<?php

declare(strict_types=1);

namespace PixelCoreAi;

final class Plugin
{
    private const THEME = 'pixel-core';

    private static ?self $instance = null;

    private function __construct()
    {
        UpdateChecker::register();
        AiEditorRole::register();
        add_action('after_setup_theme', [self::class, 'boot']);
    }

    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public static function boot(): void
    {
        // get_template() is the parent slug, so this also holds for Pixel Core child themes.
        if (get_template() !== self::THEME) {
            add_action('admin_notices', [self::class, 'missing_theme_notice']);
            return;
        }

        Abilities::register();
        ServerIdentity::register();
        TestPage::register();
    }

    public static function missing_theme_notice(): void
    {
        if (! current_user_can('activate_plugins')) {
            return;
        }

        echo '<div class="notice notice-error"><p>';
        echo esc_html__('Pixel Core AI only works with the Pixel Core theme or a Pixel Core child theme.', 'pixel-core-ai');
        echo '</p></div>';
    }
}
