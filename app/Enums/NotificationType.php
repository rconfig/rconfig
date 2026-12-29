<?php

// app/Enums/NotificationType.php

namespace App\Enums;

enum NotificationType: string
{
    // System notifications
    case SYSTEM_NOTIFICATION_ERROR = 'system.notification_error';
    case SYSTEM_HEALTH_CHECK_FAILED = 'system.health_check_failed';
    case SYSTEM_HEALTH_CHECK_RECOVERED = 'system.health_check_recovered';
    case SYSTEM_SECURITY_CHECK_FAILED = 'system.security_check_failed';
    case SYSTEM_SECURITY_CHECK_RECOVERED = 'system.security_check_recovered';

    // Config notifications
    case CONFIG_DOWNLOAD_COMPLETED = 'config.download_completed';
    case CONFIG_PURGE_COMPLETED = 'config.purge_completed';
    case CONFIG_PURGE_FAILED_COMPLETED = 'config.purge_failed_completed';
    case CONFIG_CHANGED = 'config.changed';

    // Connection notifications
    case CONNECTION_DEVICE_FAILURE = 'connection.device_failure';

    // Task notifications
    case TASK_COMPLETED = 'task.completed';
    case TASK_DOWNLOAD_REPORT = 'task.download_report';

    public function category(): NotificationCategory
    {
        return match ($this) {
            self::SYSTEM_NOTIFICATION_ERROR,
            self::SYSTEM_HEALTH_CHECK_FAILED,
            self::SYSTEM_HEALTH_CHECK_RECOVERED,
            self::SYSTEM_SECURITY_CHECK_FAILED,
            self::SYSTEM_SECURITY_CHECK_RECOVERED => NotificationCategory::SYSTEM,

            self::CONFIG_DOWNLOAD_COMPLETED,
            self::CONFIG_PURGE_COMPLETED,
            self::CONFIG_PURGE_FAILED_COMPLETED,
            self::CONFIG_CHANGED => NotificationCategory::CONFIG,

            self::CONNECTION_DEVICE_FAILURE => NotificationCategory::CONNECTION,

            self::TASK_COMPLETED,
            self::TASK_DOWNLOAD_REPORT => NotificationCategory::TASK,

        };
    }

    public function label(): string
    {
        return match ($this) {
            self::SYSTEM_NOTIFICATION_ERROR => 'Notification System Error',
            self::SYSTEM_HEALTH_CHECK_FAILED => 'Health Check Failed',
            self::SYSTEM_HEALTH_CHECK_RECOVERED => 'Health Check Recovered',
            self::SYSTEM_SECURITY_CHECK_FAILED => 'Security Check Failed',
            self::SYSTEM_SECURITY_CHECK_RECOVERED => 'Security Check Recovered',
            self::CONFIG_DOWNLOAD_COMPLETED => 'Configuration Download Completed',
            self::CONFIG_PURGE_COMPLETED => 'Configuration Purge Completed',
            self::CONFIG_PURGE_FAILED_COMPLETED => 'Failed Configuration Purge Completed',
            self::CONFIG_CHANGED => 'Configuration Changed',
            self::CONNECTION_DEVICE_FAILURE => 'Device Connection Failure',
            self::TASK_COMPLETED => 'Task Completed',
            self::TASK_DOWNLOAD_REPORT => 'Download Task Report',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::SYSTEM_NOTIFICATION_ERROR => 'Alerts when notification system encounters errors',
            self::SYSTEM_HEALTH_CHECK_FAILED => 'Alerts when a system health check (database, Redis, Horizon, disk space, etc.) starts failing',
            self::SYSTEM_HEALTH_CHECK_RECOVERED => 'Notifications when a failing system health check passes again',
            self::SYSTEM_SECURITY_CHECK_FAILED => 'Alerts when a Security Center check starts failing (Admin accounts only)',
            self::SYSTEM_SECURITY_CHECK_RECOVERED => 'Notifications when a failing Security Center check passes again (Admin accounts only)',
            self::CONFIG_DOWNLOAD_COMPLETED => 'Notifications when manual config downloads complete',
            self::CONFIG_PURGE_COMPLETED => 'Alerts when configuration purge operations finish',
            self::CONFIG_PURGE_FAILED_COMPLETED => 'Notifications when failed config purge operations complete',
            self::CONFIG_CHANGED => 'Email alerts when a device configuration changes between versions',
            self::CONNECTION_DEVICE_FAILURE => 'Alerts when devices fail to connect via SSH, Telnet, or API',
            self::TASK_COMPLETED => 'Notifications when scheduled tasks complete',
            self::TASK_DOWNLOAD_REPORT => 'Email reports for download task completion',
        };
    }

    public function defaultChannels(): array
    {
        return match ($this) {
            // Critical alerts - all channels by default
            self::CONNECTION_DEVICE_FAILURE => ['db' => true, 'mail' => true],

            // Regular operations - DB only
            self::CONFIG_DOWNLOAD_COMPLETED => ['db' => true, 'mail' => true],
            self::CONFIG_PURGE_COMPLETED => ['db' => true, 'mail' => true],
            self::CONFIG_PURGE_FAILED_COMPLETED => ['db' => true, 'mail' => true],

            // Config change alerts - email only
            self::CONFIG_CHANGED => ['db' => false, 'mail' => true],

            // Reports - Mail preferred
            self::TASK_COMPLETED => ['db' => true, 'mail' => true],
            self::TASK_DOWNLOAD_REPORT => ['db' => true, 'mail' => true],

            // Errors - All channels
            self::SYSTEM_NOTIFICATION_ERROR => ['db' => true, 'mail' => true],

            // Health checks - recovery closes out a failure email, so both mail by default
            self::SYSTEM_HEALTH_CHECK_FAILED,
            self::SYSTEM_HEALTH_CHECK_RECOVERED,
            self::SYSTEM_SECURITY_CHECK_FAILED,
            self::SYSTEM_SECURITY_CHECK_RECOVERED => ['db' => true, 'mail' => true],
        };
    }

    /**
     * Whether only Admin accounts receive this type, whatever a user's own preferences say.
     */
    public function isAdminOnly(): bool
    {
        return match ($this) {
            self::SYSTEM_SECURITY_CHECK_FAILED,
            self::SYSTEM_SECURITY_CHECK_RECOVERED => true,

            default => false,
        };
    }

    public function severity(): string
    {
        return match ($this) {
            self::SYSTEM_HEALTH_CHECK_FAILED,
            self::SYSTEM_SECURITY_CHECK_FAILED => 'error',

            self::CONNECTION_DEVICE_FAILURE => 'warning',

            default => 'info',
        };
    }
}
