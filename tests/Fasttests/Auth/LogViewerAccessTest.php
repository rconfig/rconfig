<?php

use App\Models\User;

beforeEach(function () {
    $this->beginTransaction();

    // The log viewer API only reads the session for requests that come from the app's own pages.
    $this->withHeaders(['Referer' => config('app.url')]);
});

afterEach(function () {
    $this->rollBackTransaction();
});

dataset('log viewer paths', ['/log-viewer', '/log-viewer/api/files', '/log-viewer/api/folders', '/log-viewer/api/logs']);

test('a standard user cannot open the log viewer', function (string $path) {
    $user = User::factory()->create(['role' => 'User']);

    $this->actingAs($user)->get($path)->assertForbidden();
})->with('log viewer paths');

test('an account without a known role cannot open the log viewer', function () {
    $user = User::factory()->create(['role' => 'something-else']);

    $this->actingAs($user)->get('/log-viewer/api/files')->assertForbidden();
});

test('a guest cannot open the log viewer', function (string $path) {
    $this->get($path)->assertForbidden();
})->with('log viewer paths');

test('an admin can open the log viewer', function (string $role, string $path) {
    $admin = User::factory()->create(['role' => $role]);

    $this->actingAs($admin)->get($path)->assertOk();
})->with(['Admin', 'admin'])->with(['/log-viewer', '/log-viewer/api/files']);

test('a standard user cannot delete log files through the log viewer', function () {
    $user = User::factory()->create(['role' => 'User']);

    $this->actingAs($user)
        ->postJson('/log-viewer/api/delete-multiple-files', ['files' => []])
        ->assertForbidden();
});
