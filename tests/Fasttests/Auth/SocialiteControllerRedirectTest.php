<?php

use Laravel\Socialite\Facades\Socialite;

/**
 * The SSO redirect must use the provider's default HTTP client, which
 * validates TLS certificates. For SAML2 that client downloads the identity
 * provider metadata, whose signing certificate is the trust anchor for every
 * SAML login, so it must never be fetched with verification turned off.
 */
test('sso redirect keeps the default tls verifying http client', function (string $provider) {
    $driver = Mockery::mock();
    $driver->shouldNotReceive('setHttpClient');
    $driver->shouldReceive('redirect')->once()->andReturn(redirect()->away('https://idp.example.test/login'));

    Socialite::shouldReceive('driver')->once()->with($provider)->andReturn($driver);

    $this->get("/auth/redirect/{$provider}")->assertRedirect('https://idp.example.test/login');
})->with(['saml2', 'google', 'microsoft', 'okta']);

test('saml2 driver http client verifies tls certificates', function () {
    config(['services.saml2.metadata' => 'https://idp.example.test/metadata.xml']);

    $driver = Socialite::driver('saml2');
    $client = (fn () => $this->getHttpClient())->call($driver);

    expect($client->getConfig('verify'))->not->toBeFalse();
});

test('unsupported sso provider redirects to login without building a driver', function () {
    Socialite::shouldReceive('driver')->never();

    $this->get('/auth/redirect/github')->assertRedirect('/login');
});
