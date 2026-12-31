<?php

declare(strict_types=1);

namespace Cloudproud\EmberWordPress;

use Ember\Client;
use Ember\Config;

/**
 * Who may do what: which records the site's wpdb gave and changed, for whom, and what WordPress said it checked. The SDK keeps
 * at most 64 statements with 12 rows each, and no value leaves this host. Nothing here runs a query.
 */
final class Access
{
    /** Bytes the producer reads of a text; a longer one only tells that it is there. */
    private const TEXT = 64;
    private const DEED = '~^((?:[\s(]++|/\*.*?\*/|(?:--|\#)[^\n]*+\n)*+)(select|insert|update|delete|replace)\b~is';
    private const FROM = '~\bfrom[\s(]+(?:`?[^\s`.,;()]++`?\s*\.\s*)?`?([^\s`.,;()]++)~i';
    /** A long text, wherever it is not within a comment, a name or a short text. */
    private const LONG = '~(?:/\*.*?\*/|(?:--\s|\#)[^\n]*+|`[^`]*+`|\'(?:[^\'\\\\]|\\\\.|\'\'){0,' . self::TEXT . '}+\'(?!\')|"(?:[^"\\\\]|\\\\.|""){0,'
        . self::TEXT . '}+"(?!"))(*SKIP)(*FAIL)|\'[^\'\\\\]*+(?:(?:\\\\.|\'\')[^\'\\\\]*+)*+\'|"[^"\\\\]*+(?:(?:\\\\.|"")[^"\\\\]*+)*+"~s';
    /** What WordPress keeps for itself: reading it says nothing about people. */
    private const OWN = ['options', 'terms', 'term_taxonomy', 'term_relationships', 'termmeta', 'sitemeta', 'site', 'blogs', 'blogmeta'];
    private const PLUGINS = ['actionscheduler_actions', 'actionscheduler_claims', 'actionscheduler_groups', 'actionscheduler_logs',
        'woocommerce_sessions'];
    /** WordPress's own capabilities about one object, with the table it is in. */
    private const OBJECTS = [
        'read_post' => 'posts', 'edit_post' => 'posts', 'delete_post' => 'posts', 'publish_post' => 'posts',
        'read_page' => 'posts', 'edit_page' => 'posts', 'delete_page' => 'posts',
        'add_post_meta' => 'posts', 'edit_post_meta' => 'posts', 'delete_post_meta' => 'posts',
        'edit_comment' => 'comments',
        'add_comment_meta' => 'comments', 'edit_comment_meta' => 'comments', 'delete_comment_meta' => 'comments',
        'edit_term' => 'terms', 'delete_term' => 'terms', 'assign_term' => 'terms',
        'add_term_meta' => 'terms', 'edit_term_meta' => 'terms', 'delete_term_meta' => 'terms',
        'edit_user' => 'users', 'delete_user' => 'users', 'remove_user' => 'users', 'promote_user' => 'users',
        'add_user_meta' => 'users', 'edit_user_meta' => 'users', 'delete_user_meta' => 'users',
    ];

    /** @var array<string,true> */
    private array $own = [];
    private ?string $prefix = null;
    /** Who is signed in now, 0 for nobody. */
    private int $user = 0;
    /** @var array{int,array<string,mixed>} the last person with their row */
    private array $known = [0, []];

    public function __construct(private readonly Client $client)
    {
    }

    /** What turns it off, or '' when it is on: `users`, `constant` or `server`. */
    public static function off(array $settings, Config $config, ?Client $client): string
    {
        return match (true) {
            !$settings['principal'] => 'users',
            defined('EMBER_ACCESS') && !filter_var(EMBER_ACCESS, FILTER_VALIDATE_BOOLEAN) => 'constant',
            !$config->access || extension_loaded('ember') || ($client && !method_exists($client, 'statement')) => 'server',
            default => '',
        };
    }

    public function register(Trace $trace): void
    {
        $trace->filter('user_has_cap', $this->claim(...), PHP_INT_MAX, 3);
    }

    /** The row of wp_users as WordPress loaded it, with what WordPress makes of the person here. */
    public function person(?\WP_User $user): void
    {
        $this->user = $user?->ID ?? 0;
        // Who they were when they came in counts: a request can give its own user another role.
        if ($user && $this->known[0] !== $user->ID) {
            $row = ['role' => array_values($user->roles)[0] ?? ''];
            if (is_multisite()) {
                // Where get_super_admins() finds them, without its query.
                $admins = $GLOBALS['super_admins'] ?? wp_cache_get(get_current_network_id() . ':site_admins', 'site-options');
                if (is_array($admins)) {
                    $row['super_admin'] = in_array($user->data->user_login ?? null, $admins, true);
                }
            }
            $row += (array) $user->data;
            unset($row['user_pass'], $row['user_activation_key']);
            $this->known = [$user->ID, $row];
        }
        \ember_set_person($user ? $this->known[1] : []);
    }

    /** What WordPress answered about the signed-in user, by the rule of WP_User::has_cap(). */
    private function claim($granted, $needed, $args): void
    {
        $name = $args[0] ?? null;
        if ($this->user === 0 || (int) ($args[1] ?? 0) !== $this->user || !is_string($name) || self::background()) {
            return;
        }
        $allowed = true;
        foreach ((array) $needed as $cap) {
            if ($cap !== 'exist' && ($cap === 'do_not_allow' || empty($granted[$cap]))) {
                $allowed = false;
                break;
            }
        }
        // Post types have their own names for these, such as edit_product.
        $table = isset($args[2]) ? self::OBJECTS[$GLOBALS['post_type_meta_caps'][$name] ?? $name] ?? null : null;
        \ember_claim($name, $allowed, $table === null ? '' : (string) $GLOBALS['wpdb']->$table);
    }

    /** Learn the names of the tables to skip while the site that a statement is about is the current one. */
    public function site(\wpdb $db): void
    {
        if ($this->prefix === $db->prefix) {
            return;
        }
        $this->prefix = $db->prefix;
        foreach (self::OWN as $table) {
            if (isset($db->$table)) {
                $this->own[$db->$table] = true;
            }
        }
        foreach (self::PLUGINS as $table) {
            $this->own[$db->prefix . $table] = true;
        }
    }

    /** The statement $db ran last, once it succeeded and before the next one starts. */
    public function statement(\wpdb $db): void
    {
        $sql = $db->last_query;
        if (self::background() || !preg_match(self::DEED, $sql, $m)) {
            return;
        }
        [$start, $before, $deed] = $m;
        $deed = strtolower($deed);
        if ($deed === 'select') {
            if (!preg_match(self::FROM, $sql, $m, 0, strlen($start)) || isset($this->own[$m[1]])) {
                return;
            }
            $count = (int) $db->num_rows;
            if ($count === 0) {
                return; // Nobody saw anything. WordPress asks for so much that is not there that these would fill all 64 places.
            }
            $rows = self::rows($db);
        } else {
            // wpdb itself does not see a write behind a comment.
            $dbh = trim($before) !== '' && $db->dbh instanceof \mysqli ? $db->dbh : null;
            $count = (int) ($dbh ? $dbh->affected_rows : $db->rows_affected);
            if ($count < 1) {
                return; // It changed nothing.
            }
            $id = $deed === 'insert' || $deed === 'replace' ? (int) ($dbh ? $dbh->insert_id : $db->insert_id) : 0;
            $rows = $id > 0 ? [['id' => $id]] : [];
        }
        if (strlen($sql) > self::TEXT) {
            // A post's text can be larger than all that a request may send.
            $sql = preg_replace(self::LONG, "'\u{2026}'", $sql) ?? $sql;
        }
        $this->client->statement($sql, [], $count, $rows, true);
    }

    /** @return array<object|array<string,mixed>> the first rows, with the columns the database gave */
    private static function rows(\wpdb $db): array
    {
        $rows = is_array($db->last_result) ? array_slice($db->last_result, 0, 12) : [];
        if (!$rows) {
            return [];
        }
        $result = $db->result;
        if ($result instanceof \mysqli_result) {
            if (count((array) $rows[0]) === $result->field_count && !isset($rows[0]->filter)) {
                return $rows;
            }
            $names = array_column($result->fetch_fields(), 'name');
        } else {
            try {
                $names = (array) $db->get_col_info(); // HyperDB frees the result, and has kept these.
            } catch (\Throwable) {
                $names = [];
            }
        }
        // WordPress adds `filter` to a post, and plugins can add more. Of two columns with one name only one is in the row, and
        // nothing says of which table.
        $columns = array_flip($names);
        return !$columns || count($columns) < count($names) ? []
            : array_map(static fn($row): array => array_intersect_key((array) $row, $columns), $rows);
    }

    /** With ALTERNATE_WP_CRON a visitor's request goes on as the cron run. */
    private static function background(): bool
    {
        return defined('DOING_CRON') && DOING_CRON;
    }
}
