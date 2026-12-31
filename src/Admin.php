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

    private static function notice(): void
    {
        $message = match ($_GET['ember_result'] ?? '') {
            'connected' => __('Queue ready. Delivery is not confirmed until Ember acknowledges a batch.', 'ember-wordpress'),
            'scheduled' => __('Delivery schedule saved. Remove any external job you no longer use.', 'ember-wordpress'),
            'disconnected' => __('Ember disconnected. Remove any external job and revoke the old key in Ember.', 'ember-wordpress'),
            'cleanup' => __('Cleanup was incomplete. Revoke the key and check private storage before reconnecting.', 'ember-wordpress'),
            'schedule-error' => __('Could not update WP-Cron. Check the scheduler and save the delivery settings again.', 'ember-wordpress'),
            'prepare-error' => __('Could not prepare delivery. Check the service, enrollment key and private storage permissions.', 'ember-wordpress'),
            'invalid' => __('Check the service name, connection key and delivery settings.', 'ember-wordpress'),
            default => '',
        };
        if ($message !== '') {
            $ok = in_array($_GET['ember_result'], ['connected', 'scheduled', 'disconnected'], true);
            echo '<div role="status" class="notice notice-' . ($ok ? 'success' : 'error') . ' inline"><p>' . esc_html($message) . '</p></div>';
        }
    }

    private static function connection(Delivery $delivery): void
    {
        if (!Connection::canManage()) {
            esc_html_e('Your network administrator manages the connection on the main site.', 'ember-wordpress');
            return;
        }
        self::notice();
        $connection = $delivery->connection;
        if ($delivery->host && !$connection) {
            return;
        }
        if (!$connection && ($requirement = Connection::requirement())) {
            echo '<p>' . esc_html($requirement) . '</p>';
            return;
        }
        $target = admin_url('admin-post.php');
        $nonce = wp_create_nonce('ember_connection');
        $external = ($connection['scheduler'] ?? 'wp') === 'external';
        if ($delivery->host) {
            echo '<p>' . esc_html__('Your host controls delivery. The saved WordPress connection is paused.', 'ember-wordpress') . '</p>';
        } else {
            ?>
            <form method="post" action="<?php echo esc_url($target); ?>" id="ember-connection">
                <input type="hidden" name="action" value="ember_connection">
                <input type="hidden" name="operation" value="<?php echo $connection ? 'schedule' : 'connect'; ?>">
                <input type="hidden" name="_wpnonce" value="<?php echo esc_attr($nonce); ?>">
                <table class="form-table" role="presentation">
                    <?php if (!$connection) : ?>
                        <tr>
                            <th scope="row"><label for="ember-service"><?php esc_html_e('Service name', 'ember-wordpress'); ?></label></th>
                            <td><input type="text" class="regular-text" id="ember-service" name="service" required maxlength="64" pattern="[a-zA-Z0-9_.\-]+">
                                <p class="description"><?php esc_html_e('Use the service name from Ember, not the site URL.', 'ember-wordpress'); ?></p></td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="ember-key"><?php esc_html_e('Connection key', 'ember-wordpress'); ?></label></th>
                            <td><input type="password" class="regular-text" id="ember-key" name="connection_key" required maxlength="4096" autocomplete="new-password" spellcheck="false">
                                <p class="description"><?php esc_html_e('Paste a key scoped to this service. Ember saves it outside the web root, not in the database. Only use this on a trusted hosting account.', 'ember-wordpress'); ?></p></td>
                        </tr>
                    <?php endif; ?>
                    <tr>
                        <th scope="row"><label for="ember-scheduler"><?php esc_html_e('Delivery', 'ember-wordpress'); ?></label></th>
                        <td>
                            <select id="ember-scheduler" name="scheduler">
                                <option value="wp" <?php selected(!$external); ?>><?php esc_html_e('WP-Cron (automatic)', 'ember-wordpress'); ?></option>
                                <option value="external" <?php selected($external); ?>><?php esc_html_e('External scheduler', 'ember-wordpress'); ?></option>
                            </select>
                            <p class="description"><?php esc_html_e('WP-Cron runs about every five minutes when visitors reach WordPress. For quiet or cached sites, use an external scheduler. Activity expires after 15 minutes.', 'ember-wordpress'); ?></p>
                        </td>
                    </tr>
                </table>
                <?php submit_button($connection ? __('Save delivery', 'ember-wordpress') : __('Connect', 'ember-wordpress'),
                    $connection ? 'secondary' : 'primary'); ?>
            </form>
            <?php
            if ($external) {
                try {
                    $command = Connection::command($connection);
                    ?>
                    <p><label for="ember-command"><?php esc_html_e('Run this command every five minutes in your hosting panel as the site owner. Use your host’s PHP CLI path if needed.', 'ember-wordpress'); ?></label></p>
                    <textarea id="ember-command" class="large-text code" rows="3" readonly><?php echo esc_textarea($command); ?></textarea>
                    <?php
                } catch (\Throwable) {
                    echo '<p>' . esc_html__('The worker command is unavailable. Check access to private storage.', 'ember-wordpress') . '</p>';
                }
            }
        }
        if ($connection) {
            ?>
            <details>
                <summary><?php esc_html_e('Disconnect or replace the connection key', 'ember-wordpress'); ?></summary>
                <form id="ember-disconnect" action="<?php echo esc_url($target); ?>" method="post">
                    <input type="hidden" name="action" value="ember_connection">
                    <input type="hidden" name="operation" value="disconnect">
                    <input type="hidden" name="_wpnonce" value="<?php echo esc_attr($nonce); ?>">
                    <p><label><input type="checkbox" name="confirm" required value="1">
                        <?php esc_html_e('Delete the saved key and unsent activity for this deployment. This does not revoke the key in Ember.', 'ember-wordpress'); ?></label></p>
                    <?php submit_button(__('Disconnect', 'ember-wordpress'), 'secondary'); ?>
                </form>
            </details>
            <?php
        }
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
            'principal' => __('Name the signed-in user of each request and learn who may do what', 'ember-wordpress'),
        ];
        ?>
        <div class="wrap">
            <h1>Ember</h1>
            <h2><?php esc_html_e('Connection', 'ember-wordpress'); ?></h2>
            <?php $setup = !$delivery->host && !$delivery->connection; ?>
            <?php if ($setup) : ?>
                <?php self::connection($delivery); ?>
                <details <?php echo $test ? 'open' : ''; ?>>
                    <summary><?php esc_html_e('Using a host agent instead?', 'ember-wordpress'); ?></summary>
            <?php endif; ?>
            <p><strong><?php echo esc_html($delivery->mode()); ?></strong>
                <?php if ($delivery->connection && !$delivery->host) : ?>
                    <code><?php echo esc_html($delivery->connection['service']); ?></code>
                <?php endif; ?>
                &mdash; <?php echo esc_html($label); ?></p>
            <p class="description" role="status"><?php echo esc_html($message); ?></p>
            <?php if ($settings['enabled']) : ?>
                <form method="post" action="<?php echo esc_url(admin_url('options-general.php?page=ember-wordpress')); ?>">
                    <input type="hidden" name="_wpnonce" value="<?php echo esc_attr(wp_create_nonce('ember_probe')); ?>">
                    <?php submit_button(__('Test connection', 'ember-wordpress'), 'secondary', 'ember_probe'); ?>
                </form>
            <?php endif; ?>
            <?php if ($setup) : ?>
                </details>
            <?php else : ?>
                <?php self::connection($delivery); ?>
            <?php endif; ?>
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
                <p class="description"><?php esc_html_e('With the signed-in user, Ember finds people who open or change what is not theirs, such as another customer’s order. It compares their user ID and role with the records WordPress reads and changes for them. Values in those records stay on this server. Without this setting, Ember cannot tell users apart and does not find this.', 'ember-wordpress'); ?></p>
                <p class="description"><?php esc_html_e('A server-installed SDK or PHP extension controls its own capture, including request bodies. Disabling the plugin does not stop those sensors.', 'ember-wordpress'); ?></p>
                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }
}
