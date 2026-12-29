<?php

namespace Tests\Traits;

use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;

/**
 * Drives several signed-in browsers in one test, each with its own cookies.
 *
 * Laravel keeps the resolved guards and the loaded session between requests in a
 * test, so without this reset one "browser" would inherit the session of another.
 */
trait SimulatesBrowsers
{
    /** @var array<string, array<string, string>> Decrypted cookies per browser. */
    private array $browserCookies = [];

    /**
     * Send a request as the named browser.
     *
     * @param  array<string, mixed>  $data
     */
    protected function browse(string $browser, string $method, string $uri, array $data = [], string $accept = 'application/json'): TestResponse
    {
        Auth::forgetGuards();
        Auth::shouldUse('web');
        $this->app['session']->driver()->flush();
        $this->defaultCookies = $this->browserCookies[$browser] ?? [];

        $response = $this->call($method, $uri, $data, $this->prepareCookiesForRequest(), [], $this->transformHeadersToServerVars([
            'Accept' => $accept,
            'Referer' => 'http://localhost/',
        ]));

        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->isCleared()) {
                unset($this->browserCookies[$browser][$cookie->getName()]);
            } else {
                $this->browserCookies[$browser][$cookie->getName()] = $response->getCookie($cookie->getName())->getValue();
            }
        }

        return $response;
    }

    protected function browsePage(string $browser, string $uri = '/dashboard'): TestResponse
    {
        return $this->browse($browser, 'GET', $uri, accept: 'text/html');
    }

    /**
     * Sign in through the login form.
     */
    protected function signIn(string $browser, string $login, string $password): TestResponse
    {
        return $this->browse($browser, 'POST', '/login', [
            'username' => $login,
            'email' => $login,
            'password' => $password,
        ]);
    }
}
