<?php

declare(strict_types=1);

namespace Cloudproud\EmberWordPress;

use Ember\Span;

final class Outbound
{
    private const METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'CONNECT', 'TRACE'];

    public static function register(Trace $trace): void
    {
        // Filters may issue nested requests. Count starts without retaining arguments or URLs.
        $pending = 0;
        $trace->filter('http_request_args', static function () use (&$pending): void {
            ++$pending;
        }, PHP_INT_MAX);

        // A preempted call returns without http_api_debug. Only time calls that proceed.
        $trace->filter('pre_http_request', static function ($pre, array $args, $url) use ($trace, &$pending): void {
            if ($pending === 0) {
                return;
            }
            --$pending;
            if ($pre !== false) {
                return;
            }

            $method = $args['method'];
            $index = is_string($method) && strlen($method) <= 7
                ? array_search(strtoupper($method), self::METHODS, true)
                : false;
            $target = is_string($url) ? (wp_parse_url($url) ?: []) : [];
            $trace->begin('http', 'wordpress.http', Span::KIND_CLIENT, [
                'http.request.method' => $index === false ? '_OTHER' : self::METHODS[$index],
            ] + array_filter([
                'url.scheme' => strtolower($target['scheme'] ?? ''),
                'server.address' => trim($target['host'] ?? '', '[]'),
                'server.port' => $target['port'] ?? null,
            ]));
        }, PHP_INT_MAX, 3);

        $trace->on('http_api_debug', static function ($response, $context) use ($trace): void {
            if ($context === 'response') {
                $trace->end('http', $response instanceof \WP_Error || ($response['response']['code'] ?? 0) >= 400);
            }
        }, PHP_INT_MIN, 2);
    }
}
