<?php

namespace App\Console\Commands;

use App\Services\System\SelfSignedSslService;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Reads or saves APP_URL for setup_ssl.sh, which runs it as the web user.
 */
class SslAppUrlCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'rconfig:ssl-app-url
        {url? : The https:// address to save as APP_URL}
        {--check : Print the current APP_URL and check that .env is safe to rebuild from, without changing anything}';

    /**
     * @var string
     */
    protected $description = 'Set APP_URL to an https:// address and rebuild the cached settings (used by setup_ssl.sh)';

    public function handle(SelfSignedSslService $service): int
    {
        $url = (string) $this->argument('url');

        try {
            if ($this->option('check')) {
                // setup_ssl.sh reads this line, so it is printed even when the check below fails.
                $this->line('app-url=' . config('app.url'));
                $service->assertEnvMatchesCachedConfig();

                return self::SUCCESS;
            }

            if (! str_starts_with($url, 'https://') || filter_var($url, FILTER_VALIDATE_URL) === false) {
                $this->components->error('Pass the full https:// address, for example https://rconfig.example.com');

                return self::FAILURE;
            }

            $service->assertEnvMatchesCachedConfig();
            $service->setAppUrl($url);
        } catch (RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Set APP_URL to {$url}.");

        return self::SUCCESS;
    }
}
