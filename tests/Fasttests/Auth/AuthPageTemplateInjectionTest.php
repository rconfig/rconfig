<?php

use App\Models\Banner;

/**
 * The auth pages are mounted as an in-DOM Vue template (createApp({}) on
 * #app with the runtime compiler), so any server text rendered inside #app
 * is compiled. Blade escaping stops HTML but not Vue syntax, so stored or
 * request-supplied text must reach the page as inert data.
 */
beforeEach(function () {
    $this->beginTransaction();
});

afterEach(function () {
    $this->rollBackTransaction();
});

$payload = "{{ Math.max.constructor('document.documentElement.dataset.x=1')() }}";

test('login banner is rendered inside v-pre so vue does not compile it', function () use ($payload) {
    $banner = Banner::query()->first() ?? Banner::factory()->create();
    $banner->update(['login_banner' => $payload]);

    $response = $this->get(route('login'));

    $response->assertOk();
    $response->assertSee('<span v-pre>' . e($payload) . '</span>', false);
});

test('login banner plain text is still shown', function () {
    $banner = Banner::query()->first() ?? Banner::factory()->create();
    $banner->update(['login_banner' => 'Authorised users only']);

    $this->get(route('login'))->assertOk()->assertSee('Authorised users only');
});

test('password reset token is passed as a static prop, not a compiled expression', function () {
    $token = "x'+Math.max.constructor('document.documentElement.dataset.y=1')()+'";

    $response = $this->get(route('password.reset', ['token' => $token]));

    $response->assertOk();
    $response->assertDontSee(':token=', false);
    $response->assertSee('<reset-password-component token="' . e($token) . '">', false);
});

test('password reset page still passes an ordinary token to the component', function () {
    $this->get(route('password.reset', ['token' => 'abc123def456']))
        ->assertOk()
        ->assertSee('<reset-password-component token="abc123def456">', false);
});
