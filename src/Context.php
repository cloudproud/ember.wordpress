<?php

namespace Cloudproud\EmberWordPress;

final class Context
{
    public static function principal(?Access $access): void
    {
        if (!function_exists('ember_set_principal')) {
            return;
        }

        // Multisite shares user IDs across blogs. Switching blogs changes roles, not identity.
        $record = static function ($user = null) use ($access): void {
            static $assigned = false;
            try {
                $id = $user instanceof \WP_User ? $user->ID : null;
                if (is_int($id) && $id > 0) {
                    \ember_set_principal('wp:user:' . $id);
                    $assigned = true;
                    $access?->person($user);
                } elseif ($assigned) {
                    \ember_set_principal('');
                    $assigned = false;
                    $access?->person(null);
                }
            } catch (\Throwable) {
                // Telemetry must not interfere with authentication.
            }
        };

        // Observe an already resolved user without triggering WordPress authentication.
        $current = static fn () => $record($GLOBALS['current_user'] ?? null);
        add_action('set_current_user', $current, 1, 0);
        // wp_signon() need not set the global current user during the login request.
        add_action('wp_login', static fn ($login, $user = null) => $record($user), 1, 2);
        add_action('wp_logout', $record, 1, 0);
        $current();
    }

    public static function database(\Ember\Client $client): void
    {
        if ($server = self::server()) {
            [$address, $port] = $server;
            if ($port === null) {
                $address = 'unix:' . $address;
            } else {
                $address = (str_contains($address, ':') ? "[$address]" : $address) . ':' . $port;
            }
            $client->databaseConnection($GLOBALS['wpdb']->dbh->thread_id, $address);
        }
    }

    /** @return array{string,?int}|null the host and port, or the socket path, the stock wpdb is connected to */
    public static function server(): ?array
    {
        $db = $GLOBALS['wpdb'] ?? null;
        if (!$db instanceof \wpdb || $db::class !== \wpdb::class || !$db->ready
            || !defined('DB_HOST') || $db->dbhost !== DB_HOST) {
            return null;
        }

        // Stock wpdb exposes the existing connection via __get(). Never ping or reconnect it.
        $connection = $db->dbh;
        if (!$connection instanceof \mysqli || $connection::class !== \mysqli::class) {
            return null;
        }
        $parts = $db->parse_db_host(DB_HOST);
        if (!$parts) {
            return null;
        }
        [$host, $port, $socket, $ipv6] = $parts;

        // mysqlnd reports the transport and TCP host, but not the port or socket path.
        $info = $connection->host_info;
        if ($info === 'Localhost via UNIX socket' && strcasecmp($host, 'localhost') === 0) {
            $socket ??= ini_get('mysqli.default_socket');
            return $socket && str_starts_with($socket, '/') ? [$socket, null] : null;
        }
        if ($host !== '' && $info === ($ipv6 ? "[$host]" : $host) . ' via TCP/IP') {
            return [$host, (int) ($port ?? ini_get('mysqli.default_port'))];
        }
        return null;
    }
}
