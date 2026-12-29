<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Tests\Traits\SimulatesBrowsers;

/*
 * GHSA-pjgc-r76c-jpx4: pages ended a session once the account's password had
 * changed, but the API did not, so an existing session kept its API access.
 */

uses(SimulatesBrowsers::class);

const SESSION_OLD_PASSWORD = 'old-Passw0rd';
const SESSION_NEW_PASSWORD = 'new-Passw0rd';

beforeEach(function () {
    $this->beginTransaction();
    $this->user = User::factory()->create(['password' => Hash::make(SESSION_OLD_PASSWORD), 'role' => 'User']);
    $this->admin = User::factory()->create(['password' => Hash::make(SESSION_OLD_PASSWORD), 'role' => 'Admin']);

    $this->changeOwnPassword = fn (string $browser) => $this->browse($browser, 'POST', "/api/user/{$this->user->id}/change-password", [
        'current_password' => SESSION_OLD_PASSWORD,
        'new_password' => SESSION_NEW_PASSWORD,
        'new_password_confirmation' => SESSION_NEW_PASSWORD,
    ])->assertOk();

    $this->editUserAsAdmin = fn (string $browser, User $user) => $this->browse($browser, 'PATCH', "/api/users/{$user->id}", [
        'name' => $user->name,
        'email' => $user->email,
        'username' => $user->username,
        'role' => $user->role,
        'password' => SESSION_NEW_PASSWORD,
        'repeat_password' => SESSION_NEW_PASSWORD,
    ])->assertOk();
});

afterEach(function () {
    $this->rollbackTransaction();
});

test('a user changing their own password ends their other sessions but not this one', function () {
    $this->signIn('own', $this->user->email, SESSION_OLD_PASSWORD);
    $this->signIn('other', $this->user->email, SESSION_OLD_PASSWORD);
    $this->browse('other', 'GET', '/api/user/profile')->assertOk()->assertJsonPath('email', $this->user->email);

    ($this->changeOwnPassword)('own');

    $this->browse('other', 'GET', '/api/user/profile')->assertUnauthorized();
    $this->browsePage('other')->assertRedirect('/login');
    $this->browse('own', 'GET', '/api/user/profile')->assertOk();
    $this->browsePage('own')->assertOk();
});

test('an admin resetting a password ends the sessions of that user only', function () {
    $this->signIn('user', $this->user->email, SESSION_OLD_PASSWORD);
    $this->signIn('admin', $this->admin->email, SESSION_OLD_PASSWORD);
    $this->browse('user', 'GET', '/api/user/profile')->assertOk();

    ($this->editUserAsAdmin)('admin', $this->user);

    $this->browse('user', 'GET', '/api/user/profile')->assertUnauthorized();
    $this->browse('admin', 'GET', '/api/user/profile')->assertOk();
});

test('an email password reset ends existing sessions', function () {
    $this->signIn('other', $this->user->email, SESSION_OLD_PASSWORD);

    $this->browse('reset', 'POST', '/password/reset', [
        'token' => Password::broker()->createToken($this->user),
        'email' => $this->user->email,
        'password' => SESSION_NEW_PASSWORD,
        'password_confirmation' => SESSION_NEW_PASSWORD,
    ]);
    expect(Hash::check(SESSION_NEW_PASSWORD, $this->user->fresh()->password))->toBeTrue();

    $this->browse('other', 'GET', '/api/user/profile')->assertUnauthorized();
});

test('an admin editing their own account stays signed in, and their other sessions end', function () {
    $this->signIn('own', $this->admin->email, SESSION_OLD_PASSWORD);
    $this->signIn('other', $this->admin->email, SESSION_OLD_PASSWORD);

    ($this->editUserAsAdmin)('own', $this->admin);

    $this->browse('own', 'GET', '/api/user/profile')->assertOk();
    $this->browsePage('own')->assertOk();
    $this->browse('other', 'GET', '/api/user/profile')->assertUnauthorized();
});

test('a second sso sign-in does not end the first session', function (string $provider, string $method, array $params) {
    $this->user->update(['microsoft_id' => 'sso-1', 'is_socialite' => true]);
    $storedPassword = $this->user->fresh()->password;

    Socialite::shouldReceive('driver->user')->andReturn((new SocialiteUser)->map([
        'id' => 'sso-1',
        'name' => 'SSO User',
        'email' => $this->user->email,
        'token' => 'token',
        'refreshToken' => 'refresh-token',
    ]));

    $this->browse('first', $method, "/auth/callback/{$provider}", $params)->assertRedirect('/dashboard');
    $this->browse('second', $method, "/auth/callback/{$provider}", $params)->assertRedirect('/dashboard');

    foreach (['first', 'second'] as $browser) {
        $this->browse($browser, 'GET', '/api/user/profile')->assertOk()->assertJsonPath('id', $this->user->id);
        $this->browsePage($browser)->assertOk();
    }
    expect($this->user->fresh()->password)->toBe($storedPassword);
})->with([
    'saml2' => ['saml2', 'POST', ['SAMLResponse' => 'encoded-response']],
    'google' => ['google', 'GET', ['code' => 'some-code']],
    'okta' => ['okta', 'GET', ['code' => 'some-code']],
    'microsoft' => ['microsoft', 'GET', ['code' => 'some-code']],
]);

test('an sso account with no stored password stays signed in', function () {
    // Google, Okta and SAML2 sign-in create accounts without setting a password.
    $this->user->update(['microsoft_id' => 'sso-1', 'is_socialite' => true, 'password' => '']);

    Socialite::shouldReceive('driver->user')->andReturn((new SocialiteUser)->map([
        'id' => 'sso-1',
        'name' => 'SSO User',
        'email' => $this->user->email,
        'token' => 'token',
        'refreshToken' => 'refresh-token',
    ]));

    $this->browse('first', 'GET', '/auth/callback/google', ['code' => 'some-code'])->assertRedirect('/dashboard');

    $this->browse('first', 'GET', '/api/user/profile')->assertOk();
    $this->browsePage('first')->assertOk();
    $this->browse('first', 'GET', '/api/user/profile')->assertOk();
});

test('a new microsoft account is still created with a random password', function () {
    Socialite::shouldReceive('driver->user')->andReturn((new SocialiteUser)->map([
        'id' => 'sso-new',
        'name' => 'New User',
        'email' => 'sso-new@example.com',
        'token' => 'token',
        'refreshToken' => 'refresh-token',
    ]));

    $this->browse('new', 'GET', '/auth/callback/microsoft', ['code' => 'some-code']);

    expect(Hash::isHashed(User::where('microsoft_id', 'sso-new')->sole()->password))->toBeTrue();
});

/*
 * Sessions opened before the setting existed. Older Laravel versions stored the raw
 * password hash, and a session may hold none at all.
 */
test('a session from before the upgrade survives the first api call', function (string $stored) {
    config(['sanctum.middleware.authenticate_session' => null]);
    $this->signIn('old', $this->user->email, SESSION_OLD_PASSWORD);
    $this->browsePage('old')->assertOk();

    match ($stored) {
        'raw hash' => session()->put('password_hash_web', $this->user->fresh()->password),
        'no hash' => session()->forget('password_hash_web'),
        'current format' => null,
    };
    session()->save();

    config(['sanctum' => require config_path('sanctum.php')]);

    $this->browse('old', 'GET', '/api/user/profile')->assertOk();
    $this->browse('old', 'GET', '/api/user/profile')->assertOk();
    $this->browsePage('old')->assertOk();
})->with(['current format', 'raw hash', 'no hash']);

test('a session from before the upgrade ends if the password had already changed', function () {
    config(['sanctum.middleware.authenticate_session' => null]);
    $this->signIn('own', $this->user->email, SESSION_OLD_PASSWORD);
    $this->signIn('other', $this->user->email, SESSION_OLD_PASSWORD);
    ($this->changeOwnPassword)('own');
    $this->browse('other', 'GET', '/api/user/profile')->assertOk();

    config(['sanctum' => require config_path('sanctum.php')]);

    $this->browse('other', 'GET', '/api/user/profile')->assertUnauthorized();
});
