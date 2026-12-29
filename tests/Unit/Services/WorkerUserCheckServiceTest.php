<?php

use App\Enums\WorkerCheckStatus;
use App\Services\System\WorkerUserCheckService;
use Illuminate\Support\Facades\Cache;
use Tests\Traits\FakesHostFilesystem;

uses(FakesHostFilesystem::class);

beforeEach(function () {
    $this->host = $this->fakeHostFilesystem();
    $this->host->userNames = [0 => 'root', 48 => 'apache'];
});

test('it finds this install\'s Horizon master with its user', function () {
    $this->host->processList = [
        ['pid' => 10, 'uid' => 48, 'arguments' => ['php', base_path('artisan'), 'horizon']],
    ];

    expect(app(WorkerUserCheckService::class)->runningHorizonProcesses())->toBe([[
        'pid' => 10,
        'uid' => 48,
        'user' => 'apache',
        'command' => 'php ' . base_path('artisan') . ' horizon',
    ]]);
});

test('it skips other app folders, Horizon subcommands and unrelated processes', function () {
    $this->host->processList = [
        ['pid' => 11, 'uid' => 0, 'arguments' => ['php', '/var/www/html/rconfig8/artisan', 'horizon']],
        ['pid' => 12, 'uid' => 0, 'arguments' => ['php', base_path() . '8/artisan', 'horizon']],
        ['pid' => 13, 'uid' => 48, 'arguments' => ['php', base_path('artisan'), 'horizon:work', 'redis']],
        ['pid' => 14, 'uid' => 48, 'arguments' => ['php', base_path('artisan'), 'horizon:supervisor']],
        ['pid' => 15, 'uid' => 0, 'arguments' => ['/usr/bin/redis-server', '127.0.0.1:6379']],
        ['pid' => 16, 'uid' => 0, 'arguments' => []],
    ];

    expect(app(WorkerUserCheckService::class)->runningHorizonProcesses())->toBe([]);
});

test('it falls back to the uid when the user has no name', function () {
    $this->host->processList = [
        ['pid' => 17, 'uid' => 4242, 'arguments' => ['php', base_path('artisan'), 'horizon']],
    ];

    expect(app(WorkerUserCheckService::class)->runningHorizonProcesses()[0]['user'])->toBe('4242');
});

test('the expected user is the web user', function () {
    $this->fakeHostFilesystem(osRelease: "NAME=\"Ubuntu\"\nID=ubuntu\n");

    expect(app(WorkerUserCheckService::class)->expectedUser())->toBe(['www-data', 'www-data']);
});

// --- report() ---------------------------------------------------------------------------

/**
 * One check from a report, by key.
 *
 * @param  array{checks: list<array{key: string}>}  $report
 * @return array{key: string, label: string, status: WorkerCheckStatus, message: string, details: array<string, mixed>}
 */
function reportCheck(array $report, string $key): array
{
    return collect($report['checks'])->firstWhere('key', $key);
}

/**
 * @return array<string, mixed>
 */
function workerReport(): array
{
    return app(WorkerUserCheckService::class)->report();
}

describe('report', function () {
    beforeEach(function () {
        config(['cache.default' => 'array']);
        Cache::flush();

        $this->host = $this->fakeHealthyWorkerBox();
        $this->appDir = base_path();
    });

    test('a correctly set up box is all good, with root\'s cron table skipped when not root', function () {
        $report = workerReport();

        expect($report['state'])->toBe('all_good')
            ->and($report['summary'])->toBe('All good')
            ->and($report['status'])->toBe(WorkerCheckStatus::Ok)
            ->and($report['fix'])->toBeNull()
            ->and($report['web_user'])->toBe('apache')
            ->and($report['checked_as_root'])->toBeFalse()
            ->and(array_column($report['checks'], 'key'))->toBe(['horizon', 'scheduler_cron_file', 'root_crontab', 'supervisor_config', 'apache_config', 'code_ownership'])
            ->and(reportCheck($report, 'horizon')['message'])->toBe('Horizon runs as apache (PID 4321).')
            ->and(reportCheck($report, 'scheduler_cron_file')['status'])->toBe(WorkerCheckStatus::Ok)
            ->and(reportCheck($report, 'root_crontab')['status'])->toBe(WorkerCheckStatus::Skipped)
            ->and(reportCheck($report, 'root_crontab')['message'])->toContain('Not running as root')
            ->and(reportCheck($report, 'supervisor_config')['status'])->toBe(WorkerCheckStatus::Ok)
            ->and($this->host->crontabReads)->toBe([]);
    });

    // --- Application files ---

    test('an application file the web user can change fails', function (string $path, array $stat) {
        $this->host->putFile("{$this->appDir}/{$path}", '', $stat);

        $report = workerReport();

        expect(reportCheck($report, 'code_ownership')['status'])->toBe(WorkerCheckStatus::Fail)
            ->and(reportCheck($report, 'code_ownership')['message'])->toContain("{$this->appDir}/{$path}")
            ->and($report['state'])->toBe('misconfigured')
            ->and($report['fix'])->toBe("Run sudo ./update.sh from {$this->appDir}");
    })->with([
        'owned by the web user' => ['artisan', ['uid' => 48]],
        'owned by the web user but read only' => ['update.sh', ['uid' => 48, 'mode' => 0444]],
        'writable by the web group' => ['setup_cron.sh', ['gid' => 48, 'mode' => 0664]],
        'writable by everyone' => ['composer.json', ['mode' => 0646]],
        'the git folder' => ['.git', ['uid' => 48, 'mode' => 0755, 'type' => 'dir']],
    ]);

    test('the app folder itself and files deep inside it are checked', function () {
        $this->host->pathStats[$this->appDir]['uid'] = 48;
        $this->host->putFile("{$this->appDir}/vendor", '', ['mode' => 0755, 'type' => 'dir']);
        $this->host->putFile("{$this->appDir}/vendor/autoload.php", '', ['uid' => 48]);

        expect(reportCheck(workerReport(), 'code_ownership')['details']['paths'])
            ->toBe([$this->appDir, "{$this->appDir}/vendor/autoload.php"]);
    });

    test('storage, bootstrap/cache and .env may belong to the web user', function () {
        $this->host->putFile("{$this->appDir}/bootstrap", '', ['mode' => 0755, 'type' => 'dir']);
        foreach (['storage', 'bootstrap/cache'] as $dir) {
            $this->host->putFile("{$this->appDir}/{$dir}", '', ['uid' => 48, 'mode' => 0775, 'type' => 'dir']);
            $this->host->putFile("{$this->appDir}/{$dir}/file.php", '', ['uid' => 48]);
        }
        $this->host->putFile("{$this->appDir}/.env", '', ['uid' => 48]);
        $this->host->putFile("{$this->appDir}/artisan", '', ['gid' => 48]);

        expect(reportCheck(workerReport(), 'code_ownership')['status'])->toBe(WorkerCheckStatus::Ok);
    });

    test('at most five files are named', function () {
        foreach (range(1, 9) as $number) {
            $this->host->putFile("{$this->appDir}/file{$number}.php", '', ['uid' => 48]);
        }

        $check = reportCheck(workerReport(), 'code_ownership');

        expect($check['details']['paths'])->toHaveCount(5)
            ->and($check['message'])->toContain('There may be more.');
    });

    test('a folder above the app folder that the web user can change is only a warning', function () {
        $parent = dirname($this->appDir);
        $this->host->pathStats[$parent] = ['uid' => 48, 'gid' => 48, 'mode' => 0755, 'type' => 'dir'];

        $report = workerReport();

        expect(reportCheck($report, 'code_ownership')['status'])->toBe(WorkerCheckStatus::Warn)
            ->and(reportCheck($report, 'code_ownership')['message'])->toContain("apache can change {$parent},")
            ->and($report['state'])->toBe('all_good');
    });

    // --- Apache config ---

    test('Apache config that comes from the app folder fails, however the link gets there', function (string $link, ?string $target, ?string $resolved) {
        $this->host->pathStats[$link] = ['uid' => 0, 'gid' => 0, 'mode' => 0777, 'type' => 'link'];
        $this->host->fileContents[$link] = '';
        $target = str_replace('APP', $this->appDir, (string) $target);
        $this->host->linkTargets[$link] = $target;
        if ($resolved !== null) {
            $this->host->resolvedPaths[$link] = str_replace('APP', $this->appDir, $resolved);
        }

        $report = workerReport();

        expect(reportCheck($report, 'apache_config')['status'])->toBe(WorkerCheckStatus::Fail)
            ->and(reportCheck($report, 'apache_config')['message'])->toContain("{$link} links to {$this->appDir}/rconfig-vhost")
            ->and($report['state'])->toBe('misconfigured')
            ->and($report['fix'])->toBe("Run sudo ./update.sh from {$this->appDir}");
    })->with([
        'direct link' => ['/etc/httpd/conf.d/rconfig-vhost.conf', 'APP/rconfig-vhost.local.conf', 'APP/rconfig-vhost.local.conf'],
        'another name' => ['/etc/httpd/conf.d/custom.conf', 'APP/rconfig-vhost.conf', 'APP/rconfig-vhost.conf'],
        'through a second link' => ['/etc/httpd/conf.d/rconfig-vhost.conf', '/etc/httpd/vhosts/rconfig.conf', 'APP/rconfig-vhost.conf'],
        'dangling' => ['/etc/httpd/conf.d/rconfig-vhost.conf', 'APP/rconfig-vhost.local.conf', null],
        'the app file is itself a link' => ['/etc/httpd/conf.d/rconfig-vhost.conf', 'APP/rconfig-vhost.local.conf', '/etc/shadow'],
    ]);

    test('a site config the web user can write fails', function (array $stat) {
        $this->host->pathStats['/etc/httpd/conf.d/rconfig-vhost.conf'] = array_merge(['uid' => 0, 'gid' => 0, 'mode' => 0644, 'type' => 'file'], $stat);

        expect(reportCheck(workerReport(), 'apache_config')['status'])->toBe(WorkerCheckStatus::Fail);
    })->with([[['uid' => 48]], [['mode' => 0664]], [['mode' => 0646]]]);

    test('links to other apps and to sites-available are fine on Ubuntu', function () {
        $this->host = $this->fakeHostFilesystem(osRelease: "NAME=\"Ubuntu\"\nID=ubuntu\n");
        foreach (['rconfig8' => $this->appDir . '8/rconfig-vhost.conf', 'rconfig-vhost' => '/etc/apache2/sites-available/rconfig-vhost.conf'] as $name => $target) {
            $link = "/etc/apache2/sites-enabled/{$name}.conf";
            $this->host->putFile($link, '', ['type' => 'link', 'mode' => 0777]);
            $this->host->resolvedPaths[$link] = $target;
        }

        expect(reportCheck(workerReport(), 'apache_config')['status'])->toBe(WorkerCheckStatus::Ok);
    });

    test('a box with no Apache config is skipped', function () {
        unset($this->host->pathStats['/etc/httpd/conf.d/rconfig-vhost.conf'], $this->host->fileContents['/etc/httpd/conf.d/rconfig-vhost.conf']);

        expect(reportCheck(workerReport(), 'apache_config')['status'])->toBe(WorkerCheckStatus::Skipped);
    });

    // --- Horizon ---

    test('Horizon not running is a warning that mentions hidepid, not a failure', function () {
        $this->host->processList = [];

        $report = workerReport();

        expect(reportCheck($report, 'horizon')['status'])->toBe(WorkerCheckStatus::Warn)
            ->and(reportCheck($report, 'horizon')['message'])->toContain('Horizon is not running')
            ->and(reportCheck($report, 'horizon')['message'])->toContain('hidepid')
            ->and($report['status'])->toBe(WorkerCheckStatus::Warn)
            ->and($report['state'])->toBe('all_good')
            ->and($report['fix'])->toBeNull();
    });

    test('Horizon as root fails and the box is still running as root when nothing else is in place', function () {
        $this->host->processList = [['pid' => 99, 'uid' => 0, 'arguments' => ['php', "{$this->appDir}/artisan", 'horizon']]];
        $this->host->pathStats = [];

        $report = workerReport();

        expect(reportCheck($report, 'horizon')['status'])->toBe(WorkerCheckStatus::Fail)
            ->and(reportCheck($report, 'horizon')['message'])->toBe('Horizon runs as root (PID 99). It must run as apache only.')
            ->and($report['state'])->toBe('still_root')
            ->and($report['summary'])->toBe('Still running as root')
            ->and($report['fix'])->toBe("Run sudo ./update.sh from {$this->appDir}");
    });

    test('Horizon as root alongside a correct cron file and Supervisor config is mixed', function () {
        $this->host->processList = [['pid' => 99, 'uid' => 0, 'arguments' => ['php', "{$this->appDir}/artisan", 'horizon']]];

        expect(workerReport()['state'])->toBe('mixed');
    });

    test('two Horizon masters, one as root and one as apache, fail as mixed', function () {
        $this->host->processList[] = ['pid' => 99, 'uid' => 0, 'arguments' => ['php', "{$this->appDir}/artisan", 'horizon']];

        $report = workerReport();

        expect(reportCheck($report, 'horizon')['message'])->toBe('Horizon runs as apache (PID 4321) and root (PID 99). It must run as apache only.')
            ->and(reportCheck($report, 'horizon')['details']['processes'])->toBe([['pid' => 4321, 'user' => 'apache'], ['pid' => 99, 'user' => 'root']])
            ->and($report['state'])->toBe('mixed');
    });

    test('Horizon as another user that is not root fails as misconfigured', function () {
        $this->host->userNames[1000] = 'deploy';
        $this->host->processList = [['pid' => 7, 'uid' => 1000, 'arguments' => ['php', "{$this->appDir}/artisan", 'horizon']]];

        $report = workerReport();

        expect(reportCheck($report, 'horizon')['status'])->toBe(WorkerCheckStatus::Fail)
            ->and($report['state'])->toBe('misconfigured');
    });

    test('rConfig PRO\'s root Horizon on the same box is ignored', function () {
        $this->host->processList[] = ['pid' => 55, 'uid' => 0, 'arguments' => ['php', '/var/www/html/rconfig8/artisan', 'horizon']];
        $this->host->processList[] = ['pid' => 56, 'uid' => 0, 'arguments' => ['php', "{$this->appDir}8/artisan", 'horizon']];

        $report = workerReport();

        expect(reportCheck($report, 'horizon')['status'])->toBe(WorkerCheckStatus::Ok)
            ->and($report['state'])->toBe('all_good');
    });

    // --- Scheduler cron file ---

    test('a missing cron file fails', function () {
        unset($this->host->pathStats['/etc/cron.d/rconfig-core']);

        $check = reportCheck(workerReport(), 'scheduler_cron_file');

        expect($check['status'])->toBe(WorkerCheckStatus::Fail)
            ->and($check['message'])->toBe('/etc/cron.d/rconfig-core is missing, so the scheduler is not set up to run as apache.');
    });

    test('a cron file that is a symlink fails', function () {
        $this->host->pathStats['/etc/cron.d/rconfig-core']['type'] = 'link';

        expect(reportCheck(workerReport(), 'scheduler_cron_file')['message'])->toContain('is a symlink');
    });

    test('a cron file not owned by root:root fails and names the owner', function () {
        $this->host->pathStats['/etc/cron.d/rconfig-core']['uid'] = 48;

        $report = workerReport();

        expect(reportCheck($report, 'scheduler_cron_file')['status'])->toBe(WorkerCheckStatus::Fail)
            ->and(reportCheck($report, 'scheduler_cron_file')['message'])->toContain('owned by apache (uid 48, gid 0), not root:root')
            ->and($report['state'])->toBe('misconfigured');
    });

    test('a group writable cron file fails on its mode', function () {
        $this->host->pathStats['/etc/cron.d/rconfig-core']['mode'] = 0664;

        expect(reportCheck(workerReport(), 'scheduler_cron_file')['message'])->toContain('has mode 0664, not 0644');
    });

    test('a cron file that runs the scheduler as root fails as still on root', function () {
        $this->host->putFile('/etc/cron.d/rconfig-core', "* * * * * root cd {$this->appDir} && php artisan schedule:run\n");
        $this->host->processList = [];
        unset($this->host->pathStats['/etc/supervisord.d/rconfig-core-horizon.ini']);

        $report = workerReport();

        expect(reportCheck($report, 'scheduler_cron_file')['message'])->toBe('/etc/cron.d/rconfig-core runs the scheduler as root, not apache.')
            ->and($report['state'])->toBe('still_root');
    });

    test('a cron file with no line for this install fails, and PRO\'s line does not count', function () {
        $this->host->putFile('/etc/cron.d/rconfig-core', implode("\n", [
            "# * * * * * apache cd {$this->appDir} && php artisan schedule:run",
            '* * * * * apache cd /var/www/html/rconfig8 && php artisan schedule:run',
            "* * * * * apache cd {$this->appDir}8 && php artisan schedule:run",
        ]));

        expect(reportCheck(workerReport(), 'scheduler_cron_file')['message'])->toContain("has no line that runs this install's scheduler");
    });

    test('an @reboot style cron line is read with its user in the second field', function () {
        $this->host->putFile('/etc/cron.d/rconfig-core', "@hourly apache php {$this->appDir}/artisan schedule:run\n");

        expect(reportCheck(workerReport(), 'scheduler_cron_file')['status'])->toBe(WorkerCheckStatus::Ok);
    });

    test('a cron file that cannot be read fails', function () {
        unset($this->host->fileContents['/etc/cron.d/rconfig-core']);

        expect(reportCheck(workerReport(), 'scheduler_cron_file')['message'])->toContain('could not be read');
    });

    // --- Root's cron table ---

    test('as root, a clean root cron table is OK and is really read', function () {
        $this->host = $this->fakeHealthyWorkerBox(isRoot: true);
        $this->host->crontabs['root'] = ['exitCode' => 0, 'output' => "0 3 * * * /usr/local/bin/backup\n", 'errorOutput' => ''];

        $report = workerReport();

        expect(reportCheck($report, 'root_crontab')['status'])->toBe(WorkerCheckStatus::Ok)
            ->and($report['checked_as_root'])->toBeTrue()
            ->and($report['state'])->toBe('all_good')
            ->and($this->host->crontabReads)->toBe(['root']);
    });

    test('as root, root with no cron table at all is OK', function () {
        $this->host = $this->fakeHealthyWorkerBox(isRoot: true);

        expect(reportCheck(workerReport(), 'root_crontab')['status'])->toBe(WorkerCheckStatus::Ok);
    });

    test('as root, this install\'s schedule:run in root\'s cron table fails as mixed', function () {
        $this->host = $this->fakeHealthyWorkerBox(isRoot: true);
        $this->host->crontabs['root'] = ['exitCode' => 0, 'output' => "* * * * * cd {$this->appDir} && php artisan schedule:run >> /dev/null 2>&1\n", 'errorOutput' => ''];

        $report = workerReport();

        expect(reportCheck($report, 'root_crontab')['status'])->toBe(WorkerCheckStatus::Fail)
            ->and(reportCheck($report, 'root_crontab')['message'])->toContain("Root's cron table still runs this install's scheduler as root")
            ->and($report['state'])->toBe('mixed');
    });

    test('as root, rConfig PRO\'s schedule:run in root\'s cron table is ignored', function () {
        $this->host = $this->fakeHealthyWorkerBox(isRoot: true);
        $this->host->crontabs['root'] = ['exitCode' => 0, 'output' => "* * * * * cd /var/www/html/rconfig8 && php artisan schedule:run\n", 'errorOutput' => ''];

        expect(reportCheck(workerReport(), 'root_crontab')['status'])->toBe(WorkerCheckStatus::Ok);
    });

    test('as root, a cron table that cannot be read is a warning', function () {
        $this->host = $this->fakeHealthyWorkerBox(isRoot: true);
        $this->host->crontabs['root'] = ['exitCode' => 1, 'output' => '', 'errorOutput' => "crontab: permission denied\n"];

        $check = reportCheck(workerReport(), 'root_crontab');

        expect($check['status'])->toBe(WorkerCheckStatus::Warn)
            ->and($check['message'])->toContain('permission denied');
    });

    test('a recent root scheduler run is a warning, both as root and not', function (bool $isRoot) {
        $this->host = $this->fakeHealthyWorkerBox(isRoot: $isRoot);
        Cache::put(WorkerUserCheckService::ROOT_SCHEDULER_CACHE_KEY, now()->getTimestamp(), now()->addMinutes(15));

        $report = workerReport();

        expect(reportCheck($report, 'root_crontab')['status'])->toBe(WorkerCheckStatus::Warn)
            ->and(reportCheck($report, 'root_crontab')['message'])->toContain('The scheduler ran as root in the last 15 minutes')
            ->and($report['status'])->toBe(WorkerCheckStatus::Warn)
            ->and($report['fix'])->toBeNull();
    })->with(['as root' => true, 'as the web user' => false]);

    // --- Supervisor config ---

    test('the Supervisor config is looked for in the Ubuntu folder on Ubuntu', function () {
        $host = $this->fakeHostFilesystem(osRelease: "NAME=\"Ubuntu\"\nID=ubuntu\nID_LIKE=debian\n", isRoot: false);
        $host->userNames = [0 => 'root', 33 => 'www-data'];
        $host->processList = [['pid' => 1, 'uid' => 33, 'arguments' => ['php', "{$this->appDir}/artisan", 'horizon']]];
        $host->putFile('/etc/cron.d/rconfig-core', "* * * * * www-data cd {$this->appDir} && php artisan schedule:run\n");
        $host->putFile('/etc/supervisor/conf.d/rconfig-core-horizon.conf', "[program:rconfig-core-horizon]\nuser=www-data\n");

        $report = workerReport();

        expect($report['state'])->toBe('all_good')
            ->and(reportCheck($report, 'supervisor_config')['details']['path'])->toBe('/etc/supervisor/conf.d/rconfig-core-horizon.conf');
    });

    test('an unknown OS is a warning for the Supervisor config', function () {
        $this->fakeHostFilesystem(osRelease: "ID=plan9\n", isRoot: false);

        expect(reportCheck(workerReport(), 'supervisor_config')['status'])->toBe(WorkerCheckStatus::Warn);
    });

    test('Amazon Linux is no longer a supported OS family for the Supervisor config', function () {
        $this->fakeHostFilesystem(osRelease: "NAME=\"Amazon Linux\"\nID=\"amzn\"\nID_LIKE=\"fedora\"\n", isRoot: false);

        expect(reportCheck(workerReport(), 'supervisor_config')['status'])->toBe(WorkerCheckStatus::Warn);
    });

    test('a missing Supervisor config fails', function () {
        unset($this->host->pathStats['/etc/supervisord.d/rconfig-core-horizon.ini']);

        expect(reportCheck(workerReport(), 'supervisor_config')['message'])->toBe('/etc/supervisord.d/rconfig-core-horizon.ini is missing, so Supervisor does not run Horizon for this install.');
    });

    test('a symlinked Supervisor config fails', function () {
        $this->host->pathStats['/etc/supervisord.d/rconfig-core-horizon.ini']['type'] = 'link';

        expect(reportCheck(workerReport(), 'supervisor_config')['message'])->toContain('is a symlink');
    });

    test('a Supervisor config not owned by root or not 0644 fails', function () {
        $this->host->pathStats['/etc/supervisord.d/rconfig-core-horizon.ini']['gid'] = 48;
        $this->host->pathStats['/etc/supervisord.d/rconfig-core-horizon.ini']['mode'] = 0666;

        $message = reportCheck(workerReport(), 'supervisor_config')['message'];

        expect($message)->toContain('not root:root')->and($message)->toContain('has mode 0666, not 0644');
    });

    test('a Supervisor config with user=root fails', function () {
        $this->host->putFile('/etc/supervisord.d/rconfig-core-horizon.ini', "[program:rconfig-core-horizon]\nuser=root\n");

        expect(reportCheck(workerReport(), 'supervisor_config')['message'])->toContain('sets user=root, not apache');
    });

    test('a Supervisor config with no user= runs Horizon as root and fails', function () {
        $this->host->putFile('/etc/supervisord.d/rconfig-core-horizon.ini', "[program:rconfig-core-horizon]\ncommand=php {$this->appDir}/artisan horizon\n");

        expect(reportCheck(workerReport(), 'supervisor_config')['message'])->toContain('has no user= line, so Supervisor runs Horizon as root');
    });

    test('the rendered stub with an unsafe change fails', function (Closure $edit, string $message, string $state) {
        $rendered = str_replace(
            ['RCONFIG_APP_DIR', 'RCONFIG_WEB_USER'],
            [$this->appDir, 'apache'],
            file_get_contents(base_path('horizon_supervisor.ini'))
        );
        $edited = $edit($rendered);
        $this->host->putFile('/etc/supervisord.d/rconfig-core-horizon.ini', $edited);

        $report = workerReport();
        $check = reportCheck($report, 'supervisor_config');

        expect($edited)->not->toBe($rendered)
            ->and($check['status'])->toBe(WorkerCheckStatus::Fail)
            ->and($check['message'])->toContain($message)
            ->and($report['state'])->toBe($state);
    })->with([
        'extra program with no user' => [fn (string $config): string => $config . "\n[program:extra]\ncommand=/bin/true\n", '[program:extra] has no user= line, so Supervisor runs it as root', 'mixed'],
        'extra program with user=0' => [fn (string $config): string => $config . "\n[program:extra]\ncommand=/bin/true\nuser=0\n", '[program:extra] sets user=0, not apache', 'mixed'],
        'extra program as the web user' => [fn (string $config): string => $config . "\n[program:extra]\ncommand=/bin/true\nuser=apache\n", 'unexpected section [program:extra]', 'misconfigured'],
        'event listener' => [fn (string $config): string => $config . "\n[eventlistener:extra]\ncommand=/bin/true\nevents=TICK_60\n", 'unexpected section [eventlistener:extra]', 'mixed'],
        'include' => [fn (string $config): string => $config . "\n[include]\nfiles=/tmp/*.ini\n", 'unexpected section [include]', 'misconfigured'],
        'section hidden behind a carriage return' => [fn (string $config): string => $config . "; note\r[program:extra]\rcommand=/bin/true\n", 'unexpected section [program:extra]', 'mixed'],
        'user line that only continues the line above' => [fn (string $config): string => str_replace("\nuser=apache", "\n  user=apache", $config), 'has no user= line, so Supervisor runs Horizon as root', 'mixed'],
        'changed stdout_logfile' => [fn (string $config): string => str_replace('stdout_logfile=/dev/null', 'stdout_logfile=/tmp/extra.log', $config), 'sets stdout_logfile=/tmp/extra.log', 'misconfigured'],
        'no Horizon program' => [fn (string $config): string => str_replace('[program:rconfig-core-horizon]', '[program:other]', $config), 'has no [program:rconfig-core-horizon] section', 'misconfigured'],
    ]);

    test('an old Supervisor file that runs this install fails', function (string $kind) {
        $legacy = '/etc/supervisord.d/horizon_supervisor.ini';

        if ($kind === 'symlink') {
            $this->host->pathStats[$legacy] = ['uid' => 0, 'gid' => 0, 'mode' => 0777, 'type' => 'link'];
            $this->host->resolvedPaths[$legacy] = "{$this->appDir}/horizon_supervisor.ini";
        } else {
            $this->host->putFile($legacy, "[program:horizon]\ncommand=php {$this->appDir}/artisan horizon\nuser=root\n");
        }

        $report = workerReport();

        expect(reportCheck($report, 'supervisor_config')['status'])->toBe(WorkerCheckStatus::Fail)
            ->and(reportCheck($report, 'supervisor_config')['message'])->toContain("Old Supervisor config {$legacy} still runs this install")
            ->and($report['state'])->toBe('mixed');
    })->with(['symlink', 'regular file']);

    test('the rendered stub, which runs Horizon through a /bin/sh log wrapper, passes', function () {
        $rendered = str_replace(
            ['RCONFIG_APP_DIR', 'RCONFIG_WEB_USER'],
            [$this->appDir, 'apache'],
            file_get_contents(base_path('horizon_supervisor.ini'))
        );
        $this->host->putFile('/etc/supervisord.d/rconfig-core-horizon.ini', $rendered);

        expect($rendered)->toContain("command=/bin/sh -c 'exec php {$this->appDir}/artisan horizon")
            ->and(reportCheck(workerReport(), 'supervisor_config')['status'])->toBe(WorkerCheckStatus::Ok);
    });

    test('an old Supervisor file whose shell wrapped command runs this install fails', function () {
        $legacy = '/etc/supervisord.d/horizon_supervisor.ini';
        $this->host->putFile($legacy, "[program:horizon]\ncommand=/bin/sh -c 'exec php {$this->appDir}/artisan horizon >> {$this->appDir}/storage/logs/horizon.log 2>&1'\nuser=apache\n");

        expect(reportCheck(workerReport(), 'supervisor_config')['message'])->toContain("Old Supervisor config {$legacy} still runs this install");
    });

    test('rConfig PRO\'s shell wrapped Supervisor file is ignored, even from a folder sharing this one\'s prefix', function (string $proDir) {
        $proDir = str_replace('APP', $this->appDir, $proDir);
        $this->host->putFile('/etc/supervisord.d/horizon_supervisor.ini', "[program:horizon]\ncommand=/bin/sh -c 'exec php {$proDir}/artisan horizon >> {$proDir}/storage/logs/horizon.log 2>&1'\nuser=apache\n");

        expect(reportCheck(workerReport(), 'supervisor_config')['status'])->toBe(WorkerCheckStatus::Ok);
    })->with(['/var/www/html/rconfig8', 'APP8']);

    test('rConfig PRO\'s old Supervisor file is ignored', function () {
        $legacy = '/etc/supervisord.d/horizon_supervisor.ini';
        $this->host->putFile($legacy, "[program:horizon]\ncommand=php /var/www/html/rconfig8/artisan horizon\nuser=apache\n");
        $this->host->pathStats['/etc/supervisord.d/horizon_supervisor.conf'] = ['uid' => 0, 'gid' => 0, 'mode' => 0777, 'type' => 'link'];
        $this->host->resolvedPaths['/etc/supervisord.d/horizon_supervisor.conf'] = '/var/www/html/rconfig8/horizon_supervisor.ini';

        expect(reportCheck(workerReport(), 'supervisor_config')['status'])->toBe(WorkerCheckStatus::Ok);
    });

    // --- Overall ---

    test('a box with nothing in place and no Horizon is not set up', function () {
        $this->host->processList = [];
        $this->host->pathStats = [];

        $report = workerReport();

        expect($report['state'])->toBe('not_set_up')
            ->and($report['summary'])->toBe('Not set up')
            ->and($report['status'])->toBe(WorkerCheckStatus::Fail);
    });

    test('Docker skips every check', function () {
        $this->host = $this->fakeHealthyWorkerBox(isRoot: true, isDocker: true);
        $this->host->processList = [['pid' => 1, 'uid' => 0, 'arguments' => ['php', "{$this->appDir}/artisan", 'horizon']]];

        $report = workerReport();

        expect($report['state'])->toBe('docker')
            ->and($report['status'])->toBe(WorkerCheckStatus::Skipped)
            ->and($report['checks'])->toBe([])
            ->and($this->host->crontabReads)->toBe([]);
    });
});
