<?php

namespace Cloudproud\EmberWordPress;

use Ember\Client;
use Ember\Span;
use Ember\Tracer;
use Throwable;

/** A bounded, flat invocation. No user-derived names or attributes enter this API. */
final class Trace
{
    private const LIMIT = 512; // Database spans and the root included.
    private const RESERVED = 64; // Never for database spans: one checkout runs hundreds before its last markers.
    private Tracer $tracer;
    private Span $root;
    private int $count = 1;
    /** @var array<string,list<Span>> */
    private array $open = [];
    private bool $closed = false;
    private bool $missed = false;

    /** @param ?string $job the name of a background run, null for an HTTP request */
    public function __construct(Client $client, private readonly ?string $job = null)
    {
        $this->tracer = $client->tracer('cloudproud.ember.wordpress', '0.5.0');
        $this->on('shutdown', $this->finish(...), PHP_INT_MAX);
        if ($job !== null) {
            $this->root = $this->tracer->startSpan('wordpress.job', Span::KIND_INTERNAL, ['ember.job' => $job]);
            return;
        }
        $method = strlen($_SERVER['REQUEST_METHOD']) <= 7 ? strtoupper($_SERVER['REQUEST_METHOD']) : '_OTHER';
        $methods = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'CONNECT', 'TRACE'];
        $this->root = $this->tracer->startSpan('wordpress.request', Span::KIND_SERVER, [
            'http.request.method' => in_array($method, $methods, true) ? $method : '_OTHER',
            'http.route' => '/index.php',
        ], null, isset($_SERVER['REQUEST_TIME_FLOAT']) ? (int) ($_SERVER['REQUEST_TIME_FLOAT'] * 1e9) : null);
    }

    /** Name the HTTP event and its trace alike. $missed: no route matches, unless the response says otherwise. */
    public function route(string $route, bool $missed = false): void
    {
        if ($this->job !== null) {
            return;
        }
        $this->missed = $missed;
        $this->root->setAttribute('http.route', $route);
        // Absent from older extensions, which keep naming the script.
        if (function_exists('ember_set_route')) {
            \ember_set_route($route);
        }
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

    public function acceptsStatement(): bool
    {
        return !$this->closed && $this->count < self::LIMIT - self::RESERVED;
    }

    /** A finished statement. WordPress does not report its duration. */
    public function statement(array $attributes, int $time, bool $error): void
    {
        if ($this->acceptsStatement()) {
            ++$this->count;
            $span = $this->tracer->startSpan('wordpress.db', Span::KIND_CLIENT, $attributes, $this->root, $time);
            if ($error) {
                $span->setStatus(Span::STATUS_ERROR);
            }
            $span->end($time);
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
        if ($this->job !== null) {
            if ($fatal) {
                $this->root->setStatus(Span::STATUS_ERROR);
            }
            $this->root->end();
            return;
        }
        $status = http_response_code() ?: 200;
        if ($this->missed && ($status === 404 || $status === 405) && function_exists('ember_set_route')) {
            \ember_set_route('');
        }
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
