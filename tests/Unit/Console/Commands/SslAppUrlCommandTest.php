<?php

use App\Services\Utilities\HostFilesystem;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Process;
use Tests\Traits\FakesHostFilesystem;

uses(FakesHostFilesystem::class);

/**
 * .env and the config cache live in the faked HostFilesystem and every process
 * is faked, so nothing on the real host is read or changed. setup_ssl.sh, which
 * runs this command, is covered by tests/Unit/SetupSslScriptTest.php.
 */
const CONFIG_CACHE = '/fake/bootstrap/cache/config.php';
const CACHED_CONFIG = "<?php return ['app' => ['url' => 'http://rconfig.example.com']];\n";

beforeEach(function () {
    expect(App::configurationIsCached())->toBeFalse('Clear the config cache before running these tests: they must never rebuild it.');

    config(['app.url' => 'http://rconfig.example.com']);

    $this->envPath = App::environmentFilePath();
    $this->host = $this->fakeHostFilesystem(isRoot: false);
    $this->host->existingPaths = [];

    putAppFile($this->host, $this->envPath, "APP_NAME=rConfig\nAPP_URL=http://rconfig.example.com\n");
});

afterEach(function () {
    unset($_SERVER['APP_CONFIG_CACHE']);
});

function putAppFile(HostFilesystem $host, string $path, string $contents): void
{
    $host->putFile($path, $contents);
    $host->existingPaths[] = $path;
}

/**
 * Point the config cache at a fake path, with .env holding the running DB settings minus $dropKeys.
 *
 * @param  list<string>  $dropKeys
 */
function withCachedConfig(object $test, array $dropKeys = []): void
{
    // Non-empty running credentials: with an empty running password (as on CI), a
    // dropped DB_PASSWORD rebuilds to the same value and is rightly not reported.
    $connection = (string) config('database.default');
    config([
        "database.connections.{$connection}.username" => 'rconfig_running',
        "database.connections.{$connection}.password" => 'running-secret',
    ]);

    $_SERVER['APP_CONFIG_CACHE'] = CONFIG_CACHE;
    putAppFile($test->host, CONFIG_CACHE, CACHED_CONFIG);

    $settings = [
        'DB_CONNECTION' => $connection,
        'DB_DATABASE' => config("database.connections.{$connection}.database"),
        'DB_USERNAME' => 'rconfig_running',
        'DB_PASSWORD' => 'running-secret',
    ];

    foreach (array_diff_key($settings, array_flip($dropKeys)) as $key => $value) {
        $test->host->fileContents[$test->envPath] .= "{$key}='{$value}'\n";
    }
}

function fakeConfigCache(HostFilesystem $host, bool $builds = true): void
{
    Process::fake(['*config:cache*' => function () use ($host, $builds) {
        if ($builds) {
            return Process::result(output: 'Configuration cached successfully.');
        }

        // A failed config:cache has already cleared the live cache, as Laravel's does.
        unset($host->fileContents[CONFIG_CACHE]);
        $host->existingPaths = array_values(array_diff($host->existingPaths, [CONFIG_CACHE]));

        return Process::result(output: "SQLSTATE[HY000] [1045] Access denied for user 'forge'@'localhost' (using password: NO)", exitCode: 1);
    }]);
    Process::preventStrayProcesses();
}

test('check prints the current APP_URL and changes nothing', function () {
    fakeConfigCache($this->host);

    $this->artisan('rconfig:ssl-app-url --check')->expectsOutput('app-url=http://rconfig.example.com')->assertExitCode(0);

    expect($this->host->writes)->toBe([]);
    Process::assertNothingRan();
});

test('it saves APP_URL and needs no rebuild when nothing is cached', function () {
    fakeConfigCache($this->host);

    $this->artisan('rconfig:ssl-app-url https://rconfig.example.com')->assertExitCode(0);

    expect($this->host->fileContents[$this->envPath])->toBe("APP_NAME=rConfig\nAPP_URL=https://rconfig.example.com\n")
        ->and(config('app.url'))->toBe('https://rconfig.example.com');
    Process::assertNothingRan();
});

test('it rejects anything but a full https address', function (string $url) {
    fakeConfigCache($this->host);

    $this->artisan('rconfig:ssl-app-url', ['url' => $url])->assertExitCode(1);

    expect($this->host->writes)->toBe([]);
})->with(['missing' => '', 'http' => 'http://rconfig.example.com', 'no scheme' => 'rconfig.example.com', 'line break' => "https://a.example\nAPP_DEBUG=true"]);

test('it refuses, in check mode too, when .env lost the cached DB settings', function (array $arguments) {
    withCachedConfig($this, dropKeys: ['DB_USERNAME', 'DB_PASSWORD']);
    fakeConfigCache($this->host);

    $this->artisan('rconfig:ssl-app-url', $arguments)
        ->expectsOutputToContain('(DB_USERNAME, DB_PASSWORD)')
        ->assertExitCode(1);

    expect($this->host->writes)->toBe([])
        ->and($this->host->fileContents[CONFIG_CACHE])->toBe(CACHED_CONFIG);
    Process::assertNothingRan();
})->with(['check' => [['--check' => true]], 'save' => [['url' => 'https://rconfig.example.com']]]);

test('a cached config is rebuilt', function () {
    withCachedConfig($this);
    fakeConfigCache($this->host);

    $this->artisan('rconfig:ssl-app-url https://rconfig.example.com')->assertExitCode(0);

    Process::assertRan(fn ($process): bool => array_slice((array) $process->command, 1) === ['artisan', 'config:cache', '--no-interaction']);
});

test('a failed config cache rebuild puts the previous cache back', function () {
    withCachedConfig($this);
    fakeConfigCache($this->host, builds: false);

    $this->artisan('rconfig:ssl-app-url https://rconfig.example.com')
        ->expectsOutputToContain('previous ones were kept')
        ->assertExitCode(1);

    expect($this->host->fileContents[CONFIG_CACHE])->toBe(CACHED_CONFIG)
        ->and($this->host->fileContents[$this->envPath])->toContain('APP_URL=https://');
});
