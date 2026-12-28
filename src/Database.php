<?php

declare(strict_types=1);

namespace Cloudproud\EmberWordPress;

use Ember\Sql;

/** Keep only the template while waiting for the outcome of a wpdb query. */
final class Database
{
    public static function register(Trace $trace): void
    {
        $db = $GLOBALS['wpdb'] ?? null;
        if (!$db instanceof \wpdb || !$db->dbh instanceof \mysqli) {
            return;
        }
        $system = ['db.system.name' => stripos($db->dbh->server_info, 'mariadb') !== false ? 'mariadb' : 'mysql'];
        $server = [];
        if ($address = Context::server()) {
            $server = array_filter(['server.address' => $address[0], 'server.port' => $address[1]]);
        }

        // The filter runs before the statement and nothing runs after it: its outcome shows at the next one.
        $pending = null;
        $settle = static function () use ($trace, $db, $system, $server, &$pending): void {
            if ($pending === null) {
                return;
            }
            [$attributes, $time, $queries] = $pending;
            $pending = null;
            // Plugins can open their own wpdb for another server. Only the site's updates these counters.
            $own = $db->num_queries === $queries + 1;
            if ($own) {
                $attributes += $server + ['db.namespace' => DB_NAME];
                if ($db->dbh instanceof \mysqli && $db->dbh->thread_id > 0) {
                    $attributes['db.connection.id'] = (string) $db->dbh->thread_id;
                }
                $verb = $attributes['db.operation.name'] ?? '';
                if ($db->last_error === '' && $verb === 'SELECT') {
                    $attributes['db.response.returned_rows'] = $db->num_rows;
                } elseif ($db->last_error === '' && in_array($verb, ['INSERT', 'UPDATE', 'DELETE', 'REPLACE'], true)) {
                    $attributes['db.response.affected_rows'] = $db->rows_affected;
                }
            }
            $trace->statement($system + $attributes, $time, $own && $db->last_error !== '');
        };
        $trace->filter('query', static function ($sql) use ($trace, $db, $settle, &$pending): void {
            $settle();
            if (!$trace->acceptsStatement() || !is_string($sql) || $sql === '') {
                return;
            }
            $pending = [Sql::attributes($sql, 'mysql'), \Ember\Tracer::now(), $db->num_queries];
        }, PHP_INT_MAX);
        $trace->on('shutdown', $settle, PHP_INT_MAX - 1);
    }
}
