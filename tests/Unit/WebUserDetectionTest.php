<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Traits\FakesHostFilesystem;

uses(FakesHostFilesystem::class);

/**
 * The root scripts work the web user out for themselves, because root must
 * never run artisan. These tests keep their answer equal to
 * rconfig_web_user(). Neither user has to exist on the host: a script that
 * stops because the user is missing still names the user it picked.
 */
dataset('supported os-release files', [
    'Rocky' => ["NAME=\"Rocky Linux\"\nID=\"rocky\"\nID_LIKE=\"rhel centos fedora\"\n", 'apache'],
    'AlmaLinux' => ["NAME=\"AlmaLinux\"\nID=\"almalinux\"\nID_LIKE=\"rhel centos fedora\"\n", 'apache'],
    'RHEL' => ["NAME=\"Red Hat Enterprise Linux\"\nID=\"rhel\"\nID_LIKE=\"fedora\"\n", 'apache'],
    'CentOS Stream' => ["NAME=\"CentOS Stream\"\nID=\"centos\"\nID_LIKE=\"rhel fedora\"\n", 'apache'],
    'Oracle Linux' => ["NAME=\"Oracle Linux Server\"\nID=\"ol\"\nID_LIKE=\"fedora\"\n", 'apache'],
    'Ubuntu' => ["NAME=\"Ubuntu\"\nID=ubuntu\nID_LIKE=debian\n", 'www-data'],
]);

beforeEach(function () {
    $this->root = sys_get_temp_dir() . '/rconfig-web-user-' . bin2hex(random_bytes(6));
    File::makeDirectory("{$this->root}/dir", 0755, true);
    File::makeDirectory("{$this->root}/bin", 0755, true);
    File::put("{$this->root}/crontab", "#!/bin/sh\nexit 1\n");
    chmod("{$this->root}/crontab", 0755);
});

afterEach(function () {
    File::deleteDirectory($this->root);
});

test('each script picks the same web user as rconfig_web_user()', function (string $script, string $osRelease, string $expected) {
    $this->fakeHostFilesystem(osRelease: $osRelease);
    File::put("{$this->root}/os-release", $osRelease);
    File::copy(base_path($script), "{$this->root}/{$script}");

    if ($script === 'update.sh') {
        // Only the detection function runs. The script itself never does.
        $source = File::get(base_path('update.sh'));
        expect(preg_match('/^detect_web_user\(\) \{.*?^\}$/ms', $source, $function))->toBe(1);
        $family = $expected === 'apache' ? 'rhel' : 'debian';
        $command = ['bash', '-c', "fail() { echo \"\$*\"; exit 1; }\n{$function[0]}\ndetect_web_user {$family}\necho \"web user: \$WEB_USER\""];
    } else {
        // The scripts that need root and a Core folder get a throwaway one, and
        // every tool that could change the host is a fake.
        File::put("{$this->root}/artisan", '');
        File::put("{$this->root}/composer.json", '{"description": "rConfig V8 Core"}');
        foreach (['id' => 'echo 0', 'chown' => ':', 'composer' => ':', 'runuser' => 'exit 1'] as $name => $body) {
            File::put("{$this->root}/bin/{$name}", "#!/bin/sh\n{$body}\n");
            chmod("{$this->root}/bin/{$name}", 0755);
        }
        $command = ['bash', "{$this->root}/{$script}"];
    }

    $result = Process::env([
        'PATH' => "{$this->root}/bin:" . getenv('PATH'),
        'IS_DOCKER' => '',
        'RCONFIG_PERMISSIONS_TEST' => '1',
        'RCONFIG_VENDOR_TEST' => '1',
        'RCONFIG_SSL_TEST' => '1',
        'RCONFIG_SSL_ROOT' => "{$this->root}/dir",
        'RCONFIG_TEST_WEB_USER' => '',
        'RCONFIG_OS_RELEASE' => "{$this->root}/os-release",
        'RCONFIG_SUPERVISOR_DIR' => "{$this->root}/dir",
        'RCONFIG_CRON_DIR' => "{$this->root}/dir",
        'RCONFIG_CRONTAB' => "{$this->root}/crontab",
        'RCONFIG_CRONTAB_BACKUP_DIR' => "{$this->root}/dir",
    ])->run($command);

    expect(rconfig_web_user()[0])->toBe($expected)
        ->and($result->output() . $result->errorOutput())->toMatch("/(web user:? '?|\. )" . preg_quote($expected, '/') . '\\b/');
})->with(['update.sh', 'setup_supervisor.sh', 'setup_cron.sh', 'setup_permissions.sh', 'setup_vendor.sh', 'setup_ssl.sh'])->with('supported os-release files');
