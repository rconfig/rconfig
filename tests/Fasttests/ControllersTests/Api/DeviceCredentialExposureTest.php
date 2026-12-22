<?php

use App\Models\Category;
use App\Models\Device;
use App\Models\DeviceCredentials;
use App\Models\Task;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/*
 * GHSA-q698-hj7x-pv3w: device records embedded in other API responses carried
 * decrypted device credentials, and credential sets ignored MASK_DEVICE_CREDENTIALS.
 */

beforeEach(function () {
    $this->beginTransaction();
    $this->actingAs(User::factory()->create(['role' => 'User']));

    $this->device = Device::factory()->create([
        'device_username' => 'DEV-USER-123',
        'device_password' => 'DEV-SECRET-123',
        'device_enable_password' => 'DEV-ENABLE-123',
    ]);
});

afterEach(function () {
    $this->rollbackTransaction();
});

/**
 * @param  TestResponse  $response
 */
function assertNoDeviceCredentials($response): void
{
    $response->assertOk();
    $body = $response->getContent();

    foreach (['DEV-USER-123', 'DEV-SECRET-123', 'DEV-ENABLE-123'] as $secret) {
        expect($body)->not->toContain($secret);
    }
    foreach (Device::CREDENTIAL_ATTRIBUTES as $attribute) {
        expect($body)->not->toContain('"' . $attribute . '"');
    }
}

dataset('masking', [
    'masking off' => [false],
    'masking on' => [true],
]);

test('category list does not return embedded device credentials', function (bool $masking) {
    config(['rConfig.mask_device_credentials' => $masking]);
    $category = Category::factory()->create();
    $category->device()->attach($this->device->id);

    $response = $this->getJson('/api/categories?perPage=100');

    assertNoDeviceCredentials($response);
    expect(collect($response->json('data'))->firstWhere('id', $category->id)['device'][0]['device_name'])
        ->toBe($this->device->device_name);
})->with('masking');

test('credential set list and detail do not return embedded device credentials', function (bool $masking) {
    config(['rConfig.mask_device_credentials' => $masking]);
    $credential = DeviceCredentials::factory()->create();
    $this->device->update(['device_cred_id' => $credential->id]);

    assertNoDeviceCredentials($this->getJson('/api/device-credentials?perPage=100'));
    assertNoDeviceCredentials($this->getJson('/api/settings/credentials/' . $credential->id));
})->with('masking');

test('task list and detail do not return embedded device credentials', function (bool $masking) {
    config(['rConfig.mask_device_credentials' => $masking]);
    $task = Task::factory()->create();
    $task->device()->attach($this->device->id);

    assertNoDeviceCredentials($this->getJson('/api/tasks?perPage=100'));
    $response = $this->getJson('/api/tasks/' . $task->id);
    assertNoDeviceCredentials($response);
    expect($response->json('device.0.device_name'))->toBe($this->device->device_name);
})->with('masking');

test('credential set secrets are masked in list and detail when masking is on', function () {
    config(['rConfig.mask_device_credentials' => true]);
    $credential = DeviceCredentials::factory()->create([
        'cred_username' => 'CRED-USER-123',
        'cred_password' => 'CRED-SECRET-123',
        'cred_enable_password' => 'CRED-ENABLE-123',
    ]);

    foreach (['/api/device-credentials?perPage=100', '/api/settings/credentials/' . $credential->id] as $url) {
        $body = $this->getJson($url)->assertOk()->getContent();

        expect($body)->not->toContain('CRED-USER-123')
            ->not->toContain('CRED-SECRET-123')
            ->not->toContain('CRED-ENABLE-123');
    }

    expect($this->getJson('/api/settings/credentials/' . $credential->id)->json('cred_password'))
        ->toBe('CR*************');
});

test('credential set secrets are returned as before when masking is off', function () {
    config(['rConfig.mask_device_credentials' => false]);
    $credential = DeviceCredentials::factory()->create(['cred_password' => 'CRED-SECRET-123']);

    expect($this->getJson('/api/settings/credentials/' . $credential->id)->json('cred_password'))
        ->toBe('CRED-SECRET-123');
});

test('saving a credential set with its masked values keeps the stored secrets', function () {
    config(['rConfig.mask_device_credentials' => true]);
    $credential = DeviceCredentials::factory()->create([
        'cred_username' => 'CRED-USER-123',
        'cred_password' => 'CRED-SECRET-123',
        'cred_enable_password' => 'CRED-ENABLE-123',
    ]);
    $masked = $this->getJson('/api/settings/credentials/' . $credential->id)->json();

    $this->patchJson('/api/settings/credentials/' . $credential->id, [
        'cred_name' => 'renamed set',
        'cred_description' => 'desc',
        'cred_username' => $masked['cred_username'],
        'cred_password' => $masked['cred_password'],
        'cred_enable_password' => $masked['cred_enable_password'],
    ])->assertOk();

    $fresh = $credential->fresh();
    expect($fresh->cred_name)->toBe('renamed set')
        ->and($fresh->cred_username)->toBe('CRED-USER-123')
        ->and($fresh->cred_password)->toBe('CRED-SECRET-123')
        ->and($fresh->cred_enable_password)->toBe('CRED-ENABLE-123');
});

test('a new password still replaces the stored one when masking is on', function () {
    config(['rConfig.mask_device_credentials' => true]);
    $credential = DeviceCredentials::factory()->create(['cred_password' => 'CRED-SECRET-123']);

    $this->patchJson('/api/settings/credentials/' . $credential->id, [
        'cred_name' => $credential->cred_name,
        'cred_description' => 'desc',
        'cred_username' => 'new-user',
        'cred_password' => 'NEW-SECRET-456',
        'cred_enable_password' => 'NEW-ENABLE-456',
    ])->assertOk();

    expect($credential->fresh()->cred_password)->toBe('NEW-SECRET-456');
});

test('the device model still serialises its credentials for the download code', function () {
    // DeviceRecordPrepare passes Device::toArray() to the connection code, so the
    // credentials must stay visible on the model itself.
    $device = $this->device->fresh()->toArray();

    expect($device['device_username'])->toBe('DEV-USER-123')
        ->and($device['device_password'])->toBe('DEV-SECRET-123')
        ->and($device['device_enable_password'])->toBe('DEV-ENABLE-123');
});
