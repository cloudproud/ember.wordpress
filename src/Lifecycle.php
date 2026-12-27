<?php

declare(strict_types=1);

namespace Cloudproud\EmberWordPress;

final class Lifecycle
{
    private const REST_UNKNOWN = '/wp-json/{route}';

    private const ADMIN_PAGES = [
        'index.php', 'admin.php', 'admin-post.php', 'edit.php', 'post.php', 'post-new.php',
        'upload.php', 'users.php', 'user-edit.php', 'profile.php', 'plugins.php', 'plugin-install.php',
        'themes.php', 'update.php', 'update-core.php', 'options.php', 'options-general.php',
    ];

    // Entry scripts outside wp-admin that never reach the main query.
    private const SCRIPTS = [
        'xmlrpc.php', 'wp-comments-post.php', 'wp-trackback.php', 'wp-signup.php', 'wp-activate.php',
        'wp-mail.php', 'wp-links-opml.php',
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
            self::dispatched($trace, '/wp-admin/admin-ajax.php', 'wp_ajax_');
            $trace->on('wp_loaded', static fn() => $trace->begin('ajax', 'wordpress.ajax'), PHP_INT_MAX);
        } elseif (defined('WP_ADMIN') && WP_ADMIN) {
            $index = array_search($GLOBALS['pagenow'] ?? '', self::ADMIN_PAGES, true);
            $trace->route($index === false ? '/wp-admin/{page}' : '/wp-admin/' . self::ADMIN_PAGES[$index]);
            $trace->on('wp_loaded', static fn() => $trace->begin('admin', 'wordpress.admin'), PHP_INT_MAX);
            if (($GLOBALS['pagenow'] ?? '') === 'admin-post.php') {
                self::dispatched($trace, '/wp-admin/admin-post.php', 'admin_post_');
            }
        } elseif (in_array($GLOBALS['pagenow'] ?? '', self::SCRIPTS, true)) {
            $trace->route('/' . $GLOBALS['pagenow']);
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
            $path = $wp->query_vars['rest_route'] ?? '';
            if (!is_string($path) || $path === '') {
                return;
            }
            $trace->route(self::REST_UNKNOWN, true);
            $path = untrailingslashit($path) ?: '/';
            // Only the request itself names the route, not the dispatches its callback makes.
            $trace->filter('rest_request_before_callbacks', static function ($response, $handler, $request) use ($trace, &$path): void {
                if ($path !== null && $request->get_route() === $path) {
                    $path = null;
                    $trace->route(self::restRoute($request));
                }
            }, PHP_INT_MIN, 3);
        }, 9, 1);

        // WP::main calls query_posts between these hooks, independent of secondary WP_Query loops.
        $trace->on('parse_request', static fn() => $trace->begin('query', 'wordpress.main_query'), PHP_INT_MAX);
        $trace->filter('pre_handle_404', static fn() => $trace->end('query'), PHP_INT_MIN);
        $trace->on('wp', static function (\WP $wp) use ($trace): void {
            $query = $GLOBALS['wp_the_query'];
            // A missing post can match a rule of its own kind. With this error no rule matched, and a rule that takes any
            // path, as those of pages and top-level posts do, says as little.
            $missed = $query->is_404
                && (($wp->query_vars['error'] ?? '') === '404' || self::takesAny((string) $wp->matched_rule));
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
            }, $missed);
        }, 1, 1);
        $trace->on('template_redirect', static fn() => $trace->begin('template', 'wordpress.template'), PHP_INT_MIN);
    }

    private static function takesAny(string $rule): bool
    {
        $root = $GLOBALS['wp_rewrite']->root;
        return $rule !== '' && (preg_match("#^$rule#", "$root-") === 1 || preg_match("#^$rule#", "$root-/-") === 1);
    }

    /** Core exposes the route it matched only when permission is granted. Match again to name refused requests too. */
    private static function restRoute(\WP_REST_Request $request): string
    {
        $path = $request->get_route();
        $method = $request->get_method();
        $server = rest_get_server();
        $routes = [];
        foreach ($server->get_namespaces() as $namespace) {
            if (str_starts_with(trailingslashit(ltrim($path, '/')), $namespace)) {
                $routes = array_merge($routes, $server->get_routes($namespace));
            }
        }
        foreach ($routes ?: $server->get_routes() as $route => $handlers) {
            if (preg_match('@^' . $route . '$@i', $path)) {
                foreach ($handlers as $handler) {
                    if (!empty($handler['methods'][$method]) || ($method === 'HEAD' && !empty($handler['methods']['GET']))) {
                        return self::restTemplate($route) ?? self::REST_UNKNOWN;
                    }
                }
            }
        }
        return self::REST_UNKNOWN;
    }

    /** `/wp/v2/posts/(?P<id>[\d]+)` as `/wp-json/wp/v2/posts/{id}`; null for a pattern with no such form. */
    private static function restTemplate(string $route): ?string
    {
        // Balanced groups, skipping escapes and character classes. An unnamed group becomes {*}.
        $template = preg_replace_callback(
            '~(\((?:[^()\[\]\\\\]++|\\\\.|\[\^?\]?(?:[^\]\\\\]|\\\\.)*+\]|(?1))*+\))[?*+]?~',
            static fn(array $m) => preg_match('~^\(\?P?<(\w+)>~', $m[1], $name) ? '{' . $name[1] . '}' : '{*}',
            $route
        );
        $template = rtrim(str_replace(['\\-', '\\.', '\\/', '/?'], ['-', '.', '/', '/'], (string) $template), '/');
        // WooCommerce registers its v1 Store API both with and without the version segment.
        $template = '/wp-json' . preg_replace('~^/wc/store/(?!v1/)~', '/wc/store/v1/', $template);
        return preg_match('~^[A-Za-z0-9_./{}:*-]{1,128}$~D', $template) ? $template : null;
    }

    /** Append the action WordPress dispatched. An action no code registered never runs, so it names no route. */
    private static function dispatched(Trace $trace, string $route, string $hook): void
    {
        $trace->on('shutdown', static function () use ($trace, $route, $hook): void {
            $action = $_REQUEST['action'] ?? null;
            if (is_string($action) && preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $action)
                && (did_action($hook . $action) || did_action("{$hook}nopriv_{$action}"))) {
                $trace->route("$route:$action");
            }
        }, PHP_INT_MAX - 1);
    }
}
