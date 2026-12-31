<?php
/** Loaded only inside the disposable WordPress integration site. */

defined('ABSPATH') || exit;

add_action('rest_api_init', static function (): void {
    // A closed endpoint: core never reports the matched route of a refused request.
    register_rest_route('fixture/v1', '/items/(?P<item>[\\w()-]+)(?:/(?P<part>[a-z]+))?', [
        'methods' => 'GET', 'callback' => '__return_true', 'permission_callback' => '__return_false',
    ]);
});
foreach (['fixture_sync', 'fixture_export_48213'] as $hook) {
    add_action($hook, static function (): void {
        $GLOBALS['wpdb']->query('DELETE FROM ' . $GLOBALS['wpdb']->options . " WHERE option_name = 'private-example'");
    });
}
add_action('wp_ajax_nopriv_fixture_refresh', static function (): void {
    wp_send_json_success();
});

add_action('wp_loaded', static function (): void {
    $scenario = $_GET['fixture'] ?? '';
    if ($scenario === 'baseline') {
        header('Content-Type: text/plain');
        header('X-Example: unchanged');
        status_header(202);
        echo 'WordPress response';
        exit;
    }
    if ($scenario === 'failure') {
        status_header(503);
        exit('Unavailable');
    }
    if ($scenario === 'nested') {
        wp_remote_get('http://web/probe.txt', ['timeout' => 3]);
        add_filter('pre_http_request', static fn () => new WP_Error('short_circuit'));
        wp_remote_get('http://web/not-sent');
        exit('done');
    }
    if ($scenario === 'limit') {
        for ($i = 0; $i < 600; ++$i) {
            do_action('wp_login_failed', 'not_a_user', new WP_Error('invalid_username'));
        }
        exit('done');
    }
    if ($scenario === 'schedule') {
        foreach (['fixture_sync', 'fixture_export_48213'] as $hook) {
            wp_schedule_single_event(time() - 1, $hook, ['private-example']);
        }
        exit('done');
    }
    if ($scenario === 'loop') {
        for ($i = 0; $i < 600; ++$i) {
            $GLOBALS['wpdb']->query('SELECT 1');
        }
        exit('done');
    }
    if ($scenario === 'queries') {
        global $wpdb;
        $wpdb->suppress_errors();
        for ($i = 0; $i < 40; ++$i) {
            $wpdb->query('SELECT 1');
        }
        $wpdb->query("SELECT 'private-example' AS label /* private-example */ WHERE 1 = 0");
        $wpdb->query("DELETE FROM {$wpdb->options} WHERE 1 = 0");
        $wpdb->query("INSERT INTO missing (name) VALUES ('private-example')");
        $other = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $other->query('DELETE FROM missing_elsewhere');
        exit('done');
    }
    if ($scenario === 'access') {
        global $wpdb;
        define('SAVEQUERIES', true);
        $wpdb->suppress_errors();
        $first = "SELECT ID, post_author, post_title FROM {$wpdb->posts} WHERE ID = 1";
        foreach ([OBJECT, OBJECT_K, ARRAY_A, ARRAY_N] as $form) {
            $wpdb->get_results($first . " /* $form */", $form);
        }
        $wpdb->get_row($first . ' /* row */')->post_title = 'changed';
        $wpdb->get_var("SELECT COUNT(*) AS posts FROM {$wpdb->posts} WHERE post_author = 1");
        $wpdb->get_col("SELECT umeta_id FROM {$wpdb->usermeta} LIMIT 20");
        // WordPress marks a row it made a post of.
        sanitize_post($wpdb->get_row("SELECT * FROM {$wpdb->posts} WHERE ID = 1"), 'raw');
        $wpdb->get_results("SELECT * FROM {$wpdb->posts} p JOIN {$wpdb->users} u ON u.ID = p.post_author WHERE p.ID = 1");

        // Their own preferences, somebody else's, and a question about their own.
        $wpdb->get_results("SELECT meta_key AS mine FROM {$wpdb->usermeta} WHERE user_id = 2 ORDER BY umeta_id");
        $wpdb->get_results("SELECT meta_key, meta_value FROM {$wpdb->usermeta} WHERE user_id IN (1) ORDER BY umeta_id ASC");
        $wpdb->get_results("SELECT meta_key FROM {$wpdb->usermeta} WHERE user_id = 2 OR user_id = 1");

        // What WordPress keeps for itself: read, then changed.
        $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'blogname'");
        get_transient('fixture_missing');
        $wpdb->get_results("SELECT * FROM `{$wpdb->terms}` t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id");
        $wpdb->get_var("SELECT ID FROM {$wpdb->posts} WHERE ID = 0");
        $wpdb->get_var("SELECT ID FROM {$wpdb->posts} WHERE ID = 0 AND menu_order = 21");
        $wpdb->get_results($wpdb->prepare("SELECT comment_ID AS none FROM {$wpdb->comments} WHERE user_id = %s", 2));
        $wpdb->get_var("SELECT session_value FROM {$wpdb->prefix}woocommerce_sessions");
        $wpdb->get_var('SELECT FOUND_ROWS()');
        update_option('fixture_seen', (string) hrtime(true));

        $long = str_repeat("It's a private-example \\ ", 4000);
        $wpdb->insert($wpdb->postmeta, ['post_id' => 1, 'meta_key' => 'fixture', 'meta_value' => $long]);
        $id = $wpdb->insert_id;
        $wpdb->update($wpdb->postmeta, ['meta_value' => 'draft'], ['meta_id' => $id]);
        $wpdb->get_var("SELECT '12.50' AS amount FROM {$wpdb->postmeta} WHERE meta_id = $id");
        $wpdb->update($wpdb->postmeta, ['meta_value' => 'draft'], ['meta_id' => $id]); // changes nothing
        $wpdb->replace($wpdb->postmeta, ['meta_id' => $id, 'post_id' => 1, 'meta_key' => 'fixture', 'meta_value' => 'final']);
        $wpdb->query("/* fixture */ UPDATE {$wpdb->postmeta} SET meta_value = 'open' WHERE meta_id = $id");
        $wpdb->delete($wpdb->postmeta, ['meta_id' => $id]);

        // Before a text that is not ASCII wpdb first asks for the table's columns.
        $wpdb->query("SELECT comment_ID FROM {$wpdb->comments} WHERE comment_author <> 'caf\u{e9}'");
        $wpdb->query('INSERT INTO missing (name) VALUES (1)');
        $changed = static fn ($sql) => str_replace('LIMIT 7', 'LIMIT 2', $sql);
        add_filter('query', $changed, PHP_INT_MAX);
        $wpdb->get_col("SELECT umeta_id FROM {$wpdb->usermeta} LIMIT 7");
        remove_filter('query', $changed, PHP_INT_MAX);
        $other = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $other->get_results("SELECT comment_ID AS elsewhere FROM {$wpdb->comments}");
        $wpdb->query("SELECT comment_ID AS flushed FROM {$wpdb->comments}");
        $wpdb->flush();

        current_user_can('edit_posts');
        current_user_can('edit_post', 1);
        current_user_can('edit_post', 1);
        current_user_can('read_post', 1);
        current_user_can('edit_user', get_current_user_id());
        current_user_can('edit_comment', 1);
        user_can(1, 'activate_plugins');
        exit(count($wpdb->queries) > 20 ? 'done' : 'failed');
    }
    if ($scenario === 'with') {
        global $wpdb;
        exit((string) count($wpdb->get_results("WITH known AS (SELECT ID, user_pass AS user_nicename FROM {$wpdb->users} WHERE ID = 2) SELECT * FROM known")));
    }
    if ($scenario === 'observed') {
        // What the producer in PHP makes of what was sent: the names of the person's columns.
        $observe = new Ember\Pure\Access(new Ember\Pure\Hashes(str_repeat('k', 32)), new Ember\Pure\Redaction());
        exit(bin2hex($observe->observe(24, base64_decode($_POST['access']))));
    }
    if ($scenario === 'promote') {
        // The hole this is for: a form that takes the role too.
        wp_update_user(['ID' => get_current_user_id(), 'role' => sanitize_key($_POST['role'])]);
        exit('done');
    }
    if ($scenario === 'bench') {
        exit((string) memory_get_peak_usage());
    }
    if ($scenario === 'nonce' && is_user_logged_in()) {
        exit(wp_create_nonce($_GET['action'] ?? 'fixture'));
    }
    if ($scenario !== 'commerce' || !current_user_can('manage_options')) {
        return;
    }
    check_admin_referer('fixture');
    $product = wc_get_product((int) get_option('fixture_product'));
    $order = wc_create_order();
    $order->add_product($product, 1);
    $order->calculate_totals();
    $order->payment_complete();
    $refund = wc_create_refund(['order_id' => $order->get_id(), 'amount' => 1, 'refund_payment' => false]);
    exit($refund instanceof WC_Order_Refund ? 'refunded' : 'failed');
}, PHP_INT_MAX);
