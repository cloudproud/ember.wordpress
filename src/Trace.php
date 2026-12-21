<?php

namespace Cloudproud\EmberWordPress;

use Ember\Client;
use Ember\Span;
use Ember\Tracer;
use Throwable;

/** A bounded, flat invocation. No user-derived names or attributes enter this API. */
final class Trace
{
    private const LIMIT = 64;
    private Tracer $tracer;
    private Span $root;
    private int $count = 1;
    /** @var array<string,list<Span>> */
    private array $open = [];
    private bool $closed = false;

    public function __construct(Client $client)
    {
        $this->tracer = $client->tracer('cloudproud.ember.wordpress', '0.3.0');
        $method = strlen($_SERVER['REQUEST_METHOD']) <= 7 ? strtoupper($_SERVER['REQUEST_METHOD']) : '_OTHER';
        $methods = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'CONNECT', 'TRACE'];
        $this->root = $this->tracer->startSpan('wordpress.request', Span::KIND_SERVER, [
            'http.request.method' => in_array($method, $methods, true) ? $method : '_OTHER',
            'http.route' => '/index.php',
        ], null, isset($_SERVER['REQUEST_TIME_FLOAT']) ? (int) ($_SERVER['REQUEST_TIME_FLOAT'] * 1e9) : null);
        $this->on('shutdown', $this->finish(...), PHP_INT_MAX);
    }

    public function route(string $route): void
    {
        $this->root->setAttribute('http.route', $route);
    }

    public function begin(string $key, string $name, int $kind = Span::KIND_INTERNAL, array $attributes = []): void
    {
        if (!$this->closed && $this->count < self::LIMIT) {
            $this->open[$key][] = $this->tracer->startSpan($name, $kind, $attributes, $this->root);
            ++$this->count;
        }
    }

    public function end(string $key, bool $error = false): void
    {
        if (empty($this->open[$key])) {
            return;
        }
        $span = array_pop($this->open[$key]);
        if ($error) {
            $span->setStatus(Span::STATUS_ERROR);
        }
        $span->end();
    }

    public function mark(string $name, bool $error = false): void
    {
        if (!$this->closed && $this->count < self::LIMIT) {
            $this->begin('marker', $name);
            $this->end('marker', $error);
        }
    }

    private function finish(): void
    {
        $this->closed = true;
        $last = error_get_last();
        $fatal = $last && in_array($last['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true);
        foreach (array_keys($this->open) as $key) {
            while ($this->open[$key]) {
                $this->end($key, $fatal);
            }
        }
        $status = http_response_code() ?: 200;
        if ($fatal || $status >= 500) {
            $this->root->setStatus(Span::STATUS_ERROR);
        }
        $this->root->setAttribute('http.response.status_code', $status)->end();
        // The SDK owns shutdown, response size accounting, export and the END signal.
    }

    public function on(string $action, callable $fn, int $priority = 10, int $args = 0): void
    {
        add_action($action, static function (...$values) use ($fn): void {
            try {
                $fn(...$values);
            } catch (Throwable) {
                // Ignore only the observer's own failures, never exceptions from other hooks.
            }
        }, $priority, $args);
    }

    public function filter(string $hook, callable $observer, int $priority = 10, int $args = 1): void
    {
        add_filter($hook, static function ($value, ...$rest) use ($observer) {
            try {
                $observer($value, ...$rest);
            } catch (Throwable) {
                // WordPress must always get the original value back.
            }
            return $value;
        }, $priority, $args);
    }
}
