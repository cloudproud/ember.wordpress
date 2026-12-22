<?php

namespace Cloudproud\EmberWordPress;

use Ember\Client;
use Ember\Config;
use Throwable;

final class Plugin
{
    public const OPTION = 'ember_wordpress';
    public const DEFAULTS = ['enabled' => true, 'outbound' => true, 'principal' => false];

    public static function boot(string $file): void
    {
        register_activation_hook($file, static function (): void {
            add_option(self::OPTION, self::DEFAULTS);
        });
        try {
            $config = Config::fromIni();
            if (Connection::apiUrl() !== '') {
                $config->apiUrl = Connection::apiUrl();
            }
            $host = Connection::hostConfigured($config);
            Scheduler::register($file, $host);
            if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg' || !isset($_SERVER['REQUEST_METHOD'])) {
                return;
            }

            $connection = Connection::current();
            $settings = (array) get_option(self::OPTION, self::DEFAULTS) + self::DEFAULTS;
            $delivery = new Delivery($host, $connection);
            if (is_admin()) {
                Admin::register($file, $settings, $delivery);
                add_action('admin_post_ember_connection', static fn() => Connection::handle($host));
                // Never capture the connection form, even when the submitted key is invalid.
                if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'admin-post.php'
                    && ($_REQUEST['action'] ?? '') === 'ember_connection') {
                    return;
                }
            }
            if (!$settings['enabled'] || (!$host && $connection && wp_doing_cron())) {
                return;
            }

            $client = Client::current();
            $preloaded = $client !== null;
            $extension = extension_loaded('ember');
            if ($client === null) {
                // A prepended client or extension owns its own capture policy.
                $config->captureLimit = 0;
                $config->service = 'wordpress';
                if (!$delivery->configure($config)) {
                    return;
                }
                $client = new Client($config);
                $client->start();
            }
            if (Client::current() !== $client || $client->requestId() === null) {
                return;
            }
            $trace = new Trace($client);
            $delivery->attach($client, $trace, $preloaded);
            Lifecycle::register($trace);
            Activity::register($trace);
            Database::register($trace);
            $trace->on('plugins_loaded', static function () use ($trace): void {
                if (defined('WC_VERSION')) {
                    WooCommerce::register($trace);
                }
            }, 1);
            if ($settings['outbound']) {
                Outbound::register($trace);
            }
            if ($settings['principal']) {
                Context::principal();
            }
            if (!$extension) {
                Context::database($client);
            }
        } catch (Throwable) {
            // Instrumentation must never interrupt WordPress, even with an incompatible preloaded SDK.
        }
    }
}
