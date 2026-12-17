<?php

declare(strict_types=1);

namespace PixelCoreAi;

final class PageReader
{
    public const STATUSES = ['publish', 'draft', 'pending', 'private', 'future'];

    /**
     * @return list<array{id: int, title: string, url: string, final_url: string, slug: string, status: string, parent: int, front_page: bool, created_by_ai: bool, import_key: string}>
     */
    public static function list(): array
    {
        $pages = get_posts([
            'post_type'   => 'page',
            'post_status' => self::STATUSES,
            'numberposts' => -1,
            'orderby'     => ['menu_order' => 'ASC', 'title' => 'ASC'],
        ]);

        $front_page = get_option('show_on_front') === 'page' ? (int) get_option('page_on_front') : 0;
        $list = [];

        foreach ($pages as $page) {
            if (! current_user_can('edit_post', $page->ID)) {
                continue;
            }

            $list[] = [
                'id'            => $page->ID,
                'title'         => get_the_title($page),
                'url'           => (string) get_permalink($page),
                'final_url'     => self::final_url($page),
                'slug'          => $page->post_name,
                'status'        => $page->post_status,
                'parent'        => $page->post_parent,
                'front_page'    => $page->ID === $front_page,
                'created_by_ai' => (bool) get_post_meta($page->ID, PageWriter::CREATED_META, true),
                'import_key'    => (string) get_post_meta($page->ID, PageWriter::IMPORT_KEY_META, true),
            ];
        }

        return $list;
    }

    /**
     * The url a page has once it and its parents are published. Empty when one of them has no slug yet.
     */
    public static function final_url(\WP_Post $page): string
    {
        foreach ([$page->ID, ...get_post_ancestors($page)] as $id) {
            if (get_post_field('post_name', $id) === '') {
                return '';
            }
        }

        // WordPress only builds the pretty url for a published page.
        $published = clone $page;
        $published->post_status = 'publish';

        return (string) get_permalink($published);
    }

    /**
     * @param array{id?: int, url?: string} $input
     * @param list<array<string, mixed>>    $catalog
     * @param list<string>                  $disabled Names of blocks that are switched off. The site does not render them.
     */
    public static function read(array $input, array $catalog, array $disabled): array|\WP_Error
    {
        if (! function_exists('get_fields')) {
            return new \WP_Error('pixel_core_ai_acf_missing', 'Advanced Custom Fields is not active.');
        }

        $post_id = match (true) {
            isset($input['id'])  => (int) $input['id'],
            isset($input['url']) => url_to_postid((string) $input['url']),
            default              => 0,
        };

        $post = $post_id > 0 ? get_post($post_id) : null;

        if (! $post instanceof \WP_Post) {
            return new \WP_Error('pixel_core_ai_page_not_found', 'No page found for this id or url.', ['status' => 404]);
        }

        if (! current_user_can('edit_post', $post->ID)) {
            return new \WP_Error('pixel_core_ai_forbidden', 'You may not read this page.', ['status' => 403]);
        }

        $field_names = [];
        foreach ($catalog as $block) {
            $field_names[(string) ($block['name'] ?? '')] = array_column($block['fields'] ?? [], 'name');
        }

        $blocks = self::blocks(parse_blocks($post->post_content), $field_names, $disabled);

        return [
            'id'       => $post->ID,
            'title'    => get_the_title($post),
            'url'      => (string) get_permalink($post),
            'status'   => $post->post_status,
            'modified' => $post->post_modified_gmt,
            'editable' => PageWriter::is_editable($post),
            'blocks'   => array_map(
                static fn (int $index, array $block): array => ['index' => $index] + $block,
                array_keys($blocks),
                $blocks
            ),
        ];
    }

    /**
     * @param array<string, list<string>> $field_names Catalog field names per block. Blocks outside the catalog get no fields.
     * @param list<string>                $disabled    Left out, including their inner blocks.
     */
    private static function blocks(array $parsed, array $field_names, array $disabled): array
    {
        $blocks = [];

        foreach ($parsed as $block) {
            $name = $block['blockName'];

            if ($name === null) {
                if (trim($block['innerHTML']) === '') {
                    continue;
                }
                $name = 'core/freeform';
            }

            if (in_array($name, $disabled, true)) {
                continue;
            }

            $item = ['name' => $name];

            if (isset($field_names[$name])) {
                $item['fields'] = self::fields($block['attrs']['data'] ?? [], $field_names[$name]);
            }

            if ($block['innerBlocks'] !== []) {
                $item['inner_blocks'] = self::blocks($block['innerBlocks'], $field_names, $disabled);
            }

            $blocks[] = $item;
        }

        return $blocks;
    }

    /**
     * Load block data through ACF so values come back formatted and keyed by field name,
     * the same way the block's data layer sees them.
     *
     * @param list<string> $names
     */
    private static function fields(array $data, array $names): array
    {
        $block_id = wp_unique_id('block_pixel_core_ai_');

        acf_setup_meta($data, $block_id, true);
        $values = get_fields() ?: [];
        acf_reset_meta($block_id);

        $fields = [];
        foreach ($names as $name) {
            if (array_key_exists($name, $values)) {
                $fields[$name] = self::plain($values[$name]);
            }
        }

        return $fields;
    }

    /**
     * Reduce ACF values to JSON-safe data the AI can read: posts, terms and attachments become short references.
     */
    private static function plain(mixed $value): mixed
    {
        if ($value instanceof \WP_Post) {
            return [
                'id'    => $value->ID,
                'type'  => $value->post_type,
                'title' => get_the_title($value),
                'url'   => (string) get_permalink($value),
            ];
        }

        if ($value instanceof \WP_Term) {
            return [
                'id'       => $value->term_id,
                'taxonomy' => $value->taxonomy,
                'name'     => $value->name,
            ];
        }

        if (is_array($value)) {
            if (isset($value['ID'], $value['url'], $value['mime_type'])) {
                return [
                    'id'    => $value['ID'],
                    'url'   => $value['url'],
                    'alt'   => $value['alt'] ?? '',
                    'title' => $value['title'] ?? '',
                ];
            }

            return array_map([self::class, 'plain'], $value);
        }

        return is_object($value) ? null : $value;
    }
}
