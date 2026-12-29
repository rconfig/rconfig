<?php

namespace App\Console\Commands;

use App\Services\Utilities\HostFilesystem;
use Illuminate\Console\Command;

class RconfigSetupCronCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'rconfig:setup-cron';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Show how to install the scheduler cron file in /etc/cron.d (setup_cron.sh, needs root)';

    /**
     * Says how to install the scheduler cron file. setup_cron.sh is the single
     * implementation, and it needs root. This command never runs it, because
     * root must never run artisan. In Docker the container's Supervisor runs
     * the scheduler, so there is nothing to install.
     */
    public function handle(HostFilesystem $host): int
    {
        if ($host->isDocker()) {
            $this->components->info('Running in Docker: the container runs the scheduler itself, no cron file is needed.');

            return self::SUCCESS;
        }

        $this->components->warn('Installing the scheduler cron file needs root. Run this from ' . base_path() . ':');
        $this->line('   <fg=cyan>sudo ./setup_cron.sh</>');

        // Root may expect it to be installed now, so it must not look like a success.
        return $host->isRoot() ? self::FAILURE : self::SUCCESS;
    }
}
