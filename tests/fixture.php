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
    if ($scenario === 'bench') {
        exit((string) memory_get_peak_usage());
    }
    if ($scenario === 'nonce' && current_user_can('manage_options')) {
        exit(wp_create_nonce('fixture'));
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
