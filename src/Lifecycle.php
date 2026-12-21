<?php

declare(strict_types=1);

namespace Cloudproud\EmberWordPress;

final class Lifecycle
{
    private const ADMIN_PAGES = [
        'index.php', 'admin.php', 'admin-post.php', 'edit.php', 'post.php', 'post-new.php',
        'upload.php', 'users.php', 'user-edit.php', 'profile.php', 'plugins.php', 'plugin-install.php',
        'themes.php', 'update.php', 'update-core.php', 'options.php', 'options-general.php',
    ];

    private const REST_ROUTES = [
        '/wp/v2/posts', '/wp/v2/posts/{id}', '/wp/v2/pages', '/wp/v2/pages/{id}',
        '/wp/v2/media', '/wp/v2/media/{id}', '/wp/v2/comments', '/wp/v2/comments/{id}',
        '/wp/v2/users', '/wp/v2/users/{id}', '/wp/v2/users/me', '/wp/v2/search',
        '/wc/store/v1/products', '/wc/store/v1/products/{id}', '/wc/store/v1/products/collection-data',
        '/wc/store/v1/cart', '/wc/store/v1/cart/items', '/wc/store/v1/cart/add-item',
        '/wc/store/v1/cart/update-item', '/wc/store/v1/cart/remove-item', '/wc/store/v1/cart/coupons',
        '/wc/store/v1/cart/apply-coupon', '/wc/store/v1/cart/remove-coupon', '/wc/store/v1/cart/extensions',
        '/wc/store/v1/cart/select-shipping-rate', '/wc/store/v1/cart/update-customer',
        '/wc/store/v1/checkout', '/wc/store/v1/checkout/{id}', '/wc/store/v1/order/{id}', '/wc/store/v1/batch',
    ];

    public static function register(Trace $trace): void
    {
        $trace->begin('plugins', 'wordpress.plugins');
        $trace->on('plugins_loaded', static fn() => $trace->end('plugins'), PHP_INT_MAX);
        $trace->on('init', static fn() => $trace->begin('init', 'wordpress.init'), PHP_INT_MIN);
        $trace->on('wp_loaded', static fn() => $trace->end('init'), PHP_INT_MAX);

        // Internal REST dispatches (including nested ones) get spans, never a new root route.
        $trace->filter('rest_request_before_callbacks', static fn() => $trace->begin('rest', 'wordpress.rest.callback'), PHP_INT_MIN);
        $trace->filter('rest_request_after_callbacks', static function ($response) use ($trace): void {
            $trace->end('rest', $response instanceof \WP_Error
                || ($response instanceof \WP_HTTP_Response && $response->get_status() >= 400));
        }, PHP_INT_MAX);

        // Network plugins load before WordPress populates $pagenow in vars.php.
        $trace->on('plugins_loaded', static fn() => self::entry($trace), PHP_INT_MIN);
    }

    private static function entry(Trace $trace): void
    {
        // These entry points dispatch after wp_loaded and commonly exit without a matching end hook.
        if (defined('DOING_CRON') && DOING_CRON) {
            $trace->route('/wp-cron.php');
            $trace->on('wp_loaded', static fn() => $trace->begin('cron', 'wordpress.cron'), PHP_INT_MAX);
        } elseif (defined('DOING_AJAX') && DOING_AJAX) {
            $trace->route('/wp-admin/admin-ajax.php');
            $trace->on('wp_loaded', static fn() => $trace->begin('ajax', 'wordpress.ajax'), PHP_INT_MAX);
        } elseif (defined('WP_ADMIN') && WP_ADMIN) {
            $index = array_search($GLOBALS['pagenow'] ?? '', self::ADMIN_PAGES, true);
            $trace->route($index === false ? '/wp-admin/{page}' : '/wp-admin/' . self::ADMIN_PAGES[$index]);
            $trace->on('wp_loaded', static fn() => $trace->begin('admin', 'wordpress.admin'), PHP_INT_MAX);
        } elseif (($GLOBALS['pagenow'] ?? '') === 'wp-login.php') {
            $trace->route('/wp-login.php');
            $trace->on('wp_loaded', static fn() => $trace->begin('login', 'wordpress.login'), PHP_INT_MAX);
        } else {
            self::frontend($trace);
        }
    }

    private static function frontend(Trace $trace): void
    {
        // Core serves REST at priority 10 and exits, even on an authentication or routing error.
        $trace->on('parse_request', static function (\WP $wp) use ($trace): void {
            if (!empty($wp->query_vars['rest_route'])) {
                $trace->route(self::restRoute($wp->query_vars['rest_route']));
            }
        }, 9, 1);

        // WP::main calls query_posts between these hooks, independent of secondary WP_Query loops.
        $trace->on('parse_request', static fn() => $trace->begin('query', 'wordpress.main_query'), PHP_INT_MAX);
        $trace->filter('pre_handle_404', static fn() => $trace->end('query'), PHP_INT_MIN);
        $trace->on('wp', static function () use ($trace): void {
            $query = $GLOBALS['wp_the_query'];
            $trace->route(match (true) {
                $query->is_404 => '/404',
                $query->is_robots => '/robots.txt',
                $query->is_favicon => '/favicon.ico',
                $query->is_feed => '/feed',
                $query->is_search => '/search',
                $query->is_home => '/',
                $query->is_attachment => '/attachment/{slug}',
                $query->is_page => '/page/{slug}',
                $query->is_single => '/post/{slug}',
                $query->is_archive => '/archive',
                default => '/index.php',
            });
        }, 1);
        $trace->on('template_redirect', static fn() => $trace->begin('template', 'wordpress.template'), PHP_INT_MIN);
    }

    private static function restRoute(mixed $path): string
    {
        if (!is_string($path) || strlen($path) > 256) {
            return '/wp-json/{route}';
        }
        // WooCommerce registers its v1 Store API both with and without the version segment.
        $path = preg_replace(['~^/wc/store/(?!v1/)~', '~/[0-9]+\z~'], ['/wc/store/v1/', '/{id}'], strtolower(rtrim($path, '/')));
        $index = array_search($path, self::REST_ROUTES, true);
        return $index === false ? '/wp-json/{route}' : '/wp-json' . self::REST_ROUTES[$index];
    }
}
