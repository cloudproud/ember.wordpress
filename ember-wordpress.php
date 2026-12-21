<?php
/**
 * Plugin Name: Ember for WordPress
 * Plugin URI: https://github.com/cloudproud/ember.wordpress
 * Description: Capture HTTP activity and WordPress and WooCommerce traces with a scheduled PHP worker or a host-managed Ember sender. Configure capture in Settings → Ember.
 * Version: 0.2.0
 * Requires at least: 6.8
 * Requires PHP: 8.2
 * Author: Cloudproud
 * Update URI: https://github.com/cloudproud/ember.wordpress
 * Text Domain: ember-wordpress
 */

namespace Cloudproud\EmberWordPress;

defined('ABSPATH') || exit;

// A source checkout without its dependencies must not take the site down.
if (!is_readable(__DIR__ . '/vendor/autoload.php')) {
    add_action('admin_notices', static function (): void {
        if (current_user_can('activate_plugins')) {
            echo '<div class="notice notice-error"><p>' . esc_html__('Ember is missing its PHP SDK. Install the ember-wordpress.zip release asset instead of the source archive.', 'ember-wordpress') . '</p></div>';
        }
    });
    return;
}

require_once __DIR__ . '/vendor/autoload.php';
Plugin::boot(__FILE__);
