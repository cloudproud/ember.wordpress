<?php

namespace Cloudproud\EmberWordPress;

final class WooCommerce
{
    private const PAGES = ['checkout' => '/checkout', 'cart' => '/cart', 'shop' => '/shop'];

    public static function register(Trace $trace): void
    {
        self::routes($trace);

        // Time the work between hooks, not the extensions on either side of it.
        foreach ([
            'calculate_totals' => 'woocommerce.cart.calculate_totals',
            'order_object_save' => 'woocommerce.order.save',
            'order_refund_object_save' => 'woocommerce.refund.save',
        ] as $operation => $name) {
            $trace->on("woocommerce_before_{$operation}", static fn () => $trace->begin($name, $name), PHP_INT_MAX);
            $trace->on("woocommerce_after_{$operation}", static fn () => $trace->end($name), PHP_INT_MIN);
        }

        // No hook arguments: orders, checkout forms and gateway contexts can all carry private data.
        foreach ([
            'woocommerce_add_to_cart' => 'woocommerce.cart.add',
            'woocommerce_cart_item_removed' => 'woocommerce.cart.remove',
            'woocommerce_cart_item_restored' => 'woocommerce.cart.restore',
            'woocommerce_after_cart_item_quantity_update' => 'woocommerce.cart.quantity',
            'woocommerce_cart_emptied' => 'woocommerce.cart.empty',
            'woocommerce_applied_coupon' => 'woocommerce.cart.coupon.apply',
            'woocommerce_removed_coupon' => 'woocommerce.cart.coupon.remove',
            'woocommerce_before_checkout_process' => 'woocommerce.checkout.start',
            'woocommerce_checkout_order_processed' => 'woocommerce.checkout.order_processed',
            'woocommerce_new_order' => 'woocommerce.order.create',
            'woocommerce_order_status_changed' => 'woocommerce.order.status_changed',
            'woocommerce_payment_complete' => 'woocommerce.payment.complete',
            'woocommerce_process_shop_order_meta' => 'woocommerce.admin.order.edit',
            'woocommerce_payment_gateway_enabled' => 'woocommerce.admin.gateway.enable',
            'woocommerce_create_refund' => 'woocommerce.refund.start',
            'woocommerce_order_refunded' => 'woocommerce.order.refunded',
            'woocommerce_refund_deleted' => 'woocommerce.refund.delete',
            'woocommerce_store_api_validate_add_to_cart' => 'woocommerce.store_api.cart.validate_add',
            'woocommerce_store_api_checkout_update_draft' => 'woocommerce.store_api.checkout.update_draft',
            'woocommerce_store_api_checkout_update_order_from_request' => 'woocommerce.store_api.checkout.update_order',
            'woocommerce_store_api_checkout_order_created' => 'woocommerce.store_api.checkout.order_created',
            'woocommerce_store_api_checkout_order_processed' => 'woocommerce.store_api.checkout.order_processed',
        ] as $hook => $name) {
            $trace->on($hook, static fn () => $trace->mark($name), PHP_INT_MIN);
        }
        $trace->on('woocommerce_checkout_order_exception', static fn () => $trace->mark('woocommerce.checkout.order_error', true));
        $trace->on('woocommerce_after_checkout_validation', static function ($data, $errors) use ($trace): void {
            if ($errors instanceof \WP_Error && $errors->has_errors()) {
                $trace->mark('woocommerce.checkout.validation_failed', true);
            }
        }, PHP_INT_MAX, 2);

        // Neither the Store API dispatch nor a successful classic redirect means funds settled.
        $trace->on(
            'woocommerce_rest_checkout_process_payment_with_context',
            static fn () => $trace->mark('woocommerce.store_api.payment.dispatch'),
            PHP_INT_MIN
        );
        $trace->filter('woocommerce_payment_successful_result', static fn () => $trace->mark('woocommerce.gateway.success_result'));
    }

    private static function routes(Trace $trace): void
    {
        // Observe IDs WooCommerce resolves itself. Calling is_cart(), is_checkout() or
        // is_shop() would run extension filters and could fetch uncached options.
        $pages = [];
        $blog = get_current_blog_id();
        foreach (self::PAGES as $page => $route) {
            $trace->filter("woocommerce_get_{$page}_page_id", static function ($id) use (&$pages, $route, $blog): void {
                if (get_current_blog_id() === $blog) {
                    $pages[$route] = (int) $id;
                }
            }, PHP_INT_MAX);
        }
        $trace->on('wp', static function () use ($trace, &$pages): void {
            global $post;
            if (!did_action('woocommerce_init')) {
                return;
            }
            if (is_singular('product')) {
                $trace->route('/product/{slug}');
            } elseif (is_post_type_archive('product')) {
                $trace->route('/shop');
            } elseif (is_page() && $post instanceof \WP_Post) {
                $content = $post->post_content;
                foreach (self::PAGES as $page => $route) {
                    if ($post->ID === ($pages[$route] ?? null)
                        || ($page !== 'shop' && self::hasPageContent($content, $page))
                    ) {
                        $trace->route($route);
                        return;
                    }
                }
            }
        }, 20);

        // Classic AJAX runs at template_redirect, often on the home URL.
        $trace->on('template_redirect', static function () use ($trace): void {
            $action = $_GET['wc-ajax'] ?? null;
            if (is_string($action) && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $action) && has_action("wc_ajax_$action")) {
                $trace->route("/wc-ajax:$action");
            }
        }, PHP_INT_MIN);
        foreach ([
            'wc_ajax_checkout' => '/checkout',
            'wc_ajax_update_order_review' => '/checkout',
            'wc_ajax_add_to_cart' => '/cart',
            'wc_ajax_remove_from_cart' => '/cart',
        ] as $hook => $route) {
            $trace->on($hook, static fn () => $trace->route($route), PHP_INT_MIN);
        }
    }

    private static function hasPageContent(string $content, string $page): bool
    {
        return has_block("woocommerce/{$page}", $content)
            || (str_contains($content, "[woocommerce_{$page}") && has_shortcode($content, "woocommerce_{$page}"));
    }
}
