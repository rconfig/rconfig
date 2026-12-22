<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\StoreSettingsEmailRequest;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\TestMailNotification;
use App\Traits\RespondsWithHttpStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

class SettingEmailController extends ApiBaseController
{
    use RespondsWithHttpStatus;

    public function __construct(Setting $model, $modelname = 'setting')
    {
        $this->model = $model;
        $this->modelname = $modelname;
    }

    /**
     * The stored password is hidden on the model, so the form only learns
     * whether one is set.
     */
    public function show($id, $relationship = null, $withCount = null): JsonResponse
    {
        $setting = parent::show($id);

        return response()->json([
            ...$setting->toArray(),
            'mail_password_set' => filled($setting->mail_password),
        ]);
    }

    /**
     * A blank or missing password keeps the stored one, because the form never
     * receives it to send back.
     */
    public function update($id, StoreSettingsEmailRequest $request)
    {
        $attributes = $request->toDTO()->toArray();

        if (blank($attributes['mail_password'] ?? null)) {
            unset($attributes['mail_password']);
        }

        parent::updateResource($id, $attributes, 1);

        // Mail settings are cached on use by App\Services\Email\MailConfigService, so clear them here
        Cache::forget('mail_settings');

        if (! App()->environment('testing')) {
            Artisan::call('config:cache'); // cannot to a config:cache when testing
        }

        return $this->successResponse(Str::ucfirst($this->modelname) . ' edited successfully!');
    }

    public function TestMailNotifications()
    {
        try {
            $users = $this->makeRecipients();
            foreach ($users as $user) {
                Notification::send($user, new TestMailNotification);
            }

            return $this->successResponse('Test notification sent successfully!');
        } catch (\Exception $exception) {
            activityLogIt(__CLASS__, __FUNCTION__, 'error', $exception->getMessage(), 'Test Notifications');

            return $this->failureResponse($exception->getMessage());
        }
    }

    public function TestMail()
    {
        try {
            $users = $this->makeRecipients();
            foreach ($users as $user) {
                Mail::send('emails.test-mail', [], function ($message) use ($user) {
                    $message->to($user->email)->subject('rConfig Test Mail');
                });
            }

            return $this->successResponse('Email settings tested successfully, please check your email for the test message!');
        } catch (\Exception $exception) {
            activityLogIt(__CLASS__, __FUNCTION__, 'error', $exception->getMessage(), 'Test Mail');

            return $this->failureResponse($exception->getMessage());
        }
    }

    private function makeRecipients()
    {
        $mailToEmail = Setting::findOrFail(1)->mail_to_email;

        if (! $mailToEmail) {
            return $this->failureResponse('Invalid recipient email address');
        }

        $recipientsArr = explode(';', trim($mailToEmail, ';'));

        foreach ($recipientsArr as $recipient) {
            $users[] = User::make(['email' => trim($recipient)]);
        }

        return $users;
    }
}
