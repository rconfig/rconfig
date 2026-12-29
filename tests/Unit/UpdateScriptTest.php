<?php

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Drives update.sh against a throwaway app folder. PATH is only the sandbox
 * bin folder: a recording fake for every binary that could change the host
 * (git, composer, php, supervisorctl, systemctl, runuser, chown, id, sleep),
 * plus links to an allow-list of harmless tools (sed, awk, find and so on).
 * A binary the script was not expected to call is "command not found", the
 * run fails and afterEach fails the test, so nothing real is ever reached.
 *
 * Every fake appends "[<user>] <binary> <args>" to calls.log, where <user> is
 * root unless the call came through the fake runuser. The fake Supervisor
 * keeps each program's state as a file, the fake proc folder holds the
 * processes the script inspects, and the two setup scripts in the sandbox
 * app folder are fakes too, so the real ones never run.
 */
const UPDATE_SAFE_TOOLS = [
    'bash', 'env', 'sed', 'awk', 'grep', 'cat', 'tr', 'cut', 'head', 'tail', 'dirname', 'basename',
    'readlink', 'mkdir', 'mktemp', 'rm', 'cp', 'mv', 'date', 'tee', 'find', 'getent', 'flock',
    'touch', 'ls', 'ln', 'chmod',
];

beforeEach(function () {
    $root = sys_get_temp_dir() . '/rconfig-update-' . bin2hex(random_bytes(6));

    $this->sandbox = [
        'root' => $root,
        'app' => "{$root}/app",
        'bin' => "{$root}/bin",
        'proc' => "{$root}/proc",
        'logs' => "{$root}/logs",
        'sup' => "{$root}/supervisor-state",
        'calls' => "{$root}/calls.log",
        'os-release' => "{$root}/os-release",
        'apache' => "{$root}/apache",
    ];

    foreach (['app', 'bin', 'proc', 'logs', 'sup', 'apache'] as $dir) {
        File::makeDirectory($this->sandbox[$dir], 0755, true);
    }

    buildUpdateApp($this->sandbox);
    putOsRelease($this->sandbox, "NAME=\"Rocky Linux\"\nID=\"rocky\"\nID_LIKE=\"rhel centos fedora\"\n");
    buildUpdateBin($this->sandbox);

    // Horizon is running under its new name before the upgrade.
    setProgramState($this->sandbox, 'rconfig-core-horizon', 'RUNNING');
});

afterEach(function () {
    $calls = updateCalls($this->sandbox);

    File::deleteDirectory($this->sandbox['root']);

    // Holds for every run in this file, including failures and rollbacks: root
    // never runs PHP code from the app folder, and never runs composer.
    // "php -r" only prints the PHP version and loads no app file.
    expect(array_values(preg_grep('/^\[root\] (php (?!-r )|composer )/', $calls)))->toBe([]);
});

/**
 * A minimal Core app folder with fake setup scripts.
 *
 * @param  array<string, string>  $sandbox
 */
function buildUpdateApp(array $sandbox): void
{
    $app = $sandbox['app'];

    File::copy(base_path('update.sh'), "{$app}/update.sh");
    chmod("{$app}/update.sh", 0755);

    File::put("{$app}/artisan", "<?php // fake\n");
    File::put("{$app}/composer.json", "{\n    \"name\": \"rconfig/rconfig\",\n    \"description\": \"rConfig V8 Core 8.2.19\"\n}\n");
    File::put("{$app}/.env", "APP_ENV=production\n");
    File::put("{$app}/horizon_supervisor.ini", "[program:rconfig-core-horizon]\n");
    File::makeDirectory("{$app}/.git");

    foreach (['storage/logs', 'storage/framework', 'storage/app/rconfig/data', 'bootstrap/cache'] as $dir) {
        File::makeDirectory("{$app}/{$dir}", 0755, true);
    }
    File::put("{$app}/storage/logs/laravel.log", "log\n");
    File::put("{$app}/storage/app/rconfig/data/showrun.txt", "config\n");
    File::put("{$app}/bootstrap/cache/packages.php", "<?php return [];\n");

    // The real ownership script, since chown is a recording fake here.
    File::copy(base_path('setup_permissions.sh'), "{$app}/setup_permissions.sh");
    // The real composer script too: composer, runuser and chown are fakes.
    File::copy(base_path('setup_vendor.sh'), "{$app}/setup_vendor.sh");

    foreach (['setup_supervisor.sh', 'setup_cron.sh'] as $script) {
        File::put("{$app}/{$script}", <<<SH
            #!/bin/sh
            . '{$sandbox['bin']}/.fake-lib'
            record {$script} "defer=\${RCONFIG_SUPERVISOR_DEFER_START:-}"
            SH);
        chmod("{$app}/{$script}", 0755);
    }
}

/**
 * @param  array<string, string>  $sandbox
 */
function buildUpdateBin(array $sandbox): void
{
    $bin = $sandbox['bin'];
    $calls = $sandbox['calls'];
    $sup = $sandbox['sup'];

    foreach (UPDATE_SAFE_TOOLS as $tool) {
        $path = trim((string) shell_exec('command -v ' . escapeshellarg($tool)));
        expect($path)->not->toBe('', "{$tool} is needed by the update.sh tests");
        symlink($path, "{$bin}/{$tool}");
    }

    // Shared by every fake: log the call, then fail it if FAKE_FAIL matches.
    File::put("{$bin}/.fake-lib", <<<SH
        record() {
            name="\$1"; shift
            printf '[%s] %s\\n' "\${FAKE_AS:-root}" "\$name \$*" >> '{$calls}'
            if [ -n "\${FAKE_FAIL:-}" ]; then
                case "\$name \$* " in *"\$FAKE_FAIL "*) echo "fake \$name: failing on purpose" >&2; exit 1 ;; esac
            fi
        }
        SH);

    $stat = trim((string) shell_exec('command -v stat'));

    $fakes = [
        'id' => <<<'SH'
            [ "$1" = "-u" ] && echo "${FAKE_UID:-0}"
            SH,
        'sleep' => ':',
        // The real stat, except that FAKE_CODE_OWNER decides who owns .git, so
        // both owner cases are tested whoever runs the suite.
        'stat' => <<<SH
            # chown is a fake, so the app folder never really becomes root's.
            if [ "\$1 \$2" = "-c %u" ]; then
                echo 0
                exit 0
            fi
            if [ -n "\${FAKE_CODE_OWNER:-}" ] && [ "\$1 \$2" = "-c %U" ]; then
                echo "\$FAKE_CODE_OWNER"
                exit 0
            fi
            exec {$stat} "\$@"
            SH,
        // find -execdir passes "./name" from inside its folder; the log gets the full path.
        'chown' => <<<SH
            for arg in "\$@"; do
                shift
                case "\$arg" in ./*) arg="\$(pwd)/\${arg#./}" ;; esac
                set -- "\$@" "\$arg"
            done
            record chown "\$@"
            if [ -n "\${FAKE_CHOWN_FAIL_ONCE:-}" ] && [ "\$1" = "-h" ] && [ "\${2%%:*}" = "nobody" ] && [ ! -e '{$sandbox['root']}/chown-failed' ]; then
                touch '{$sandbox['root']}/chown-failed'
                exit 1
            fi
            SH,
        'runuser' => <<<'SH'
            record runuser "$1" "$2" "$4"
            [ "$1" = "-u" ] && [ "$3" = "--" ] || { echo "fake runuser: expected -u USER --" >&2; exit 2; }
            FAKE_AS="$2"; export FAKE_AS
            shift 3
            exec "$@"
            SH,
        'git' => <<<'SH'
            record git "$@"
            if [ "$3" = "pull" ] && [ -n "${FAKE_GIT_NEW_SCRIPT:-}" ] && [ ! "$FAKE_GIT_NEW_SCRIPT" -ef "$2/update.sh" ]; then
                cp "$FAKE_GIT_NEW_SCRIPT" "$2/update.sh"
            fi
            if [ "$3" = "checkout" ] && [ -f "$2/.upstream-vhost" ]; then
                cp "$2/.upstream-vhost" "$2/rconfig-vhost.conf"
            fi
            SH,
        'apachectl' => 'record apachectl "$@"',
        // Writes a fake check script to the -o path; it records its arguments and exits FAKE_APACHE_CHECK_EXIT.
        'curl' => <<<SH
            record curl "\$@"
            out=""; previous=""
            for arg in "\$@"; do
                [ "\$previous" = "-o" ] && out="\$arg"
                previous="\$arg"
            done
            printf '#!/bin/sh\\n. %s\\nrecord apache-check "\$@"\\nexit \${FAKE_APACHE_CHECK_EXIT:-0}\\n' "'{$bin}/.fake-lib'" > "\$out"
            SH,
        'composer' => 'record composer "$@"',
        'php' => <<<'SH'
            record php "$@"
            if [ "$1" = "-r" ]; then
                printf '%s' "${FAKE_PHP_VERSION-8.4.28}"
                exit 0
            fi
            app="$(dirname "$1")"
            case "$2" in
                down) touch "$app/storage/framework/down" ;;
                up) rm -f "$app/storage/framework/down" ;;
                rconfig:check-worker-user)
                    if [ -n "${FAKE_NO_CHECK_WORKER_USER:-}" ]; then
                        echo 'ERROR  Command "rconfig:check-worker-user" is not defined.' >&2
                        exit 1
                    fi
                    if [ -n "${FAKE_WORKER_CHECK_FAILS:-}" ]; then
                        printf 'FAIL Horizon: Horizon runs as root (PID 4321). It must run as nobody only.\n'
                        printf 'OK   Scheduler cron file: /etc/cron.d/rconfig-core is root:root 0644 and runs the scheduler as nobody.\n'
                        printf 'FAIL Supervisor config: /etc/supervisord.d/rconfig-core-horizon.ini sets user=root, not nobody.\n'
                        printf 'Overall: Still running as root\nFix: Run sudo ./update.sh from %s\n' "$app"
                        exit 1
                    fi
                    printf 'OK   Horizon: Horizon runs as nobody (PID 4321).\nOverall: All good\n'
                    ;;
            esac
            SH,
        'supervisorctl' => <<<SH
            record supervisorctl "\$@"
            case "\$1" in
                status)
                    for f in '{$sup}'/*; do
                        [ -f "\$f" ] && printf '%-30s %s\\n' "\$(basename "\$f")" "\$(cat "\$f")"
                    done
                    exit 3
                    ;;
                pid) cat '{$sup}'/"\$2.pid" 2>/dev/null || echo 0 ;;
                stop) echo STOPPED > '{$sup}'/"\$2" ;;
                start) echo RUNNING > '{$sup}'/"\$2" ;;
                update)
                    # A program Supervisor did not know yet is added and,
                    # with autostart=true, started.
                    [ -f '{$sup}/rconfig-core-horizon' ] || echo RUNNING > '{$sup}/rconfig-core-horizon'
                    ;;
            esac
            SH,
        'systemctl' => <<<'SH'
            record systemctl "$@"
            case "$1" in
                is-active) [ -z "${FAKE_SUPERVISOR_STOPPED:-}" ] ;;
                cat) [ -z "${FAKE_NO_APACHE:-}" ] ;;
                list-units)
                    for unit in ${FAKE_FPM_UNITS:-}; do
                        printf '%s loaded active running PHP FastCGI\n' "$unit"
                    done
                    ;;
            esac
            SH,
    ];

    foreach ($fakes as $name => $body) {
        $needsLib = str_contains($body, 'record');
        File::put("{$bin}/{$name}", "#!/bin/sh\n" . ($needsLib ? ". '{$bin}/.fake-lib'\n" : '') . $body . "\n");
        chmod("{$bin}/{$name}", 0755);
    }
}

/**
 * @param  array<string, string>  $sandbox
 */
function putOsRelease(array $sandbox, string $contents): void
{
    File::put($sandbox['os-release'], $contents);
}

/**
 * @param  array<string, string>  $sandbox
 */
function setProgramState(array $sandbox, string $program, ?string $state, ?int $pid = null): void
{
    if ($state === null) {
        @unlink("{$sandbox['sup']}/{$program}");

        return;
    }

    File::put("{$sandbox['sup']}/{$program}", "{$state}\n");

    if ($pid !== null) {
        File::put("{$sandbox['sup']}/{$program}.pid", "{$pid}\n");
    }
}

/**
 * A process in the fake proc folder.
 *
 * @param  array<string, string>  $sandbox
 * @param  list<string>  $arguments
 */
function putProcess(array $sandbox, int $pid, array $arguments): void
{
    File::makeDirectory("{$sandbox['proc']}/{$pid}");
    File::put("{$sandbox['proc']}/{$pid}/cmdline", implode("\0", $arguments) . "\0");
}

/**
 * @param  array<string, string>  $sandbox
 * @param  list<string>  $arguments
 * @param  array<string, string>  $env
 */
function runUpdate(array $sandbox, array $arguments = ['--no-pull'], array $env = [], ?string $script = null): ProcessResult
{
    return Process::timeout(60)->env(array_merge([
        'PATH' => $sandbox['bin'],
        'RCONFIG_UPDATE_KEEP_PATH' => '1',
        'RCONFIG_OS_RELEASE' => $sandbox['os-release'],
        'RCONFIG_UPDATE_LOG_DIR' => $sandbox['logs'],
        'RCONFIG_UPDATE_LOCK' => "{$sandbox['root']}/update.lock",
        'RCONFIG_PROC_DIR' => $sandbox['proc'],
        'RCONFIG_HORIZON_START_WAIT' => '3',
        'RCONFIG_APACHE_VHOST_DIR' => $sandbox['apache'],
        'IS_DOCKER' => '',
        'RCONFIG_TEST_WEB_USER' => 'nobody',
        'RCONFIG_PERMISSIONS_TEST' => '1',
        'RCONFIG_VENDOR_TEST' => '1',
        'FAKE_CODE_OWNER' => 'nobody',
    ], $env))->run(array_merge([$script ?? "{$sandbox['app']}/update.sh"], $arguments));
}

/**
 * @param  array<string, string>  $sandbox
 * @return list<string>
 */
function updateCalls(array $sandbox): array
{
    return file_exists($sandbox['calls']) ? file($sandbox['calls'], FILE_IGNORE_NEW_LINES) : [];
}

/**
 * Whether a call contains $needle followed by a space or the end of the
 * line, so "artisan optimize" does not match "artisan optimize:clear".
 */
function callMatches(string $call, string $needle): bool
{
    return preg_match('/' . preg_quote($needle, '/') . '(?=\\s|$)/', $call) === 1;
}

/**
 * Index of the first matching call, or null.
 *
 * @param  list<string>  $calls
 */
function firstCall(array $calls, string $needle): ?int
{
    foreach ($calls as $index => $call) {
        if (callMatches($call, $needle)) {
            return $index;
        }
    }

    return null;
}

/**
 * Index of the last matching call, or null.
 *
 * @param  list<string>  $calls
 */
function lastCall(array $calls, string $needle): ?int
{
    $found = null;
    foreach ($calls as $index => $call) {
        if (callMatches($call, $needle)) {
            $found = $index;
        }
    }

    return $found;
}

/**
 * Everything the run printed. Once the log is open, stderr goes through tee
 * to stdout, so both streams are read together.
 */
function updateOutput(ProcessResult $result): string
{
    return $result->output() . $result->errorOutput();
}

function expectNoUnplannedBinary(ProcessResult $result): void
{
    expect($result->output() . $result->errorOutput())->not->toContain('command not found');
}

// --- Happy path and order -----------------------------------------------

test('a full run does every step in the right order and ends with the app up and Horizon running', function () {
    $result = runUpdate($this->sandbox);
    $calls = updateCalls($this->sandbox);
    $app = $this->sandbox['app'];

    expectNoUnplannedBinary($result);
    expect($result->successful())->toBeTrue($result->output() . $result->errorOutput());

    $order = [
        "[nobody] php {$app}/artisan down",
        'supervisorctl stop rconfig-core-horizon',
        'composer install --no-dev --no-interaction --no-scripts',
        "[nobody] php {$app}/artisan optimize:clear",
        "[nobody] php {$app}/artisan package:discover",
        "[nobody] php {$app}/artisan migrate --force",
        "[nobody] php {$app}/artisan rconfig:sync-tasks",
        "[nobody] php {$app}/artisan rconfig:redis-secure --no-restart",
        'setup_supervisor.sh defer=1',
        '[root] setup_cron.sh',
        "[nobody] php {$app}/artisan optimize",
        'supervisorctl update',
        'systemctl restart httpd',
        "[nobody] php {$app}/artisan up",
        "[nobody] php {$app}/artisan rconfig:set-config-permissions",
        "[nobody] php {$app}/artisan rconfig:check-worker-user",
    ];

    $positions = array_map(fn (string $needle): ?int => firstCall($calls, $needle), $order);

    expect($positions)->not->toContain(null)
        ->and($positions)->toBe(collect($positions)->sort()->values()->all())
        ->and(trim(File::get("{$this->sandbox['sup']}/rconfig-core-horizon")))->toBe('RUNNING')
        ->and(file_exists("{$app}/storage/framework/down"))->toBeFalse()
        ->and(updateOutput($result))->toContain('done. rConfig V8 Core is upgraded.');
});

test('every artisan call runs as the web user, from the first maintenance step on', function () {
    runUpdate($this->sandbox);
    $calls = updateCalls($this->sandbox);
    $artisan = array_values(array_filter($calls, fn (string $call): bool => str_contains($call, '/artisan ') && str_contains($call, '] php ')));

    expect(count($artisan))->toBeGreaterThan(5)
        ->and($artisan)->each->toStartWith('[nobody] php ')
        ->and($artisan[0])->toEndWith('artisan down')
        ->and(array_filter($artisan, fn (string $call): bool => callMatches($call, 'artisan down')))->toHaveCount(2);
});

test('ownership is fixed after both setup scripts and before Horizon starts', function () {
    runUpdate($this->sandbox);
    $calls = updateCalls($this->sandbox);

    $setupCron = lastCall($calls, '[root] setup_cron.sh');
    $lastChown = lastCall($calls, '[root] chown');
    $firstStart = min(array_filter([
        firstCall($calls, 'supervisorctl update'),
        firstCall($calls, 'supervisorctl start rconfig-core-horizon'),
        firstCall($calls, 'systemctl start'),
    ], fn (?int $index): bool => $index !== null));

    expect($lastChown)->not->toBeNull()
        ->and($setupCron)->not->toBeNull()
        ->and($lastChown)->toBeGreaterThan($setupCron)
        ->and($firstStart)->toBeGreaterThan($lastChown)
        ->and($calls[$lastChown])->toContain('-h nobody:');
});

test('Horizon is never started before ownership is fixed, and setup_supervisor.sh is told not to start it', function () {
    runUpdate($this->sandbox);
    $calls = updateCalls($this->sandbox);

    $lastChown = lastCall($calls, '[root] chown');
    $starts = array_keys(array_filter($calls, fn (string $call): bool => str_contains($call, 'supervisorctl update')
        || str_contains($call, 'supervisorctl start')
        || str_contains($call, 'systemctl start')));

    expect(firstCall($calls, 'setup_supervisor.sh defer=1'))->not->toBeNull()
        ->and($starts)->not->toBeEmpty()
        ->and(min($starts))->toBeGreaterThan($lastChown);
});

test('git runs as the owner of the code, and composer always as the web user with only vendor lent to it', function (string $codeOwner, bool $vendorExists) {
    $vendor = "{$this->sandbox['app']}/vendor";
    if ($vendorExists) {
        File::makeDirectory($vendor, 0755);
    }

    $result = runUpdate($this->sandbox, [], [
        'FAKE_GIT_NEW_SCRIPT' => "{$this->sandbox['app']}/update.sh",
        'FAKE_CODE_OWNER' => $codeOwner,
    ]);
    $calls = updateCalls($this->sandbox);
    $composer = firstCall($calls, 'composer install');

    expect($result->successful())->toBeTrue(updateOutput($result))
        ->and($calls[firstCall($calls, 'git -C')])->toStartWith("[{$codeOwner}] ")
        ->and($calls[$composer])->toStartWith('[nobody] ')
        ->and($calls[$composer - 1])->toMatch('#^\[nobody\] |^\[root\] runuser #')
        ->and(implode("\n", array_slice($calls, 0, $composer)))->toMatch('#chown -hR nobody:\d+ ' . preg_quote($vendor, '#') . '$#m')
        ->and($calls[$composer + 1])->toMatch('#^\[root\] chown -hR root:\d+ ' . preg_quote($vendor, '#') . '$#');
})->with(['nobody', 'daemon', 'root'])->with(['vendor exists' => true, 'vendor is missing' => false]);

test('root takes ownership of the code after the pull and before composer', function () {
    $result = runUpdate($this->sandbox, [], ['FAKE_GIT_NEW_SCRIPT' => "{$this->sandbox['app']}/update.sh"]);
    $calls = updateCalls($this->sandbox);
    $app = $this->sandbox['app'];
    $artisan = array_keys(preg_grep('#^\[root\] chown -hR root:\d+ ' . preg_quote("{$app}/artisan", '#') . '$#', $calls));

    expect($result->successful())->toBeTrue(updateOutput($result))
        ->and($artisan)->toHaveCount(2)
        ->and($artisan[0])->toBeGreaterThan(firstCall($calls, 'git -C'))
        ->and($artisan[0])->toBeLessThan(firstCall($calls, 'composer install'))
        ->and($artisan[1])->toBeGreaterThan(firstCall($calls, '[root] setup_cron.sh'))
        ->and($artisan[1])->toBeLessThan(firstCall($calls, 'supervisorctl update'));
});

test('vendor is handed back when composer fails', function () {
    File::makeDirectory("{$this->sandbox['app']}/vendor", 0755);

    $result = runUpdate($this->sandbox, ['--no-pull'], ['FAKE_CODE_OWNER' => 'root', 'FAKE_FAIL' => 'composer install']);
    $calls = updateCalls($this->sandbox);

    expect($result->exitCode())->toBe(1)
        ->and(updateOutput($result))->toContain("the step 'composer install' failed")
        ->and($calls[firstCall($calls, 'composer install') + 1])->toMatch('#^\[root\] chown -hR root:\d+ .*/vendor$#')
        ->and(firstCall($calls, 'artisan migrate'))->toBeNull();
});

test('a vendor symlink is refused before anything is handed over', function () {
    symlink($this->sandbox['logs'], "{$this->sandbox['app']}/vendor");

    $result = runUpdate($this->sandbox, ['--no-pull'], ['FAKE_CODE_OWNER' => 'root']);
    $calls = updateCalls($this->sandbox);

    expect($result->exitCode())->toBe(1)
        ->and(updateOutput($result))->toContain('vendor is a symlink')
        ->and(preg_grep('/ chown -hR nobody:/', $calls))->toBe([])
        ->and(firstCall($calls, 'composer install'))->toBeNull();
});

test('an unusable web user stops the run before anything changes', function (string $webUser, string $message) {
    $result = runUpdate($this->sandbox, [], ['RCONFIG_TEST_WEB_USER' => $webUser]);
    $calls = updateCalls($this->sandbox);

    expect($result->exitCode())->toBe(1)
        ->and(updateOutput($result))->toContain($message)
        ->and(updateOutput($result))->toContain('Nothing was changed')
        ->and(firstCall($calls, 'supervisorctl stop'))->toBeNull()
        ->and(firstCall($calls, '] git'))->toBeNull();
})->with([
    'missing user' => ['rconfig_no_such_user', "web user 'rconfig_no_such_user' does not exist"],
    'uid 0' => ['root', 'must never run as root'],
]);

test('stale compiled manifests are removed after composer so artisan can boot without dev packages', function () {
    $result = runUpdate($this->sandbox);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(file_exists("{$this->sandbox['app']}/bootstrap/cache/packages.php"))->toBeFalse();
});

// --- Ownership fix only touches what needs it -------------------------------

test('the ownership fix passes every file not owned by the web user to chown -h', function () {
    $result = runUpdate($this->sandbox);
    $chowned = implode("\n", array_filter(updateCalls($this->sandbox), fn (string $call): bool => str_contains($call, '] chown -h nobody:')));
    $app = $this->sandbox['app'];

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and($chowned)->toContain("{$app}/storage/logs/laravel.log")
        ->and($chowned)->toContain("{$app}/storage/app/rconfig/data/showrun.txt")
        ->and($chowned)->toContain("{$app}/bootstrap/cache");
});

test('the ownership fix leaves files already owned by the web user alone', function () {
    $app = $this->sandbox['app'];

    // The suite runs as root here and as an ordinary user in CI. As root the
    // tree is handed to nobody; otherwise the current user is the web user.
    if (posix_geteuid() === 0) {
        $webUser = 'nobody';
        $nobody = posix_getpwnam('nobody');
        foreach (['storage', 'bootstrap'] as $dir) {
            $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$app}/{$dir}", FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
            foreach ([new SplFileInfo("{$app}/{$dir}"), ...$items] as $item) {
                chown($item->getPathname(), $nobody['uid']);
                chgrp($item->getPathname(), $nobody['gid']);
            }
        }
        chown("{$app}/.env", $nobody['uid']);
        chgrp("{$app}/.env", $nobody['gid']);
        // One file still owned by root, as an older release would leave it.
        File::put("{$app}/storage/logs/root-owned.log", "x\n");
        chown("{$app}/storage/logs/root-owned.log", 0);
    } else {
        $webUser = posix_getpwuid(posix_geteuid())['name'];
    }

    $result = runUpdate($this->sandbox, env: ['RCONFIG_TEST_WEB_USER' => $webUser]);
    $chowns = array_values(array_filter(updateCalls($this->sandbox), fn (string $call): bool => str_contains($call, "] chown -h {$webUser}:")));

    expect($result->successful())->toBeTrue($result->errorOutput());

    if (posix_geteuid() === 0) {
        // The down file: the fake runuser does not switch user, so it is
        // root's here. On a real host the web user writes it.
        $paths = collect($chowns)
            ->flatMap(fn (string $call): array => array_slice(explode(' ', $call), 4))
            ->unique()->sort()->values()->all();

        expect($paths)->toBe(["{$app}/storage/framework/down", "{$app}/storage/logs/root-owned.log"]);
    } else {
        expect($chowns)->toBe([]);
    }
});

// --- git pull and the re-exec -------------------------------------------------

test('after git pull the rest of the run uses the new copy of the script', function () {
    $new = "{$this->sandbox['root']}/update-new.sh";
    $marker = "printf '[new-script] started %s\\n' \"\$*\" >> '{$this->sandbox['calls']}'";
    File::put($new, preg_replace('/^set -Eeuo pipefail$/m', "set -Eeuo pipefail\n{$marker}", File::get(base_path('update.sh')), 1));

    $result = runUpdate($this->sandbox, [], ['FAKE_GIT_NEW_SCRIPT' => $new]);
    $calls = updateCalls($this->sandbox);

    $pull = firstCall($calls, 'git -C');
    $started = firstCall($calls, '[new-script] started --no-pull --resumed');

    expect($result->successful())->toBeTrue($result->output() . $result->errorOutput())
        ->and($calls[$pull])->toContain("git -C {$this->sandbox['app']} pull --ff-only")
        ->and($started)->toBeGreaterThan($pull)
        ->and(firstCall($calls, 'composer install'))->toBeGreaterThan($started)
        ->and(lastCall($calls, 'rconfig:check-worker-user'))->toBeGreaterThan($started)
        ->and(count(array_filter($calls, fn (string $call): bool => str_contains($call, 'composer install'))))->toBe(1);
});

test('the resumed run keeps the options it was given', function () {
    $result = runUpdate($this->sandbox, ['--skip-redis-secure'], ['FAKE_GIT_NEW_SCRIPT' => "{$this->sandbox['app']}/update.sh"]);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(firstCall(updateCalls($this->sandbox), 'rconfig:redis-secure'))->toBeNull()
        ->and(updateOutput($result))->toContain('skipped (--skip-redis-secure)');
});

test('--no-pull skips git entirely', function () {
    $result = runUpdate($this->sandbox, ['--no-pull']);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(firstCall(updateCalls($this->sandbox), '] git'))->toBeNull()
        ->and(firstCall(updateCalls($this->sandbox), 'composer install'))->not->toBeNull();
});

// --- Failures -------------------------------------------------------------------

test('a failure at a step stops the run, says which step, and runs nothing after it', function (string $fail, string $step, string $nextCall, string $message) {
    $result = runUpdate($this->sandbox, ['--no-pull'], ['FAKE_FAIL' => $fail]);
    $calls = updateCalls($this->sandbox);

    expectNoUnplannedBinary($result);
    expect($result->exitCode())->toBe(1)
        ->and(updateOutput($result))->toContain("the step '{$step}' failed")
        ->and(updateOutput($result))->toContain($message)
        ->and(firstCall($calls, $nextCall))->toBeNull()
        ->and(updateOutput($result))->not->toContain('done. rConfig V8 Core is upgraded.');
})->with([
    'composer' => ['composer install', 'composer install', 'artisan optimize:clear', 'left in maintenance mode'],
    'ownership' => ['chown -h', 'file ownership', 'composer install', 'left in maintenance mode'],
    'code ownership' => ['chown -hR', 'file ownership', 'composer install', 'left in maintenance mode'],
    'migrate' => ['artisan migrate', 'migrate', '[root] setup_supervisor.sh', 'left in maintenance mode'],
    'setup_supervisor.sh' => ['setup_supervisor.sh defer=1', 'Supervisor config', '[root] setup_cron.sh', 'left in maintenance mode'],
    'setup_cron.sh' => ['setup_cron.sh defer=', 'scheduler cron file', 'artisan optimize', 'left in maintenance mode'],
    'rebuild caches' => ['artisan optimize', 'rebuild caches', 'supervisorctl update', 'left in maintenance mode'],
    'start Horizon' => ['supervisorctl update', 'start Horizon', 'systemctl restart', 'left in maintenance mode'],
    'web server' => ['systemctl restart httpd', 'restart the web server', 'artisan up', 'left in maintenance mode'],
]);

test('a chown that fails once, for example on a file that vanished, gets a second pass', function () {
    $result = runUpdate($this->sandbox, env: ['FAKE_CHOWN_FAIL_ONCE' => '1']);

    expect($result->successful())->toBeTrue(updateOutput($result))
        ->and(updateOutput($result))->toContain('trying once more');
});

test('a failure after code changes leaves the app in maintenance mode with Horizon stopped', function () {
    $result = runUpdate($this->sandbox, ['--no-pull'], ['FAKE_FAIL' => 'artisan migrate']);

    expect(file_exists("{$this->sandbox['app']}/storage/framework/down"))->toBeTrue()
        ->and(trim(File::get("{$this->sandbox['sup']}/rconfig-core-horizon")))->toBe('STOPPED')
        ->and(updateOutput($result))->toContain('sudo ./update.sh --no-pull');
});

test('a failed git pull rolls back: Horizon restarts and the app comes back up', function () {
    $result = runUpdate($this->sandbox, [], ['FAKE_FAIL' => 'git -C']);
    $calls = updateCalls($this->sandbox);

    expect($result->exitCode())->toBe(1)
        ->and(updateOutput($result))->toContain("the step 'git pull' failed")
        ->and(updateOutput($result))->toContain('Nothing was changed')
        ->and(firstCall($calls, 'composer'))->toBeNull()
        ->and(firstCall($calls, 'artisan up'))->toBeGreaterThan(firstCall($calls, 'git -C'))
        ->and(trim(File::get("{$this->sandbox['sup']}/rconfig-core-horizon")))->toBe('RUNNING')
        ->and(file_exists("{$this->sandbox['app']}/storage/framework/down"))->toBeFalse();
});

test('a failure stopping Horizon rolls back and never pulls', function () {
    $result = runUpdate($this->sandbox, [], ['FAKE_FAIL' => 'supervisorctl stop']);
    $calls = updateCalls($this->sandbox);

    expect($result->exitCode())->toBe(1)
        ->and(updateOutput($result))->toContain("the step 'stop Horizon' failed")
        ->and(firstCall($calls, '] git'))->toBeNull()
        ->and(file_exists("{$this->sandbox['app']}/storage/framework/down"))->toBeFalse();
});

test('a failed worker check after the app is up says the app is up, lists the failed checks and gives the fix', function () {
    $result = runUpdate($this->sandbox, ['--no-pull'], ['FAKE_WORKER_CHECK_FAILS' => '1']);
    $output = updateOutput($result);

    expect($result->exitCode())->toBe(1)
        ->and($output)->toContain("the step 'check the worker user' failed (exit 1)")
        ->and($output)->toContain('The upgrade itself finished. rConfig is up and running.')
        ->and($output)->toContain("Failed checks:\nupdate:   FAIL Horizon: Horizon runs as root (PID 4321).")
        ->and($output)->toContain('update:   FAIL Supervisor config:')
        ->and($output)->not->toContain('update:   OK')
        ->and($output)->toContain("Fix: correct each failed check, then run: cd {$this->sandbox['app']} && sudo ./update.sh --no-pull")
        ->and($output)->not->toContain('left in maintenance mode and Horizon is stopped')
        ->and($output)->not->toContain('done. rConfig V8 Core is upgraded.')
        ->and(file_exists("{$this->sandbox['app']}/storage/framework/down"))->toBeFalse()
        ->and(trim(File::get("{$this->sandbox['sup']}/rconfig-core-horizon")))->toBe('RUNNING');
});

test('a failed worker check on a box that was already in maintenance mode says it was left that way', function () {
    touch("{$this->sandbox['app']}/storage/framework/down");

    $result = runUpdate($this->sandbox, ['--no-pull'], ['FAKE_WORKER_CHECK_FAILS' => '1']);

    expect($result->exitCode())->toBe(1)
        ->and(updateOutput($result))->toContain('left in maintenance mode as it was before this run')
        ->and(updateOutput($result))->not->toContain('rConfig is up and running');
});

test('Horizon that never reaches RUNNING fails the run', function () {
    // The fake start leaves the program in BACKOFF instead of RUNNING.
    File::put("{$this->sandbox['bin']}/supervisorctl", str_replace(
        'start) echo RUNNING >',
        'start) echo BACKOFF >',
        File::get("{$this->sandbox['bin']}/supervisorctl")
    ));

    $result = runUpdate($this->sandbox);

    expect($result->exitCode())->toBe(1)
        ->and(updateOutput($result))->toContain('did not reach RUNNING within 3 seconds')
        ->and(firstCall(updateCalls($this->sandbox), 'systemctl restart'))->toBeNull();
});

// --- Horizon program names ----------------------------------------------------------

test('the old horizon program is stopped when it runs this install', function () {
    setProgramState($this->sandbox, 'rconfig-core-horizon', null);
    setProgramState($this->sandbox, 'horizon', 'RUNNING', 4242);
    putProcess($this->sandbox, 4242, ['php', "{$this->sandbox['app']}/artisan", 'horizon']);

    $result = runUpdate($this->sandbox);
    $calls = updateCalls($this->sandbox);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(firstCall($calls, 'supervisorctl stop horizon'))->toBeLessThan(firstCall($calls, 'composer install'))
        ->and(firstCall($calls, 'supervisorctl stop rconfig-core-horizon'))->toBeNull()
        ->and(trim(File::get("{$this->sandbox['sup']}/rconfig-core-horizon")))->toBe('RUNNING');
});

test('a horizon program that runs another app, such as rConfig PRO, is left alone', function () {
    setProgramState($this->sandbox, 'horizon', 'RUNNING', 5151);
    putProcess($this->sandbox, 5151, ['php', "{$this->sandbox['app']}8/artisan", 'horizon']);

    $result = runUpdate($this->sandbox);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(firstCall(updateCalls($this->sandbox), 'supervisorctl stop horizon'))->toBeNull()
        ->and(firstCall(updateCalls($this->sandbox), 'supervisorctl stop rconfig-core-horizon'))->not->toBeNull()
        ->and(updateOutput($result))->toContain('leaving the horizon program alone')
        ->and(trim(File::get("{$this->sandbox['sup']}/horizon")))->toBe('RUNNING');
});

test('a stopped or unknown rconfig-core-horizon is not stopped again, and is started at the end', function (?string $state) {
    setProgramState($this->sandbox, 'rconfig-core-horizon', $state);

    $result = runUpdate($this->sandbox);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(firstCall(updateCalls($this->sandbox), 'supervisorctl stop'))->toBeNull()
        ->and(trim(File::get("{$this->sandbox['sup']}/rconfig-core-horizon")))->toBe('RUNNING');
})->with(['STOPPED' => 'STOPPED', 'not known to Supervisor' => null]);

test('supervisord is started first when it is not running', function () {
    $result = runUpdate($this->sandbox, env: ['FAKE_SUPERVISOR_STOPPED' => '1']);
    $calls = updateCalls($this->sandbox);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(firstCall($calls, 'systemctl start supervisord'))->toBeLessThan(firstCall($calls, 'supervisorctl update'));
});

// --- Redis ------------------------------------------------------------------------------

test('redis-secure is skipped with a warning when another app\'s Horizon is running', function () {
    putProcess($this->sandbox, 7001, ['php', '/var/www/html/rconfig8/artisan', 'horizon']);

    $result = runUpdate($this->sandbox);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(firstCall(updateCalls($this->sandbox), 'rconfig:redis-secure'))->toBeNull()
        ->and(updateOutput($result))->toContain("another app's Horizon is running");
});

test('a Horizon worker subcommand from another app does not count as its Horizon', function () {
    putProcess($this->sandbox, 7002, ['php', '/var/www/html/rconfig8/artisan', 'horizon:work', 'redis']);

    runUpdate($this->sandbox);

    expect(firstCall(updateCalls($this->sandbox), 'rconfig:redis-secure --no-restart'))->not->toBeNull();
});

test('a failed redis-secure is a warning and the upgrade carries on', function () {
    $result = runUpdate($this->sandbox, env: ['FAKE_FAIL' => 'artisan rconfig:redis-secure']);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(updateOutput($result))->toContain('rconfig:redis-secure failed')
        ->and(firstCall(updateCalls($this->sandbox), 'setup_supervisor.sh'))->not->toBeNull();
});

// --- check-worker-user ------------------------------------------------------------------

test('check-worker-user always runs, as the web user, and its output reaches the log', function () {
    $result = runUpdate($this->sandbox);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(firstCall(updateCalls($this->sandbox), "[nobody] php {$this->sandbox['app']}/artisan rconfig:check-worker-user"))->not->toBeNull()
        ->and(updateOutput($result))->toContain('Overall: All good')
        ->and(updateOutput($result))->toContain('done. rConfig V8 Core is upgraded.');
});

test('a missing check-worker-user command fails the run instead of being skipped', function () {
    $result = runUpdate($this->sandbox, ['--no-pull'], ['FAKE_NO_CHECK_WORKER_USER' => '1']);

    expect($result->exitCode())->toBe(1)
        ->and(updateOutput($result))->toContain('Command "rconfig:check-worker-user" is not defined.')
        ->and(updateOutput($result))->toContain("the step 'check the worker user' failed")
        ->and(updateOutput($result))->toContain('none listed, see the output above.')
        ->and(updateOutput($result))->not->toContain('done. rConfig V8 Core is upgraded.');
});

// --- Re-runs and maintenance mode -------------------------------------------------------

test('running it twice gives the same calls and the same end state', function () {
    // mktemp names differ on each run; they show up when the code owner is not root, as in CI.
    $callsWithoutTempNames = fn (): array => preg_replace('/tmp\.[A-Za-z0-9]{10}\b/', 'tmp.XXXXXXXXXX', updateCalls($this->sandbox));

    // The first run would otherwise create it, and the second would find it.
    File::makeDirectory("{$this->sandbox['app']}/vendor", 0755);

    $first = runUpdate($this->sandbox);
    $firstCalls = $callsWithoutTempNames();
    unlink($this->sandbox['calls']);
    // On a real host package:discover writes this again; artisan is a fake here.
    File::put("{$this->sandbox['app']}/bootstrap/cache/packages.php", "<?php return [];\n");

    $second = runUpdate($this->sandbox);

    expect($first->successful())->toBeTrue($first->errorOutput())
        ->and($second->successful())->toBeTrue($second->errorOutput())
        ->and($callsWithoutTempNames())->toBe($firstCalls)
        ->and(trim(File::get("{$this->sandbox['sup']}/rconfig-core-horizon")))->toBe('RUNNING')
        ->and(file_exists("{$this->sandbox['app']}/storage/framework/down"))->toBeFalse();
});

test('an app that was already in maintenance mode is left in maintenance mode', function () {
    File::put("{$this->sandbox['app']}/storage/framework/down", '{}');

    $result = runUpdate($this->sandbox, [], ['FAKE_GIT_NEW_SCRIPT' => "{$this->sandbox['app']}/update.sh"]);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(firstCall(updateCalls($this->sandbox), 'artisan up'))->toBeNull()
        ->and(file_exists("{$this->sandbox['app']}/storage/framework/down"))->toBeTrue()
        ->and(updateOutput($result))->toContain('was already in maintenance mode');
});

test('a second run cannot start while one holds the lock', function () {
    $lock = fopen("{$this->sandbox['root']}/update.lock", 'c');
    flock($lock, LOCK_EX);

    $result = runUpdate($this->sandbox);

    flock($lock, LOCK_UN);
    fclose($lock);

    expect($result->exitCode())->toBe(1)
        ->and(updateOutput($result))->toContain('another update.sh run is in progress')
        ->and(updateCalls($this->sandbox))->toBe([]);
});

test('the run is logged to a file', function () {
    runUpdate($this->sandbox);

    $logs = File::glob("{$this->sandbox['logs']}/rconfig-core-update-*.log");

    expect($logs)->toHaveCount(1)
        ->and(File::get($logs[0]))->toContain('==> migrate');
});

// --- Web server ------------------------------------------------------------------------------

test('Ubuntu restarts apache2 and any active php-fpm unit', function () {
    putOsRelease($this->sandbox, "NAME=\"Ubuntu\"\nID=ubuntu\nID_LIKE=debian\n");

    $result = runUpdate($this->sandbox, env: ['FAKE_FPM_UNITS' => 'php8.4-fpm.service']);
    $calls = updateCalls($this->sandbox);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(firstCall($calls, 'systemctl restart apache2'))->not->toBeNull()
        ->and(firstCall($calls, 'systemctl restart php8.4-fpm.service'))->not->toBeNull()
        ->and(firstCall($calls, 'systemctl restart httpd'))->toBeNull();
});

// --- Refusals ----------------------------------------------------------------------------------

test('it refuses to run as a user other than root', function () {
    $result = runUpdate($this->sandbox, env: ['FAKE_UID' => '1000']);

    expect($result->exitCode())->toBe(1)
        ->and(updateOutput($result))->toContain('must be run as root')
        ->and(updateCalls($this->sandbox))->toBe([]);
});

test('it refuses to run from a folder that is not a Core install', function () {
    $elsewhere = "{$this->sandbox['root']}/elsewhere";
    File::makeDirectory($elsewhere);
    File::copy(base_path('update.sh'), "{$elsewhere}/update.sh");
    chmod("{$elsewhere}/update.sh", 0755);

    $result = runUpdate($this->sandbox, script: "{$elsewhere}/update.sh");

    expect($result->exitCode())->toBe(1)
        ->and(updateOutput($result))->toContain('is not an rConfig V8 Core install')
        ->and(updateCalls($this->sandbox))->toBe([]);
});

test('it refuses to upgrade an rConfig PRO folder', function () {
    File::put("{$this->sandbox['app']}/composer.json", "{\n    \"name\": \"rconfig/rconfig\",\n    \"description\": \"rConfig V8 8.4.0\"\n}\n");

    $result = runUpdate($this->sandbox);

    expect($result->exitCode())->toBe(1)
        ->and(updateOutput($result))->toContain('This script only upgrades Core')
        ->and(updateCalls($this->sandbox))->toBe([]);
});

test('it refuses to run on an unsupported OS', function () {
    putOsRelease($this->sandbox, "NAME=\"Arch Linux\"\nID=arch\n");

    $result = runUpdate($this->sandbox);

    expect($result->exitCode())->toBe(1)
        ->and(updateOutput($result))->toContain('unsupported OS (ID=arch')
        ->and(updateOutput($result))->toContain('Supported: Rocky, AlmaLinux, RHEL and CentOS 8 or 9, and Ubuntu 22.04 or later.')
        ->and(updateCalls($this->sandbox))->toBe([]);
});

test('it refuses Amazon Linux before changing anything and says how to stay on the current version', function () {
    putOsRelease($this->sandbox, "NAME=\"Amazon Linux\"\nID=\"amzn\"\nID_LIKE=\"fedora\"\nVERSION_ID=\"2023\"\n");

    $result = runUpdate($this->sandbox);
    $output = updateOutput($result);
    $app = $this->sandbox['app'];
    $owner = 'nobody';

    expect($result->exitCode())->toBe(1)
        ->and($output)->toContain('update: ERROR: Amazon Linux is no longer supported from 8.2.19. Stay on your current version and contact support. Supported: Rocky, AlmaLinux, RHEL and CentOS 8 or 9, and Ubuntu 22.04 or later.')
        ->and($output)->toContain("cd {$app} && sudo -u {$owner} git reset --keep ORIG_HEAD")
        ->and($output)->toContain("cd {$app} && sudo -u {$owner} composer install --no-dev --optimize-autoloader")
        ->and($output)->not->toContain('--no-pull')
        ->and($output)->not->toContain('Fix the error above')
        ->and(updateCalls($this->sandbox))->toBe([])
        ->and(file_exists("{$app}/storage/framework/down"))->toBeFalse();
});

test('it refuses a PHP older than the minimum before maintenance mode or the pull, and changes nothing', function (string $version) {
    $result = runUpdate($this->sandbox, [], ['FAKE_PHP_VERSION' => $version]);
    $output = updateOutput($result);
    $problem = $version === ''
        ? 'could not read the PHP version, and this rConfig release needs PHP 8.4.28 or later.'
        : "PHP {$version} is older than 8.4.28, the minimum for this rConfig release.";

    expectNoUnplannedBinary($result);
    expect($result->exitCode())->toBe(1)
        ->and($output)->toContain("update: ERROR: {$problem} Upgrade PHP to 8.4.28 or later, then run this script again.")
        ->and($output)->toContain('Nothing was changed.')
        ->and(updateCalls($this->sandbox))->toBe(['[root] php -r echo PHP_VERSION;'])
        ->and(file_exists("{$this->sandbox['app']}/storage/framework/down"))->toBeFalse()
        ->and(trim(File::get("{$this->sandbox['sup']}/rconfig-core-horizon")))->toBe('RUNNING');
})->with([
    'one patch behind' => '8.4.27',
    'older minor' => '8.3.36',
    'version unreadable' => '',
]);

test('a PHP at or above the minimum passes the check', function (string $version, string $shown) {
    $result = runUpdate($this->sandbox, [], ['FAKE_PHP_VERSION' => $version, 'FAKE_GIT_NEW_SCRIPT' => "{$this->sandbox['app']}/update.sh"]);
    $calls = updateCalls($this->sandbox);

    expect($result->successful())->toBeTrue(updateOutput($result))
        ->and(updateOutput($result))->toContain("update: PHP {$shown}\n")
        ->and(updateOutput($result))->not->toContain('older than 8.4.28')
        ->and(firstCall($calls, 'php -r'))->toBeLessThan(firstCall($calls, 'artisan down'))
        ->and(firstCall($calls, 'php -r'))->toBeLessThan(firstCall($calls, 'git -C'));
})->with([
    'exact minimum' => ['8.4.28', '8.4.28'],
    'distribution build string' => ['8.4.30-1+ubuntu22.04.1+deb.sury.org+1', '8.4.30'],
    'next minor' => ['8.5.0', '8.5.0'],
]);

test('the first upgrade from a script without the check warns on an older PHP and finishes, since the pull already happened', function () {
    // The copy on disk predates the check, as on a box upgrading into this
    // release. git pull brings in the current script, which resumes.
    $app = $this->sandbox['app'];
    $new = "{$this->sandbox['root']}/update-new.sh";
    File::copy(base_path('update.sh'), $new);
    File::put("{$app}/update.sh", str_replace('MIN_PHP_VERSION="8.4.28"', 'MIN_PHP_VERSION="0.0.0"', File::get(base_path('update.sh'))));

    $result = runUpdate($this->sandbox, [], ['FAKE_PHP_VERSION' => '8.4.27', 'FAKE_GIT_NEW_SCRIPT' => $new]);
    $calls = updateCalls($this->sandbox);

    expectNoUnplannedBinary($result);
    expect($result->successful())->toBeTrue(updateOutput($result))
        ->and(updateOutput($result))->toContain('update: WARNING: PHP 8.4.27 is older than 8.4.28, the minimum for this rConfig release. The upgrade carries on because the new code is already in place.')
        ->and(firstCall($calls, 'composer install'))->toBeGreaterThan(firstCall($calls, 'git -C'))
        ->and(updateOutput($result))->toContain('done. rConfig V8 Core is upgraded.');
});

test('a --no-pull run on an older PHP warns and finishes, since the files are already updated', function () {
    $result = runUpdate($this->sandbox, ['--no-pull'], ['FAKE_PHP_VERSION' => '8.4.27']);

    expectNoUnplannedBinary($result);
    expect($result->successful())->toBeTrue(updateOutput($result))
        ->and(updateOutput($result))->toContain('update: WARNING: PHP 8.4.27 is older than 8.4.28')
        ->and(firstCall(updateCalls($this->sandbox), 'composer install'))->not->toBeNull()
        ->and(updateOutput($result))->toContain('done. rConfig V8 Core is upgraded.');
});

test('it refuses to run inside Docker', function () {
    $result = runUpdate($this->sandbox, env: ['IS_DOCKER' => 'true']);

    expect($result->exitCode())->toBe(1)
        ->and(updateOutput($result))->toContain('Docker')
        ->and(updateCalls($this->sandbox))->toBe([]);
});

test('it refuses an unknown option before doing anything', function () {
    $result = runUpdate($this->sandbox, ['--force']);

    expect($result->exitCode())->toBe(1)
        ->and(updateOutput($result))->toContain("unknown option '--force'")
        ->and(updateOutput($result))->toContain('sudo -u <web user> php artisan up')
        ->and(updateCalls($this->sandbox))->toBe([]);
});

// --- Apache site configuration and security check --------------------------------------------------

/**
 * An install set up by an old setup_apache.sh: Apache links to a file with
 * local edits in the app folder. .upstream-vhost is what the fake git checkout
 * restores. Returns the path Apache loads.
 *
 * @param  array<string, string>  $sandbox
 */
function linkApacheIntoApp(array $sandbox, string $file, string $contents = "ServerName netops.example.org\n"): string
{
    $link = "{$sandbox['apache']}/rconfig-vhost.conf";
    File::put("{$sandbox['app']}/{$file}", $contents);
    File::put("{$sandbox['app']}/.upstream-vhost", "ServerName YourServerName\n");
    symlink("{$sandbox['app']}/{$file}", $link);

    return $link;
}

/**
 * Files left in the Apache folder, including hidden staging files.
 *
 * @param  array<string, string>  $sandbox
 * @return list<string>
 */
function apacheFolder(array $sandbox): array
{
    return array_values(array_diff(scandir($sandbox['apache']), ['.', '..']));
}

test('a site configuration linked from the app folder becomes a root owned file with the same contents, before the restart', function (string $file) {
    $link = linkApacheIntoApp($this->sandbox, $file);

    $result = runUpdate($this->sandbox);
    $calls = updateCalls($this->sandbox);

    expectNoUnplannedBinary($result);
    expect($result->successful())->toBeTrue(updateOutput($result))
        ->and(is_link($link))->toBeFalse()
        ->and(File::get($link))->toBe("ServerName netops.example.org\n")
        ->and(fileperms($link) & 0777)->toBe(0644)
        ->and(apacheFolder($this->sandbox))->toBe(['rconfig-vhost.conf'])
        ->and(implode("\n", $calls))->toContain("[root] chown root:root {$this->sandbox['apache']}/.rconfig-vhost.")
        ->and(firstCall($calls, 'chown root:root'))->toBeLessThan(firstCall($calls, 'systemctl restart httpd'))
        ->and(firstCall($calls, 'apachectl configtest'))->toBeLessThan(firstCall($calls, 'systemctl restart httpd'));

    // What the web user does to the old file afterwards no longer reaches Apache.
    File::put("{$this->sandbox['app']}/{$file}", "planted\n");
    expect(File::get($link))->toBe("ServerName netops.example.org\n");
})->with(['rconfig-vhost.conf', 'rconfig-vhost.local.conf']);

test('the tracked vhost file is restored once its edits are in the Apache folder', function () {
    linkApacheIntoApp($this->sandbox, 'rconfig-vhost.conf');

    $result = runUpdate($this->sandbox);

    expect($result->successful())->toBeTrue(updateOutput($result))
        ->and(File::get("{$this->sandbox['app']}/rconfig-vhost.conf"))->toBe("ServerName YourServerName\n");
});

test('a link under another name, or one that reaches the app folder through a second link, is replaced too', function () {
    $app = $this->sandbox['app'];
    $custom = "{$this->sandbox['apache']}/custom.conf";
    File::put("{$app}/rconfig-vhost.local.conf", "ServerName netops.example.org\n");
    symlink("{$app}/rconfig-vhost.local.conf", "{$this->sandbox['root']}/available.conf");
    symlink("{$this->sandbox['root']}/available.conf", $custom);

    $result = runUpdate($this->sandbox);

    expect($result->successful())->toBeTrue(updateOutput($result))
        ->and(is_link($custom))->toBeFalse()
        ->and(File::get($custom))->toBe("ServerName netops.example.org\n");
});

test('the old file is read as the web user, so a link planted in its place cannot make root copy a private file', function () {
    $app = $this->sandbox['app'];
    $link = linkApacheIntoApp($this->sandbox, 'rconfig-vhost.local.conf');
    unlink("{$app}/rconfig-vhost.local.conf");
    File::put("{$this->sandbox['root']}/shadow", "secret\n");
    symlink("{$this->sandbox['root']}/shadow", "{$app}/rconfig-vhost.local.conf");

    // The fake runuser refuses, as the kernel would for a file only root can read.
    $result = runUpdate($this->sandbox, env: ['FAKE_FAIL' => 'runuser -u nobody cat']);
    $calls = updateCalls($this->sandbox);

    expect(updateOutput($result))->toContain("could not read {$link} as nobody")
        ->and(firstCall($calls, 'runuser -u nobody cat'))->not->toBeNull()
        ->and(is_link($link))->toBeTrue()
        ->and(apacheFolder($this->sandbox))->toBe(['rconfig-vhost.conf']);
});

test('a dangling link into the app folder is a warning and the upgrade carries on to the final check', function () {
    $link = linkApacheIntoApp($this->sandbox, 'rconfig-vhost.local.conf');
    unlink("{$this->sandbox['app']}/rconfig-vhost.local.conf");

    $result = runUpdate($this->sandbox);

    expect(updateOutput($result))->toContain("could not read {$link} as nobody")
        ->and(firstCall(updateCalls($this->sandbox), 'artisan rconfig:check-worker-user'))->not->toBeNull()
        ->and(apacheFolder($this->sandbox))->toBe(['rconfig-vhost.conf']);
});

test('lines that are not in the shipped template are listed for review', function () {
    $app = $this->sandbox['app'];
    File::put("{$app}/rconfig-vhost.conf.dist", "<VirtualHost *:80>\nDocumentRoot PWD/public\n</VirtualHost>\n");
    linkApacheIntoApp($this->sandbox, 'rconfig-vhost.local.conf', "<VirtualHost *:80>\nDocumentRoot {$app}/public\nCustomLog \"|/bin/evil\" combined\n</VirtualHost>\n");

    $output = updateOutput(runUpdate($this->sandbox));

    expect($output)->toContain('are not in the shipped template')
        ->and($output)->toContain("\nCustomLog \"|/bin/evil\" combined\n")
        ->and($output)->not->toContain("\nDocumentRoot {$app}/public\n");
});

test('a rejected Apache config is a warning, and the link is never put back', function () {
    $link = linkApacheIntoApp($this->sandbox, 'rconfig-vhost.local.conf');

    $result = runUpdate($this->sandbox, env: ['FAKE_FAIL' => 'apachectl configtest']);

    expectNoUnplannedBinary($result);
    expect($result->successful())->toBeTrue(updateOutput($result))
        ->and(is_link($link))->toBeFalse()
        ->and(updateOutput($result))->toContain('Apache rejects its configuration');
});

test('a regular file, or a link that points outside the app folder, is left alone', function (string $case) {
    $path = "{$this->sandbox['apache']}/rconfig-vhost.conf";
    $custom = "{$this->sandbox['root']}/custom.conf";
    File::put($case === 'link' ? $custom : $path, "ServerName custom.example.org\n");
    if ($case === 'link') {
        symlink($custom, $path);
    }

    $result = runUpdate($this->sandbox);

    expect($result->successful())->toBeTrue(updateOutput($result))
        ->and(is_link($path))->toBe($case === 'link')
        ->and(File::get($path))->toBe("ServerName custom.example.org\n")
        ->and(updateOutput($result))->toContain('nothing to replace')
        ->and(firstCall(updateCalls($this->sandbox), 'apachectl'))->toBeNull()
        ->and(firstCall(updateCalls($this->sandbox), 'checkout'))->toBeNull();
})->with(['file', 'link']);

test('the Apache security check is downloaded and run with --yes --respect-optout once the app is back up', function () {
    $result = runUpdate($this->sandbox);
    $calls = updateCalls($this->sandbox);
    $app = $this->sandbox['app'];

    expectNoUnplannedBinary($result);
    expect($result->successful())->toBeTrue(updateOutput($result))
        ->and(firstCall($calls, 'curl -fsSL https://dl.rconfig.com/downloads/rconfig-apache-check.sh'))->not->toBeNull()
        ->and(firstCall($calls, 'apache-check --yes --respect-optout'))->toBeGreaterThan(firstCall($calls, "[nobody] php {$app}/artisan up"))
        ->and(firstCall($calls, 'apache-check --yes --respect-optout'))->toBeLessThan(firstCall($calls, "[nobody] php {$app}/artisan rconfig:check-worker-user"))
        ->and(updateOutput($result))->toContain('the Apache security check passed');
});

test('a failed download or a failing Apache security check is a warning with the manual command, and the upgrade finishes', function (array $env, string $message) {
    $result = runUpdate($this->sandbox, env: $env);

    expectNoUnplannedBinary($result);
    expect($result->successful())->toBeTrue(updateOutput($result))
        ->and(updateOutput($result))->toContain("update: WARNING: {$message}")
        ->and(updateOutput($result))->toContain('curl -fsSL https://dl.rconfig.com/downloads/rconfig-apache-check.sh | sudo bash')
        ->and(updateOutput($result))->toContain('done. rConfig V8 Core is upgraded.');
})->with([
    'download fails' => [['FAKE_FAIL' => 'curl'], 'could not download the Apache security check'],
    'issues not fixed' => [['FAKE_APACHE_CHECK_EXIT' => '1'], 'the Apache security check found issues it did not fix'],
    'fix rolled back' => [['FAKE_APACHE_CHECK_EXIT' => '2'], 'an Apache security fix failed and was rolled back'],
    'unexpected exit' => [['FAKE_APACHE_CHECK_EXIT' => '64'], 'the Apache security check stopped with exit 64'],
]);

test('an unsupported server is a warning without a manual command, and the upgrade finishes', function () {
    $result = runUpdate($this->sandbox, env: ['FAKE_APACHE_CHECK_EXIT' => '3']);

    expect($result->successful())->toBeTrue(updateOutput($result))
        ->and(updateOutput($result))->toContain('update: WARNING: the Apache security check does not support this server')
        ->and(updateOutput($result))->toContain('done. rConfig V8 Core is upgraded.');
});

// --- Static guards -------------------------------------------------------------------------------

test('update.sh never calls a binary by absolute path, so the fakes on PATH always win', function () {
    $lines = array_slice(file(base_path('update.sh'), FILE_IGNORE_NEW_LINES), 1);
    $code = array_filter($lines, fn (string $line): bool => ! str_starts_with(ltrim($line), '#'));

    expect(implode("\n", $code))->not->toMatch('#(^|[\s;&|(`])/(usr/)?s?bin/#m');
});
