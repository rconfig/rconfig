<?php

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Drives setup_apache.sh against a throwaway app folder and /etc
 * (RCONFIG_ETC_DIR). PATH is only the sandbox bin folder: a recording fake for
 * every binary that could change the host, plus links to an allow-list of
 * harmless tools, so the real Apache, systemd and file owners are never
 * reached. The fake sudo runs its command, and records the user it was given.
 */
beforeEach(function () {
    $root = sys_get_temp_dir() . '/rconfig-setup-apache-' . bin2hex(random_bytes(6));

    $this->sandbox = [
        'root' => $root,
        'app' => "{$root}/app",
        'bin' => "{$root}/bin",
        'etc' => "{$root}/etc",
        'calls' => "{$root}/calls.log",
    ];

    foreach (['app', 'bin', 'etc/httpd/conf.d', 'etc/apache2/sites-enabled'] as $dir) {
        File::makeDirectory("{$root}/{$dir}", 0755, true);
    }

    File::copy(base_path('setup_apache.sh'), "{$this->sandbox['app']}/setup_apache.sh");
    File::copy(base_path('rconfig-vhost.conf.dist'), "{$this->sandbox['app']}/rconfig-vhost.conf.dist");

    foreach (['sh', 'awk', 'cat', 'chmod', 'cp', 'grep', 'head', 'ln', 'mktemp', 'rm', 'sed', 'tr', 'unlink'] as $tool) {
        symlink(trim((string) shell_exec('command -v ' . escapeshellarg($tool))), "{$this->sandbox['bin']}/{$tool}");
    }

    $record = "echo \"\$(basename_of \"\$0\") \$*\" >> '{$this->sandbox['calls']}'";
    $fakes = array_fill_keys(['chown', 'systemctl', 'service', 'a2enmod', 'httpd', 'apachectl', 'bash'], '');
    $fakes['bash'] = 'case "$1" in */setup_permissions.sh) exit "${FAKE_PERMISSIONS_EXIT:-0}" ;; esac';
    $fakes['curl'] = 'exit 0';
    $fakes['hostname'] = 'echo rconfig.example.org';
    $fakes['ip'] = 'echo "2: eth0    inet 192.0.2.10/24 brd 192.0.2.255 scope global eth0"';
    $fakes['sudo'] = <<<'SH'
        if [ "$1" = "-u" ]; then
            shift 2
            [ -z "${FAKE_WEB_USER_CANNOT_READ:-}" ] || exit 1
        fi
        exec "$@"
        SH;

    foreach ($fakes as $name => $body) {
        File::put("{$this->sandbox['bin']}/{$name}", "#!/bin/sh\nbasename_of() { printf '%s' \"\${1##*/}\"; }\n{$record}\n{$body}\n");
        chmod("{$this->sandbox['bin']}/{$name}", 0755);
    }
});

afterEach(function () {
    File::deleteDirectory($this->sandbox['root']);
});

/**
 * Runs the script and returns the path Apache loads.
 *
 * @param  array<string, string>  $sandbox
 * @param  array<string, string>  $env
 */
function runSetupApache(array $sandbox, string $family = 'rhel', array $env = []): ProcessResult
{
    File::put("{$sandbox['etc']}/" . ($family === 'rhel' ? 'redhat-release' : 'lsb-release'), "test\n");

    $result = Process::timeout(30)->path($sandbox['app'])->env(array_merge([
        'PATH' => $sandbox['bin'],
        'RCONFIG_ETC_DIR' => $sandbox['etc'],
        'USER' => 'root',
    ], $env))->run(["{$sandbox['bin']}/sh", './setup_apache.sh']);

    expect($result->errorOutput())->not->toContain('not found');

    return $result;
}

function setupApacheVhost(array $sandbox, string $family = 'rhel'): string
{
    return $sandbox['etc'] . ($family === 'rhel' ? '/httpd/conf.d' : '/apache2/sites-enabled') . '/rconfig-vhost.conf';
}

test('a new install gets a root owned regular file, with nothing for Apache in the app folder', function (string $family) {
    runSetupApache($this->sandbox, $family);
    $vhost = setupApacheVhost($this->sandbox, $family);

    expect(is_link($vhost))->toBeFalse()
        ->and(is_file($vhost))->toBeTrue()
        ->and(fileperms($vhost) & 0777)->toBe(0644)
        ->and(File::get($vhost))->toContain('ServerName rconfig.example.org')
        ->and(File::get($vhost))->toContain('ServerAlias 192.0.2.10')
        ->and(File::get($vhost))->toContain("DocumentRoot {$this->sandbox['app']}/public")
        ->and(File::get($this->sandbox['calls']))->toContain("chown root:root {$vhost}")
        ->and(file_exists("{$this->sandbox['app']}/rconfig-vhost.local.conf"))->toBeFalse();
})->with(['rhel', 'debian']);

test('a link left by an older version becomes a regular file that keeps the local edits', function (string $family, string $webUser) {
    $vhost = setupApacheVhost($this->sandbox, $family);
    $old = "{$this->sandbox['app']}/rconfig-vhost.local.conf";
    File::put($old, "ServerName netops.example.org\n");
    symlink($old, $vhost);

    runSetupApache($this->sandbox, $family);

    expect(is_link($vhost))->toBeFalse()
        ->and(File::get($vhost))->toBe("ServerName netops.example.org\n")
        ->and(File::get($old))->toBe("ServerName netops.example.org\n")
        ->and(File::get($this->sandbox['calls']))->toContain("sudo -u {$webUser} cat {$vhost}");
})->with([['rhel', 'apache'], ['debian', 'www-data']]);

test('a link the web user cannot read, or a dangling one, is replaced by the template', function (string $case) {
    $vhost = setupApacheVhost($this->sandbox);
    $target = "{$this->sandbox['app']}/rconfig-vhost.local.conf";
    symlink($target, $vhost);
    if ($case === 'unreadable') {
        File::put($target, "secret\n");
    }

    runSetupApache($this->sandbox, env: ['FAKE_WEB_USER_CANNOT_READ' => '1']);

    expect(is_link($vhost))->toBeFalse()
        ->and(File::get($vhost))->toContain('ServerName rconfig.example.org')
        ->and(File::get($vhost))->not->toContain('secret')
        ->and(file_exists($target))->toBe($case === 'unreadable');
})->with(['unreadable', 'dangling']);

test('running it again keeps an edited site configuration', function () {
    $vhost = setupApacheVhost($this->sandbox);
    File::put($vhost, "ServerName edited.example.org\n");

    runSetupApache($this->sandbox);

    expect(File::get($vhost))->toBe("ServerName edited.example.org\n");
});

test('it hands ownership to setup_permissions.sh and never gives the app folder to the web user', function (string $family) {
    $result = runSetupApache($this->sandbox, $family);
    $calls = File::get($this->sandbox['calls']);

    expect($result->successful())->toBeTrue()
        ->and($calls)->toContain("sudo bash {$this->sandbox['app']}/setup_permissions.sh")
        ->and($calls)->not->toContain('chown -R');
})->with(['rhel', 'debian']);

test('it stops with an error when ownership cannot be set', function () {
    $result = runSetupApache($this->sandbox, env: ['FAKE_PERMISSIONS_EXIT' => '1']);

    expect($result->exitCode())->toBe(1)
        ->and($result->errorOutput())->toContain('could not set the file owners')
        ->and(File::get($this->sandbox['calls']))->not->toContain('systemctl restart');
});
