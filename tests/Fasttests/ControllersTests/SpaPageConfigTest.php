<?php

use App\Models\User;
use App\Services\Utilities\HostFilesystem;

/**
 * @return array<string, string>
 */
function spaPageConfig(string $html): array
{
    preg_match('#<script id="app-config" type="application/json">(.*?)</script>#s', $html, $match);

    return json_decode($match[1] ?? '', true, flags: JSON_THROW_ON_ERROR);
}

test('the app page gives the front end an artisan command that runs as the web user', function () {
    $this->app->instance(HostFilesystem::class, Mockery::mock(HostFilesystem::class, ['readOsRelease' => 'NAME="Rocky Linux"', 'isDocker' => false]));

    $html = $this->actingAs(User::factory()->create())->get('/dashboard')->assertOk()->getContent();

    expect(spaPageConfig($html))->toBe([
        'appDirPath' => rconfig_appdir_path(),
        'artisanCommand' => 'cd ' . rconfig_appdir_path() . ' && sudo -u apache php artisan',
    ]);
});

test('the artisan command leaves out sudo in Docker', function () {
    $this->app->instance(HostFilesystem::class, Mockery::mock(HostFilesystem::class, ['isDocker' => true]));

    $html = $this->actingAs(User::factory()->create())->get('/dashboard')->assertOk()->getContent();

    expect(spaPageConfig($html)['artisanCommand'])->toBe('cd ' . rconfig_appdir_path() . ' && php artisan');
});
