#!/usr/bin/env bash
set -euo pipefail
export WP_IMAGE=${WP_IMAGE:-wordpress:php8.3-apache}
export COMPOSE_PROJECT_NAME=emberwp${BASHPID}
export RUN_DIR="$(mktemp -d "$PWD/data/run.XXXXXXXX")"
chmod 755 "$RUN_DIR"
export DB_PASSWORD=$(openssl rand -hex 18)
export WP_PASSWORD=$(openssl rand -hex 18)
compose=(docker compose -f tests/compose.yml)
cleanup() {
    if [[ ${KEEP_SITE:-0} == 1 ]]; then
        (umask 077; declare -p COMPOSE_PROJECT_NAME RUN_DIR DB_PASSWORD WP_PASSWORD WP_IMAGE URL > data/site.env)
        return
    fi
    "${compose[@]}" down -v --remove-orphans >/dev/null
    rm -rf "$RUN_DIR"
}
trap cleanup EXIT
printf '%s\n' 'display_errors=On' 'error_reporting=E_ALL' 'memory_limit=512M' 'ember.capture_limit=0' > "$RUN_DIR/test.ini"
if [[ -n ${EMBER_SO:-} ]]; then
    cp "$EMBER_SO" "$RUN_DIR/ember.so"
    printf '%s\n' 'extension=/run/ember/ember.so' 'opcache.enable=0' >> "$RUN_DIR/test.ini"
    export SENSOR=extension
elif [[ ${SENSOR:-} == prepend ]]; then
    cp -r vendor/cloudproud/ember.php "$RUN_DIR/sdk"
    echo 'auto_prepend_file=/run/ember/sdk/bootstrap.php' >> "$RUN_DIR/test.ini"
else
    # Exercise the plugin default, not an operator-provided capture limit.
    sed -i '/ember.capture_limit/d' "$RUN_DIR/test.ini"
fi
{
    echo 'server { listen 80; root /var/www/html; location = /probe.txt { return 200 "ok"; }'
    if [[ $WP_IMAGE == *fpm* ]]; then
        echo 'index index.php; location / { try_files $uri $uri/ /index.php?$args; }
          location ~ \.php$ { include fastcgi_params; fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name; fastcgi_pass wp:9000; }'
    else
        echo 'location / { proxy_set_header Host $host; proxy_pass http://wp:80; }'
    fi
    echo '}'
} > "$RUN_DIR/default.conf"
"${compose[@]}" up -d --wait --wait-timeout 60 web
export URL="http://$(docker inspect --format '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$("${compose[@]}" ps -q web)")"
wp() { "${compose[@]}" run -T --rm --no-deps cli "$@"; }
install=install
activate=--activate
if [[ ${MULTISITE:-0} == 1 ]]; then install=multisite-install; activate=--activate-network; fi
wp core "$install" --url="$URL" --title='Ember integration' --admin_user=operator --admin_email=admin@example.org --skip-email --prompt=admin_password <<< "$WP_PASSWORD" >/dev/null 2>&1 || { echo 'WordPress setup failed'; exit 1; }
wp core version
"${compose[@]}" exec -T wp mkdir -p /var/www/html/wp-content/mu-plugins
"${compose[@]}" cp tests/fixture.php wp:/var/www/html/wp-content/mu-plugins/ember-fixture.php
if [[ ${MULTISITE:-0} == 1 ]]; then wp site create --slug=second; fi
wp user create reader reader@example.org --role=subscriber --prompt=user_pass <<< "$WP_PASSWORD" >/dev/null 2>&1 || { echo 'User setup failed'; exit 1; }
if [[ ${EXTRAS:-0} == 1 ]]; then
    fetch() {
        if [[ ! -f data/$1.zip ]]; then curl -fsSL "https://downloads.wordpress.org/plugin/$2.zip" -o "data/$1.zip"; fi
        echo "$3  data/$1.zip" | sha256sum -c -
        cp "data/$1.zip" "$RUN_DIR/$1.zip"
    }
    fetch woocommerce woocommerce.11.4.1 6070f03b539574e8f74e1fecbe46f310f8319bdc5b75e67f2c080c1f0834b478
    fetch cache wp-super-cache.3.1.7 5625949208581a64fae7f7815983e1a94567b871dce62fed334f374fee8a3d45
fi
PYTHON=${PYTHON:-python3}
"$PYTHON" tests/check.py baseline
wp plugin install /artifacts/ember-wordpress.zip "$activate"
if [[ ${MULTISITE:-0} == 1 ]]; then
    wp plugin is-active ember-wordpress --network
else
    wp plugin is-active ember-wordpress
fi
if [[ ${SENSOR:-} == pure || ${SENSOR:-} == cron ]]; then
    webuser() { "${compose[@]}" exec -T -u www-data wp "$@"; }
    if [[ -n ${EMBER_RECEIVER:-} ]]; then
        "${compose[@]}" cp "$EMBER_RECEIVER" wp:/tmp/ember-receiver
        "${compose[@]}" exec -T -d -u www-data wp /tmp/ember-receiver /tmp/shop.key /tmp/results private-example
        webuser timeout 10 sh -c 'until test -s /tmp/shop.key; do sleep .05; done'
    else
        # Disposable enrollment credential pointing at a closed loopback port. No external service in CI.
        webuser php -r '
            require "wp-content/plugins/ember-wordpress/vendor/autoload.php";
            $wire = Ember\Protobuf::str(1, "https://127.0.0.1:1") . Ember\Protobuf::bytes(2, random_bytes(16))
                . Ember\Protobuf::bytes(3, random_bytes(32));
            umask(0077);
            file_put_contents("/tmp/shop.key", "emberkey1_" . sodium_bin2base64($wire . hash("crc32b", $wire, true), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING));'
    fi
    check_delivery() {
        webuser sh -ec 'grep -q "^event shop http" /tmp/results && grep -q "^span shop" /tmp/results'
    }
fi
if [[ ${SENSOR:-} == cron ]]; then
    "${compose[@]}" exec -T wp chown www-data:www-data /var/www
    "${compose[@]}" exec -T wp chmod 755 /var/www
    if [[ ${MULTISITE:-0} == 1 ]]; then
        # The disposable server lacks multisite's usual rewrite from /<blog>/wp-admin/ to wp-admin/.
        "${compose[@]}" exec -T wp sh -ec 'mkdir second; ln -s ../wp-admin second/wp-admin'
    fi
    webuser cat /tmp/shop.key | "$PYTHON" tests/check.py cron
    # Stream the disposable database, never the matching lines, to the checker.
    "${compose[@]}" exec -T db sh -ec 'MYSQL_PWD="$MARIADB_PASSWORD" mariadb-dump -u "$MARIADB_USER" --no-tablespaces "$MARIADB_DATABASE"' |
        awk '/emberkey1_/ { leaked=1 } END { exit leaked }'
    if [[ -n ${EMBER_RECEIVER:-} ]]; then check_delivery; fi
    network=()
    if [[ ${MULTISITE:-0} == 1 ]]; then network=(--network); fi
    wp plugin deactivate ember-wordpress "${network[@]}"
    wp eval-file /fixtures/cron.php inactive
    wp plugin activate ember-wordpress "${network[@]}"
    wp eval-file /fixtures/cron.php wp
elif [[ ${SENSOR:-} == pure ]]; then
    # Exercise the installed Composer proxy, outside WP, as the same account as Apache/PHP-FPM.
    worker() { webuser php -d ffi.enable=false wp-content/plugins/ember-wordpress/vendor/bin/ember-php "$1" /tmp/queue /tmp/shop.key shop; }
    webuser mkdir -m 700 /tmp/queue
    worker prepare
    worker drain | grep -q '"reason":"empty"'
    "$PYTHON" tests/check.py pure
    webuser sh -ec 'if grep -aFq private-example /tmp/queue/*; then exit 1; fi'
    if [[ -n ${EMBER_RECEIVER:-} ]]; then
        worker drain | grep -q '"reason":"ok"'
        "$PYTHON" tests/check.py acknowledged
        check_delivery
    else
        if worker drain > "$RUN_DIR/drain.json"; then echo 'Expected offline delivery failure'; exit 1; fi
        grep -Eq '"dropped":[1-9].*"reason":"registration"' "$RUN_DIR/drain.json"
    fi
else
    if [[ ${SENSOR:-} == prepend || ${SENSOR:-} == extension ]]; then
        # An existing client or extension must win over the plugin's transport configuration.
        echo /tmp/not-prepared > "$RUN_DIR/queue-dir"
    fi
    "$PYTHON" tests/check.py active
fi
if [[ ${EXTRAS:-0} == 1 ]]; then
    wp plugin install /run/ember/woocommerce.zip --activate
    wp eval-file /fixtures/catalog.php > "$RUN_DIR/catalog.json"
    "$PYTHON" tests/check.py commerce
    wp plugin install /run/ember/cache.zip --skip-plugins=woocommerce --activate
    wp plugin is-active wp-super-cache
    wp eval 'wp_cache_enable(); wp_super_cache_enable();' --skip-plugins=woocommerce
    "$PYTHON" tests/check.py cache
fi
if [[ ${KEEP_SITE:-0} != 1 ]]; then
    if [[ ${MULTISITE:-0} == 1 ]]; then
        wp plugin deactivate ember-wordpress --network
        wp plugin uninstall ember-wordpress
    else
        wp plugin uninstall ember-wordpress --deactivate
    fi
    wp eval 'if (get_option("ember_wordpress") !== false) {exit(1);}'
    if [[ ${SENSOR:-} == cron ]]; then wp eval-file /fixtures/cron.php absent; fi
fi
