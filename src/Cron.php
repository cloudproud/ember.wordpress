<?php

declare(strict_types=1);

namespace Cloudproud\EmberWordPress;

/** Scheduled hooks, over HTTP (wp-cron.php) or from `wp cron event run`. Never retains their arguments. */
final class Cron
{
    /** Root name of a WP-CLI run. Over HTTP the wp-cron.php request is the root. */
    public const JOB = 'wp-cron';

    /** @return list<string>|null the hooks this process may run, null when it is no cron run */
    public static function hooks(): ?array
    {
        if (defined('WP_CLI') && WP_CLI) {
            $runner = \WP_CLI::get_runner();
            if (array_slice($runner->arguments, 0, 3) !== ['cron', 'event', 'run']) {
                return null;
            }
            $named = array_slice($runner->arguments, 3);
            if ($named) {
                return $named;
            }
            $jobs = empty($runner->assoc_args['all']) ? wp_get_ready_cron_jobs() : _get_cron_array();
        } elseif (wp_doing_cron()) {
            $jobs = wp_get_ready_cron_jobs();
        } else {
            return null;
        }
        return array_values(array_unique(array_merge(...array_values(array_map(array_keys(...), $jobs)))));
    }

    /** @param list<string> $hooks */
    public static function register(Trace $trace, array $hooks): void
    {
        foreach ($hooks as $hook) {
            // Some plugins schedule one hook per object. Name them together.
            $name = preg_replace(
                '/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}|(?=[a-f]*[0-9])[0-9a-f]{8,}|[0-9]{3,}/i',
                '{id}',
                $hook
            );
            $name = 'wordpress.cron.' . substr(preg_replace('/[^!-~]/', '_', $name), 0, 100);
            $trace->on($hook, static fn() => $trace->begin($name, $name), PHP_INT_MIN);
            $trace->on($hook, static fn() => $trace->end($name), PHP_INT_MAX);
        }
    }
}
