<?php

use App\Services\System\WorkerUserCheckService;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Drives setup_permissions.sh against a throwaway Core folder, with "nobody" as
 * the web user. The refusal tests run for anyone. The others change real file
 * owners, so they skip when the suite does not run as root.
 */
beforeEach(function () {
    $this->root = sys_get_temp_dir() . '/rconfig-permissions-' . bin2hex(random_bytes(6));
    $this->coreApp = "{$this->root}/app";

    foreach (['app/Models', '.git/hooks', 'vendor/bin', 'public', 'bootstrap/cache', 'storage/logs', 'storage/app/rconfig/data'] as $dir) {
        File::makeDirectory("{$this->coreApp}/{$dir}", 0755, true);
    }

    File::copy(base_path('setup_permissions.sh'), "{$this->coreApp}/setup_permissions.sh");
    File::put("{$this->coreApp}/composer.json", '{"description": "rConfig V8 Core 8"}');
    File::put("{$this->coreApp}/os-release", "ID=\"rocky\"\n");

    foreach (['artisan', 'update.sh', 'app/Models/Device.php', '.git/config', 'vendor/autoload.php', 'public/index.php', 'bootstrap/app.php',
        'bootstrap/cache/config.php', 'storage/logs/laravel.log', 'storage/app/rconfig/data/showrun.txt', '.env', '.env.backup'] as $file) {
        File::put("{$this->coreApp}/{$file}", "x\n");
    }
});

afterEach(function () {
    File::deleteDirectory($this->root);
});

/**
 * @param  array<string, string>  $env
 */
function runSetupPermissions(string $app, array $env = []): ProcessResult
{
    return Process::timeout(60)->env(array_merge([
        'RCONFIG_PERMISSIONS_TEST' => '1',
        'RCONFIG_TEST_WEB_USER' => 'nobody',
        'RCONFIG_OS_RELEASE' => "{$app}/os-release",
        'IS_DOCKER' => '',
    ], $env))->run(['bash', "{$app}/setup_permissions.sh"]);
}

/**
 * Whether the web user passes a test(1) check on a path, for example "-w".
 */
function webUserCan(string $check, string $path): bool
{
    return Process::run(['runuser', '-u', 'nobody', '--', 'test', $check, $path])->successful();
}

function giveEverythingToWebUser(string $app): void
{
    Process::run(['chown', '-hR', 'nobody:' . posix_getpwnam('nobody')['gid'], $app])->throw();
}

$needsRoot = fn (): bool => posix_geteuid() !== 0;

test('it refuses a folder that is not a Core install, Docker, and a user other than root', function (Closure $arrange, array $env, string $message) {
    File::makeDirectory("{$this->root}/bin");
    File::put("{$this->root}/bin/id", "#!/bin/sh\necho \"\${FAKE_UID:-0}\"\n");
    File::put("{$this->root}/bin/chown", "#!/bin/sh\ntouch '{$this->root}/chowned'\n");
    chmod("{$this->root}/bin/id", 0755);
    chmod("{$this->root}/bin/chown", 0755);
    $arrange($this->coreApp);

    $result = runSetupPermissions($this->coreApp, ['PATH' => "{$this->root}/bin:" . getenv('PATH'), ...$env]);

    expect($result->exitCode())->toBe(1)
        ->and($result->errorOutput())->toContain($message)
        ->and(file_exists("{$this->root}/chowned"))->toBeFalse();
})->with([
    'not Core' => [fn (string $app) => File::put("{$app}/composer.json", '{"description": "rConfig PRO"}'), [], 'is not an rConfig V8 Core install'],
    'Docker' => [fn () => null, ['IS_DOCKER' => 'true'], 'Docker container'],
    'not root' => [fn () => null, ['FAKE_UID' => '1000'], 'must be run as root'],
    'web user is root' => [fn () => null, ['RCONFIG_TEST_WEB_USER' => 'root'], 'must never run as root'],
    'no such web user' => [fn () => null, ['RCONFIG_TEST_WEB_USER' => 'rconfig_no_such_user'], 'does not exist on this host'],
    'unsupported OS' => [fn (string $app) => File::put("{$app}/os-release", "ID=arch\n"), ['RCONFIG_TEST_WEB_USER' => ''], 'unsupported OS'],
]);

test('the web user can read all the code and change none of it', function (int $mode) {
    giveEverythingToWebUser($this->coreApp);
    foreach (['artisan', 'app/Models/Device.php', 'vendor/autoload.php'] as $file) {
        chmod("{$this->coreApp}/{$file}", $mode);
    }

    $result = runSetupPermissions($this->coreApp);

    expect($result->successful())->toBeTrue($result->errorOutput());

    foreach (['', '/artisan', '/update.sh', '/setup_permissions.sh', '/app', '/app/Models', '/app/Models/Device.php', '/.git', '/.git/hooks',
        '/.git/config', '/vendor', '/vendor/autoload.php', '/public/index.php', '/bootstrap', '/bootstrap/app.php'] as $path) {
        expect(fileowner($this->coreApp . $path))->toBe(0, "{$path} must belong to root")
            ->and(webUserCan('-r', $this->coreApp . $path))->toBeTrue("{$path} must be readable")
            ->and(webUserCan('-w', $this->coreApp . $path))->toBeFalse("{$path} must not be writable");
    }
})->with(['open to everyone' => 0666, 'closed to others' => 0600])->skip($needsRoot, 'Needs root to change file owners.');

test('the web user can still write to storage, bootstrap/cache and .env', function () {
    Process::run(['chown', '-hR', 'root:root', $this->coreApp])->throw();
    chmod("{$this->coreApp}/.env", 0600);

    expect(runSetupPermissions($this->coreApp)->successful())->toBeTrue();

    foreach (['storage', 'storage/logs', 'storage/logs/laravel.log', 'storage/app/rconfig/data/showrun.txt', 'bootstrap/cache', 'bootstrap/cache/config.php', '.env'] as $path) {
        expect(webUserCan('-w', "{$this->coreApp}/{$path}"))->toBeTrue("{$path} must be writable");
    }
})->skip($needsRoot, 'Needs root to change file owners.');

test('private files are not opened to other users, and stored configs keep their mode', function () {
    giveEverythingToWebUser($this->coreApp);
    chmod("{$this->coreApp}/.env.backup", 0600);
    chmod("{$this->coreApp}/.env", 0600);
    chmod("{$this->coreApp}/storage/app/rconfig/data/showrun.txt", 0440);

    runSetupPermissions($this->coreApp);
    clearstatcache();

    expect(fileperms("{$this->coreApp}/.env.backup") & 0007)->toBe(0)
        ->and(fileperms("{$this->coreApp}/.env") & 0777)->toBe(0600)
        ->and(fileperms("{$this->coreApp}/storage/app/rconfig/data/showrun.txt") & 0777)->toBe(0440);
})->skip($needsRoot, 'Needs root to change file owners.');

test('a planted link never changes the file or folder it points to', function () {
    $outside = "{$this->root}/outside";
    File::makeDirectory($outside, 0700);
    File::put("{$outside}/secret", "x\n");
    chmod("{$outside}/secret", 0600);
    foreach (['evil', 'vendor/evil', 'storage/evil', 'bootstrap/evil', 'bootstrap/cache/evil'] as $link) {
        symlink($outside, "{$this->coreApp}/{$link}");
        symlink("{$outside}/secret", "{$this->coreApp}/{$link}-file");
    }
    giveEverythingToWebUser($this->coreApp);

    expect(runSetupPermissions($this->coreApp)->successful())->toBeTrue();
    clearstatcache();

    foreach ([$outside => 0700, "{$outside}/secret" => 0600] as $path => $mode) {
        expect(fileowner($path))->toBe(0)
            ->and(filegroup($path))->toBe(0)
            ->and(fileperms($path) & 0777)->toBe($mode);
    }
})->skip($needsRoot, 'Needs root to change file owners.');

test('a linked storage folder or .env is left alone, and a linked bootstrap is refused', function () {
    $outside = "{$this->root}/outside";
    File::makeDirectory($outside, 0700);
    File::put("{$outside}/file", "x\n");
    File::deleteDirectory("{$this->coreApp}/storage");
    File::delete("{$this->coreApp}/.env");
    symlink($outside, "{$this->coreApp}/storage");
    symlink("{$outside}/file", "{$this->coreApp}/.env");

    $result = runSetupPermissions($this->coreApp);

    expect($result->successful())->toBeTrue()
        ->and($result->errorOutput())->toContain('storage is a symlink')
        ->and(fileowner($outside))->toBe(0)
        ->and(fileowner("{$outside}/file"))->toBe(0);

    File::deleteDirectory("{$this->coreApp}/bootstrap");
    symlink($outside, "{$this->coreApp}/bootstrap");

    expect(runSetupPermissions($this->coreApp)->exitCode())->toBe(1);
})->skip($needsRoot, 'Needs root to change file owners.');

test('running it twice changes nothing the second time', function () {
    giveEverythingToWebUser($this->coreApp);
    $listing = fn (): string => Process::run(['find', $this->coreApp, '-printf', '%p %U:%G %m\\n'])->throw()->output();

    runSetupPermissions($this->coreApp);
    $first = $listing();
    $result = runSetupPermissions($this->coreApp);

    expect($result->successful())->toBeTrue()
        ->and($listing())->toBe($first);
})->skip($needsRoot, 'Needs root to change file owners.');

test('the worker check allows the web user the same paths as the script', function () {
    $paths = (new ReflectionClassConstant(WorkerUserCheckService::class, 'WEB_WRITABLE_PATHS'))->getValue();

    expect(File::get(base_path('setup_permissions.sh')))->toContain('for path in ' . implode(' ', $paths) . '; do');
});

test('a relative entry in the PATH of root does not stop it', function () {
    // Outside test mode the web user comes from the OS, so use one that exists here.
    $osRelease = posix_getpwnam('apache') !== false ? "ID=rocky\n" : "ID=ubuntu\n";
    File::put("{$this->coreApp}/os-release", $osRelease);

    $result = runSetupPermissions($this->coreApp, ['RCONFIG_PERMISSIONS_TEST' => '0', 'PATH' => getenv('PATH') . ':.:']);

    expect($result->successful())->toBeTrue($result->errorOutput());
})->skip(fn (): bool => posix_geteuid() !== 0 || (posix_getpwnam('apache') === false && posix_getpwnam('www-data') === false), 'Needs root and a web server user.');
