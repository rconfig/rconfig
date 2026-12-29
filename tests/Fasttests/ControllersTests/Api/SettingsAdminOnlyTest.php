<?php

use App\Http\Requests\StoreSettingsBannerRequest;
use App\Http\Requests\StoreSettingsDebugRequest;
use App\Http\Requests\StoreSettingsDeviceCredRequest;
use App\Http\Requests\StoreSettingsTimezoneRequest;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
 * Install wide settings are Admin only. Artisan is faked, because the debug and timezone
 * handlers write to the environment file.
 */

beforeEach(function () {
    $this->realArtisan = app(Kernel::class);
    $this->artisanCalls = [];

    $fake = Mockery::mock(Kernel::class);
    $fake->shouldReceive('call')->andReturnUsing(function (string $command): int {
        $this->artisanCalls[] = $command;

        return 0;
    });
    Artisan::swap($fake);
});

afterEach(function () {
    Artisan::swap($this->realArtisan);
});

function settingsRow(): array
{
    return (array) DB::table('settings')->where('id', 1)->first();
}

dataset('admin only reads', [
    'settings' => ['/api/settings/settings/1'],
    'banner' => ['/api/settings/banner/1'],
    'timezone' => ['/api/settings/timezone/1'],
    'timezone list' => ['/api/settings/get-timezone-list'],
    'email' => ['/api/settings/email/1'],
    'default credentials' => ['/api/settings/defaultcred/1'],
    'debug' => ['/api/settings/debug/1'],
    'socialite status' => ['/api/settings/socialite-status'],
    'schedule' => ['/api/settings/schedule/list'],
    'compare options' => ['/api/settings/compare-options'],
    'compare options template' => ['/api/settings/compare-options/default-template'],
]);

dataset('admin only changes', [
    'debug' => ['debug', ['phpDebugging' => true, 'deviceDebugging' => true]],
    'timezone' => ['timezone', ['timezone' => 'Europe/Rome']],
    'banner' => ['banner', ['login_banner' => 'Changed by a standard user']],
    'default credentials' => ['defaultcred', ['defaultDeviceUsername' => 'x', 'defaultDevicePassword' => 'x', 'defaultEnablePassword' => 'x']],
    'compare options' => ['compare-options', ['context' => 9, 'lengthLimit' => 10, 'ignoreCase' => true, 'ignoreLineEnding' => true, 'ignoreWhitespace' => true, 'config_compare_exclusion_file' => "#[global]\n/.*/"]],
]);

test('a standard user cannot read the setting', function (string $endpoint) {
    $this->actingAs(User::factory()->create(['role' => 'User']))->getJson($endpoint)->assertStatus(403);
})->with('admin only reads');

test('a standard user cannot change the setting', function (string $setting, array $payload, string $method) {
    $before = settingsRow();
    $status = $this->actingAs(User::factory()->create(['role' => 'User']))
        ->json($method, "/api/settings/{$setting}/1", $payload)
        ->status();

    // Compare options has no PUT route, so that request is refused as an unsupported method.
    expect($status)->toBe($setting === 'compare-options' && $method === 'PUT' ? 405 : 403)
        ->and($this->artisanCalls)->toBe([])
        ->and(settingsRow())->toBe($before);
})->with('admin only changes')->with(['PUT', 'PATCH']);

test('an admin can read the setting', function (string $endpoint) {
    // The schedule is built by the real console kernel, and no read calls Artisan.
    Artisan::swap($this->realArtisan);

    $this->actingAs(User::factory()->create(['role' => 'Admin']))->getJson($endpoint)->assertOk();
})->with('admin only reads');

test('an admin can change the debug setting', function (string $method) {
    $this->actingAs(User::factory()->create(['role' => 'Admin']))
        ->json($method, '/api/settings/debug/1', ['phpDebugging' => true, 'deviceDebugging' => false])
        ->assertOk();

    expect($this->artisanCalls)->toBe(['env:set APP_DEBUG="true"']);
})->with(['PUT', 'PATCH']);

test('a standard user keeps access to device credential sets', function () {
    $this->actingAs(User::factory()->create(['role' => 'User']))->getJson('/api/settings/credentials')->assertOk();
});

test('the settings requests refuse a standard user on their own', function (string $request) {
    $instance = new $request;

    $instance->setUserResolver(fn () => User::factory()->make(['role' => 'User']));
    expect($instance->authorize())->toBeFalse();

    $instance->setUserResolver(fn () => User::factory()->make(['role' => 'Admin']));
    expect($instance->authorize())->toBeTrue();
})->with([
    StoreSettingsBannerRequest::class,
    StoreSettingsDebugRequest::class,
    StoreSettingsDeviceCredRequest::class,
    StoreSettingsTimezoneRequest::class,
]);
