<?php

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Drives setup_ssl.sh against a throwaway Core folder and /etc
 * (RCONFIG_SSL_ROOT). PATH is only the sandbox bin folder: a recording fake for
 * every binary that could change the host, plus links to harmless tools, so
 * the real Apache, firewall and services are never reached. openssl is real.
 */
beforeEach(function () {
    $this->root = sys_get_temp_dir() . '/rconfig-ssl-' . bin2hex(random_bytes(6));
    $this->coreApp = "{$this->root}/app";
    $this->etc = "{$this->root}/etc";
    $this->vhost = "{$this->etc}/httpd/conf.d/rconfig-ssl.conf";
    $this->cert = "{$this->etc}/pki/tls/certs/rconfig-selfsigned.crt";
    $this->key = "{$this->etc}/pki/tls/private/rconfig-selfsigned.key";

    foreach (['bin', 'app/public', 'etc/httpd/conf.d', 'etc/httpd/modules', 'etc/pki/tls/certs', 'etc/pki/tls/private'] as $dir) {
        File::makeDirectory("{$this->root}/{$dir}", 0755, true);
    }
    File::copy(base_path('setup_ssl.sh'), "{$this->coreApp}/setup_ssl.sh");
    File::put("{$this->coreApp}/artisan", '');
    File::put("{$this->coreApp}/composer.json", '{"description": "rConfig V8 Core 8"}');
    File::put("{$this->root}/os-release", "ID=rocky\n");
    File::put("{$this->etc}/httpd/conf.d/ssl.conf", '');
    File::put("{$this->etc}/httpd/modules/mod_ssl.so", '');
    File::put("{$this->etc}/httpd/conf.d/rconfig-vhost.conf", sslHttpVhost($this->coreApp, 'YourServerName'));

    foreach (['awk', 'bash', 'cat', 'chmod', 'cp', 'cut', 'dirname', 'env', 'getent', 'grep', 'mktemp', 'openssl', 'readlink', 'rm', 'sed', 'tail', 'tr'] as $tool) {
        symlink(trim((string) shell_exec('command -v ' . escapeshellarg($tool))), "{$this->root}/bin/{$tool}");
    }

    $record = "printf '[%s] %s\\n' \"\${FAKE_AS:-root}\" \"\${0##*/} \$*\" >> '{$this->root}/calls'";
    foreach ([
        'id' => 'echo "${FAKE_UID:-0}"',
        'hostname' => 'echo "${FAKE_FQDN:-Box.Example.Net}"',
        'runuser' => 'FAKE_AS="$2"; export FAKE_AS; shift 3; exec "$@"',
        'php' => <<<'SH'
            [ -z "${FAKE_ARTISAN_BROKEN:-}" ] || { echo "no database"; exit 1; }
            case "$*" in
                *--check*)
                    echo "app-url=${FAKE_APP_URL-http://rconfig.example.com}"
                    [ -z "${FAKE_ENV_MISMATCH:-}" ] || { echo "ERROR (DB_PASSWORD)"; exit 1; }
                    ;;
                *) exit "${FAKE_SAVE_EXIT:-0}" ;;
            esac
            SH,
        'apachectl' => 'exit "${FAKE_CONFIGTEST_EXIT:-0}"',
        'systemctl' => '[ "$1" != "is-active" ] || [ -n "${FAKE_FIREWALLD:-}" ]',
        'ufw' => '[ "$1" != "status" ] || echo "Status: ${FAKE_UFW:-inactive}"',
        'firewall-cmd' => '',
        'dnf' => '',
        'a2enmod' => '',
        'a2ensite' => '',
        'a2dissite' => '',
    ] as $name => $body) {
        File::put("{$this->root}/bin/{$name}", "#!/bin/sh\n{$record}\n{$body}\n");
        chmod("{$this->root}/bin/{$name}", 0755);
    }
});

afterEach(function () {
    expect(preg_grep('/^\[root\] php /', sslCalls($this->root)))->toBe([]);
    File::deleteDirectory($this->root);
});

function sslHttpVhost(string $app, string $serverName): string
{
    return "<VirtualHost *:80>\n    ServerName {$serverName}\n    DocumentRoot {$app}/public\n</VirtualHost>\n";
}

/**
 * @param  list<string>  $arguments
 * @param  array<string, string>  $env
 */
function runSetupSsl(string $root, array $arguments = [], array $env = []): ProcessResult
{
    $result = Process::timeout(60)->env(array_merge([
        'PATH' => "{$root}/bin",
        'RCONFIG_SSL_TEST' => '1',
        'RCONFIG_SSL_ROOT' => $root,
        'RCONFIG_TEST_WEB_USER' => 'nobody',
        'RCONFIG_OS_RELEASE' => "{$root}/os-release",
        'IS_DOCKER' => '',
    ], $env))->run(["{$root}/bin/bash", "{$root}/app/setup_ssl.sh", ...$arguments]);

    expect($result->errorOutput())->not->toContain('command not found');

    return $result;
}

/**
 * @return list<string>
 */
function sslCalls(string $root): array
{
    return file_exists("{$root}/calls") ? file("{$root}/calls", FILE_IGNORE_NEW_LINES) : [];
}

test('it sets up HTTPS on Rocky and saves APP_URL as the web user', function () {
    $before = File::get("{$this->etc}/httpd/conf.d/rconfig-vhost.conf");
    $result = runSetupSsl($this->root);
    $site = File::get($this->vhost);
    $certificate = openssl_x509_parse(File::get($this->cert));

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and($result->output())->toContain('rConfig is now at https://rconfig.example.com')
        ->and($site)->toContain("<VirtualHost *:443>\n    ServerName rconfig.example.com\n    DocumentRoot \"{$this->coreApp}/public\"")
        ->and($site)->toContain("SSLCertificateFile {$this->cert}")
        ->and($site)->toContain("SSLCertificateKeyFile {$this->key}")
        ->and($site)->toContain('RewriteRule ^/?(.*) https://%{SERVER_NAME}/$1 [R=301,L]')
        ->and(strpos($site, '*:80'))->toBeLessThan(strpos($site, '*:443'))
        ->and($site)->toContain("# BEGIN rconfig-apache-check dotfile deny\n")
        ->and($site)->toContain('<LocationMatch "(?i)/\.(?!well-known(/|$))">' . "\n        Require all denied\n    </LocationMatch>")
        ->and($site)->not->toContain('Listen 443')
        ->and($certificate['extensions']['subjectAltName'])->toBe('DNS:rconfig.example.com')
        ->and(fileperms($this->key) & 0777)->toBe(0600)
        ->and(fileperms($this->cert) & 0777)->toBe(0644)
        ->and(File::get("{$this->etc}/httpd/conf.d/rconfig-vhost.conf"))->toBe($before)
        ->and(sslCalls($this->root))->toContain('[root] systemctl restart httpd')
        ->and(sslCalls($this->root))->toContain('[nobody] php artisan rconfig:ssl-app-url https://rconfig.example.com --no-interaction')
        ->and(preg_grep('/ (dnf|firewall-cmd) /', sslCalls($this->root)))->toBe([]);
});

test('it sets up HTTPS on Ubuntu through sites-available and a2ensite', function () {
    File::moveDirectory("{$this->etc}/httpd", "{$this->root}/unused");
    foreach (['apache2/sites-available', 'apache2/sites-enabled', 'ssl/certs', 'ssl/private'] as $dir) {
        File::makeDirectory("{$this->etc}/{$dir}", 0755, true);
    }

    $result = runSetupSsl($this->root);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(File::get("{$this->etc}/apache2/sites-available/rconfig-ssl.conf"))->toContain("SSLCertificateFile {$this->etc}/ssl/certs/rconfig-selfsigned.crt")
        ->and(sslCalls($this->root))->toContain('[root] a2enmod ssl rewrite')
        ->and(sslCalls($this->root))->toContain('[root] a2ensite rconfig-ssl')
        ->and(sslCalls($this->root))->toContain('[root] systemctl restart apache2');
});

test('the name comes from the option, APP_URL, the site, then the host', function (array $arguments, string $appUrl, string $serverName, string $expected, string $san) {
    File::put("{$this->etc}/httpd/conf.d/rconfig-vhost.conf", sslHttpVhost($this->coreApp, $serverName));

    $result = runSetupSsl($this->root, $arguments, ['FAKE_APP_URL' => $appUrl]);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(File::get($this->vhost))->toContain("ServerName {$expected}\n")
        ->and(openssl_x509_parse(File::get($this->cert))['extensions']['subjectAltName'])->toBe($san);
})->with([
    'option' => [['--hostname=10.1.2.3'], 'http://rconfig.example.com', 'netops.example.org', '10.1.2.3', 'IP Address:10.1.2.3'],
    'APP_URL over the site' => [[], 'http://RConfig.example.com:8080/x', 'netops.example.org', 'rconfig.example.com', 'DNS:rconfig.example.com'],
    'an IP APP_URL' => [[], 'http://10.1.2.3', 'netops.example.org', '10.1.2.3', 'IP Address:10.1.2.3'],
    'no APP_URL' => [[], '', 'netops.example.org', 'netops.example.org', 'DNS:netops.example.org'],
    'a localhost APP_URL' => [[], 'http://localhost', 'netops.example.org', 'netops.example.org', 'DNS:netops.example.org'],
    'nothing but the host' => [[], 'http://localhost', 'YourServerName', 'box.example.net', 'DNS:box.example.net'],
]);

test('an unsafe name is refused before anything changes, wherever it comes from', function (array $arguments, string $appUrl, string $serverName) {
    File::put("{$this->etc}/httpd/conf.d/rconfig-vhost.conf", sslHttpVhost($this->coreApp, $serverName));

    $result = runSetupSsl($this->root, $arguments, ['FAKE_APP_URL' => $appUrl]);

    expect($result->exitCode())->toBe(1)
        ->and($result->errorOutput())->toContain('not a valid hostname')
        ->and(file_exists($this->vhost))->toBeFalse()
        ->and(file_exists($this->key))->toBeFalse();
})->with([
    'option' => [["--hostname=evil.com\nInclude /etc/shadow"], '', 'a.example'],
    'APP_URL' => [[], 'http://evil.com"$(id)', 'a.example'],
    'site' => [[], '', 'evil;id'],
]);

test('a rejected Apache configuration puts every file back', function (bool $force) {
    if ($force) {
        File::put($this->vhost, "old site\n");
        File::put($this->cert, "old cert\n");
    }

    $result = runSetupSsl($this->root, $force ? ['--force'] : [], ['FAKE_CONFIGTEST_EXIT' => '1']);

    expect($result->exitCode())->toBe(1)
        ->and($result->errorOutput())->toContain('rolled back')
        ->and(file_exists($this->key))->toBeFalse()
        ->and(file_exists($this->vhost) ? File::get($this->vhost) : null)->toBe($force ? "old site\n" : null)
        ->and(file_exists($this->cert) ? File::get($this->cert) : null)->toBe($force ? "old cert\n" : null)
        ->and(preg_grep('/systemctl restart|ssl-app-url https/', sslCalls($this->root)))->toBe([]);
})->with(['new' => false, 'force' => true]);

test('dry run and a second run change nothing', function (bool $alreadySetUp, array $arguments, string $message) {
    if ($alreadySetUp) {
        File::put($this->vhost, "<VirtualHost *:443>\nDocumentRoot \"{$this->coreApp}/public\"\n</VirtualHost>\n");
    }

    $result = runSetupSsl($this->root, $arguments);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and($result->output())->toContain($message)
        ->and(file_exists($this->key))->toBeFalse()
        ->and(preg_grep('/systemctl|a2|dnf|ssl-app-url https/', sslCalls($this->root)))->toBe([]);
})->with([
    'dry run' => [false, ['--dry-run'], '[dry run]'],
    'second run' => [true, [], 'already set up'],
]);

test('force replaces the site this script made', function () {
    File::put($this->vhost, "<VirtualHost *:443>\nDocumentRoot \"{$this->coreApp}/public\"\n</VirtualHost>\n");

    expect(runSetupSsl($this->root, ['--force'])->successful())->toBeTrue()
        ->and(File::get($this->vhost))->toContain('dotfile deny');
});

test('an HTTPS site set up by hand is left alone', function () {
    File::put("{$this->etc}/httpd/conf.d/manual-ssl.conf", "<VirtualHost _default_:443>\n    documentroot \"{$this->coreApp}/public/\"\n</VirtualHost>\n");

    $result = runSetupSsl($this->root);

    expect($result->successful())->toBeTrue()
        ->and($result->errorOutput())->toContain('already has an HTTPS site')
        ->and($result->errorOutput())->toContain('sudo -u nobody php artisan rconfig:ssl-app-url https://rconfig.example.com')
        ->and(file_exists($this->vhost))->toBeFalse();
});

test('it stops before changing anything when rConfig cannot be read or .env does not match', function (array $env, string $message) {
    $result = runSetupSsl($this->root, [], $env);

    expect($result->exitCode())->toBe(1)
        ->and($result->errorOutput())->toContain($message)
        ->and($result->errorOutput())->toContain('Nothing was changed')
        ->and(file_exists($this->key))->toBeFalse();
})->with([
    'artisan fails' => [['FAKE_ARTISAN_BROKEN' => '1'], 'could not read APP_URL'],
    '.env mismatch' => [['FAKE_ENV_MISMATCH' => '1'], '(DB_PASSWORD)'],
]);

test('a failure to save APP_URL is reported with the command to retry', function () {
    $result = runSetupSsl($this->root, [], ['FAKE_SAVE_EXIT' => '1']);

    expect($result->exitCode())->toBe(1)
        ->and($result->errorOutput())->toContain('HTTPS is set up, but APP_URL could not be saved')
        ->and(file_exists($this->vhost))->toBeTrue();
});

test('options and missing packages', function () {
    unlink("{$this->etc}/httpd/modules/mod_ssl.so");
    unlink("{$this->etc}/httpd/conf.d/ssl.conf");

    $result = runSetupSsl($this->root, ['--no-redirect', '--days', '30'], ['FAKE_FIREWALLD' => '1']);
    $certificate = openssl_x509_parse(File::get($this->cert));

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(File::get($this->vhost))->toContain('Listen 443 https')
        ->and(File::get($this->vhost))->not->toContain('*:80')
        ->and($result->errorOutput())->toContain('not redirected')
        ->and($certificate['validTo_time_t'] - $certificate['validFrom_time_t'])->toBe(30 * 86400)
        ->and(sslCalls($this->root))->toContain('[root] dnf install -y mod_ssl')
        ->and(sslCalls($this->root))->toContain('[root] firewall-cmd --permanent --add-service=https')
        ->and(sslCalls($this->root))->toContain('[root] firewall-cmd --reload');
});

test('it opens an active ufw', function () {
    expect(runSetupSsl($this->root, [], ['FAKE_UFW' => 'active'])->successful())->toBeTrue()
        ->and(sslCalls($this->root))->toContain('[root] ufw allow 443/tcp');
});

test('it refuses to start', function (array $arguments, array $env, string $message) {
    $result = runSetupSsl($this->root, $arguments, $env);

    expect($result->exitCode())->toBe(1)
        ->and($result->errorOutput())->toContain($message)
        ->and(file_exists($this->key))->toBeFalse();
})->with([
    'not root' => [[], ['FAKE_UID' => '1000'], 'must be run as root'],
    'Docker' => [[], ['IS_DOCKER' => 'true'], 'does not apply in Docker'],
    'days out of range' => [['--days=0'], [], '--days must be between'],
    'too many days' => [['--days=3651'], [], '--days must be between'],
    'unknown option' => [['--nope'], [], 'unknown option'],
]);

test('it stops when Apache is not installed', function () {
    File::moveDirectory("{$this->etc}/httpd", "{$this->root}/unused");

    expect(runSetupSsl($this->root)->errorOutput())->toContain('could not find Apache');
});
