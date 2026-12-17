<?php
/**
 * Plugin Name: Pixel Core AI
 * Plugin URI:  https://github.com/pixelcreation/pixel-core-ai
 * Description: MCP abilities to read Pixel Core sites and create and update draft pages.
 * Version:     0.1.0
 * Author:      Pixel Creation
 * Requires at least: 6.9
 * Requires PHP: 8.2
 * Requires Plugins: mcp-adapter
 * Text Domain: pixel-core-ai
 *
 * @package PixelCoreAi
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

define('PIXEL_CORE_AI_FILE', __FILE__);
define('PIXEL_CORE_AI_PATH', plugin_dir_path(__FILE__));

$autoloader = PIXEL_CORE_AI_PATH . 'vendor/autoload.php';

if (! file_exists($autoloader)) {
    add_action('admin_notices', static function (): void {
        if (! current_user_can('activate_plugins')) {
            return;
        }

        echo '<div class="notice notice-error"><p>';
        echo esc_html__(
            'Pixel Core AI requires Composer dependencies. Run "composer install" in the plugin directory.',
            'pixel-core-ai'
        );
        echo '</p></div>';
    });

    return;
}

require_once $autoloader;

register_activation_hook(PIXEL_CORE_AI_FILE, [PixelCoreAi\AiEditorRole::class, 'sync']);

PixelCoreAi\Plugin::instance();
