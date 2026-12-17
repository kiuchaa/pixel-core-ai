<?php

declare(strict_types=1);

namespace PixelCoreAi;

/**
 * Finds the existing media and items that block fields refer to by id.
 */
final class ContentFinder
{
    public const FORM = 'form';
    private const PER_PAGE = 50;

    /**
     * @param array{search?: string, page?: int} $input
     * @return array{items: list<array<string, mixed>>, total: int, pages: int}
     */
    public static function media(array $input): array
    {
        $query = new \WP_Query([
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'post_mime_type' => 'image',
            'posts_per_page' => self::PER_PAGE,
            'paged'          => $input['page'] ?? 1,
            's'              => $input['search'] ?? '',
        ]);

        $items = [];
        foreach ($query->posts as $media) {
            $meta = wp_get_attachment_metadata($media->ID);
            $items[] = [
                'id'        => $media->ID,
                'title'     => $media->post_title,
                'alt'       => (string) get_post_meta($media->ID, '_wp_attachment_image_alt', true),
                'url'       => (string) wp_get_attachment_url($media->ID),
                'mime_type' => $media->post_mime_type,
                'width'     => (int) ($meta['width'] ?? 0),
                'height'    => (int) ($meta['height'] ?? 0),
            ];
        }

        return ['items' => $items, 'total' => $query->found_posts, 'pages' => $query->max_num_pages];
    }

    /**
     * @param array{type: string, search?: string, page?: int} $input
     * @param list<array<string, mixed>>                       $catalog
     * @return array{items: list<array<string, mixed>>, total: int, pages: int}|\WP_Error
     */
    public static function content(array $input, array $catalog): array|\WP_Error
    {
        $types = self::types($catalog);

        if (! in_array($input['type'], $types, true)) {
            return new \WP_Error('pixel_core_ai_unknown_type', 'Unknown type. Use one of: ' . implode(', ', $types) . '.', ['status' => 400]);
        }

        if ($input['type'] === self::FORM) {
            return self::form_list($input['search'] ?? '');
        }

        $query = new \WP_Query([
            'post_type'      => $input['type'],
            'post_status'    => 'publish',
            'posts_per_page' => self::PER_PAGE,
            'paged'          => $input['page'] ?? 1,
            's'              => $input['search'] ?? '',
            'orderby'        => ['title' => 'ASC'],
        ]);

        $viewable = is_post_type_viewable($input['type']);
        $items = [];
        foreach ($query->posts as $post) {
            $items[] = [
                'id'    => $post->ID,
                'title' => $post->post_title,
                'url'   => $viewable ? (string) get_permalink($post) : '',
            ];
        }

        return ['items' => $items, 'total' => $query->found_posts, 'pages' => $query->max_num_pages];
    }

    /**
     * @return array<int, string> Form id => title.
     */
    public static function forms(): array
    {
        if (! function_exists('Ninja_Forms')) {
            return [];
        }

        $forms = [];
        foreach (Ninja_Forms()->form()->get_forms() as $form) {
            $forms[(int) $form->get_id()] = (string) $form->get_setting('title');
        }

        return $forms;
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int, pages: int}
     */
    private static function form_list(string $search): array
    {
        $items = [];
        foreach (self::forms() as $id => $title) {
            if ($search === '' || mb_stripos($title, $search) !== false) {
                $items[] = ['id' => $id, 'title' => $title, 'url' => ''];
            }
        }

        return ['items' => $items, 'total' => count($items), 'pages' => $items === [] ? 0 : 1];
    }

    /**
     * Only types that a block on this site can refer to, so other post types stay hidden.
     *
     * @param list<array<string, mixed>> $catalog
     * @return list<string>
     */
    private static function types(array $catalog): array
    {
        $types = ['page'];

        $collect = static function (array $fields) use (&$collect, &$types): void {
            foreach ($fields as $field) {
                if ($field['type'] === 'ninja_forms_field') {
                    $types[] = self::FORM;
                }
                array_push($types, ...array_values((array) ($field['limits']['post_type'] ?? [])));
                $collect($field['sub_fields'] ?? []);
            }
        };

        foreach ($catalog as $block) {
            $collect($block['fields'] ?? []);
        }

        return array_values(array_unique($types));
    }
}
