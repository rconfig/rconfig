<?php

namespace App\Providers;

use App\Models\Device;
use App\Models\TrackedJob;
use App\Observers\DeviceObserver;
use App\Services\Email\MailConfigService;
use Barryvdh\LaravelIdeHelper\IdeHelperServiceProvider;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Http\Request;
use Illuminate\Mail\MailManager;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Opcodes\LogViewer\Facades\LogViewer;

class AppServiceProvider extends ServiceProvider
{
    protected $trackedJob;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Mail configuration service
        $this->app->singleton(MailConfigService::class);

        $this->configureMailLazyLoading();
    }

    /**
     * Configure lazy loading of mail configuration.
     *
     * Mail settings are loaded from the database only when the mail system
     * is actually used, rather than on every request. This avoids unnecessary
     * database queries on requests that never send mail.
     *
     * The MailConfigService is registered as a singleton and triggered via
     * afterResolving hooks when MailFactory, MailManager, or the mailer alias
     * is resolved by the container.
     */
    protected function configureMailLazyLoading(): void
    {
        $configure = function () {
            $this->app->make(MailConfigService::class)->configure();
        };

        $this->app->afterResolving(MailFactory::class, $configure);
        $this->app->afterResolving(MailManager::class, $configure);
        $this->app->afterResolving('mailer', $configure);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->registerIdeHelper();
        $this->configureHttps();
        $this->configurePasswordResetUrl();
        $this->runObservers();
        $this->logViewerAuthCheck();
        $this->configureQueueLogging();
        $this->configureRateLimiters();
    }

    /**
     * Named so its counter is separate from the api group's throttle, which keys on the same user.
     */
    protected function configureRateLimiters(): void
    {
        RateLimiter::for('security-review-run', fn (Request $request): Limit => Limit::perMinute(6)->by('security-review-run|' . ($request->user()?->getAuthIdentifier() ?? $request->ip())));
    }

    /**
     * ide-helper is a dev dependency, so it is missing after update.sh runs
     * composer install --no-dev. A box left on APP_ENV=local must still boot.
     */
    protected function registerIdeHelper(): void
    {
        if ($this->app->environment('local') && class_exists($this->ideHelperProvider())) {
            $this->app->register($this->ideHelperProvider());
        }
    }

    /**
     * @return class-string
     */
    protected function ideHelperProvider(): string
    {
        return IdeHelperServiceProvider::class;
    }

    /**
     * Build the password reset link from APP_URL, never from the request.
     *
     * The stock notification uses url(), which takes its host from the Host header of the
     * anonymous request that asked for the reset. Anyone could then send a genuine reset
     * email whose link points at their own server and collect the token.
     */
    protected function configurePasswordResetUrl(): void
    {
        ResetPassword::createUrlUsing(function (object $notifiable, string $token): string {
            return rtrim((string) config('app.url'), '/') . route('password.reset', [
                'token' => $token,
                'email' => $notifiable->getEmailForPasswordReset(),
            ], false);
        });
    }

    protected function configureHttps(): void
    {
        if (config('app.force_https') && $this->app->environment('production')) {
            \URL::forceScheme('https');
        }
    }

    protected function runObservers(): void
    {
        // Prevent loading tasks and related models during unit tests to avoid premature autoloading and mocking conflicts
        // Task model loads many related models, which can cause issues in unit tests.
        if (app()->runningUnitTests()) {
            return;
        }

        Device::observe(DeviceObserver::class);
    }

    /**
     * Restrict the log viewer to Admin accounts, as for Horizon.
     */
    protected function logViewerAuthCheck(): void
    {
        LogViewer::auth(fn (Request $request): bool => $request->user()?->isAdmin() ?? false);
    }

    protected function configureQueueLogging(): void
    {
        Queue::before(function (JobProcessing $event) {
            $this->handleJobStarted($event);
        });

        Queue::after(function (JobProcessed $event) {
            $this->handleJobCompleted($event);
        });

        Queue::failing(function (JobFailed $event) {
            $this->handleJobFailed($event);
        });
    }

    protected function handleJobStarted(JobProcessing $event): void
    {
        $jobName = $event->job->resolveName();

        if ($this->shouldTrackJob($jobName)) {
            Log::info('Job ready: ' . $jobName);
            Log::info('Job dispatched: ' . json_encode($event->job->payload(), JSON_PRETTY_PRINT));

            $this->trackedJob = TrackedJob::create([
                'trackable_id' => $event->job->getJobId(),
                'trackable_type' => $jobName,
                'queue' => $event->job->getQueue(),
            ]);

            $this->trackedJob->markAsStarted();
            $this->trackedJob->setPayload($event->job->payload());
            Log::info('Job started: ' . $jobName);
        }
    }

    /**
     * Handle job completed event
     */
    protected function handleJobCompleted(JobProcessed $event): void
    {
        $jobName = $event->job->resolveName();

        if ($this->shouldTrackJob($jobName)) {
            $this->trackedJob = TrackedJob::where('trackable_id', $event->job->getJobId())->first();
            $this->trackedJob->setOutput('Job done: ' . $jobName);
            $this->trackedJob->markAsFinished('Job done: ' . $jobName);
            Log::notice('Job done: ' . $jobName);
        }
    }

    /**
     * Handle job failed event
     */
    protected function handleJobFailed(JobFailed $event): void
    {
        $jobName = $event->job->resolveName();

        if ($this->shouldTrackJob($jobName)) {
            $this->trackedJob = TrackedJob::where('trackable_id', $event->job->getJobId())->first();
            $this->trackedJob->setOutput('Job failed: ' . $jobName . '(' . $event->exception->getMessage() . ')');
            $this->trackedJob->markAsFailed($event->exception);
        }

        Log::error('Job failed: ' . $jobName . '(' . $event->exception->getMessage() . ')');
    }

    protected function shouldTrackJob(string $jobName): bool
    {
        $trackedJobs = [
            'App\Jobs\DownloadConfigNowJob',
            'App\Jobs\DeviceDownloadJob',
            'App\Jobs\PurgeConfigsJob',
        ];

        return in_array($jobName, $trackedJobs) ||
            str_contains($jobName, 'rconfig:download-api');
    }
}
