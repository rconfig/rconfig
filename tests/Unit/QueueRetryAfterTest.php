<?php

/**
 * Redis hands a reserved job to another worker once retry_after passes. Every
 * Horizon supervisor runs with tries=1, so a job still running when that
 * happens is failed by the second worker while the first copy carries on, and
 * the download task report goes out without it (#404).
 */
test('the redis retry_after is longer than every Horizon supervisor timeout', function () {
    $retryAfter = config('queue.connections.redis.retry_after');

    $supervisors = collect(config('horizon.environments'))
        ->flatMap(fn (array $environment, string $name): array => collect($environment)
            ->mapWithKeys(fn (array $supervisor, string $key): array => [$name . '.' . $key => $supervisor])
            ->all())
        ->filter(fn (array $supervisor): bool => isset($supervisor['timeout']));

    expect($supervisors)->not->toBeEmpty();

    foreach ($supervisors as $name => $supervisor) {
        expect($retryAfter)->toBeGreaterThan((int) $supervisor['timeout'], "{$name} timeout is not below retry_after");
    }
});

test('the download supervisors keep the long timeout a whole task run needs', function () {
    foreach (['production', 'local'] as $environment) {
        $downloadSupervisors = collect(config("horizon.environments.{$environment}"))
            ->filter(fn (array $supervisor): bool => in_array('TaskDownloadQueue', (array) ($supervisor['queue'] ?? []), true));

        expect($downloadSupervisors)->not->toBeEmpty();

        foreach ($downloadSupervisors as $supervisor) {
            expect($supervisor['timeout'])->toBe(86400);
        }
    }
});
