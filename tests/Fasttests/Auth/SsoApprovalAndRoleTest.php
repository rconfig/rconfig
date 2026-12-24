<?php

use App\Models\User;
use App\Services\SocialAuth\SocialAuthHandler;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->beginTransaction();
});

afterEach(function () {
    $this->rollBackTransaction();
});

test('an unapproved sso user cannot log in locally', function () {
    User::factory()->create([
        'email' => 'unapproved-sso@example.test',
        'username' => 'unapprovedsso',
        'password' => Hash::make('KnownPassword1!'),
        'is_socialite' => true,
        'is_socialite_approved' => false,
        'role' => 'User',
    ]);

    $response = $this->post('/login', [
        'username' => 'unapproved-sso@example.test',
        'password' => 'KnownPassword1!',
    ]);

    expect(auth()->check())->toBeFalse('An unapproved SSO account signed in through the local login form, bypassing admin approval.');
    $response->assertRedirect('/login');
});

test('an approved sso user can log in locally', function () {
    User::factory()->create([
        'email' => 'approved-sso@example.test',
        'username' => 'approvedsso',
        'password' => Hash::make('KnownPassword1!'),
        'is_socialite' => true,
        'is_socialite_approved' => true,
        'role' => 'User',
    ]);

    $this->post('/login', [
        'username' => 'approved-sso@example.test',
        'password' => 'KnownPassword1!',
    ]);

    $this->assertAuthenticated();
});

test('a local user without the approval flag can still log in', function () {
    User::factory()->create([
        'email' => 'plain-local@example.test',
        'username' => 'plainlocal',
        'password' => Hash::make('KnownPassword1!'),
        'is_socialite' => false,
        'is_socialite_approved' => false,
        'role' => 'User',
    ]);

    $this->post('/login', [
        'username' => 'plain-local@example.test',
        'password' => 'KnownPassword1!',
    ]);

    expect(auth()->check())->toBeTrue('A local account was blocked by the SSO approval check. is_socialite_approved defaults to 0 for local users.');
});

test('a newly provisioned sso account is not an admin', function () {
    $user = User::factory()->create(['role' => 'Admin']);
    $user->wasRecentlyCreated = true;

    SocialAuthHandler::assignDefaultRoleOnCreate($user);

    expect($user->fresh()->role)->toBe('User', 'A newly provisioned SSO account was left with an elevated role.');
});

test('an existing admin is not demoted by signing in through sso', function () {
    $user = User::factory()->create(['role' => 'Admin']);
    $user->wasRecentlyCreated = false;

    SocialAuthHandler::assignDefaultRoleOnCreate($user);

    expect($user->fresh()->role)->toBe('Admin', 'An existing Administrator was demoted by an SSO sign in.');
});

function resetPasswordFor(User $user): TestResponse
{
    return test()->post('/password/reset', [
        'token' => Password::broker()->createToken($user),
        'email' => $user->email,
        'password' => 'NewPassword1!',
        'password_confirmation' => 'NewPassword1!',
    ]);
}

test('a password reset does not sign in an unapproved sso user', function () {
    $user = User::factory()->create(['is_socialite' => true, 'is_socialite_approved' => false, 'role' => 'User']);

    resetPasswordFor($user)->assertRedirect('/dashboard');

    $this->assertGuest();
    $this->getJson('/api/user/profile')->assertUnauthorized();
    expect(Hash::check('NewPassword1!', $user->fresh()->password))->toBeTrue();
});

test('an unapproved sso user cannot log in with the password they reset', function () {
    $user = User::factory()->create(['is_socialite' => true, 'is_socialite_approved' => false, 'role' => 'User']);

    resetPasswordFor($user);
    $this->post('/login', ['username' => $user->email, 'password' => 'NewPassword1!'])
        ->assertRedirect('/login')
        ->assertSessionHas('message', 'Your account is not approved to use rConfig yet. Please contact the administrator.');

    $this->assertGuest();
});

test('a password reset signs in accounts that do not need sso approval', function (bool $isSocialite, bool $isApproved) {
    $user = User::factory()->create(['is_socialite' => $isSocialite, 'is_socialite_approved' => $isApproved, 'role' => 'User']);

    resetPasswordFor($user)->assertRedirect('/dashboard');

    $this->assertAuthenticatedAs($user);
})->with([
    'approved sso account' => [true, true],
    'local account without the approval flag' => [false, false],
]);
