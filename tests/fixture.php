<?php
/** Loaded only inside the disposable WordPress integration site. */

defined('ABSPATH') || exit;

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
        for ($i = 0; $i < 200; ++$i) {
            do_action('wp_login_failed', 'not_a_user', new WP_Error('invalid_username'));
        }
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
