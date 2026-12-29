<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class RconfigWebUserCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'rconfig:web-user';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Print the OS user Horizon and the scheduler should run as on this host';

    /**
     * Prints rconfig_web_user() and nothing else, so an operator or a script
     * that already runs as the web user can read it. The root scripts never
     * call it: root must not run artisan, so they work the user out from the
     * OS, and WebUserDetectionTest keeps both answers the same. It does not
     * check the user exists.
     */
    public function handle(): int
    {
        [$user] = rconfig_web_user();

        $this->line($user);

        return self::SUCCESS;
    }
}
