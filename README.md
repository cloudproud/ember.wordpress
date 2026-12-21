# Ember for WordPress

Capture WordPress HTTP requests and correlate them with WordPress and WooCommerce spans in Ember. Requires
WordPress 6.8+ and 64-bit PHP 8.2+. The ZIP includes the PHP SDK and scheduled worker. On shared hosting
you can run without an agent, native library, FFI, Composer or a permanent background process.
Do not publish this private distribution to WordPress.org.

## Install

1. Download **[ember-wordpress.zip](https://github.com/cloudproud/ember.wordpress/releases/latest/download/ember-wordpress.zip)**
   and `SHA256SUMS` from the same release. Verify `sha256sum -c SHA256SUMS`. Do not use the GitHub source ZIP.
2. In **Plugins → Add Plugin → Upload Plugin**, install the ZIP. Before activating, set up the
   [scheduled PHP worker](#shared-hosting-scheduled-php-worker) or use a [host-managed sender](#host-managed-senders).
3. Activate the plugin to start capture.
   On multisite, network activation covers every site; **Settings → Ember** is per site. Use one service per
   PHP deployment, not per multisite blog. CLI commands are not traced by the plugin.
4. In **Settings → Ember**, choose instrumentation and **Test connection**. **Tools → Site Health** runs
   the same local check. A successful test means the local sender accepted a span, not that Ember stored it.
   Visit a page and check the service's recent requests and traces in Ember.
5. For updates, upload the next release ZIP and choose **Replace current with uploaded**. Deactivate to stop
   plugin instrumentation. Deletion removes the plugin options, not independent sensors or stored evidence.

### Shared hosting: scheduled PHP worker

For low-volume sites on a trusted account. You need private **local** storage outside the web root,
access to `wp-config.php`, and a hosting panel that can schedule PHP CLI commands with arguments.
Web PHP needs Sodium. CLI PHP also needs curl, OpenSSL, mbstring and ctype. The ZIP includes phpseclib for
PHP 8.2–8.4. Use the same dedicated account for PHP, preparation and scheduled jobs. Plugins and sites
running as that account are **not isolated**. Use a host-managed sender if you cannot trust them all.

1. In the hosting file manager, create an empty private directory with permissions `0700`. Put the
   service-scoped Ember connection key in a separate file with permissions `0600`. Keep both outside
   the web root and backups. Never paste the connection key into WordPress, job arguments or site options.
2. Run this once as a hosting-panel job. Replace the paths and `shop` (your Ember service node) throughout.
   Use the host’s PHP CLI path. Wait for `Queue ready.` and remove the one-time job.

   ```sh
   php /home/site/public_html/wp-content/plugins/ember-wordpress/vendor/bin/ember-php prepare /home/site/ember/queue /home/site/ember/shop.key shop
   ```

3. In `wp-config.php`, before WordPress loads, set **only the queue directory**. Use its absolute path,
   without symlinks or a trailing slash. The worker manages the queue public key.

   ```php
   define('EMBER_PHP_QUEUE', '/home/site/ember/queue');
   ```

4. Schedule this command every five minutes. It runs outside WordPress, even when nobody visits.
   Do not call it from a web request or a WordPress shutdown hook.

   ```sh
   php /home/site/public_html/wp-content/plugins/ember-wordpress/vendor/bin/ember-php drain /home/site/ember/queue /home/site/ember/shop.key shop
   ```

5. Activate and use **Settings → Ember → Test connection**. A local test queues a span, not a network
   request. Check the last batch acknowledgement after the next drain. The job reports `accepted`, `dropped`,
   `reason` and `lastSuccess` (Unix seconds). An empty queue needs no enrollment. An unavailable status
   can also mean the worker is busy. Check the job output if the timestamp stays missing or old during traffic.

Each HTTP event, trace export and database binding uses a separate encrypted slot. Requests never wait for
network delivery or a lock, but local file operations still cost time. Do not use network mounts.
Each run attempts up to 64 submissions or 1 MiB, not 64 page views. The 256-slot queue can use about
49 MiB. Full queues, contention and failed delivery can lose activity. Drains discard submissions older
than 15 minutes; ciphertext remains if scheduling stops. Delayed or split deliveries may miss live
database correlation. Use an agent or native sender for busy sites.

A configured queue never falls back to the socket on failure. For rotation, stop capture, drain the old
queue, prepare a new directory with the new key, update the path and scheduled job, then resume capture.
Deactivating or removing the plugin does not cancel external jobs or erase private storage. Before uninstall,
drain any wanted activity, remove the job and configuration, and retire the queue and credential separately.

### Host-managed senders

Existing clients and `ember.so` take precedence. System `php.ini` settings for a native sender, PHP queue
(`ember.php_queue`) or explicit agent socket also take precedence over `EMBER_PHP_QUEUE`. With no
transport configured the plugin uses the host agent. Check `ember.enabled` if capture is disabled.

- **Agent**: Ask the host to expose the service's **own** agent socket at `/run/ember/ember.sock`, or
  set `ember.socket` in `php.ini`. Do not share the directory with unrelated sites: writers submit as
  that service. Keep enrollment keys in the agent, not WordPress.
- **PHP extension**: configure the host's `ember.so` for socket or standalone delivery. The plugin exports
  spans through it and leaves HTTP events, PHP activity and database signals to the extension.
- **Existing client**: a prepended [PHP SDK](https://github.com/cloudproud/ember.php) owns request capture,
  delivery and shutdown. Use SDK 0.3.0. The plugin does not start a second request.
- **Standalone SDK**: only on an isolated, trusted server where the operator already allows PHP FFI. Install
  the matching native library outside the site and set `ember.native_library`, `ember.node` and
  `ember.key_file` in startup `php.ini`. Restart PHP. FFI grants scripts native code execution; do not enable
  it for untrusted plugins. Standalone failures never fall back to a socket.

## Coverage and privacy

Plugin-managed capture omits request body bytes. The SDK still captures request paths, query strings, headers,
client addresses, body size, response status and size. Authorization and Cookie values are replaced by their
lengths. Other headers and query strings can contain sensitive data. The local sender hashes identities and seals
evidence before upload; authorized investigations can reveal sealed evidence. Review the site's privacy obligations
before activation. A server-installed client or extension may capture bodies independently; configure
`ember.capture_limit=0` there if needed. No connection secrets are stored by this plugin.

The HTTP operation names the PHP entry script. A separate SERVER span uses a fixed route template such as
`/post/{slug}`, `/wp-json/wp/v2/posts/{id}`, `/wp-admin/admin-ajax.php` or `/checkout`. Unknown REST endpoints
share `/wp-json/{route}`. The plugin emits at most 64 spans including the root. Child spans cover plugin loading
after Ember starts, initialization, main query, template handling, REST callbacks, admin, AJAX and HTTP cron.
Outgoing WordPress HTTP API timing is optional; the plugin records the method, not URLs or payloads.
User association is off by default. When enabled it sets `wp:user:<numeric ID>` as principal without replacing
the operator's actor strategy. User IDs are shared across blogs in a multisite network.

Login results, password resets, account and role changes, publishing, plugin and theme changes, updates and
selected settings changes are fixed trace markers. WooCommerce adds product, cart, checkout and shop routes,
cart totals, order and refund saves, Store API, payment and refund activity. Gateway markers indicate workflow
steps, not provider latency or settlement. Span names are keyed in redacted traces. These are **not** an audit
log or a new sensor source. Framework hooks cannot attest to all runtime activity. A distinct `wordpress`
source would need its own accepted sensor mapping, shared vectors and detection rules; existing `http` and
`trace` support these workflows without a wire change.

The plugin misses early bootstrap, full-page cache hits that skip plugins, and PHP scripts outside WordPress.
It can signal the existing stock mysqli connection when the address is known, not custom drop-ins or later
reconnects. Actual SQL coverage requires a server-side database sensor. Use the PHP extension for runtime
activity including file writes and commands. No `SAVEQUERIES`, global hook interception or SQL logging.

## Build and test

On Linux with Git, Make, Docker Compose, PHP, Python 3, OpenSSL, curl, unzip and zip:

```sh
python3 -m venv data/venv
data/venv/bin/pip install -r tests/requirements.txt
make build                                      # dist/ember-wordpress.zip
make test PYTHON=data/venv/bin/python           # real WordPress, MariaDB and socket capture
make test PYTHON=data/venv/bin/python SENSOR=pure WP_IMAGE=wordpress:6.8-php8.2-apache
make test PYTHON=data/venv/bin/python SENSOR=pure EMBER_RECEIVER=/absolute/path/to/ember-receiver
make test PYTHON=data/venv/bin/python EXTRAS=1  # WooCommerce and WP Super Cache
make test PYTHON=data/venv/bin/python WP_IMAGE=wordpress:6.8-php8.2-apache MULTISITE=1
make test PYTHON=data/venv/bin/python WP_IMAGE=wordpress:php8.4-fpm SENSOR=prepend
make test PYTHON=data/venv/bin/python EMBER_SO=/absolute/path/to/compatible/ember.so
```

Tests install the ZIP into disposable containers, decode synthetic submissions, exercise transport failures and
compare warm request timings and PHP peak memory. They require a directly reachable local Docker bridge. The
extension must match the image's PHP ABI. `SENSOR=pure` tests offline delivery failure by default. Supply
Ember’s Linux `edge-native` example `ember-receiver` to verify signed HTTP, spans, bindings and the
acknowledgement in WordPress. Use `make lock` only when updating dependencies. Composer pins the public
SDK release and its worker dependencies in `composer.lock`. Push a matching `v` version tag to test and
release the ZIP and checksum in this private repository.
