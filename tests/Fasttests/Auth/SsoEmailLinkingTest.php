<?php

use App\Models\User;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

/*
 * GHSA-97fw-9hq8-gp54: a new SSO identity whose email belonged to an existing
 * account was linked to that account and signed in as it, Admins included.
 * These tests run the real callback route for every provider.
 */

beforeEach(function () {
    $this->beginTransaction();
});

afterEach(function () {
    $this->rollbackTransaction();
});

dataset('sso providers', [
    'saml2' => ['saml2', 'post', ['SAMLResponse' => 'encoded-response']],
    'google' => ['google', 'get', ['code' => 'some-code']],
    'okta' => ['okta', 'get', ['code' => 'some-code']],
    'microsoft' => ['microsoft', 'get', ['code' => 'some-code']],
]);

/**
 * @param  array<string, string>  $params
 */
function ssoCallback(string $provider, string $method, array $params): TestResponse
{
    $url = '/auth/callback/' . $provider;

    return $method === 'post'
        ? test()->post($url, $params)
        : test()->get($url . '?' . http_build_query($params));
}

function fakeSsoIdentity(string $id, string $email): void
{
    Socialite::shouldReceive('driver->user')->andReturn((new SocialiteUser)->map([
        'id' => $id,
        'name' => 'Mallory',
        'email' => $email,
        'token' => 'token',
        'refreshToken' => 'refresh-token',
    ]));
}

test('a new sso identity with an admin account email is refused and not linked', function (string $provider, string $method, array $params) {
    $admin = User::factory()->create([
        'email' => 'boss@lab.local',
        'role' => 'Admin',
        'is_socialite_approved' => true,
        'microsoft_id' => null,
    ]);

    fakeSsoIdentity('mallory', 'boss@lab.local');

    $response = ssoCallback($provider, $method, $params);

    $response->assertRedirect(route('login'));
    expect(session('message'))->toBe('An account with this email address already exists. Contact your administrator.');
    $this->assertGuest();

    $admin->refresh();
    expect($admin->microsoft_id)->toBeNull()
        ->and($admin->microsoft_token)->toBeNull()
        ->and($admin->role)->toBe('Admin');
    expect(User::where('email', 'boss@lab.local')->count())->toBe(1);
})->with('sso providers');

test('the refusal is written to the activity log', function (string $provider, string $method, array $params) {
    User::factory()->create(['email' => 'boss@lab.local', 'microsoft_id' => null]);

    fakeSsoIdentity('mallory', 'boss@lab.local');

    ssoCallback($provider, $method, $params);

    $this->assertDatabaseHas('activity_log', [
        'description' => 'SSO login refused: the email boss@lab.local already belongs to another account.',
    ]);
})->with('sso providers');

test('an sso identity cannot take over an account already linked to a different identity', function (string $provider, string $method, array $params) {
    $victim = User::factory()->create([
        'email' => 'boss@lab.local',
        'role' => 'Admin',
        'microsoft_id' => 'real-boss',
    ]);

    fakeSsoIdentity('mallory', 'boss@lab.local');

    ssoCallback($provider, $method, $params)->assertRedirect(route('login'));

    $this->assertGuest();
    expect($victim->refresh()->microsoft_id)->toBe('real-boss');
})->with('sso providers');

test('a linked identity whose email changes to another account email is refused', function (string $provider, string $method, array $params) {
    $victim = User::factory()->create(['email' => 'boss@lab.local', 'role' => 'Admin', 'microsoft_id' => null]);
    $linked = User::factory()->create(['email' => 'mallory@lab.local', 'role' => 'User', 'microsoft_id' => 'mallory']);

    fakeSsoIdentity('mallory', 'boss@lab.local');

    ssoCallback($provider, $method, $params)->assertRedirect(route('login'));

    $this->assertGuest();
    expect($victim->refresh()->microsoft_id)->toBeNull()
        ->and($linked->refresh()->email)->toBe('mallory@lab.local');
})->with('sso providers');

test('an already linked and approved identity still signs in to its own account', function (string $provider, string $method, array $params) {
    $user = User::factory()->create([
        'email' => 'alice@lab.local',
        'role' => 'User',
        'is_socialite_approved' => true,
        'microsoft_id' => 'alice',
    ]);

    fakeSsoIdentity('alice', 'alice@lab.local');

    ssoCallback($provider, $method, $params)->assertRedirect('/dashboard');

    $this->assertAuthenticatedAs($user);
})->with('sso providers');

test('a new identity with an unused email still creates an unapproved user account', function (string $provider, string $method, array $params) {
    fakeSsoIdentity('carol', 'carol@lab.local');

    ssoCallback($provider, $method, $params)->assertRedirect('/login');

    $this->assertGuest();
    $created = User::where('email', 'carol@lab.local')->firstOrFail();
    expect($created->microsoft_id)->toBe('carol')
        ->and($created->role)->toBe('User')
        ->and((bool) $created->is_socialite_approved)->toBeFalse();
})->with('sso providers');
