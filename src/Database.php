<?php

declare(strict_types=1);

namespace Cloudproud\EmberWordPress;

/** Statement verbs of the site's wpdb, from its `query` filter. Never retains SQL. */
final class Database
{
    private const SELECTS = 32;
    private const OTHERS = 16;

    public static function register(Trace $trace): void
    {
        $db = $GLOBALS['wpdb'] ?? null;
        if (!$db instanceof \wpdb || !$db->dbh instanceof \mysqli) {
            return;
        }
        $system = ['db.system.name' => stripos($db->dbh->server_info, 'mariadb') !== false ? 'mariadb' : 'mysql'];
        $server = [];
        if ($address = Context::server()) {
            $server = array_filter(['server.address' => $address[0], 'server.port' => $address[1], 'db.namespace' => DB_NAME]);
        }

        // The filter runs before the statement and nothing runs after it: its outcome shows at the next one.
        $pending = null;
        $left = ['SELECT' => self::SELECTS, '' => self::OTHERS];
        $settle = static function () use ($trace, $db, $system, $server, &$pending): void {
            if ($pending === null) {
                return;
            }
            [$verb, $time, $queries] = $pending;
            $pending = null;
            // Plugins can open their own wpdb for another server. This counter only moves for the site's.
            $own = $db->num_queries !== $queries;
            $trace->statement($system + ($own ? $server : []) + ($verb !== '' ? ['db.operation.name' => $verb] : []),
                $time, $own && $db->last_error !== '');
        };
        $trace->filter('query', static function ($sql) use ($db, $settle, &$pending, &$left): void {
            $settle();
            if (!is_string($sql) || $sql === '') {
                return;
            }
            $verb = preg_match('/^[\s(]*(SELECT|INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP|TRUNCATE)\b/i', $sql, $m)
                ? strtoupper($m[1]) : '';
            $kind = $verb === 'SELECT' ? 'SELECT' : '';
            if ($left[$kind] > 0) {
                --$left[$kind];
                $pending = [$verb, \Ember\Tracer::now(), $db->num_queries];
            }
        }, PHP_INT_MAX);
        $trace->on('shutdown', $settle, PHP_INT_MAX - 1);
    }
}
