# Ember for WordPress

Capture WordPress HTTP requests and correlate them with WordPress and WooCommerce spans in Ember. Requires
WordPress 6.8+, 64-bit PHP 8.2+ and a local Ember sender. This private distribution bundles the PHP SDK.
Do not publish the package or its SDK mirror to WordPress.org.

## Install

1. Ask the host to enroll an Ember service and expose its **own** agent socket directory to PHP at
   `/run/ember` (`ember.sock` inside). Use `ember.socket` in the server's `php.ini` for another location.
   Do not share the directory with unrelated sites: writers submit as that service. Keep enrollment keys in
   the agent, not WordPress. An existing `ember.so` or prepended Ember SDK can also supply the transport.
2. Download **[ember-wordpress.zip](https://github.com/cloudproud/ember.wordpress/releases/latest/download/ember-wordpress.zip)**
   and `SHA256SUMS` from the same release. Verify `sha256sum -c SHA256SUMS`. Do not use the GitHub source ZIP.
3. In **Plugins → Add Plugin → Upload Plugin**, install the ZIP and activate. Activation starts capture.
   On multisite, network activation covers every site; **Settings → Ember** is per site. Use one service per
   PHP deployment, not per multisite blog. CLI commands are not traced by the plugin.
4. In **Settings → Ember**, choose instrumentation and **Test connection**. **Tools → Site Health** runs
   the same local check. A successful test means the local sender accepted a span, not that Ember stored it.
   Visit a page and check the service's recent requests and traces in Ember.
5. For updates, upload the next release ZIP and choose **Replace current with uploaded**. Deactivate to stop
   plugin instrumentation. Deletion removes the plugin options, not independent sensors or stored evidence.

If delivery fails, verify socket directory access as the PHP worker, agent counters, service enrollment and
`ember.enabled`. A missing or full sender drops submissions without waiting for remote delivery. Do not put
a connection key, token, or native library in the plugin directory, site options or document root.

### Hosting options

- **Agent** (recommended): no native PHP code or Composer needed on the site.
- **PHP extension**: configure the host's `ember.so` for socket or standalone delivery. The plugin exports
  spans through it and leaves HTTP events, PHP activity and database signals to the extension.
- **Existing client**: a prepended [PHP SDK](https://github.com/cloudproud/ember.php) owns request capture,
  delivery and shutdown. Use a compatible 0.1.0 client. The plugin does not start a second request.
- **Standalone SDK**: only on an isolated, trusted server where the operator already allows PHP FFI. Install
  the matching native library outside the site and set `ember.native_library`, `ember.node` and
  `ember.key_file` in startup `php.ini`. Restart PHP. FFI grants scripts native code execution; do not enable
  it for untrusted plugins. Standalone failures never fall back to a socket.

**Shared hosting without any local sender is unsupported.** A ZIP can create spans but cannot use the current
SDK to deliver them on such a host. Ember requires local extraction, keyed hashing, evidence sealing and signed
enrollment and delivery. A direct WordPress HTTP POST does not provide these, and even a nonblocking HTTP call
can wait for DNS or connection setup. WP-Cron would require persisting sensitive telemetry before delivery.
The customer-run OTLP collector accepts only spans, not sensor readings. A host-provided agent socket is the
smallest supported deployment. A future pure-PHP sender would need a separate reviewed Ember producer, a safe
credential boundary and a bounded asynchronous runtime; this plugin neither spools nor forwards raw telemetry.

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
make test PYTHON=data/venv/bin/python EXTRAS=1  # WooCommerce and WP Super Cache
make test PYTHON=data/venv/bin/python WP_IMAGE=wordpress:6.8-php8.2-apache MULTISITE=1
make test PYTHON=data/venv/bin/python WP_IMAGE=wordpress:php8.4-fpm SENSOR=prepend
make test PYTHON=data/venv/bin/python EMBER_SO=/absolute/path/to/compatible/ember.so
```

Tests install the ZIP into disposable containers, decode synthetic submissions, exercise transport failures and
compare warm request timings and PHP peak memory. They require a directly reachable local Docker bridge. The
extension must match the image's PHP ABI. Use `make lock` only when updating dependencies. The private
`sdk-php/0.1.0` tag mirrors the exact upstream `cloudproud/ember.php` release commit pinned in the Makefile;
it is not a fork. Update that mirror, pin, Composer metadata and lock together. CI needs no cross-repository
secret. Push a matching `v` version tag to test and release the ZIP and checksum in this private repository.
