<?php

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Drives setup_vendor.sh against a throwaway Core folder. composer, runuser,
 * chown and id are recording fakes. UpdateScriptTest covers it inside an
 * upgrade.
 */
beforeEach(function () {
    $this->root = sys_get_temp_dir() . '/rconfig-vendor-' . bin2hex(random_bytes(6));
    $this->coreApp = "{$this->root}/app";
    File::makeDirectory("{$this->root}/bin", 0755, true);
    File::makeDirectory($this->coreApp);
    File::copy(base_path('setup_vendor.sh'), "{$this->coreApp}/setup_vendor.sh");
    File::put("{$this->coreApp}/artisan", '');
    File::put("{$this->coreApp}/composer.json", '{"description": "rConfig V8 Core 8"}');
    File::put("{$this->root}/os-release", "ID=rocky\n");

    foreach ([
        'id' => 'echo "${FAKE_UID:-0}"',
        'stat' => 'echo "${FAKE_APP_OWNER:-0}"',
        'chown' => "echo \"chown \$*\" >> '{$this->root}/calls'",
        'runuser' => 'FAKE_AS="$2"; export FAKE_AS; shift 3; exec "$@"',
        'composer' => "echo \"composer as \${FAKE_AS:-root}: \$*\" >> '{$this->root}/calls'; exit \"\${FAKE_COMPOSER_EXIT:-0}\"",
    ] as $name => $body) {
        File::put("{$this->root}/bin/{$name}", "#!/bin/sh\n{$body}\n");
        chmod("{$this->root}/bin/{$name}", 0755);
    }
});

afterEach(function () {
    File::deleteDirectory($this->root);
});

/**
 * @param  array<string, string>  $env
 */
function runSetupVendor(string $root, array $env = []): ProcessResult
{
    return Process::timeout(30)->env(array_merge([
        'PATH' => "{$root}/bin:" . getenv('PATH'),
        'RCONFIG_VENDOR_TEST' => '1',
        'RCONFIG_TEST_WEB_USER' => 'nobody',
        'RCONFIG_OS_RELEASE' => "{$root}/os-release",
        'IS_DOCKER' => '',
    ], $env))->run(['bash', "{$root}/app/setup_vendor.sh"]);
}

test('composer runs as the web user, and root takes vendor back even when it fails', function (string $composerExit) {
    $result = runSetupVendor($this->root, ['FAKE_COMPOSER_EXIT' => $composerExit]);
    $calls = file("{$this->root}/calls", FILE_IGNORE_NEW_LINES);
    $gid = posix_getpwnam('nobody')['gid'];

    expect($result->exitCode())->toBe((int) $composerExit)
        ->and($calls[1])->toBe("chown -hR nobody:{$gid} {$this->coreApp}/vendor")
        ->and($calls[2])->toStartWith('composer as nobody: install --no-dev --no-interaction --no-scripts')
        ->and($calls[3])->toBe("chown -hR root:{$gid} {$this->coreApp}/vendor")
        ->and($calls)->toHaveCount(4);
})->with(['0', '1']);

test('it refuses before composer runs', function (Closure $arrange, array $env, string $message) {
    $arrange($this->coreApp);

    $result = runSetupVendor($this->root, $env);

    expect($result->exitCode())->toBe(1)
        ->and($result->errorOutput())->toContain($message)
        ->and(file_exists("{$this->root}/calls"))->toBeFalse();
})->with([
    'not root' => [fn () => null, ['FAKE_UID' => '1000'], 'must be run as root'],
    'Docker' => [fn () => null, ['IS_DOCKER' => 'true'], 'Docker container'],
    'not Core' => [fn (string $app) => File::put("{$app}/composer.json", '{}'), [], 'is not an rConfig V8 Core install'],
    'root does not own the app folder' => [fn () => null, ['FAKE_APP_OWNER' => '48'], 'sudo ./setup_permissions.sh first'],
    'vendor is a link' => [fn (string $app) => symlink('/tmp', "{$app}/vendor"), [], 'is a symlink'],
]);
