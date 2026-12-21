<?php

namespace Cloudproud\EmberWordPress;

final class Activity
{
    public static function register(Trace $trace): void
    {
        // Accept no arguments on hooks carrying credentials, reset passwords or account details.
        foreach ([
            'wp_login' => 'wordpress.login.success',
            'after_password_reset' => 'wordpress.password.reset',
            'user_register' => 'wordpress.user.create',
            'deleted_user' => 'wordpress.user.delete',
            'set_user_role' => 'wordpress.user.role.set',
            'granted_super_admin' => 'wordpress.super_admin.grant',
            'revoked_super_admin' => 'wordpress.super_admin.revoke',
            'activated_plugin' => 'wordpress.plugin.activate',
            'deactivated_plugin' => 'wordpress.plugin.deactivate',
            'switch_theme' => 'wordpress.theme.switch',
            'trashed_post' => 'wordpress.post.trash',
        ] as $hook => $name) {
            $trace->on($hook, static fn () => $trace->mark($name));
        }
        $trace->on('wp_login_failed', static fn () => $trace->mark('wordpress.login.failed', true));
        // set_role() also fires these hooks for each actual grant and revocation.
        $trace->on('add_user_role', static function ($id, $role) use ($trace): void {
            $trace->mark($role === 'administrator' ? 'wordpress.admin.grant' : 'wordpress.user.role.add');
        }, 10, 2);
        $trace->on('remove_user_role', static function ($id, $role) use ($trace): void {
            $trace->mark($role === 'administrator' ? 'wordpress.admin.revoke' : 'wordpress.user.role.remove');
        }, 10, 2);
        $trace->on('deleted_plugin', static function ($file, $deleted) use ($trace): void {
            $trace->mark('wordpress.plugin.delete', !$deleted);
        }, 10, 2);

        // A bulk update reports a single operation, not a result per package.
        $trace->on('upgrader_process_complete', static function ($upgrader, $extra) use ($trace): void {
            $name = match ([$extra['type'] ?? null, $extra['action'] ?? null]) {
                ['plugin', 'install'] => 'wordpress.plugin.install',
                ['plugin', 'update'] => 'wordpress.plugin.update',
                ['theme', 'install'] => 'wordpress.theme.install',
                ['theme', 'update'] => 'wordpress.theme.update',
                ['core', 'update'] => 'wordpress.core.update',
                default => null,
            };
            if ($name !== null) {
                $trace->mark($name);
            }
        }, 10, 2);

        $optionChanged = static function ($option) use ($trace): void {
            if (in_array($option, [
                'home', 'siteurl', 'admin_email', 'new_admin_email', 'users_can_register', 'default_role',
                'registration', 'site_admins', 'active_plugins', 'active_sitewide_plugins', 'template',
                'stylesheet', 'upload_path', 'upload_url_path', 'auto_update_plugins', 'auto_update_themes',
                'auto_update_core_major', 'auto_update_core_minor', 'auto_update_core_dev',
            ], true)) {
                $trace->mark('wordpress.option.change');
            }
        };
        foreach (['added_option', 'updated_option', 'deleted_option'] as $hook) {
            $trace->on($hook, $optionChanged, 10, 1);
        }
        // Single-site network option calls already fire the regular option hooks.
        if (is_multisite()) {
            foreach (['add_site_option', 'update_site_option', 'delete_site_option'] as $hook) {
                $trace->on($hook, $optionChanged, 10, 1);
            }
        }

        $trace->on('transition_post_status', static function ($new, $old) use ($trace): void {
            if ($new === 'publish' && $old !== 'publish') {
                $trace->mark('wordpress.post.publish');
            }
        }, 10, 2);
        $trace->on('deleted_post', static function ($id, $post) use ($trace): void {
            // Deleting a post can also delete dozens of revisions, each firing this action.
            if ($post->post_type !== 'revision') {
                $trace->mark('wordpress.post.delete');
            }
        }, 10, 2);
    }
}
