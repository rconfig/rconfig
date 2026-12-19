<?php

use App\Http\Requests\StoreCategoryRequest;
use App\Http\Requests\StoreCommandRequest;
use App\Http\Requests\StoreDeviceCredentialsRequest;
use App\Http\Requests\StoreDeviceModelRequest;
use App\Http\Requests\StoreDeviceRequest;
use App\Http\Requests\StoreSettingsBannerRequest;
use App\Http\Requests\StoreSettingsDebugRequest;
use App\Http\Requests\StoreSettingsDeviceCredRequest;
use App\Http\Requests\StoreSettingsEmailRequest;
use App\Http\Requests\StoreTagRequest;
use App\Http\Requests\StoreTemplateRequest;
use App\Http\Requests\StoreUserRequest;
use App\Http\Requests\StoreVendorRequest;
use App\Http\Requests\UpdateTaskRequest;
use App\Models\Category;
use App\Models\Command;
use App\Models\Device;
use App\Models\DeviceCredentials;
use App\Models\Tag;
use App\Models\Task;
use App\Models\Template;
use App\Models\User;
use App\Models\Vendor;

/*
 * RCO-2500. Route::resource() sends PUT to update() as well as PATCH, but these form requests
 * only built rules for POST and PATCH, so a PUT was saved with no validation at all
 * (the same gap as GHSA-x54v-x2cr-38gf). Every update now validates PUT like PATCH.
 */

beforeEach(function () {
    $this->beginTransaction();

    // Admin, so the Admin-only routes (users, email settings) reach validation too.
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
});

afterEach(function () {
    $this->rollBackTransaction();
});

dataset('put update endpoints', [
    'categories' => [fn () => '/api/categories/' . Category::factory()->create()->id, ['categoryName']],
    'commands' => [fn () => '/api/commands/' . Command::factory()->create()->id, ['command', 'categoryArray']],
    'device credentials' => [fn () => '/api/settings/credentials/' . DeviceCredentials::factory()->create()->id, ['cred_name', 'cred_username']],
    'devices' => [fn () => '/api/devices/' . Device::factory()->create()->id, ['device_name', 'device_vendor', 'device_model']],
    'login banner' => [fn () => '/api/settings/banner/1', ['login_banner']],
    'debug settings' => [fn () => '/api/settings/debug/1', ['deviceDebugging', 'phpDebugging']],
    'default device credentials' => [fn () => '/api/settings/defaultcred/1', ['defaultDeviceUsername', 'defaultDevicePassword']],
    'email settings' => [fn () => '/api/settings/email/1', ['mail_host', 'mail_from_email']],
    'tags' => [fn () => '/api/tags/' . Tag::factory()->create()->id, ['tagname']],
    'templates' => [fn () => '/api/templates/' . Template::factory()->create()->id, ['templateName', 'code']],
    'users' => [fn () => '/api/users/' . User::factory()->create(['role' => 'User'])->id, ['name', 'email']],
    'vendors' => [fn () => '/api/vendors/' . Vendor::factory()->create()->id, ['vendorName']],
    'tasks' => [fn () => '/api/tasks/' . Task::factory()->create()->id, ['task_name', 'task_command', 'task_cron']],
]);

test('a PUT update with an empty body is refused', function (Closure $uri, array $expectedErrors) {
    $response = $this->json('put', $uri(), []);

    $response->assertStatus(422);
    $response->assertJsonValidationErrors($expectedErrors);
})->with('put update endpoints');

test('a refused PUT leaves the record unchanged', function () {
    $tag = Tag::factory()->create();

    $this->json('put', '/api/tags/' . $tag->id, ['tagname' => str_repeat('x', 51)])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['tagname']);

    $this->assertDatabaseHas('tags', ['id' => $tag->id, 'tagname' => $tag->tagname]);
});

test('a valid PUT update still succeeds', function () {
    $tag = Tag::factory()->create();

    $this->json('put', '/api/tags/' . $tag->id, ['tagname' => 'PutUpdatedTag'])
        ->assertStatus(200);

    $this->assertDatabaseHas('tags', ['id' => $tag->id, 'tagname' => 'PutUpdatedTag']);
});

dataset('update form requests', [
    StoreCategoryRequest::class,
    StoreCommandRequest::class,
    StoreDeviceCredentialsRequest::class,
    StoreDeviceModelRequest::class,
    StoreDeviceRequest::class,
    StoreSettingsBannerRequest::class,
    StoreSettingsDebugRequest::class,
    StoreSettingsDeviceCredRequest::class,
    StoreSettingsEmailRequest::class,
    StoreTagRequest::class,
    StoreTemplateRequest::class,
    StoreUserRequest::class,
    StoreVendorRequest::class,
    UpdateTaskRequest::class,
]);

/*
 * Covers every request, including the device model one, whose route only answers PATCH today.
 */
test('PUT gets the same rules as PATCH', function (string $requestClass) {
    $patchRules = $requestClass::create('/', 'PATCH')->rules();
    $putRules = $requestClass::create('/', 'PUT')->rules();

    expect($patchRules)->not->toBeEmpty();
    expect(array_keys($putRules))->toBe(array_keys($patchRules));
})->with('update form requests');
