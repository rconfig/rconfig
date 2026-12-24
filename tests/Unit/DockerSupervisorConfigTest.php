<?php

/**
 * @return array<string, array<string, string>>
 */
function dockerSupervisorConfig(): array
{
    return (array) parse_ini_file(base_path('docker/supervisord.conf'), true, INI_SCANNER_RAW);
}

it('sends the Apache logs to the container output', function () {
    $apache = dockerSupervisorConfig()['program:apache2'];

    expect($apache['stdout_logfile'])->toBe('/dev/stdout')
        ->and($apache['stderr_logfile'])->toBe('/dev/stderr');
});

it('turns off log rotation for every program that logs to the container output', function () {
    foreach (dockerSupervisorConfig() as $section => $settings) {
        foreach (['stdout_logfile', 'stderr_logfile'] as $key) {
            if (str_starts_with($settings[$key] ?? '', '/dev/std')) {
                expect($settings["{$key}_maxbytes"] ?? null)->toBe('0', "{$section} {$key} needs maxbytes=0, or supervisord cannot open it.");
            }
        }
    }
});
