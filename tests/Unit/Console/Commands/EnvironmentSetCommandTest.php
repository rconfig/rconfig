<?php

use App\Console\Commands\EnvironmentSetCommand;

beforeEach(function () {
    $this->command = new EnvironmentSetCommand;
    $this->envFile = tempnam(sys_get_temp_dir(), 'rconfig-env-test-');
    file_put_contents($this->envFile, "APP_NAME=rConfig\nTIMEZONE=Europe/Dublin\nAPP_DEBUG=false\n");
});

afterEach(function () {
    @unlink($this->envFile);
});

dataset('values that could add or swallow .env lines', [
    'line feed' => ["UTC\nSESSION_DRIVER=cookie"],
    'carriage return' => ["UTC\rSESSION_DRIVER=cookie"],
    'quote breakout' => ["UTC\"\nAPP_PREVIOUS_KEYS=\"base64:abc\"\nRCX=\""],
    'double quote' => ['UTC"x'],
    'backslash' => ['UTC\\'],
    'null byte' => ["UTC\0"],
    'quote inside surrounding quotes' => ['"a"b"'],
]);

test('setEnvVariable refuses a value that could change other .env lines', function (string $value) {
    $this->command->setEnvVariable("TIMEZONE=Europe/Dublin\n", 'TIMEZONE', $value);
})->throws(InvalidArgumentException::class)->with('values that could add or swallow .env lines');

test('env:set exits non-zero and leaves the file unchanged for an unsafe value', function (string $value) {
    $before = file_get_contents($this->envFile);

    $this->artisan('env:set', ['key' => 'TIMEZONE', 'value' => $value, 'env_file' => $this->envFile])
        ->assertExitCode(1);

    expect(file_get_contents($this->envFile))->toBe($before);
})->with('values that could add or swallow .env lines');

test('env:set still writes a plain value and exits zero', function () {
    $this->artisan('env:set', ['key' => 'TIMEZONE', 'value' => 'America/New_York', 'env_file' => $this->envFile])
        ->assertExitCode(0);

    expect(file_get_contents($this->envFile))
        ->toContain("TIMEZONE=America/New_York\n")
        ->toContain("APP_NAME=rConfig\n")
        ->not->toContain('Europe/Dublin');
});

test('a value with spaces is quoted once', function () {
    [$content] = $this->command->setEnvVariable("APP_NAME=rConfig\n", 'APP_NAME', 'rConfig Core');

    expect($content)->toBe("APP_NAME=\"rConfig Core\"\n");
});

test('a value already in double quotes is not quoted twice', function () {
    $this->artisan('env:set', ['key' => 'APP_NAME', 'value' => 'rConfig Core', 'env_file' => $this->envFile])
        ->assertExitCode(0);

    expect(file_get_contents($this->envFile))->toContain("APP_NAME=\"rConfig Core\"\n");

    [$content] = $this->command->setEnvVariable("APP_NAME=rConfig\n", 'APP_NAME', '"rConfig Core"');

    expect($content)->toBe("APP_NAME=\"rConfig Core\"\n");
});

test('values written by the Redis and SSL services are still accepted', function (string $key, string $value) {
    [$content] = $this->command->setEnvVariable("{$key}=old\n", $key, $value);

    expect($content)->toBe("{$key}={$value}\n");
})->with([
    'redis password' => ['REDIS_PASSWORD', bin2hex(random_bytes(32))],
    'redis rollback to null' => ['REDIS_PASSWORD', 'null'],
    'https app url' => ['APP_URL', 'https://rconfig.example.test'],
]);

test('the string form used by the debug setting still writes an unquoted value', function (string $flag) {
    expect(Artisan::call('env:set APP_DEBUG="' . $flag . '" ' . $this->envFile))->toBe(0);

    expect(file_get_contents($this->envFile))->toContain("APP_DEBUG={$flag}\n");
})->with(['true', 'false']);
