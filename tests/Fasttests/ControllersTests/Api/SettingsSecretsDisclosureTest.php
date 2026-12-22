<?php

use App\Models\Setting;
use App\Models\User;
use App\Services\Email\MailConfigService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;

const STORED_MAIL_PASSWORD = 'Stored-Smtp-Secret-1';
const STORED_DEVICE_PASSWORD = 'Stored-Device-Secret-2';
const STORED_ENABLE_PASSWORD = 'Stored-Enable-Secret-3';

beforeEach(function () {
    Setting::findOrFail(1)->update([
        'mail_authcheck' => 1,
        'mail_username' => 'smtp-user',
        'mail_password' => STORED_MAIL_PASSWORD,
        'defaultDevicePassword' => STORED_DEVICE_PASSWORD,
        'defaultEnablePassword' => STORED_ENABLE_PASSWORD,
    ]);
    Cache::forget('mail_settings');
});

/**
 * A valid email settings update, without a password.
 *
 * @return array<string, mixed>
 */
function emailSettingsWithoutPassword(): array
{
    return [
        'mail_host' => 'smtp.example.test',
        'mail_port' => 587,
        'mail_from_email' => 'rconfig@example.test',
        'mail_to_email' => 'ops@example.test',
        'mail_authcheck' => true,
        'mail_username' => 'smtp-user',
        'mail_driver' => 'smtp',
        'mail_encryption' => 'tls',
        'mail_verify_peer' => 0,
        'mail_auto_tls' => 0,
    ];
}

dataset('settings read endpoints', [
    'settings' => ['/api/settings/settings/1'],
    'banner' => ['/api/settings/banner/1'],
    'timezone' => ['/api/settings/timezone/1'],
    'email' => ['/api/settings/email/1'],
    'default credentials' => ['/api/settings/defaultcred/1'],
    'debug' => ['/api/settings/debug/1'],
]);

dataset('roles', ['User', 'Admin']);

test('settings endpoints never return a stored secret', function (string $endpoint, string $role) {
    $this->actingAs(User::factory()->create(['role' => $role]));

    $response = $this->getJson($endpoint)->assertSuccessful();

    $response->assertJsonMissingPath('mail_password');
    $response->assertJsonMissingPath('defaultDevicePassword');
    $response->assertJsonMissingPath('defaultEnablePassword');

    $body = $response->getContent();
    expect($body)->not->toContain(STORED_MAIL_PASSWORD)
        ->and($body)->not->toContain(STORED_DEVICE_PASSWORD)
        ->and($body)->not->toContain(STORED_ENABLE_PASSWORD);
})->with('settings read endpoints')->with('roles');

test('the email settings report whether a password is stored', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));

    $this->getJson('/api/settings/email/1')
        ->assertSuccessful()
        ->assertJson(['mail_username' => 'smtp-user', 'mail_password_set' => true]);

    Setting::findOrFail(1)->update(['mail_password' => null]);

    $this->getJson('/api/settings/email/1')
        ->assertSuccessful()
        ->assertJson(['mail_password_set' => false]);
});

test('saving the email settings without a password keeps the stored one', function (?string $submitted) {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));

    $payload = emailSettingsWithoutPassword();
    if ($submitted !== 'omit') {
        $payload['mail_password'] = $submitted;
    }

    $this->patchJson('/api/settings/email/1', $payload)->assertSuccessful();

    $setting = Setting::findOrFail(1);
    expect($setting->mail_host)->toBe('smtp.example.test')
        ->and($setting->mail_password)->toBe(STORED_MAIL_PASSWORD);
})->with([
    'field omitted' => ['omit'],
    'empty string' => [''],
    'null' => [null],
]);

test('saving the email settings with a new password replaces the stored one', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));

    $payload = [...emailSettingsWithoutPassword(), 'mail_password' => 'Brand-New-Secret-4'];

    $this->patchJson('/api/settings/email/1', $payload)->assertSuccessful();

    expect(Setting::findOrFail(1)->mail_password)->toBe('Brand-New-Secret-4');
});

test('outgoing mail still uses the stored password', function () {
    app()->forgetInstance(MailConfigService::class);
    app(MailConfigService::class)->configure();

    expect(Config::get('mail.mailers.smtp.password'))->toBe(STORED_MAIL_PASSWORD);
});
