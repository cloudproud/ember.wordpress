<?php

declare(strict_types=1);

namespace Cloudproud\EmberWordPress;

use Ember\Sql;

/** Keep only the text and template while waiting for the outcome of a wpdb query. */
final class Database
{
    /** Statements that can wait: wpdb can ask for a table's columns before it runs one, and plugins have a wpdb of their own. */
    private const OPEN = 3;

    public static function register(Trace $trace, ?Access $access): void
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

        $report = static function (array $statement, bool $own) use ($trace, $access, $db, $system, $server): void {
            [, $queries, $attributes, $time] = $statement;
            // After $wpdb->flush() nothing tells what came of it.
            $succeeded = $own && $db->last_error === '' && is_string($db->last_query);
            if ($attributes !== null) {
                if ($own) {
                    $attributes += $server + ['db.namespace' => DB_NAME];
                    if ($db->dbh instanceof \mysqli && $db->dbh->thread_id > 0) {
                        $attributes['db.connection.id'] = (string) $db->dbh->thread_id;
                    }
                    $verb = $attributes['db.operation.name'] ?? '';
                    if ($succeeded && $verb === 'SELECT') {
                        $attributes['db.response.returned_rows'] = $db->num_rows;
                    } elseif ($succeeded && in_array($verb, ['INSERT', 'UPDATE', 'DELETE', 'REPLACE'], true)) {
                        $attributes['db.response.affected_rows'] = $db->rows_affected;
                    }
                }
                $trace->statement($system + $attributes, $time, $own && $db->last_error !== '');
            }
            if ($succeeded) {
                $access?->statement($db);
            }
        };

        // The filter runs before the statement and wpdb calls nothing after it: its outcome shows at the next one.
        /** @var list<array{string,int,?array,int}> $open text, queries counted before it, attributes and time */
        $open = [];
        $settle = static function () use ($db, $report, &$open): void {
            if (!$open) {
                return;
            }
            // Only the site's own wpdb updates these. A filter behind this one can have changed the text of the last statement.
            $last = count($open) - 1;
            $ran = $db->num_queries === $open[$last][1] + 1 ? $last : null;
            foreach ($open as $i => [$sql, $queries]) {
                if ($sql === $db->last_query && $db->num_queries > $queries) {
                    $ran = $i;
                }
            }
            if ($ran === null) {
                return;
            }
            // Those after it ran before it.
            $done = array_splice($open, $ran);
            for ($i = count($done) - 1; $i >= 0; --$i) {
                $report($done[$i], $i === 0);
            }
        };
        $trace->filter('query', static function ($sql) use ($trace, $access, $db, $settle, $report, &$open): void {
            $settle();
            $traced = $trace->acceptsStatement();
            if ((!$traced && !$access) || !is_string($sql) || $sql === '') {
                return;
            }
            $access?->site($db);
            if (count($open) === self::OPEN) {
                $report(array_shift($open), false);
            }
            $open[] = [$sql, $db->num_queries, $traced ? Sql::attributes($sql, 'mysql') : null, \Ember\Tracer::now()];
        }, PHP_INT_MAX);
        // LudicrousDB forgets the outcome before it asks the filter for the next statement, but says when one is done.
        $trace->on('queried', $settle, PHP_INT_MIN);
        $trace->on('shutdown', static function () use ($settle, $report, &$open): void {
            $settle();
            foreach ($open as $statement) {
                $report($statement, false);
            }
            $open = [];
        }, PHP_INT_MAX - 1);
    }
}
