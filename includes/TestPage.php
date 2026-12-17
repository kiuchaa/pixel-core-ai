<?php

declare(strict_types=1);

namespace PixelCoreAi;

final class TestPage
{
    private const SLUG = 'pixel-core-ai';
    // ACF points the theme's Pixel Core AI menu at its first child, so that slug is the parent here.
    private const PARENT_SLUG = 'pixel-ai';
    private const NONCE = 'pixel_core_ai_test';

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'register_menu'], 100);
    }

    public static function register_menu(): void
    {
        add_submenu_page(
            self::PARENT_SLUG,
            __('MCP Endpoints', 'pixel-core-ai'),
            __('MCP Endpoints', 'pixel-core-ai'),
            Abilities::CAPABILITY,
            self::SLUG,
            [self::class, 'render']
        );
    }

    public static function render(): void
    {
        $abilities = Abilities::all();

        $ran = null;
        $inputs = [];

        if (isset($_POST['ability'], $_POST['input'])) {
            check_admin_referer(self::NONCE);

            $ran = sanitize_text_field(wp_unslash($_POST['ability']));
            $inputs[$ran] = trim(wp_unslash((string) $_POST['input']));
        }
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('MCP Endpoints', 'pixel-core-ai'); ?></h1>
            <p><?php esc_html_e('Run each MCP ability as the current user and see what it returns.', 'pixel-core-ai'); ?></p>

            <?php foreach ($abilities as $ability) : ?>
                <?php $name = $ability->get_name(); ?>
                <div class="card" style="max-width: none;">
                    <h2><?php echo esc_html($ability->get_label()); ?> <code><?php echo esc_html($name); ?></code></h2>
                    <p><?php echo esc_html($ability->get_description()); ?></p>

                    <details>
                        <summary><?php esc_html_e('Input schema', 'pixel-core-ai'); ?></summary>
                        <pre><?php echo esc_html(self::json($ability->get_input_schema())); ?></pre>
                    </details>

                    <form method="post">
                        <?php wp_nonce_field(self::NONCE); ?>
                        <input type="hidden" name="ability" value="<?php echo esc_attr($name); ?>">
                        <p>
                            <label for="<?php echo esc_attr('input-' . $name); ?>"><?php esc_html_e('Input (JSON)', 'pixel-core-ai'); ?></label><br>
                            <textarea id="<?php echo esc_attr('input-' . $name); ?>" name="input" rows="3" class="large-text code"><?php echo esc_textarea($inputs[$name] ?? '{}'); ?></textarea>
                        </p>
                        <?php submit_button(__('Run', 'pixel-core-ai'), 'secondary', 'submit', false); ?>
                    </form>

                    <?php if ($ran === $name) : ?>
                        <h3><?php esc_html_e('Response', 'pixel-core-ai'); ?></h3>
                        <pre style="max-height: 600px; overflow: auto; background: #f6f7f7; padding: 12px;"><?php echo esc_html(self::json(self::run($ability, $inputs[$name]))); ?></pre>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
        <?php
    }

    private static function run(\WP_Ability $ability, string $json): mixed
    {
        $input = $json === '' ? null : json_decode($json, true);

        if ($json !== '' && json_last_error() !== JSON_ERROR_NONE) {
            return ['error' => 'invalid_json', 'message' => json_last_error_msg()];
        }

        $result = $ability->execute($input);

        if (is_wp_error($result)) {
            return ['error' => $result->get_error_code(), 'message' => $result->get_error_message()];
        }

        return $result;
    }

    private static function json(mixed $value): string
    {
        return (string) wp_json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
