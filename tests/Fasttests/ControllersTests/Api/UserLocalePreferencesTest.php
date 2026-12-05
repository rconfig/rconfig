<?php

use App\Models\User;

/**
 * Regression tests for #410: the profile's Time & Locale form could reset
 * a preference the user never touched.
 */
beforeEach(function () {
    $this->beginTransaction();

    $this->user = User::factory()->create([
        'locale' => 'en_GB',
        'datestyle' => 'DD/MM/YYYY',
        'timestyle' => '12',
    ]);
});

afterEach(function () {
    $this->rollBackTransaction();
});

test('setLocale saves all three preferences', function () {
    $this->actingAs($this->user)->postJson('/api/user/' . $this->user->id . '/setLocale', [
        'locale' => 'fr_FR',
        'datestyle' => 'YYYY-MM-DD',
        'timestyle' => '24',
    ])->assertSuccessful();

    $this->user->refresh();

    expect($this->user->locale)->toBe('fr_FR')
        ->and($this->user->datestyle)->toBe('YYYY-MM-DD')
        ->and($this->user->timestyle)->toBe('24');
});

test('setLocale leaves preferences that were not sent unchanged', function () {
    $this->actingAs($this->user)->postJson('/api/user/' . $this->user->id . '/setLocale', [
        'datestyle' => 'YYYY-MM-DD',
    ])->assertSuccessful();

    $this->user->refresh();

    expect($this->user->datestyle)->toBe('YYYY-MM-DD')
        ->and($this->user->locale)->toBe('en_GB')
        ->and($this->user->timestyle)->toBe('12');
});

test('the profile endpoint returns the saved preferences', function () {
    $this->actingAs($this->user)->getJson('/api/user/profile')
        ->assertSuccessful()
        ->assertJsonFragment([
            'locale' => 'en_GB',
            'datestyle' => 'DD/MM/YYYY',
            'timestyle' => '12',
        ]);
});

test('setLocale rejects values the form does not offer', function (array $payload, string $field) {
    $this->actingAs($this->user)
        ->postJson('/api/user/' . $this->user->id . '/setLocale', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    $this->user->refresh();

    expect($this->user->locale)->toBe('en_GB')
        ->and($this->user->datestyle)->toBe('DD/MM/YYYY')
        ->and($this->user->timestyle)->toBe('12');
})->with([
    'unknown date format' => [['datestyle' => 'd/m/Y'], 'datestyle'],
    'legacy short date format' => [['datestyle' => 'short'], 'datestyle'],
    'unknown time format' => [['timestyle' => 'H:i'], 'timestyle'],
    'null locale' => [['locale' => null], 'locale'],
    'malformed locale' => [['locale' => '<script>'], 'locale'],
    'over-long locale' => [['locale' => 'en_GB_EXTRA'], 'locale'],
]);

test('setLocale requires authentication', function () {
    $this->postJson('/api/user/' . $this->user->id . '/setLocale', ['locale' => 'fr_FR'])
        ->assertUnauthorized();
});

test('the app page passes the saved preferences to the date formatters', function () {
    $this->withoutVite();

    $this->actingAs($this->user)->get('/dashboard')
        ->assertSuccessful()
        ->assertSee('<meta name="user-locale" content="en_GB">', false)
        ->assertSee('<meta name="user-datestyle" content="DD/MM/YYYY">', false)
        ->assertSee('<meta name="user-timestyle" content="12">', false);
});
