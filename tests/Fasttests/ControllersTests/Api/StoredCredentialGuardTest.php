<?php

use App\Jobs\DownloadConfigNowJob;
use App\Models\Category;
use App\Models\Command;
use App\Models\Device;
use App\Models\DeviceCredentials;
use App\Models\RestApiToken;
use App\Models\Setting;
use App\Models\Tag;
use App\Models\Template;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Device\StoredCredentialGuard;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;

/*
 * With MASK_DEVICE_CREDENTIALS on, an account that sees credentials masked cannot change
 * where or how a stored login is sent. One test per item a standard user can change.
 */

beforeEach(function () {
    $this->beginTransaction();
    Queue::fake();
    config(['rConfig.mask_device_credentials' => true]);
    $this->actingAs(User::factory()->create(['role' => 'User']));

    $this->category = Category::factory()->create();
    $this->category->command()->attach(Command::factory()->create()->id);
    $this->vendor = Vendor::factory()->create();
    $this->tag = Tag::factory()->create();
    [$this->template, $this->otherTemplate] = Template::factory()->count(2)->create()->all();
    $this->set = DeviceCredentials::factory()->create(['cred_username' => 'setadmin', 'cred_password' => 'Set-Pass-1']);

    $this->ownLogin = guardedDevice(['device_cred_id' => 0]);
    $this->usingSet = guardedDevice(['device_cred_id' => $this->set->id]);
});

afterEach(function () {
    array_map('unlink', glob(storage_path('app/rconfig/templates/*guard*test*tpl*')) ?: []);
    $this->rollbackTransaction();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function guardedDevice(array $attributes): Device
{
    $device = Device::factory()->create(array_merge([
        'device_ip' => '10.1.1.1',
        'device_port_override' => 22,
        'device_category_id' => test()->category->id,
        'device_template' => test()->template->id,
        'device_username' => 'netadmin',
        'device_password' => 'Secret-Pass-1',
        'device_enable_password' => 'Enable-Pass-1',
        'device_main_prompt' => 'sw1#',
        'device_enable_prompt' => 'sw1>',
    ], $attributes));
    $device->category()->attach(test()->category->id);
    $device->vendor()->attach(test()->vendor->id);
    $device->template()->attach(test()->template->id);
    $device->tag()->attach(test()->tag->id);

    return $device;
}

/**
 * What the device form sends back after loading the device, masked credentials included.
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function guardFormPayload(Device $device, array $changes = []): array
{
    $loaded = test()->getJson('/api/devices/' . $device->id)->assertOk()->json();
    $fields = [
        'device_name', 'device_ip', 'device_port_override', 'device_model', 'device_category_id', 'device_cred_id', 'device_template',
        'device_username', 'device_password', 'device_enable_password', 'device_main_prompt', 'device_enable_prompt',
    ];

    return array_merge(array_intersect_key($loaded, array_flip($fields)), [
        'device_vendor' => test()->vendor->id,
        'device_tags' => [test()->tag->id],
    ], $changes);
}

/**
 * @return array<string, mixed>
 */
function deviceRow(Device $device): array
{
    return $device->fresh()->only([
        ...StoredCredentialGuard::CONNECTION_FIELDS, ...Device::CREDENTIAL_ATTRIBUTES, 'device_cred_id',
    ]);
}

function changedValue(string $field): mixed
{
    return [
        'device_ip' => '10.231.91.66',
        'device_port_override' => 2222,
        'device_template' => test()->otherTemplate->id,
        'device_main_prompt' => '[\s\S]',
        'device_enable_prompt' => 'other>',
    ][$field];
}

const RETYPED_LOGIN = ['device_username' => 'typed', 'device_password' => 'Typed-Pass-2', 'device_enable_password' => 'Typed-Enable-2'];

dataset('connection fields', StoredCredentialGuard::CONNECTION_FIELDS);
dataset('stored logins', ['own login' => 'ownLogin', 'credential set' => 'usingSet']);
dataset('write methods', ['patch', 'put']);

test('a connection field cannot be changed while a stored login is kept', function (string $field, string $login, string $method) {
    $device = $this->{$login};
    $before = deviceRow($device);

    $this->json($method, '/api/devices/' . $device->id, guardFormPayload($device, [$field => changedValue($field)]))
        ->assertStatus(422)->assertJsonValidationErrors($field);

    expect(deviceRow($device))->toBe($before);
})->with('connection fields')->with('stored logins')->with('write methods');

test('a connection field can be changed when the whole login is typed again', function (string $field) {
    $this->patchJson('/api/devices/' . $this->ownLogin->id, guardFormPayload($this->ownLogin, [$field => changedValue($field), ...RETYPED_LOGIN]))->assertOk();

    expect($this->ownLogin->fresh()->device_password)->toBe('Typed-Pass-2')
        ->and((string) $this->ownLogin->fresh()->{$field})->toBe((string) changedValue($field));
})->with('connection fields');

test('every masked login field must be typed again', function (string $kept) {
    $payload = guardFormPayload($this->ownLogin);
    $changes = array_merge(['device_ip' => '10.231.91.66'], RETYPED_LOGIN, [$kept => $payload[$kept]]);

    $this->patchJson('/api/devices/' . $this->ownLogin->id, array_merge($payload, $changes))
        ->assertStatus(422)->assertJsonValidationErrors('device_ip');
})->with(Device::CREDENTIAL_ATTRIBUTES);

test('leaving out or clearing login fields never carries the stored login to a new address', function (string $how, string $method) {
    $payload = guardFormPayload($this->ownLogin, ['device_ip' => '10.231.91.66']);
    foreach (Device::CREDENTIAL_ATTRIBUTES as $field) {
        if ($how === 'left out') {
            unset($payload[$field]);
        } else {
            $payload[$field] = $how === 'null' ? null : '';
        }
    }

    $this->json($method, '/api/devices/' . $this->ownLogin->id, $payload);

    $device = $this->ownLogin->fresh();
    $keptLogin = array_intersect(['netadmin', 'Secret-Pass-1', 'Enable-Pass-1'], $device->only(Device::CREDENTIAL_ATTRIBUTES));

    expect($device->device_ip === '10.231.91.66' && $keptLogin !== [])->toBeFalse();
})->with(['left out', 'null', 'empty'])->with('write methods');

test('a list sent as a template id is treated as a change', function () {
    $this->patchJson('/api/devices/' . $this->ownLogin->id, guardFormPayload($this->ownLogin, ['device_template' => [['id' => $this->otherTemplate->id]]]))
        ->assertStatus(422)->assertJsonValidationErrors('device_template');
});

test('a clone cannot take a stored login to another connection', function (string $field, string $login) {
    $payload = guardFormPayload($this->{$login}, ['device_name' => 'cloned-device', 'clone_source_id' => $this->{$login}->id, $field => changedValue($field)]);

    $this->postJson('/api/devices', $payload)->assertStatus(422)->assertJsonValidationErrors($field);

    expect(Device::where('device_name', 'cloned-device')->exists())->toBeFalse();
    Queue::assertNotPushed(DownloadConfigNowJob::class);
})->with('connection fields')->with('stored logins');

test('a clone to a new address is allowed with a typed login', function () {
    $payload = guardFormPayload($this->ownLogin, ['device_name' => 'cloned-device', 'device_ip' => '10.1.1.9', 'clone_source_id' => $this->ownLogin->id, ...RETYPED_LOGIN]);

    $this->postJson('/api/devices', $payload)->assertOk();

    expect(Device::where('device_name', 'cloned-device')->firstOrFail()->device_password)->toBe('Typed-Pass-2');
});

test('a credential set cannot be assigned to a new device', function () {
    $payload = guardFormPayload($this->ownLogin, ['device_name' => 'new-device', 'device_cred_id' => $this->set->id, ...RETYPED_LOGIN]);

    $this->postJson('/api/devices', $payload)->assertStatus(422)->assertJsonValidationErrors('device_cred_id');
});

test('a credential set cannot be assigned to an existing device', function (string $method) {
    $this->json($method, '/api/devices/' . $this->ownLogin->id, guardFormPayload($this->ownLogin, ['device_cred_id' => $this->set->id]))
        ->assertStatus(422)->assertJsonValidationErrors('device_cred_id');

    expect((int) $this->ownLogin->fresh()->device_cred_id)->toBe(0);
})->with('write methods');

test('bulk update cannot change how a stored login is sent', function (string $type, string $key, string $field, string $login) {
    $before = deviceRow($this->{$login});

    $this->postJson('/api/device/bulk-update/' . $type, [$key => changedValue($field), 'device_ids' => [$this->{$login}->id]])
        ->assertStatus(422)->assertJsonValidationErrors($field);

    expect(deviceRow($this->{$login}))->toBe($before);
})->with([
    'template' => ['template', 'template_id', 'device_template'],
    'main prompt' => ['device_main_prompt', 'device_main_prompt', 'device_main_prompt'],
    'enable prompt' => ['device_enable_prompt', 'device_enable_prompt', 'device_enable_prompt'],
])->with('stored logins');

test('bulk update cannot assign a credential set, and changes no device if one is refused', function () {
    $this->postJson('/api/device/bulk-update/credentials', ['cred_id' => $this->set->id, 'device_ids' => [$this->usingSet->id, $this->ownLogin->id]])
        ->assertStatus(422)->assertJsonValidationErrors('device_cred_id');

    expect((int) $this->ownLogin->fresh()->device_cred_id)->toBe(0);
});

test('an import row with a credential set is refused and other rows are imported', function (int $defaultCredsOn) {
    $row = fn (string $name, int $on, int $set): array => [
        'device_name' => $name, 'device_ip' => '10.231.91.66', 'device_model' => 'C9300', 'device_category_id' => $this->category->id,
        'device_template' => $this->template->id, 'device_main_prompt' => 'sw#', 'device_enable_prompt' => 'sw>', 'device_tag' => $this->tag->id,
        'device_vendor' => $this->vendor->id, 'device_username' => 'typed', 'device_password' => 'Typed-Pass-2', 'device_enable_password' => 'x',
        'device_default_creds_on' => $on, 'device_cred_id' => $set,
    ];
    $rows = [$row('import-with-set', $defaultCredsOn, $this->set->id), $row('import-typed', 0, 0)];
    $csv = implode("\n", [implode(',', array_keys($rows[0])), ...array_map(fn (array $r): string => implode(',', $r), $rows)]);

    $this->post('/api/settings/import/devices', ['file' => UploadedFile::fake()->createWithContent('devices.csv', $csv)], ['Accept' => 'application/json'])->assertOk();

    expect(Device::where('device_name', 'import-with-set')->exists())->toBeFalse()
        ->and(Device::where('device_name', 'import-typed')->exists())->toBeTrue();
})->with([1, 0]);

test('a template cannot be added', function () {
    $this->postJson('/api/templates', ['templateName' => 'guard-test-tpl-new', 'code' => 'main:'])->assertStatus(422)->assertJsonValidationErrors('code');

    expect(Template::where('templateName', 'guard-test-tpl-new')->exists())->toBeFalse();
});

test('a template cannot be changed', function (string $method) {
    $file = storage_path('app/rconfig/templates/guard-test-tpl.yml');
    file_put_contents($file, 'original');
    $this->template->update(['fileName' => '/app/rconfig/templates/guard-test-tpl.yml']);

    $this->json($method, '/api/templates/' . $this->template->id, ['templateName' => 'guard-test-tpl', 'code' => 'changed'])
        ->assertStatus(422)->assertJsonValidationErrors('code');

    expect(file_get_contents($file))->toBe('original');
})->with('write methods');

test('templates cannot be imported from GitHub', function () {
    Artisan::shouldReceive('call')->never();

    $this->getJson('/api/import-github-templates')->assertStatus(422)->assertJsonValidationErrors('code');
});

test('fields that do not affect the connection can still be changed', function (string $login) {
    $changes = ['device_name' => 'renamed-device', 'device_model' => 'C9500', 'device_version' => '17', 'ssh_key_id' => '5'];

    $this->patchJson('/api/devices/' . $this->{$login}->id, guardFormPayload($this->{$login}, $changes))->assertOk();

    expect($this->{$login}->fresh()->only(array_keys($changes)))->toEqual($changes)
        ->and($this->{$login}->fresh()->device_password)->toBe('Secret-Pass-1');
})->with('stored logins');

test('vendor, tag, model and category bulk updates still work', function (string $type) {
    $body = [
        'vendor' => ['vendor_id' => $this->vendor->id],
        'tags' => ['tag_ids' => [$this->tag->id]],
        'model' => ['device_model' => 'C9500'],
        'category' => ['category_id' => $this->category->id],
    ][$type];

    $this->postJson('/api/device/bulk-update/' . $type, [...$body, 'device_ids' => [$this->ownLogin->id, $this->usingSet->id]])->assertOk();
})->with(['vendor', 'tags', 'model', 'category']);

test('commands can still be added', function () {
    $this->postJson('/api/commands', ['command' => 'show guard test', 'description' => 'x', 'categoryArray' => [$this->category->id]])->assertOk();
});

test('a credential set can still be edited and never returns its old password', function () {
    $loaded = $this->getJson('/api/device-credentials/' . $this->set->id)->assertOk()->assertDontSee('Set-Pass-1')->json();

    $this->patchJson('/api/device-credentials/' . $this->set->id, [
        'cred_name' => $loaded['cred_name'], 'cred_username' => 'newadmin', 'cred_password' => $loaded['cred_password'], 'cred_enable_password' => $loaded['cred_enable_password'],
    ])->assertOk()->assertDontSee('Set-Pass-1');

    expect($this->set->fresh()->cred_password)->toBe('Set-Pass-1');
});

test('downloads can still be started', function () {
    $this->postJson('/api/device/download-now', ['device_id' => $this->usingSet->id])->assertOk();

    Queue::assertPushed(DownloadConfigNowJob::class);
});

test('an unused template can be deleted, and one in use cannot', function () {
    $this->deleteJson('/api/templates/' . $this->otherTemplate->id)->assertOk();
    $this->deleteJson('/api/templates/' . $this->template->id)->assertStatus(422);

    expect((int) $this->ownLogin->fresh()->device_template)->toBe($this->template->id);
});

test('changing the default credentials does not change what a device sends', function () {
    $setting = Setting::first() ?? Setting::factory()->create();
    $before = [deviceRow($this->ownLogin), deviceRow($this->usingSet)];

    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $this->patchJson('/api/settings/defaultcred/' . $setting->id, ['defaultDeviceUsername' => 'other', 'defaultDevicePassword' => 'other', 'defaultEnablePassword' => 'other'])->assertOk();

    expect([deviceRow($this->ownLogin), deviceRow($this->usingSet)])->toBe($before);
});

test('an Admin can still make every change', function (string $field) {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));

    $this->patchJson('/api/devices/' . $this->usingSet->id, guardFormPayload($this->usingSet, [$field => changedValue($field)]))->assertOk();
    $this->postJson('/api/device/bulk-update/credentials', ['cred_id' => $this->set->id, 'device_ids' => [$this->ownLogin->id]])->assertOk();

    expect((int) $this->ownLogin->fresh()->device_cred_id)->toBe($this->set->id);
})->with('connection fields');

test('nothing is refused when masking is off', function (string $field) {
    config(['rConfig.mask_device_credentials' => false]);

    $this->patchJson('/api/devices/' . $this->usingSet->id, guardFormPayload($this->usingSet, [$field => changedValue($field)]))->assertOk();
})->with('connection fields');

test('a REST API token keeps its full rights even when the first account is not an Admin', function () {
    User::orderBy('id')->firstOrFail()->update(['role' => 'User']);
    $payload = guardFormPayload($this->usingSet, ['device_ip' => '10.1.1.9']);

    $this->patchJson('/api/v1/devices/' . $this->usingSet->id, $payload, ['apitoken' => RestApiToken::factory()->create()->api_token])->assertOk();
});
