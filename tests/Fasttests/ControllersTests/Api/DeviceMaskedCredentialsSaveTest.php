<?php

use App\Models\Category;
use App\Models\Command;
use App\Models\Device;
use App\Models\Tag;
use App\Models\Template;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Support\Facades\Queue;

/*
 * RCO-2553: with MASK_DEVICE_CREDENTIALS on, the device form loads masked credentials
 * and sends them back, so saving a device wrote the masked text over its stored login.
 */

beforeEach(function () {
    $this->beginTransaction();
    Queue::fake();
    $this->actingAs(User::factory()->create(['role' => 'User']));

    $this->category = Category::factory()->create();
    $this->category->command()->attach(Command::factory()->create()->id);
    $this->vendor = Vendor::factory()->create();
    $this->template = Template::factory()->create();
    $this->tag = Tag::factory()->create();

    $this->device = Device::factory()->create([
        'device_category_id' => $this->category->id,
        'device_template' => $this->template->id,
        'device_cred_id' => 0,
        'device_username' => 'netadmin',
        'device_password' => 'Secret-Pass-1',
        'device_enable_password' => 'Enable-Pass-1',
    ]);
    $this->device->category()->attach($this->category->id);
    $this->device->vendor()->attach($this->vendor->id);
    $this->device->template()->attach($this->template->id);
    $this->device->tag()->attach($this->tag->id);
});

afterEach(function () {
    $this->rollbackTransaction();
});

/**
 * Load the device the way the edit form does and build the payload it sends back.
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function deviceFormPayload(Device $device, array $changes = []): array
{
    $loaded = test()->getJson('/api/devices/' . $device->id)->assertOk()->json();

    return array_merge([
        'device_name' => $loaded['device_name'],
        'device_ip' => $loaded['device_ip'],
        'device_model' => $loaded['device_model'],
        'device_category_id' => $loaded['device_category_id'],
        'device_cred_id' => $loaded['device_cred_id'],
        'device_username' => $loaded['device_username'],
        'device_password' => $loaded['device_password'],
        'device_enable_password' => $loaded['device_enable_password'],
        'device_main_prompt' => $loaded['device_main_prompt'],
        'device_enable_prompt' => $loaded['device_enable_prompt'],
        'device_vendor' => test()->vendor->id,
        'device_template' => test()->template->id,
        'device_tags' => [test()->tag->id],
    ], $changes);
}

/**
 * @return array{device_username: ?string, device_password: ?string, device_enable_password: ?string}
 */
function storedCredentials(int $id): array
{
    $device = Device::findOrFail($id);

    return [
        'device_username' => $device->device_username,
        'device_password' => $device->device_password,
        'device_enable_password' => $device->device_enable_password,
    ];
}

dataset('update methods', ['patch', 'put']);

test('the edit form receives masked credentials when masking is on', function () {
    config(['rConfig.mask_device_credentials' => true]);

    $payload = deviceFormPayload($this->device);

    expect($payload['device_password'])->toBe('Se***********')
        ->and($payload['device_username'])->toBe('ne******');
});

test('saving a device unchanged keeps its stored credentials when masking is on', function (string $method) {
    config(['rConfig.mask_device_credentials' => true]);

    $this->json($method, '/api/devices/' . $this->device->id, deviceFormPayload($this->device))->assertOk();

    expect(storedCredentials($this->device->id))->toBe([
        'device_username' => 'netadmin',
        'device_password' => 'Secret-Pass-1',
        'device_enable_password' => 'Enable-Pass-1',
    ]);
})->with('update methods');

test('changing one credential updates only that field when masking is on', function (string $method) {
    config(['rConfig.mask_device_credentials' => true]);

    $payload = deviceFormPayload($this->device, ['device_password' => 'New-Pass-2']);
    $this->json($method, '/api/devices/' . $this->device->id, $payload)->assertOk();

    expect(storedCredentials($this->device->id))->toBe([
        'device_username' => 'netadmin',
        'device_password' => 'New-Pass-2',
        'device_enable_password' => 'Enable-Pass-1',
    ]);
})->with('update methods');

test('a new value containing an asterisk is saved when masking is on', function () {
    config(['rConfig.mask_device_credentials' => true]);

    $payload = deviceFormPayload($this->device, ['device_password' => 'Pa**word*9']);
    $this->patchJson('/api/devices/' . $this->device->id, $payload)->assertOk();

    expect(storedCredentials($this->device->id)['device_password'])->toBe('Pa**word*9');
});

test('a short stored value that masks to itself is kept when masking is on', function () {
    config(['rConfig.mask_device_credentials' => true]);
    $this->device->update(['device_enable_password' => 'ab']);

    $this->patchJson('/api/devices/' . $this->device->id, deviceFormPayload($this->device))->assertOk();

    expect(storedCredentials($this->device->id)['device_enable_password'])->toBe('ab');
});

test('an empty stored value stays empty when masking is on', function () {
    config(['rConfig.mask_device_credentials' => true]);
    $this->device->update(['device_enable_password' => null]);

    $this->patchJson('/api/devices/' . $this->device->id, deviceFormPayload($this->device))->assertOk();

    expect(storedCredentials($this->device->id)['device_enable_password'])->toBeNull()
        ->and(storedCredentials($this->device->id)['device_password'])->toBe('Secret-Pass-1');
});

test('submitted values are saved as sent when masking is off', function () {
    config(['rConfig.mask_device_credentials' => false]);

    $payload = deviceFormPayload($this->device, ['device_password' => 'Se***********']);
    $this->patchJson('/api/devices/' . $this->device->id, $payload)->assertOk();

    expect(storedCredentials($this->device->id))->toBe([
        'device_username' => 'netadmin',
        'device_password' => 'Se***********',
        'device_enable_password' => 'Enable-Pass-1',
    ]);
});

test('an Admin cloning a device copies the source credentials, not the masked text, when masking is on', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    config(['rConfig.mask_device_credentials' => true]);

    $payload = deviceFormPayload($this->device, [
        'device_name' => $this->device->device_name . '-Clone',
        'device_ip' => '10.20.30.40',
        'clone_source_id' => $this->device->id,
    ]);
    $id = $this->postJson('/api/devices', $payload)->assertOk()->json('data.id');

    expect(storedCredentials($id))->toBe([
        'device_username' => 'netadmin',
        'device_password' => 'Secret-Pass-1',
        'device_enable_password' => 'Enable-Pass-1',
    ]);
});

test('an Admin clone keeps credentials typed in the form when masking is on', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    config(['rConfig.mask_device_credentials' => true]);

    $payload = deviceFormPayload($this->device, [
        'device_name' => $this->device->device_name . '-Clone',
        'device_ip' => '10.20.30.41',
        'device_password' => 'Clone-Pass-3',
        'clone_source_id' => $this->device->id,
    ]);
    $id = $this->postJson('/api/devices', $payload)->assertOk()->json('data.id');

    expect(storedCredentials($id)['device_password'])->toBe('Clone-Pass-3')
        ->and(storedCredentials($id)['device_username'])->toBe('netadmin');
});
