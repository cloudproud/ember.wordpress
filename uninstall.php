<?php

defined('WP_UNINSTALL_PLUGIN') || exit;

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
