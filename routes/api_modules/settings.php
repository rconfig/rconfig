<?php

use Illuminate\Support\Facades\Route;

Route::prefix('settings')->group(function () {
    /* INSTALL WIDE SETTINGS. Admin only: they apply to every account, and some are written to .env. */
    Route::middleware('admin')->group(function () {
        Route::resource('/settings', 'SettingBannerController')->only(['show']);
        Route::resource('/banner', 'SettingBannerController')->only(['show', 'update']);
        Route::resource('/timezone', 'SettingTimezoneController')->only(['show', 'update']);
        Route::get('/get-timezone-list', 'SettingTimezoneController@getTimezoneList');
        Route::resource('/email', 'SettingEmailController')->only(['show', 'update']);
        Route::get('/test-email', 'SettingEmailController@TestMail');
        Route::get('/test-notification', 'SettingEmailController@TestMailNotifications');
        Route::resource('/defaultcred', 'SettingDeviceCredController')->only(['show', 'update']);
        Route::resource('/debug', 'SettingDebugController')->only(['show', 'update']);
        Route::get('/socialite-status', 'SettingSSOController@show');
        Route::get('/schedule/list', 'ScheduleController@list');
    });

    /* DEVICE CREDENTIAL SETS. Open to every account: they are part of adding and editing devices. */
    Route::post('/credentials/delete-many', 'DeviceCredentialsController@deleteMany');
    Route::resource('/credentials', 'DeviceCredentialsController');

    /* REST API TOKENS. Admin only: every token has full Admin rights on the external API. */
    Route::resource('/rest-api-token', 'SettingRestApiTokenController')->only(['index', 'store', 'destroy'])
        ->middleware('admin');

    /* SECURITY CENTER. Admin only: the report covers accounts and API tokens, which only Admins manage. */
    Route::middleware('admin')->group(function () {
        Route::get('/security-review', 'SecurityReviewController@index');
        Route::post('/security-review/run', 'SecurityReviewController@run')->middleware('throttle:security-review-run');
        Route::get('/security-review/tasks/{token}', 'SecurityReviewController@task');
        Route::put('/security-review/notify', 'SecurityReviewController@updateNotify');
    });

    /* CONFIG COMPARE OPTIONS. Admin only: they change what every account sees in a comparison. */
    Route::middleware('admin')->group(function () {
        Route::get('/compare-options', 'CompareOptionsController@index');
        Route::get('/compare-options/default-template', 'CompareOptionsController@getDefaultTemplate');
        Route::patch('/compare-options/{id}', 'CompareOptionsController@update');
    });

    /* DATA PURGE. Admin only: retention applies to the whole install and the purge runs unattended. */
    Route::middleware('admin')->group(function () {
        Route::get('/purge', 'SettingsPurgeController@index')->name('purge.index');
        Route::get('/purge/{id}', 'SettingsPurgeController@show')->name('purge.show')->whereNumber('id');
        Route::patch('/purge/{id}', 'SettingsPurgeController@update')->name('purge.update')->whereNumber('id');
        Route::post('/purge-run-history/delete-many', 'PurgeRunController@deleteMany')->name('purge-run-history.delete-many');
        Route::get('/purge-run-history', 'PurgeRunController@index')->name('purge-run-history.index');
        Route::get('/purge-run-history/{id}', 'PurgeRunController@show')->name('purge-run-history.show')->whereNumber('id');
        Route::delete('/purge-run-history/{id}', 'PurgeRunController@destroy')->name('purge-run-history.destroy')->whereNumber('id');
    });

    Route::prefix('/export')->group(function () {
        Route::get('/list-tables', 'ExportController@listTables');
        Route::get('/get-table/{table}', 'ExportController@export');
    });
    Route::prefix('/import')->group(function () {
        Route::post('/devices', 'DeviceImportController@importDeviceFile');
    });
});
