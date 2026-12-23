<?php

namespace Cloudproud\EmberWordPress;

use Ember\Client;
use Ember\Pure\Queue;
use Ember\Pure\Worker;
use Throwable;

/** One argument-free job on the main site, even when every blog produces activity. */
final class Scheduler
{
    public const HOOK = 'ember_wordpress_drain';
    private const INTERVAL = 'ember_five_minutes';
    private const FAILURE = 'ember_wordpress_delivery_failure';

    private static bool $captured = false;

    /** This process is a captured cron run, not a visitor's request: the drain may take its time here. */
    public static function allowCapturedDrain(): void
    {
        self::$captured = true;
    }

    public static function register(string $file, bool $host): void
    {
        add_filter('cron_schedules', static function (array $schedules): array {
            $schedules[self::INTERVAL] = [
                'interval' => 5 * MINUTE_IN_SECONDS,
                'display' => __('Every five minutes (Ember)', 'ember-wordpress'),
            ];
            return $schedules;
        });
        register_deactivation_hook($file, self::clear(...));
        register_activation_hook($file, static function () use ($host): void {
            self::sync($host);
        });
        if (!is_main_site()) {
            return;
        }
        // Repair a lost event without checking the cron array on ordinary visitor requests.
        add_action('admin_init', static function () use ($host): void {
            if (Connection::current()) {
                self::sync($host);
            }
        });
        if (!$host) {
            add_action(self::HOOK, self::drain(...));
        }
    }

    public static function sync(bool $host): bool
    {
        if (!is_main_site()) {
            return false;
        }
        $scheduled = wp_next_scheduled(self::HOOK);
        if ($host || (Connection::current()['scheduler'] ?? null) !== 'wp') {
            return !$scheduled || self::clear();
        }
        return $scheduled || wp_schedule_event(time() + 30, self::INTERVAL, self::HOOK);
    }

    public static function clear(): bool
    {
        $switch = is_multisite() && !is_main_site();
        if ($switch) {
            switch_to_blog(get_main_site_id());
        }
        try {
            delete_site_option(self::FAILURE);
            return wp_clear_scheduled_hook(self::HOOK) !== false;
        } finally {
            if ($switch) {
                restore_current_blog();
            }
        }
    }

    private static function drain(): void
    {
        if ((Client::current() && !self::$captured) || (!wp_doing_cron() && !(defined('WP_CLI') && WP_CLI))) {
            return;
        }
        $connection = Connection::current();
        if (($connection['scheduler'] ?? null) !== 'wp') {
            return;
        }
        try {
            $id = $connection['id'];
            $worker = new Worker(Storage::queue($id), Storage::keyFile($id), $connection['service'], apiUrl: Connection::apiUrl(),
                redact: Connection::redact(), identityKeyFile: Connection::identityKeyFile());
            $report = $worker->runOnce();
            if ($report['reason'] === 'ok' && !$report['dropped']) {
                delete_site_option(self::FAILURE);
            } elseif (!in_array($report['reason'], ['empty', 'busy'], true)) {
                update_site_option(self::FAILURE, $report['reason'] === 'ok' ? 'invalid' : $report['reason']);
            }
        } catch (Throwable) {
            // Never interrupt the other callbacks in wp-cron.php or log a credential/path.
            update_site_option(self::FAILURE, 'configuration');
        }
    }

    /** Read file metadata only on the settings page and in Site Health, never on a visitor request. */
    public static function warning(string $queue, string $scheduler): string
    {
        $warnings = [];
        if ($scheduler === 'wp') {
            if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) {
                $warnings[] = __('Automatic WP-Cron is disabled. Confirm your host runs WordPress cron or choose the external scheduler.', 'ember-wordpress');
            }
            if (defined('ALTERNATE_WP_CRON') && ALTERNATE_WP_CRON) {
                $warnings[] = __('Ember skips jobs inside captured page requests. Use the external scheduler instead of alternate WP-Cron.', 'ember-wordpress');
            }
            if (is_main_site()) {
                $next = wp_next_scheduled(self::HOOK);
                if (!$next || $next < time() - 5 * MINUTE_IN_SECONDS) {
                    $warnings[] = __('The Ember job is missing or overdue. Check WordPress loopback requests and cron scheduling.', 'ember-wordpress');
                }
            }
            $failure = get_site_option(self::FAILURE);
            if ($failure) {
                $warnings[] = match ($failure) {
                    'registration', 'rejected' => __('Delivery failed. Check the connection key, service name and access to Ember.', 'ember-wordpress'),
                    'configuration' => __('The worker could not open the queue or credential. Check file permissions and PHP requirements.', 'ember-wordpress'),
                    'redaction' => __('Delivery stopped: check EMBER_REDACT and EMBER_IDENTITY_KEY_FILE in wp-config.php.', 'ember-wordpress'),
                    'invalid' => __('The worker discarded expired or invalid activity. Use the external scheduler if visits are infrequent.', 'ember-wordpress'),
                    default => __('The worker could not deliver a batch. Check connectivity and the next scheduled run.', 'ember-wordpress'),
                };
            }
        }
        $pending = 0;
        $oldest = time();
        for ($i = 0; $i < Queue::SLOTS; ++$i) {
            $slot = @lstat($queue . '/' . $i);
            if ($slot && $slot['size'] > 0) {
                ++$pending;
                $oldest = min($oldest, $slot['mtime']);
            }
        }
        if ($pending >= Queue::SLOTS * 0.75) {
            $warnings[] = __('The encrypted queue is nearly full. Check the worker now to prevent further drops.', 'ember-wordpress');
        }
        if ($oldest <= time() - 10 * MINUTE_IN_SECONDS) {
            $warnings[] = __('Activity has waited at least ten minutes. The worker discards items older than fifteen minutes.', 'ember-wordpress');
        }
        return implode(' ', $warnings);
    }
}
