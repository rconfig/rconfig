<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Traits\FakesHostFilesystem;

uses(FakesHostFilesystem::class);

/**
 * The suite runs as root on the dev box, so setup_cron.sh must never really
 * run from here: it would write /etc/cron.d and rewrite real crontabs. Every
 * test fakes Process and refuses any process that was not faked.
 */
beforeEach(function () {
    Process::preventStrayProcesses();
});

test('root is given the command too, and it does not look like a success', function () {
    $this->fakeHostFilesystem(isRoot: true);
    Process::fake();

    $this->artisan('rconfig:setup-cron')
        ->expectsOutputToContain('sudo ./setup_cron.sh')
        ->assertExitCode(1);

    Process::assertNothingRan();
});

test('prints the sudo command and runs nothing when not root', function () {
    $this->fakeHostFilesystem(isRoot: false);
    Process::fake();

    $this->artisan('rconfig:setup-cron')
        ->expectsOutputToContain('needs root')
        ->expectsOutputToContain('sudo ./setup_cron.sh')
        ->assertExitCode(0);

    Process::assertNothingRan();
});

test('skips in Docker and runs nothing', function () {
    $this->fakeHostFilesystem(isRoot: true, isDocker: true);
    Process::fake();

    $this->artisan('rconfig:setup-cron')
        ->expectsOutputToContain('Running in Docker')
        ->assertExitCode(0);

    Process::assertNothingRan();
});

test('no application code writes to a crontab directly', function () {
    // setup_cron.sh is the single place a crontab is changed. The old
    // installer wrote the scheduler into whichever user's crontab ran it.
    // A crontab call is a string that starts with the binary, as in
    // ['crontab', ...] or "crontab -". The only one allowed is the read-only
    // crontab -u <user> -l in HostFilesystem, used by rconfig:check-worker-user.
    $calls = collect(File::allFiles(app_path()))
        ->flatMap(function (SplFileInfo $file): array {
            preg_match_all('/^.*[\'"]crontab[\'"\s].*$/m', File::get($file->getPathname()), $matches);

            return array_map(fn (string $line): string => $file->getRelativePathname() . ': ' . trim($line), $matches[0]);
        })
        ->values()
        ->all();

    expect($calls)->toBe([
        "Services/Utilities/HostFilesystem.php: \$result = Process::timeout(30)->run(['crontab', '-u', \$user, '-l']);",
    ]);
});
