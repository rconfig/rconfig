<?php

use Illuminate\Support\Facades\Process;
use Tests\Traits\FakesHostFilesystem;

uses(FakesHostFilesystem::class);

/**
 * The work moved to setup_ssl.sh (tests/Unit/SetupSslScriptTest.php) and
 * rconfig:ssl-app-url (SslAppUrlCommandTest.php).
 */
test('the old command changes nothing and names the script, whatever options it gets', function (string $options) {
    $host = $this->fakeHostFilesystem(isRoot: true);
    Process::fake();

    $this->artisan("rconfig:ssl-self-signed {$options}")
        ->expectsOutputToContain('sudo ./setup_ssl.sh')
        ->assertExitCode(1);

    expect($host->writes)->toBe([]);
    Process::assertNothingRan();
})->with(['none' => '', 'old options' => '--hostname=a.example --force --days=30 --no-redirect --dry-run']);
