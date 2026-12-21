<?php

namespace Cloudproud\EmberWordPress;

use Ember\Client;
use Ember\Config;
use Throwable;

/** A successful local enqueue is not a platform acknowledgement. */
final class Delivery
{
    private ?Client $client = null;
    private ?Trace $trace = null;
    private bool $preloaded = false;

    public function attach(Client $client, Trace $trace, bool $preloaded): void
    {
        $this->client = $client;
        $this->trace = $trace;
        $this->preloaded = $preloaded;
    }

    public function mode(): string
    {
        if (extension_loaded('ember')) {
            return __('Ember PHP extension', 'ember-wordpress');
        }
        if ($this->preloaded) {
            return __('Existing Ember PHP client', 'ember-wordpress');
        }
        $config = Config::fromIni();
        return $config->keyFile !== '' || $config->node !== ''
            ? __('Standalone native sender', 'ember-wordpress')
            : __('Host agent', 'ember-wordpress');
    }

    /** @return array{string,string,string} Site Health status, label and explanation. */
    public function status(bool $enabled, bool $probe): array
    {
        if (!$enabled) {
            return ['good', __('WordPress tracing is off', 'ember-wordpress'),
                __('Enable tracing in Settings → Ember to run a connection test. Server sensors run independently.', 'ember-wordpress')];
        }
        if (!$this->client) {
            return ['recommended', __('Ember could not start tracing', 'ember-wordpress'),
                __('Check that PHP has Ember enabled and that the installed SDK is compatible.', 'ember-wordpress')];
        }
        try {
            $stats = Client::stats();
            if ($probe) {
                // Exercise the configured transport, including the extension. Never send a network probe.
                $this->trace->mark('wordpress.connection.test');
                $this->client->flush();
                $after = Client::stats();
                if ($after['sent'] > $stats['sent'] && $after['dropped'] === $stats['dropped'] && $after['spans_dropped'] === $stats['spans_dropped']) {
                    return ['good', __('Ember accepted a test span locally', 'ember-wordpress'),
                        __('Check the service in Ember to confirm platform delivery.', 'ember-wordpress')];
                }
            } elseif (!$stats['dropped'] && !$stats['spans_dropped']) {
                return ['good', __('WordPress tracing is active', 'ember-wordpress'),
                    __('Test the local sender, then check the service in Ember to confirm receipt.', 'ember-wordpress')];
            }
        } catch (Throwable) {
            // No diagnostics about credentials, paths or captured activity in the dashboard.
        }
        return ['recommended', __('Ember could not confirm local delivery', 'ember-wordpress'),
            __('Check the agent socket and permissions, or the standalone sender configuration in php.ini. WordPress continues serving requests.', 'ember-wordpress')];
    }
}
