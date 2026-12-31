<?php

namespace Cloudproud\EmberWordPress;

use Ember\Client;
use Ember\Config;
use Throwable;

final class Plugin
{
    public const OPTION = 'ember_wordpress';
    public const DEFAULTS = ['enabled' => true, 'outbound' => true, 'principal' => true];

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
            if (Connection::redact() !== '') {
                $config->redact = Connection::redact();
            }
            if (Connection::identityKeyFile() !== '') {
                $config->identityKeyFile = Connection::identityKeyFile();
            }
            $host = Connection::hostConfigured($config);
            Scheduler::register($file, $host);
            $cron = Cron::hooks();
            $cli = PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg' || !isset($_SERVER['REQUEST_METHOD']);
            if ($cli && !$cron) {
                return;
            }

            $connection = Connection::current();
            $settings = (array) get_option(self::OPTION, self::DEFAULTS) + self::DEFAULTS;
            $delivery = new Delivery($host, $connection);
            if (!$cli && is_admin()) {
                Admin::register($file, $settings, $delivery);
                add_action('admin_post_ember_connection', static fn() => Connection::handle($host));
                // Never capture the connection form, even when the submitted key is invalid.
                if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'admin-post.php'
                    && ($_REQUEST['action'] ?? '') === 'ember_connection') {
                    return;
                }
            }
            if (!$settings['enabled']) {
                return;
            }
            if ($cron !== null && !$host && $connection) {
                // Capturing a run that only drains the queue would refill it every time.
                if (!array_diff($cron, [Scheduler::HOOK])) {
                    return;
                }
                Scheduler::allowCapturedDrain();
            }

            $client = Client::current();
            $preloaded = $client !== null;
            $extension = extension_loaded('ember');
            if ($client === null) {
                // A prepended client or extension owns its own capture policy.
                $config->captureLimit = 0;
                $config->service = 'wordpress';
                // A cron run is nobody's request.
                $config->access = Access::off($settings, $config, null) === '' && !$cli && $cron === null;
                if (!$delivery->configure($config)) {
                    return;
                }
                $client = new Client($config);
                $client->start();
            }
            if (Client::current() !== $client || $client->requestId() === null) {
                return;
            }
            $trace = new Trace($client, $cli ? Cron::JOB : null);
            $off = Access::off($settings, $config, $client);
            $delivery->attach($client, $trace, $preloaded, $off);
            $access = $off === '' && !$cli && $cron === null ? new Access($client) : null;
            if (!$cli) {
                Lifecycle::register($trace);
            }
            Cron::register($trace, array_diff($cron ?? [], [Scheduler::HOOK]));
            Activity::register($trace);
            Database::register($trace, $access);
            $access?->register($trace);
            $trace->on('plugins_loaded', static function () use ($trace): void {
                if (defined('WC_VERSION')) {
                    WooCommerce::register($trace);
                }
            }, 1);
            if ($settings['outbound']) {
                Outbound::register($trace);
            }
            if ($settings['principal']) {
                Context::principal($access);
            }
            if (!$extension) {
                Context::database($client);
            }
        } catch (Throwable) {
            // Instrumentation must never interrupt WordPress, even with an incompatible preloaded SDK.
        }
    }
}
