<?php

namespace App\Console\Commands;

use App\Services\System\SelfSignedSslService;
use Illuminate\Console\Command;

/**
 * Replaced by setup_ssl.sh, because setting up Apache needs root and root must
 * never run artisan. Kept so an operator who runs the old command is told what
 * to run instead.
 */
class SslSelfSignedCmd extends Command
{
    /**
     * @var string
     */
    protected $signature = 'rconfig:ssl-self-signed';

    /**
     * @var string
     */
    protected $description = 'Replaced by setup_ssl.sh, which serves rConfig over HTTPS with a self-signed certificate';

    public function __construct()
    {
        parent::__construct();

        // The old options are accepted, so an old command line still gets the message below.
        $this->ignoreValidationErrors();
    }

    public function handle(): int
    {
        $this->components->error('This command is now a script, with the same options. Nothing was changed. Run it from ' . base_path() . ':');
        $this->line('   <fg=cyan>' . SelfSignedSslService::COMMAND . '</>');

        return self::FAILURE;
    }
}
