<?php

declare(strict_types=1);

namespace PixelCoreAi;

final class ServerIdentity
{
    private const SERVER_ID = 'mcp-adapter-default-server';
    private const DEFAULT_NAME = 'Pixel Site MCP';
    private const DEFAULT_ICON = 'assets/pixel-p.png';

    /**
     * The theme fills this filter with: name, icon_id. Empty values fall back to the Pixel defaults.
     */
    private const IDENTITY_FILTER = 'pixel_core_ai_server_identity';

    public static function register(): void
    {
        add_filter('mcp_adapter_default_server_config', [self::class, 'set_name']);
        add_filter('mcp_adapter_initialize_response', [self::class, 'add_icon'], 10, 3);
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function set_name(array $config): array
    {
        $config['server_name'] = trim((string) (self::identity()['name'] ?? '')) ?: self::DEFAULT_NAME;

        return $config;
    }

    /**
     * The adapter has no icon setting, so the icon is added to its initialize response.
     */
    public static function add_icon(mixed $result, \WP\MCP\Core\McpServer $server, \WP\McpSchema\Schema $schema): mixed
    {
        if (! $result instanceof \WP\McpSchema\Record\InitializeResult || $server->get_server_id() !== self::SERVER_ID) {
            return $result;
        }

        $data = (array) $result->jsonSerialize();
        $data['serverInfo'] = [
            'name'    => $server->get_server_name(),
            'version' => $server->get_server_version(),
            'icons'   => [self::icon()],
        ];

        return $schema->fromArray(\WP\McpSchema\Record\InitializeResult::class, $data);
    }

    /**
     * @return array{src: string, mimeType: string}
     */
    private static function icon(): array
    {
        $id = (int) (self::identity()['icon_id'] ?? 0);
        $url = $id > 0 ? wp_get_attachment_image_url($id, 'full') : false;

        if ($url) {
            return ['src' => $url, 'mimeType' => (string) get_post_mime_type($id)];
        }

        return ['src' => plugins_url(self::DEFAULT_ICON, PIXEL_CORE_AI_FILE), 'mimeType' => 'image/png'];
    }

    /**
     * @return array<string, mixed>
     */
    private static function identity(): array
    {
        $identity = apply_filters(self::IDENTITY_FILTER, []);

        return is_array($identity) ? $identity : [];
    }
}
