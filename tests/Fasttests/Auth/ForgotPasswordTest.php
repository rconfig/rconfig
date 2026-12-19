<?php

// https://github.com/DCzajkowski/auth-tests
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->beginTransaction();
});

afterEach(function () {
    $this->rollBackTransaction();
});

function passwordRequestRoute()
{
    return route('password.request');
}

function passwordEmailGetRoute()
{
    return route('password.email');
}

function passwordEmailPostRoute()
{
    return route('password.email');
}

test('user can view an email password form', function () {
    $response = $this->get(passwordRequestRoute());

    $response->assertSuccessful();
    $response->assertViewIs('auth.passwords.email');
});

test('user receives an email with a password reset link', function () {
    $this->withoutMiddleware();
    Notification::fake();
    $user = User::factory()->create([
        'email' => 'john@example.com',
    ]);
    $response = $this->post(passwordEmailPostRoute(), [
        'email' => 'john@example.com',
    ]);

    expect($token = DB::table('password_resets')->first())->not->toBeNull();
    Notification::assertSentTo($user, ResetPassword::class, function ($notification, $channels) use ($token) {
        return Hash::check($notification->token, $token->token) === true;
    });
});

test('user does not receive email when not registered', function () {
    $this->withoutMiddleware();
    Notification::fake();

    $response = $this->from(passwordEmailGetRoute())->post(passwordEmailPostRoute(), [
        'email' => 'nobody@example.com',
    ]);

    $response->assertRedirect(passwordEmailGetRoute());
    $response->assertSessionHasErrors('email');
    Notification::assertNotSentTo(User::factory()->make(['email' => 'nobody@example.com']), ResetPassword::class);
});

test('email is required', function () {
    $this->withoutMiddleware();
    $response = $this->from(passwordEmailGetRoute())->post(passwordEmailPostRoute(), []);

    $response->assertRedirect(passwordEmailGetRoute());
    $response->assertSessionHasErrors('email');
});

test('email is a valid email', function () {
    $this->withoutMiddleware();
    $response = $this->from(passwordEmailGetRoute())->post(passwordEmailPostRoute(), [
        'email' => 'invalid-email',
    ]);

    $response->assertRedirect(passwordEmailGetRoute());
    $response->assertSessionHasErrors('email');
});

/**
 * Request a reset for a new user with the given headers and return the link in the email.
 *
 * @param  array<string, string>  $headers
 */
function resetLinkMailedFor(object $test, array $headers = []): string
{
    $test->withoutMiddleware();
    Notification::fake();
    $user = User::factory()->create(['email' => 'victim@example.com']);

    $test->withHeaders($headers)->post(passwordEmailPostRoute(), ['email' => 'victim@example.com']);

    $link = null;
    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user, &$link) {
        $link = $notification->toMail($user)->actionUrl;

        return true;
    });

    return $link;
}

test('reset link uses APP_URL when the request carries a spoofed Host header', function () {
    config(['app.url' => 'https://rconfig.example.test']);

    $link = resetLinkMailedFor($this, ['Host' => 'attacker.example']);

    expect($link)->toStartWith('https://rconfig.example.test/password/reset/')
        ->and($link)->toContain('email=victim%40example.com')
        ->and($link)->not->toContain('attacker.example');
});

test('reset link ignores a spoofed Host header with a port', function () {
    config(['app.url' => 'https://rconfig.example.test']);

    $link = resetLinkMailedFor($this, ['Host' => 'attacker.example:8443']);

    expect($link)->toStartWith('https://rconfig.example.test/password/reset/')
        ->and($link)->not->toContain('attacker.example');
});

test('reset link ignores X-Forwarded-Host', function () {
    config(['app.url' => 'https://rconfig.example.test']);

    $link = resetLinkMailedFor($this, ['X-Forwarded-Host' => 'attacker.example']);

    expect($link)->toStartWith('https://rconfig.example.test/password/reset/')
        ->and($link)->not->toContain('attacker.example');
});

test('reset link keeps a path in APP_URL and drops its trailing slash', function () {
    config(['app.url' => 'https://rconfig.example.test/rconfig/']);

    $link = resetLinkMailedFor($this, ['Host' => 'attacker.example']);

    expect($link)->toStartWith('https://rconfig.example.test/rconfig/password/reset/');
});

test('reset link token in the email matches the stored token', function () {
    config(['app.url' => 'https://rconfig.example.test']);

    $link = resetLinkMailedFor($this, ['Host' => 'attacker.example']);
    $token = basename(parse_url($link, PHP_URL_PATH));

    expect(Hash::check($token, DB::table('password_resets')->where('email', 'victim@example.com')->value('token')))->toBeTrue();
});
