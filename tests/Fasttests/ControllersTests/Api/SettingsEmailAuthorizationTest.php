<?php

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->beginTransaction();

    // Never let a test reach a real SMTP server.
    Mail::fake();
    Notification::fake();

    $this->admin = User::factory()->create(['role' => 'Admin']);
    $this->standardUser = User::factory()->create(['role' => 'User']);

    Setting::findOrFail(1)->update([
        'mail_host' => 'smtp.original.example.test',
        'mail_port' => 25,
        'mail_from_email' => 'rconfig@original.example.test',
        'mail_to_email' => 'admin@original.example.test',
    ]);
});

afterEach(function () {
    $this->rollBackTransaction();
});

/**
 * @return array<string, mixed>
 */
function smtpSettingsPayload(string $host): array
{
    return [
        'mail_driver' => 'smtp',
        'mail_host' => $host,
        'mail_port' => 2525,
        'mail_from_email' => 'rconfig@changed.example.test',
        'mail_to_email' => 'someone@changed.example.test',
        'mail_authcheck' => false,
        'mail_username' => 'changed',
        'mail_password' => 'changed',
    ];
}

test('a standard user cannot update the smtp settings', function () {
    $this->actingAs($this->standardUser)
        ->patchJson('/api/settings/email/1', smtpSettingsPayload('smtp.changed.example.test'))
        ->assertStatus(403);

    $this->assertDatabaseHas('settings', ['id' => 1, 'mail_host' => 'smtp.original.example.test']);
    $this->assertDatabaseMissing('settings', ['mail_host' => 'smtp.changed.example.test']);
});

test('a standard user cannot update the smtp settings with put', function () {
    $this->actingAs($this->standardUser)
        ->putJson('/api/settings/email/1', smtpSettingsPayload('smtp.changed.example.test'))
        ->assertStatus(403);

    $this->assertDatabaseHas('settings', ['id' => 1, 'mail_host' => 'smtp.original.example.test']);
});

test('a standard user cannot send a test email', function () {
    $this->actingAs($this->standardUser)
        ->getJson('/api/settings/test-email')
        ->assertStatus(403);
});

test('a standard user cannot send a test notification', function () {
    $this->actingAs($this->standardUser)
        ->getJson('/api/settings/test-notification')
        ->assertStatus(403);

    Notification::assertNothingSent();
});

test('a standard user can still load the email settings form', function () {
    $this->actingAs($this->standardUser)
        ->getJson('/api/settings/email/1')
        ->assertSuccessful();
});

test('an admin can update the smtp settings', function () {
    $this->actingAs($this->admin)
        ->patchJson('/api/settings/email/1', smtpSettingsPayload('smtp.admin.example.test'))
        ->assertSuccessful();

    $this->assertDatabaseHas('settings', ['id' => 1, 'mail_host' => 'smtp.admin.example.test']);
});

test('an admin can send a test email', function () {
    $this->actingAs($this->admin)
        ->getJson('/api/settings/test-email')
        ->assertSuccessful()
        ->assertJson(['message' => 'Email settings tested successfully, please check your email for the test message!']);
});

test('an admin can send a test notification', function () {
    $this->actingAs($this->admin)
        ->getJson('/api/settings/test-notification')
        ->assertSuccessful()
        ->assertJson(['message' => 'Test notification sent successfully!']);

    Notification::assertCount(1);
});
