<?php

namespace Cloudproud\EmberWordPress;

use Ember\Client;
use Ember\Config;
use Ember\Pure\Worker;
use Throwable;

/** Only opaque storage identity and non-secret scheduling preferences belong in WordPress. */
final class Connection
{
    private const OPTION = 'ember_wordpress_connection';

    public static function current(): ?array
    {
        $connection = get_site_option(self::OPTION);
        return is_array($connection) ? $connection : null;
    }

    /** Evaluate before starting the plugin's own client. */
    public static function hostConfigured(Config $config): bool
    {
        return !$config->enabled || extension_loaded('ember') || Client::current() !== null
            || $config->keyFile !== '' || $config->node !== '' || $config->phpQueue !== ''
            || defined('EMBER_PHP_QUEUE') || (string) get_cfg_var('ember.socket') !== '';
    }

    /** The wp-config.php override of the edge API URL in the connection key, or '' for the key's URL. */
    public static function apiUrl(): string
    {
        return defined('EMBER_API_URL') && is_string(EMBER_API_URL) ? trim(EMBER_API_URL) : '';
    }

    /** The wp-config.php rules for the values to remove before sealing. An unusable constant must stop delivery. */
    public static function redact(): string
    {
        return defined('EMBER_REDACT') ? (is_string(EMBER_REDACT) ? trim(EMBER_REDACT) : '!') : '';
    }

    /** The wp-config.php path of the HMAC key for user IDs and client addresses, under the same terms. */
    public static function identityKeyFile(): string
    {
        return defined('EMBER_IDENTITY_KEY_FILE')
            ? (is_string(EMBER_IDENTITY_KEY_FILE) ? trim(EMBER_IDENTITY_KEY_FILE) : 'invalid') : '';
    }

    public static function canManage(): bool
    {
        return current_user_can('manage_options') && (!is_multisite()
            || (is_main_site() && current_user_can('manage_network_options')));
    }

    public static function requirement(): string
    {
        if (is_multisite() && !is_plugin_active_for_network(plugin_basename(dirname(__DIR__) . '/ember-wordpress.php'))) {
            return __('Network activate Ember before connecting the main site.', 'ember-wordpress');
        }
        if (!is_ssl() && wp_get_environment_type() !== 'local') {
            return __('Open WordPress administration over HTTPS before entering a connection key.', 'ember-wordpress');
        }
        if ($missing = Worker::missing()) {
            /* translators: %s: required PHP extensions or libraries. */
            return sprintf(__('Ask your host to enable the missing PHP requirements: %s.', 'ember-wordpress'), implode(', ', $missing));
        }
        if (!Storage::available()) {
            return __('No private storage is available outside the web root. Ask your host for an owner-only directory and set EMBER_PRIVATE_DIR in wp-config.php.', 'ember-wordpress');
        }
        return '';
    }

    public static function handle(bool $host): void
    {
        if (!self::canManage() || $_SERVER['REQUEST_METHOD'] !== 'POST') {
            wp_die(esc_html__('You cannot manage this connection.', 'ember-wordpress'), '', ['response' => 403]);
        }
        check_admin_referer('ember_connection');
        $key = $_POST['connection_key'] ?? '';
        unset($_POST['connection_key'], $_REQUEST['connection_key']);
        $operation = $_POST['operation'] ?? '';
        $scheduler = $_POST['scheduler'] ?? 'wp';
        $connection = self::current();
        $result = 'invalid';
        if ($connection && $operation === 'disconnect' && ($_POST['confirm'] ?? '') === '1') {
            $result = self::disconnect() ? 'disconnected' : 'cleanup';
        } elseif (!$host && in_array($scheduler, ['wp', 'external'], true)) {
            if (!$connection && $operation === 'connect' && is_string($key) && is_string($_POST['service'] ?? null)) {
                $result = self::connect(trim(wp_unslash($key)), trim(wp_unslash($_POST['service'])), $scheduler);
            } elseif ($connection && $operation === 'schedule') {
                $connection['scheduler'] = $scheduler;
                update_site_option(self::OPTION, $connection);
                $result = self::current() === $connection && Scheduler::sync(false) ? 'scheduled' : 'schedule-error';
            }
        }
        unset($key);
        wp_safe_redirect(add_query_arg(['page' => 'ember-wordpress', 'ember_result' => $result], admin_url('options-general.php')), 303);
        exit;
    }

    private static function connect(#[\SensitiveParameter] string $key, string $service, string $scheduler): string
    {
        if (!preg_match('/\A[A-Za-z0-9_.-]{1,64}\z/', $service) || strlen($key) > 4096
            || !str_starts_with($key, 'emberkey1_') || self::requirement() !== '') {
            return 'invalid';
        }
        try {
            $id = Storage::create($key, $service);
        } catch (Throwable) {
            return 'prepare-error';
        }
        if (!add_site_option(self::OPTION, ['id' => $id, 'service' => $service, 'scheduler' => $scheduler, 'created' => time()])) {
            Storage::remove($id);
            return 'prepare-error';
        }
        return Scheduler::sync(false) ? 'connected' : 'schedule-error';
    }

    public static function disconnect(): bool
    {
        $connection = self::current();
        $cleared = Scheduler::clear();
        if (!$connection) {
            return $cleared;
        }
        // Keep the storage ID recoverable if this account cannot clean up the private directory.
        return $cleared && Storage::remove($connection['id']) && delete_site_option(self::OPTION);
    }

    public static function command(array $connection): string
    {
        $args = [dirname(__DIR__) . '/vendor/bin/ember-php', 'drain', Storage::queue($connection['id']),
            Storage::keyFile($connection['id']), $connection['service']];
        $settings = [self::apiUrl(), self::redact(), self::identityKeyFile()];
        while ($settings && end($settings) === '') {
            array_pop($settings);
        }
        return 'php ' . implode(' ', array_map('escapeshellarg', [...$args, ...$settings]));
    }
}
