<?php

namespace Cloudproud\EmberWordPress;

final class Admin
{
    public static function register(string $file, array $settings, Delivery $delivery): void
    {
        add_filter('plugin_action_links_' . plugin_basename($file), static function (array $links): array {
            if (current_user_can('manage_options')) {
                $links[] = '<a href="' . esc_url(admin_url('options-general.php?page=ember-wordpress')) . '">'
                    . esc_html__('Settings', 'ember-wordpress') . '</a>';
            }
            return $links;
        });
        add_action('admin_init', static function (): void {
            register_setting('ember-wordpress', Plugin::OPTION, [
                'type' => 'array',
                'sanitize_callback' => static function ($input): array {
                    $result = [];
                    foreach (Plugin::DEFAULTS as $key => $_) {
                        $result[$key] = is_array($input) && !empty($input[$key]);
                    }
                    return $result;
                },
            ]);
        });
        add_action('admin_menu', static function () use ($settings, $delivery): void {
            add_options_page(__('Ember', 'ember-wordpress'), 'Ember', 'manage_options', 'ember-wordpress',
                static fn() => self::page($settings, $delivery));
        });
        add_filter('site_status_tests', static function (array $tests) use ($settings, $delivery): array {
            $tests['direct']['ember_wordpress'] = [
                'label' => __('Ember local delivery', 'ember-wordpress'),
                'skip_cron' => true,
                'test' => static function () use ($settings, $delivery): array {
                    [$status, $label, $description] = $delivery->status($settings['enabled'], true);
                    return [
                        'status' => $status, 'label' => $label, 'test' => 'ember_wordpress',
                        'badge' => ['label' => 'Ember', 'color' => 'blue'],
                        'description' => '<p>' . esc_html($description) . '</p>', 'actions' => '',
                    ];
                },
            ];
            return $tests;
        });
    }

    private static function page(array $settings, Delivery $delivery): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $test = isset($_POST['ember_probe']);
        if ($test) {
            check_admin_referer('ember_probe');
        }
        [, $label, $message] = $delivery->status($settings['enabled'], $test);
        $fields = [
            'enabled' => __('Trace WordPress requests and capture HTTP activity', 'ember-wordpress'),
            'outbound' => __('Time outgoing WordPress HTTP requests', 'ember-wordpress'),
            'principal' => __('Associate authenticated users by numeric ID', 'ember-wordpress'),
        ];
        ?>
        <div class="wrap">
            <h1>Ember</h1>
            <h2><?php esc_html_e('Connection', 'ember-wordpress'); ?></h2>
            <p><strong><?php echo esc_html($delivery->mode()); ?></strong> &mdash; <?php echo esc_html($label); ?></p>
            <p class="description" role="status"><?php echo esc_html($message); ?></p>
            <?php if ($settings['enabled']) : ?>
                <form method="post">
                    <?php wp_nonce_field('ember_probe'); ?>
                    <?php submit_button(__('Test connection', 'ember-wordpress'), 'secondary', 'ember_probe'); ?>
                </form>
            <?php endif; ?>
            <details>
                <summary><?php esc_html_e('Set up scheduled delivery on shared hosting', 'ember-wordpress'); ?></summary>
                <p><?php esc_html_e('Use a trusted hosting account with local storage and PHP CLI jobs. Keep the connection key and queue outside the web root. Never enter the key in WordPress.', 'ember-wordpress'); ?></p>
                <ol>
                    <li><?php esc_html_e('Create an empty private queue directory (0700). Save the Ember connection key in a separate private file (0600).', 'ember-wordpress'); ?></li>
                    <li><?php esc_html_e('Run the bundled worker once from your hosting panel as the site owner. Replace the paths and service name in this example.', 'ember-wordpress'); ?>
                        <p><code>php /home/site/public_html/wp-content/plugins/ember-wordpress/vendor/bin/ember-php prepare /home/site/ember/queue /home/site/ember/shop.key shop</code></p>
                    </li>
                    <li><?php esc_html_e('When the worker reports “Queue ready.”, add the queue path to wp-config.php before WordPress loads.', 'ember-wordpress'); ?>
                        <p><code>define('EMBER_PHP_QUEUE', '/home/site/ember/queue');</code></p>
                    </li>
                    <li><?php esc_html_e('Change prepare to drain in the hosting job and schedule it every five minutes. Test the connection and check for a batch acknowledgement after the next run.', 'ember-wordpress'); ?></li>
                </ol>
                <p><?php esc_html_e('A sender configured by your host takes precedence. Remove the scheduled job separately if you uninstall Ember.', 'ember-wordpress'); ?></p>
            </details>
            <form method="post" action="options.php">
                <?php settings_fields('ember-wordpress'); ?>
                <h2><?php esc_html_e('Instrumentation', 'ember-wordpress'); ?></h2>
                <fieldset>
                    <legend class="screen-reader-text"><?php esc_html_e('WordPress capture settings', 'ember-wordpress'); ?></legend>
                    <input type="hidden" name="ember_wordpress[enabled]" value="0">
                    <?php foreach ($fields as $key => $text) : ?>
                        <p><label><input type="checkbox" name="ember_wordpress[<?php echo esc_attr($key); ?>]" value="1" <?php checked($settings[$key]); ?>>
                            <?php echo esc_html($text); ?></label></p>
                    <?php endforeach; ?>
                </fieldset>
                <p class="description"><?php esc_html_e('HTTP activity includes paths, query strings, headers and client addresses. The plugin omits request bodies. The sender hashes user IDs locally.', 'ember-wordpress'); ?></p>
                <p class="description"><?php esc_html_e('A server-installed SDK or PHP extension controls its own capture, including request bodies. Disabling the plugin does not stop those sensors.', 'ember-wordpress'); ?></p>
                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }
}
