# Ember for WordPress

Capture WordPress HTTP requests and correlate them with WordPress and WooCommerce spans in Ember. Requires
WordPress 6.8+ and 64-bit PHP 8.2+. The ZIP includes the PHP SDK and scheduled worker. On shared hosting
you can run without an agent, native library, FFI, Composer or a permanent background process.
Do not publish this distribution to WordPress.org.

## Install

1. Download **[ember-wordpress.zip](https://github.com/cloudproud/ember.wordpress/releases/latest/download/ember-wordpress.zip)**
   and `SHA256SUMS` from the same release. Verify `sha256sum -c SHA256SUMS`. Do not use the GitHub source ZIP.
2. In **Plugins → Add Plugin → Upload Plugin**, install and activate the ZIP. On multisite, network
   activate it and open the main site's settings as a network administrator. One connection and one job
   serve the deployment. Capture preferences remain per site.
3. Open **Settings → Ember** over HTTPS. Enter the Ember service name and a connection key scoped to that
   service. Leave **WP-Cron (automatic)** selected and click **Connect**. Use an enrollment key, not a
   federated token file. Sites with a [host-managed sender](#host-managed-senders) can skip this step.
4. Visit a page. **Test connection** queues a local test span; it does not contact Ember. After the first
   scheduled run, look for a batch acknowledgement in **Settings → Ember** or **Tools → Site Health**.
   Confirm that requests and traces appear under the service in Ember. A prepared queue alone does not
   prove that the platform accepted the key.

### Automatic delivery on shared hosting

Use a trusted account with local storage and 64-bit PHP 8.2+ with Sodium, curl, OpenSSL, mbstring and
ctype. The ZIP includes phpseclib for PHP 8.2–8.4. No shell, hosting-panel job or `wp-config.php` edit is
needed on compatible hosts. The plugin checks requirements before accepting a key. HTTP setup is only
available for a local development environment.

The plugin creates a random `.ember-…` directory (0700) in the parent of the document root or the hosting
account's home directory, outside the web root. The key is a private file (0600) next to an encrypted
queue. WordPress stores only connection metadata, not the credential. Exclude the directory from backups.
If neither parent is safe and writable, ask the host to create a private local directory (0700) owned by
the PHP account and set `define('EMBER_PRIVATE_DIR', '/absolute/private/path');` in `wp-config.php`.
To deliver to a different edge API than the one in the connection key, set
`define('EMBER_API_URL', 'https://edge.example.com');` in `wp-config.php`. It follows the key URL's rules
(http or https; plain HTTP only for loopback) and applies to WP-Cron and the external scheduler command.
An invalid URL stops the worker; Site Health shows the edge API in use. Leave it unset to use the key's URL.
Never use an uploads directory or network filesystem. WP-Cron runs as WordPress: plugins and other sites
sharing the account can access its files. Use a host-managed agent instead on untrusted accounts.

WP-Cron schedules the first drain after 30 seconds, then every five minutes. It depends on visits that reach
WordPress. A separate cron request runs the worker, not the visitor's request. When using the managed
queue, the plugin skips the connection form and cron runs that only drain the queue. No credentials enter scheduled event arguments.
A quiet or fully cached site can miss the 15-minute delivery window. Site Health warns about disabled or
overdue cron, failed delivery, an aging backlog and queues at least three quarters full.

### Redact values

Values you name are replaced by `[redacted]` before the worker hashes, seals or sends anything. Set them in
`wp-config.php`:

| constant | value |
|---|---|
| `EMBER_REDACT` | rules, separated by commas or spaces |
| `EMBER_IDENTITY_KEY_FILE` | absolute path of a file with 32 to 1,024 bytes of secret text |

```php
define('EMBER_REDACT', 'query.*, !query.page, header.referer');
define('EMBER_IDENTITY_KEY_FILE', '/home/shop/ember-identity.key');
```

`!` keeps what a rule matches and the last matching rule wins. Values under secret names such as `password`, `token` or
`api_key` are left out of the sealed evidence without any rule. With an identity key, user IDs and client addresses
leave as keyed hashes that only you can recompute, and so do the hashes of [who may do what](#who-may-do-what); keep the file outside the web root and readable by PHP. The
[PHP SDK](https://github.com/cloudproud/ember.php#redact-values) describes the rules and the hashes in full.

The constants apply to WP-Cron, the external scheduler command and a standalone sender from `php.ini`. Copy the
displayed command again after you change them. A worker you set up yourself for `EMBER_PHP_QUEUE` takes them as
arguments. The host agent, `ember.so` and an existing client ignore them: set the rules there. Invalid settings stop
delivery, not the site: Site Health names them for WP-Cron, and an external job reports the `reason` `redaction`.

**When you update from a version before 0.8.0**, pages that do not exist appear under their path instead of `/404` or
`/index.php`. What the older version queued is still delivered. A worker you set up yourself for `EMBER_PHP_QUEUE` needs
SDK 0.10.0 first: an older one drops the new requests.

### External scheduler

Choose **External scheduler** under **Settings → Ember** when visits are infrequent, loopbacks are blocked
or alternate WP-Cron is in use. Save delivery and copy the displayed command into a hosting-panel job
every five minutes, as the same account that serves the site. Adjust the `php` executable if needed. The
plugin removes its recurring event; switching back to WP-Cron restores it. Delete the external job yourself
when switching back. An empty queue needs no enrollment. The worker reports `accepted`, `dropped`, `reason`
and `lastSuccess` (Unix seconds). If a check overlaps a drain, the acknowledgement may be temporarily unavailable.

Each HTTP event and trace export uses a separate encrypted slot. Requests never wait for
network delivery or a lock, but local file operations still cost time. Do not use network mounts.
Each run attempts up to 64 submissions, 1 MiB or about 3,000 spans, not 64 page views. The 256-slot queue can use about
49 MiB. Full queues, contention and failed delivery can lose activity. Drains discard submissions older
than 15 minutes; ciphertext remains if scheduling stops. Queued delivery does not link a database sensor's
statements to requests. Use an agent or native sender for that and for busy sites.

A configured queue never falls back to the socket on failure. Disabling instrumentation stops new captures
for that site, not delivery of pending data. Deactivation cancels the WordPress job and preserves setup
for reactivation. **Disconnect** or uninstall removes the plugin-managed key, queue and pending activity.
For rotation, let the old queue drain, disconnect, revoke the old key in Ember, then connect with a new one.
Remove any external job manually. Run uninstall with access to the same private directory as web PHP.

### Host-managed senders

Existing clients and `ember.so` take precedence. System `php.ini` settings for a native sender, PHP queue
(`ember.php_queue`) or explicit agent socket also take precedence over `EMBER_PHP_QUEUE`. With no
transport configured the plugin uses the host agent. Check `ember.enabled` if capture is disabled.

- **Existing PHP queue**: Keep `EMBER_PHP_QUEUE` or `ember.php_queue` and the external worker you already
  configured. The plugin never takes ownership of that queue or key. Follow the
  [PHP SDK instructions](https://github.com/cloudproud/ember.php/blob/v0.14.0/README.md#pure-php-delivery)
  for manual preparation and rotation. To switch, drain the old queue, stop its job and remove the host
  setting before connecting in WordPress.
- **Agent**: Ask the host to expose the service's **own** agent socket at `/run/ember/ember.sock`, or
  set `ember.socket` in `php.ini`. Do not share the directory with unrelated sites: writers submit as
  that service. Keep enrollment keys in the agent, not WordPress.
- **PHP extension**: configure the host's `ember.so` for socket or standalone delivery. The plugin exports
  spans through it and leaves HTTP events, PHP activity and database signals to the extension.
- **Existing client**: a prepended [PHP SDK](https://github.com/cloudproud/ember.php) owns request capture,
  delivery and shutdown. Use SDK 0.14.0. The plugin does not start a second request.
- **Standalone SDK**: only on an isolated, trusted server where the operator already allows PHP FFI. Install
  the matching native library outside the site and set `ember.native_library`, `ember.node` and
  `ember.key_file` in startup `php.ini`. Restart PHP. FFI grants scripts native code execution; do not enable
  it for untrusted plugins. Standalone failures never fall back to a socket.

## Coverage and privacy

Plugin-managed capture omits request body bytes. The SDK still captures request paths, query strings, headers,
client addresses, body size, response status and size. Authorization and Cookie values are replaced by their
lengths, and values under secret names are left out of the evidence. Other headers and query strings can contain
sensitive data: [redact](#redact-values) what must not leave the site. The local sender hashes identities and seals
evidence before upload; authorized investigations can reveal sealed evidence. Review the site's privacy obligations
before activation. A server-installed client or extension may capture bodies independently; configure
`ember.capture_limit=0` there if needed. No connection secrets are stored by this plugin.

The HTTP operation and its SERVER span share one route template, such as `/post/{slug}`,
`/wp-json/wp/v2/posts/{id}`, `/wp-admin/admin-ajax.php:heartbeat` or `/checkout`. REST templates come from the
registered route and AJAX and admin-post actions are named only when a handler ran. Unknown REST endpoints share
`/wp-json/{route}`. A 404 that matched no rewrite rule or REST route, or only a rule that takes any path, as those of
pages do, is reported as unmatched and goes by the path the client asked for: a scan shows as the paths it tries. An `ember.so`
without `ember_set_route` keeps naming the PHP entry script. The plugin emits at most 512 spans including the root,
the last 64 reserved for others than database spans. Child spans cover plugin loading after Ember starts, initialization, main query, template
handling, REST callbacks, admin, AJAX and each scheduled hook. `wp-cron.php` is an HTTP request. A
`wp cron event run` in WP-CLI is recorded as the background job `wp-cron`, without an HTTP event. Hooks go by name,
with long numbers and hashes in it replaced, never by arguments. Other WP-CLI commands are not recorded.
Outgoing WordPress HTTP API timing is optional; the plugin records the method, scheme, host and port, not
paths, queries or payloads.
Each request also says what the client's software shows of itself, so Ember finds a scanner that changes its address: its
user agent and the order of its header names, which Apache's PHP module and PHP-FPM behind Apache or nginx tell. A plugin
can add a pair with `ember_set_fingerprint('app.version', '1.2')`. If a proxy in front of the site passes the JA4 digest of the client's TLS
handshake, set `ember.ja4_header` to its header and `ember.trusted_proxies` to its network in `php.ini`. To send none of it, put
`fingerprint, header.user-agent` in [`EMBER_REDACT`](#redact-values). An event also holds how long the request took.
Each request names its signed-in user as `wp:user:<numeric ID>`, without replacing the operator's actor strategy. The sender
hashes it before upload. User IDs are shared across blogs in a multisite network. If you turn this off in **Settings → Ember**,
Ember cannot tell your users apart and does not compare [who may do what](#who-may-do-what).

Login results, password resets, account and role changes, publishing, plugin and theme changes, updates and
selected settings changes are fixed trace markers. WooCommerce adds product, cart, checkout and shop routes,
cart totals, order and refund saves, Store API, payment and refund activity. Gateway markers indicate workflow
steps, not provider latency or settlement. Ember reads the names of markers and hooks. These are **not** an audit
log or a new sensor source. Framework hooks cannot attest to all runtime activity. A distinct `wordpress`
source would need its own accepted sensor mapping, shared vectors and detection rules; existing `http` and
`trace` support these workflows without a wire change.

The plugin misses early bootstrap, full-page cache hits that skip plugins, and PHP scripts outside WordPress.
It can signal the existing stock mysqli connection when the address is known, not custom drop-ins or later
reconnects. Database spans carry the verb, outcome, server address and database name of statements through
`wpdb`. For statements up to 8 KiB, look for `db.query.template` in an investigation. It keeps identifiers
but replaces literals with `?`. Set `span.db.query.template` in your redaction rules to hide names too.
Successful reads and writes on the site's connection include the number of rows returned or affected, not
their contents. WordPress reports no duration. For the statements themselves, use a server-side database
sensor. Use the PHP extension for runtime activity including file writes and
commands. No `SAVEQUERIES`, global hook interception or SQL logging.

## Who may do what

Ember finds requests in which somebody reads or changes a record that is not theirs to touch, such as another customer's
order, or gives themselves another role. For that the plugin compares which records the database gave or changed in a request
with who asked. You do not have to do anything: it is on in a new installation.

**When you update from a version before 0.10.0**, a site keeps the settings it saved, and those leave the signed-in user out
unless you turned it on. To use this, open **Settings → Ember**, check **Name the signed-in user of each request and learn who
may do what**, and save. On a network, do this for each site. A site that never had settings of its own follows the new default,
which is on.

**What the plugin reads** in each HTTP request with a signed-in user:

- the user's row of `wp_users` as it was when they came in, with their role on this site and, on a network, whether they are a
  super admin. Never the password hash or the key of a password reset;
- each SQL statement of WordPress and its plugins with the values in it, how many rows it gave or changed, and the first 12
  rows. Of an insert, the new ID. The plugin runs no query and fetches no row of its own. At most 64 statements and 64 KiB count
  per request; of the statements at most 48 are reads, so that later changes still fit;
- each question WordPress or a plugin asked about the user's capabilities, such as `edit_post`, with the answer and the table
  of the post, comment, term or user it was about. At most 32 different ones count.

What WordPress reads for itself is skipped: options and transients, terms, the sites of a network, scheduled actions, WooCommerce
sessions and all of the signed-in user's own `usermeta`. Changes to them do count, because a visitor who changes a setting, or their own role in
`usermeta`, is what this is for. Changes that changed nothing are left out, and so are reads that gave nothing, unless they look for
something by the user's ID: that tells Ember that this user has none. Requests of visitors who are not signed in, WP-Cron and WP-CLI
send none of this.

A plugin that keeps a role, a membership or a company in tables of its own needs no setup. What your site looks up there by the user's
ID, Ember learns as something of that user.

**What stays on the host**: every value. The plugin passes them to the local agent, native library or, encrypted, the PHP queue,
where they are read and thrown away. The sealed event does not have them either. Texts of more than 64 characters never leave your
PHP process, and of the rows neither do shorter texts, amounts, times and values of columns with a [secret name](#redact-values). Other
values in the text of a statement do go to the agent on this host, also a short secret.

**What leaves the host**: names of tables, columns and capabilities, how many records, what a lookup by the user's ID asked for that
found nothing, the form of a value (such as a number, a word or a UUID), which columns match which columns of the user, and keyed hashes:

- the same for everybody: of record IDs, of single words such as `draft`, of the numbers -9 to 9 and of the user's own words, numbers
  and keys, such as the ID, the login name and the role;
- of every number above 0 and every key together with the user's ID. By it Ember sees that this user meets the same thing again, such as
  the company they belong to. For another user that thing has another hash.

You decide what is left out:

- **Leave out a column**: `define('EMBER_REDACT', 'access.wp_posts.post_status');`, or `access.who.user_login` for a column of the
  user. Use the table's full name, with its prefix. Of a record Ember then only sees whether there is a value, of the user
  nothing, and of a lookup only that it asked for one. With the host agent, set the rule there.
- **Switch it off**: `define('EMBER_ACCESS', false);` in `wp-config.php`. Requests still name the user. The setting for the
  signed-in user in **Settings → Ember** turns off both, and `ember.access=0` in `php.ini` does it for every site of the server.
  Site Health shows whether it is on.
- **Not observed**: what comes from an object cache instead of the database; statements before the plugin loads, through a
  connection a plugin opened itself or that skip `wpdb`; a statement after which a plugin calls `$wpdb->flush()`; and any service
  with `ember.so`. Statements that failed do not count. Of a statement that gives two columns the same name, as a join with
  `select *` does, the rows are left out. WordPress answers for a super admin without asking, so their capabilities do not show.
  A row counts as it was when the next statement ran, with what a plugin changed in it by then.

Database drop-ins that extend `wpdb` and use mysqli work too, such as HyperDB and LudicrousDB. This needs an Ember runtime with
access support in the host agent, native library or worker; an older one ignores it. Roles and companies in tables of their own need v0.11.0.
With the PHP queue, update the plugin after the platform: one with a runtime before v0.11.0 refuses what this version sends.

## Build and test

On Linux with Git, Make, Docker Compose, PHP, Python 3, OpenSSL, curl, unzip and zip:

```sh
python3 -m venv data/venv
data/venv/bin/pip install -r tests/requirements.txt
make build                                      # dist/ember-wordpress.zip
make lint                                       # composer.json and PHP syntax
make test PYTHON=data/venv/bin/python           # real WordPress, MariaDB and socket capture
make test PYTHON=data/venv/bin/python SENSOR=cron
make test PYTHON=data/venv/bin/python SENSOR=cron EMBER_RECEIVER=/absolute/path/to/ember-receiver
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
release the ZIP and checksum in this repository.
