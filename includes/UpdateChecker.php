<?php

declare(strict_types=1);

namespace PixelCoreAi;

use YahnisElsts\PluginUpdateChecker\v5\PucFactory;

final class UpdateChecker
{
    private const GITHUB_URL = 'https://github.com/pixelcreation/pixel-core-ai/';
    private const SLUG = 'pixel-core-ai';

    public static function register(): void
    {
        $checker = PucFactory::buildUpdateChecker(
            self::GITHUB_URL,
            PIXEL_CORE_AI_FILE,
            self::SLUG
        );

        // The token lives in wp-config.php, never in the repository.
        if (defined('PIXEL_GITHUB_TOKEN') && PIXEL_GITHUB_TOKEN !== '') {
            $checker->setAuthentication(PIXEL_GITHUB_TOKEN);
        }

        $checker->setBranch('main');

        $api = $checker->getVcsApi();
        $api->enableReleaseAssets(
            '/^pixel-core-ai\.zip$/',
            $api::REQUIRE_RELEASE_ASSETS
        );

        add_filter(
            'puc_vcs_update_detection_strategies-' . self::SLUG,
            [self::class, 'prefer_built_release']
        );
    }

    /**
     * Install only the built release zip. The GitHub source archive does not contain vendor/.
     *
     * @param array<string, callable> $strategies
     * @return array<string, callable>
     */
    public static function prefer_built_release(array $strategies): array
    {
        if (! isset($strategies['latest_release'])) {
            return [];
        }

        return [
            'latest_release' => $strategies['latest_release'],
        ];
    }
}
