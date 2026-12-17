<?php

declare(strict_types=1);

namespace PixelCoreAi;

final class AiEditorRole
{
    public const SLUG = 'pixel_ai_editor';
    private const LABEL = 'AI-redacteur';

    /**
     * REST route of the default server of the MCP Adapter.
     */
    private const MCP_ROUTE = '/mcp/mcp-adapter-default-server';

    /**
     * Raise this when CAPABILITIES changes, so existing sites pick up the change after a plugin update.
     */
    private const VERSION = 1;
    private const VERSION_OPTION = 'pixel_core_ai_role_version';

    /**
     * Everything the role may do. A capability that is not listed is denied.
     */
    private const CAPABILITIES = [
        'read',
        'edit_pages',
        'edit_others_pages',
        'edit_published_pages',
        'publish_pages',
    ];

    public static function register(): void
    {
        add_action('init', [self::class, 'maybe_sync']);
        add_filter('authenticate', [self::class, 'block_xmlrpc'], 50);
        add_filter('map_meta_cap', [self::class, 'deny_account_changes'], 10, 3);
        add_action('wp_authenticate_application_password_errors', [self::class, 'limit_to_mcp'], 10, 2);
        add_action('load-authorize-application.php', [self::class, 'block_authorize_page']);
    }

    /**
     * A leaked application password must not be able to take over the account. WordPress maps the
     * application password capabilities to edit_user, so this covers those too.
     *
     * @param list<string> $caps
     * @return list<string>
     */
    public static function deny_account_changes(array $caps, string $cap, int $user_id): array
    {
        if ($cap === 'edit_user' && self::has_role(get_userdata($user_id))) {
            return ['do_not_allow'];
        }

        return $caps;
    }

    /**
     * Application passwords of this role only work on the MCP endpoint. The MCP tools call WordPress
     * directly, so they keep working while the rest of the REST API is closed.
     */
    public static function limit_to_mcp(\WP_Error $error, \WP_User $user): void
    {
        $route = $GLOBALS['wp']->query_vars['rest_route'] ?? '';

        if (self::has_role($user) && (! is_string($route) || untrailingslashit($route) !== self::MCP_ROUTE)) {
            $error->add(
                'pixel_core_ai_mcp_only',
                'This application password only works on the MCP endpoint.',
                ['status' => 403]
            );
        }
    }

    /**
     * This core screen creates application passwords without checking create_app_password.
     */
    public static function block_authorize_page(): void
    {
        if (self::has_role(wp_get_current_user())) {
            wp_die(
                esc_html__('Only an administrator can create application passwords for this account.', 'pixel-core-ai'),
                '',
                ['response' => 403]
            );
        }
    }

    /**
     * XML-RPC lets anyone who may edit a page move it to the trash, without checking the delete capability.
     */
    public static function block_xmlrpc(\WP_User|\WP_Error|null $user): \WP_User|\WP_Error|null
    {
        if (
            defined('XMLRPC_REQUEST')
            && XMLRPC_REQUEST
            && $user instanceof \WP_User
            && self::has_role($user)
        ) {
            return new \WP_Error('pixel_core_ai_xmlrpc_blocked', 'This account may not use XML-RPC.');
        }

        return $user;
    }

    private static function has_role(\WP_User|false $user): bool
    {
        return $user !== false && in_array(self::SLUG, $user->roles, true);
    }

    /**
     * Plugin updates do not run the activation hook.
     */
    public static function maybe_sync(): void
    {
        if ((int) get_option(self::VERSION_OPTION) !== self::VERSION) {
            self::sync();
        }
    }

    /**
     * Recreate the role, so capabilities dropped from the list are dropped from the role too.
     */
    public static function sync(): void
    {
        remove_role(self::SLUG);
        add_role(self::SLUG, self::LABEL, array_fill_keys(self::CAPABILITIES, true));
        update_option(self::VERSION_OPTION, self::VERSION);
    }

    public static function remove(): void
    {
        remove_role(self::SLUG);
        delete_option(self::VERSION_OPTION);
    }
}
