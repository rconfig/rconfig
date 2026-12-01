<?php

use App\Models\Task;
use App\Notifications\MailSendTaskReportNotification;
use App\Notifications\MailTaskCompleteNotification;
use App\Notifications\MailTaskRunNotification;
use Carbon\Carbon;

/**
 * The task emails link back to the Tasks page, which the SPA serves at /tasks.
 * They used to link to /scheduled-tasks, which does not exist (#403).
 */
function taskReportData(): object
{
    return (object) [
        'task' => (object) ['id' => 1, 'task_name' => 'Nightly', 'task_desc' => 'Nightly backup'],
        'start_time' => Carbon::now()->subMinute(),
        'end_time' => Carbon::now(),
        'report_path' => '/nonexistent/report.html',
    ];
}

dataset('task emails', [
    'download task report' => fn () => new MailSendTaskReportNotification(taskReportData()),
    'download task complete' => fn () => new MailTaskCompleteNotification(taskReportData()),
    'scheduled task run' => fn () => new MailTaskRunNotification(5, ['id' => 1, 'task_name' => 'Nightly', 'task_desc' => 'Nightly backup']),
]);

test('task emails link to the Tasks page', function (object $notification) {
    $url = $notification->toMail(null)->viewData['url'];

    expect($url)->toBe(url('/tasks'));
})->with('task emails');

test('the task search result link points at the Tasks page', function () {
    expect((new Task)->view_url)->toBe('/tasks');
});
