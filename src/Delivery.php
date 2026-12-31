<?php

namespace Cloudproud\EmberWordPress;

use Ember\Client;
use Ember\Config;
use Ember\Pure\Worker;
use Throwable;

/** A successful local enqueue is not a platform acknowledgement. */
final class Delivery
{
    private ?Client $client = null;
    private ?Trace $trace = null;
    private bool $preloaded = false;
    private ?string $queue = null;
    private string $accessOff = '';

    public function __construct(public readonly bool $host, public readonly ?array $connection)
    {
    }

    /** Only the plugin-owned client may opt in, and never over a host-selected transport. */
    public function configure(Config $config): bool
    {
        if (!$config->enabled || extension_loaded('ember') || $config->keyFile !== '' || $config->node !== '') {
            return true;
        }
        if (!$this->host && $this->connection) {
            $config->phpQueue = Storage::queue($this->connection['id']);
        }
        if ($config->phpQueue !== '') {
            $this->queue = $config->phpQueue;
        } elseif (defined('EMBER_PHP_QUEUE') && (string) get_cfg_var('ember.socket') === '') {
            $this->queue = is_string(EMBER_PHP_QUEUE) ? EMBER_PHP_QUEUE : '';
            if (!str_starts_with($this->queue, '/')) {
                return false; // An explicit but invalid queue must not fall through to the agent.
            }
            $config->phpQueue = $this->queue;
        }
        return true;
    }

    /** @param string $accessOff {@see Access::off()} */
    public function attach(Client $client, Trace $trace, bool $preloaded, string $accessOff): void
    {
        $this->client = $client;
        $this->trace = $trace;
        $this->preloaded = $preloaded;
        $this->accessOff = $accessOff;
    }

    public function mode(): string
    {
        if (extension_loaded('ember')) {
            return __('Ember PHP extension', 'ember-wordpress');
        }
        if ($this->preloaded) {
            return __('Existing Ember PHP client', 'ember-wordpress');
        }
        if (!$this->host && $this->connection) {
            return $this->connection['scheduler'] === 'wp' ? __('WP-Cron', 'ember-wordpress')
                : __('External scheduler', 'ember-wordpress');
        }
        return match ($this->client?->backend()) {
            'native' => __('Standalone native sender', 'ember-wordpress'),
            'agent' => __('Host agent', 'ember-wordpress'),
            'php' => __('Scheduled PHP worker', 'ember-wordpress'),
            default => $this->queue !== null ? __('Scheduled PHP worker', 'ember-wordpress') : __('Ember', 'ember-wordpress'),
        };
    }

    /** @return array{string,string,string} Site Health status, label and explanation. */
    public function status(bool $enabled, bool $probe): array
    {
        [$status, $label, $message] = $this->check($enabled, $probe);
        if (!$this->host && $this->connection) {
            $url = Connection::apiUrl();
            $message .= ' ' . ($url !== ''
                /* translators: %s: edge API URL from EMBER_API_URL. */
                ? sprintf(__('Delivery uses the edge API at %s (EMBER_API_URL).', 'ember-wordpress'), $url)
                : __('Delivery uses the edge API in the connection key.', 'ember-wordpress'));
        }
        if ($this->client) {
            $message .= ' ' . match ($this->accessOff) {
                '' => __('Ember compares who is signed in with the records a request reads and changes.', 'ember-wordpress'),
                'users' => __('Ember does not compare who may do what, because the setting that names the signed-in user is off.', 'ember-wordpress'),
                'constant' => __('Ember does not compare who may do what, because wp-config.php turns it off (EMBER_ACCESS).', 'ember-wordpress'),
                default => __('Ember does not compare who may do what: the Ember software on this server does not support it or has it off.', 'ember-wordpress'),
            };
        }
        return [$status, $label, $message];
    }

    private function check(bool $enabled, bool $probe): array
    {
        if (!$enabled) {
            return ['good', __('WordPress tracing is off', 'ember-wordpress'),
                __('Enable tracing in Settings → Ember to run a connection test. Server sensors run independently.', 'ember-wordpress')];
        }
        if (!$this->client) {
            if (!$this->host && $this->connection) {
                return ['recommended', __('Private storage is unavailable', 'ember-wordpress'),
                    __('Check directory ownership and access. Ember has stopped capturing rather than switching senders.', 'ember-wordpress')];
            }
            if ($this->queue !== null) {
                return ['recommended', __('The PHP queue is not configured correctly', 'ember-wordpress'),
                    __('Set EMBER_PHP_QUEUE to the absolute path of the prepared private directory.', 'ember-wordpress')];
            }
            return ['recommended', __('Ember could not start tracing', 'ember-wordpress'),
                __('Check that PHP has Ember enabled and that the installed SDK is compatible.', 'ember-wordpress')];
        }
        try {
            if ($this->queue !== null && !extension_loaded('sodium')) {
                return ['recommended', __('The PHP queue needs Sodium', 'ember-wordpress'),
                    __('Ask your host to enable the Sodium extension for the PHP version serving WordPress.', 'ember-wordpress')];
            }
            $stats = Client::stats();
            if ($probe) {
                // Exercise the configured transport, including the extension. Never send a network probe.
                $this->trace->mark('wordpress.connection.test');
                $this->client->flush();
                $after = Client::stats();
                if ($after['sent'] > $stats['sent'] && $after['dropped'] === $stats['dropped'] && $after['spans_dropped'] === $stats['spans_dropped']) {
                    if ($this->queue !== null) {
                        return $this->queueStatus(true);
                    }
                    return ['good', __('Ember accepted a test span locally', 'ember-wordpress'),
                        __('Check the service in Ember to confirm platform delivery.', 'ember-wordpress')];
                }
            } elseif (!$stats['dropped'] && !$stats['spans_dropped']
                && ($this->queue === null || is_readable($this->queue . '/public'))) { // an unprepared queue takes nothing
                if ($this->queue !== null) {
                    return $this->queueStatus(false);
                }
                return ['good', __('WordPress tracing is active', 'ember-wordpress'),
                    __('Test the local sender, then check the service in Ember to confirm receipt.', 'ember-wordpress')];
            }
        } catch (Throwable) {
            // No diagnostics about credentials, paths or captured activity in the dashboard.
        }
        if ($this->queue !== null) {
            $warning = !$this->host && $this->connection && extension_loaded('sodium')
                ? Scheduler::warning($this->queue, $this->connection['scheduler']) : '';
            return ['recommended', __('Ember could not queue activity', 'ember-wordpress'),
                trim(__('Check the private directory, its owner and permissions (0700). If the queue is full, check the scheduled job.', 'ember-wordpress') . ' ' . $warning)];
        }
        return ['recommended', __('Ember could not confirm local delivery', 'ember-wordpress'),
            __('Check the agent socket and permissions, or the standalone sender configuration in php.ini. WordPress continues serving requests.', 'ember-wordpress')];
    }

    private function queueStatus(bool $probe): array
    {
        $label = $probe ? __('Ember queued a test span locally', 'ember-wordpress')
            : __('WordPress tracing is active', 'ember-wordpress');
        $last = Worker::lastSuccess($this->queue);
        $warning = !$this->host && $this->connection ? Scheduler::warning($this->queue, $this->connection['scheduler']) : '';
        if ($last === null) {
            return ['recommended', $label, trim(__('No delivery confirmation is available. Check again after the next scheduled run.', 'ember-wordpress') . ' ' . $warning)];
        }
        $message = sprintf(
            /* translators: %s: date and time in the site timezone. */
            __('Ember last acknowledged a batch on %s. New activity waits for the next scheduled drain.', 'ember-wordpress'),
            wp_date('Y-m-d H:i:s T', $last)
        );
        if ($warning !== '') {
            return ['recommended', $label, $message . ' ' . $warning];
        }
        if (time() - $last > 15 * MINUTE_IN_SECONDS) {
            $message .= ' ' . __('If the site has had traffic since then, check the scheduled job.', 'ember-wordpress');
            return ['recommended', $label, $message];
        }
        return ['good', $label, $message];
    }
}
