<?php

defined('WP_UNINSTALL_PLUGIN') || exit;

require_once __DIR__ . '/vendor/autoload.php';
if (!\Cloudproud\EmberWordPress\Connection::disconnect()) {
    wp_die(esc_html__('Ember could not finish removing private storage. Revoke the connection key and remove the private Ember directory before retrying.', 'ember-wordpress'));
}

if (is_multisite()) {
    $offset = 0;
    do {
        $ids = get_sites(['fields' => 'ids', 'number' => 100, 'offset' => $offset]);
        foreach ($ids as $id) {
            delete_blog_option($id, 'ember_wordpress');
        }
        $offset += count($ids);
    } while (count($ids) === 100);
} else {
    delete_option('ember_wordpress');
}
