<?php

declare(strict_types=1);

namespace PixelCoreAi;

/**
 * Turns a title and a list of blocks into a draft page, or changes such a draft. Every value is checked against the ACF field it goes into.
 */
final class PageWriter
{
    public const CREATED_META = '_pixel_core_ai_created';
    public const IMPORT_KEY_META = '_pixel_core_ai_import_key';

    private const WYSIWYG_TAGS = [
        'p'      => [],
        'strong' => [],
        'em'     => [],
        'a'      => ['href' => true],
        'ul'     => [],
        'li'     => [],
    ];

    /** @var list<string> */
    private array $errors = [];

    /**
     * @param array{title: string, slug?: string, parent?: int, import_key?: string, blocks: list<array{name: string, fields?: array<string, mixed>}>} $input
     * @param list<array<string, mixed>> $catalog
     * @return array<string, mixed>|\WP_Error
     */
    public static function create(array $input, array $catalog): array|\WP_Error
    {
        if (! function_exists('acf_get_field_groups')) {
            return new \WP_Error('pixel_core_ai_acf_missing', 'Advanced Custom Fields is not active.');
        }

        $import_key = $input['import_key'] ?? '';
        $existing = $import_key === '' ? null : self::find_by_import_key($import_key);

        if ($existing !== null) {
            return current_user_can('edit_post', $existing->ID)
                ? self::result($existing->ID) + ['created' => false]
                : new \WP_Error('pixel_core_ai_forbidden', 'A page with this import_key exists, but you may not edit it.', ['status' => 403]);
        }

        $writer = new self();
        $title = sanitize_text_field($input['title']);

        if ($title === '') {
            $writer->errors[] = 'title: is required.';
        }

        $location = $writer->location($input, $title);
        $content = $writer->content($input['blocks'], array_column($catalog, 'fields', 'name'));

        if ($writer->errors !== []) {
            return new \WP_Error(
                'pixel_core_ai_invalid_page',
                "No page was created. Fix these problems and try again:\n- " . implode("\n- ", $writer->errors),
                ['status' => 400]
            );
        }

        $post_id = self::save($location + [
            'post_type'    => 'page',
            'post_status'  => 'draft',
            'post_title'   => $title,
            'post_content' => $content,
            'meta_input'   => [self::CREATED_META => 1] + ($import_key === '' ? [] : [self::IMPORT_KEY_META => $import_key]),
        ]);

        return is_wp_error($post_id) ? $post_id : self::result($post_id) + ['created' => true];
    }

    /**
     * @param array{id: int, modified: string, title?: string, slug?: string, parent?: int, blocks?: list<array{index?: int, name?: string, fields?: array<string, mixed>}>} $input
     * @param list<array<string, mixed>> $catalog
     * @param list<string>               $disabled Names of blocks that are switched off.
     * @return array<string, mixed>|\WP_Error
     */
    public static function update(array $input, array $catalog, array $disabled): array|\WP_Error
    {
        if (! function_exists('acf_get_field_groups')) {
            return new \WP_Error('pixel_core_ai_acf_missing', 'Advanced Custom Fields is not active.');
        }

        $post = get_post($input['id']);
        $stored = $post instanceof \WP_Post ? self::top_level_blocks($post) : [];

        if (! $post instanceof \WP_Post || ! self::is_editable($post) || array_intersect(array_column($stored, 'blockName'), $disabled) !== []) {
            return new \WP_Error('pixel_core_ai_not_editable', 'This page cannot be changed here. Only drafts made with create-page can be changed. Tell the user that an editor has to change this page.', ['status' => 403]);
        }

        require_once ABSPATH . 'wp-admin/includes/post.php';

        if (wp_check_post_lock($post->ID)) {
            return new \WP_Error('pixel_core_ai_page_locked', 'Someone has this page open in the editor. Ask the user to close it and try again.', ['status' => 409]);
        }

        if ($input['modified'] !== $post->post_modified_gmt) {
            return new \WP_Error('pixel_core_ai_page_changed', 'The page was changed after you read it. Read it again with get-page and redo your change.', ['status' => 409]);
        }

        $writer = new self();
        $changes = ['ID' => $post->ID];

        if (isset($input['title'])) {
            $changes['post_title'] = sanitize_text_field($input['title']);
            if ($changes['post_title'] === '') {
                $writer->errors[] = 'title: is required.';
            }
        }

        if (isset($input['slug']) || isset($input['parent'])) {
            $changes += $writer->location($input, $changes['post_title'] ?? $post->post_title, $post);
        }

        if (isset($input['blocks'])) {
            $changes['post_content'] = $writer->content($input['blocks'], array_column($catalog, 'fields', 'name'), $stored);
        }

        if ($writer->errors !== []) {
            return new \WP_Error(
                'pixel_core_ai_invalid_page',
                "The page was not changed. Fix these problems and try again:\n- " . implode("\n- ", $writer->errors),
                ['status' => 400]
            );
        }

        // WordPress only stores the new version after a save, so keep the current one to go back to.
        wp_save_post_revision($post->ID);

        $post_id = self::save($changes);

        return is_wp_error($post_id) ? $post_id : self::result($post_id);
    }

    public static function is_editable(\WP_Post $post): bool
    {
        return $post->post_type === 'page'
            && $post->post_status === 'draft'
            && (bool) get_post_meta($post->ID, self::CREATED_META, true)
            && current_user_can('edit_post', $post->ID);
    }

    private static function find_by_import_key(string $import_key): ?\WP_Post
    {
        return get_posts([
            'post_type'   => 'page',
            'post_status' => PageReader::STATUSES,
            'numberposts' => 1,
            'orderby'     => 'ID',
            'order'       => 'ASC',
            'meta_key'    => self::IMPORT_KEY_META,
            'meta_value'  => $import_key,
        ])[0] ?? null;
    }

    /**
     * WordPress lets drafts share a slug and only adds a suffix on publishing. That would break links to
     * the final url, so a slug that is taken is refused here.
     *
     * @param array{slug?: string, parent?: int} $input
     * @param \WP_Post|null                      $post The page that is changed, null for a new page.
     * @return array{post_parent?: int, post_name?: string}
     */
    private function location(array $input, string $title, ?\WP_Post $post = null): array
    {
        $post_id = $post->ID ?? 0;
        $parent = (int) ($input['parent'] ?? $post->post_parent ?? 0);

        if (isset($input['parent']) && ! self::is_valid_parent($parent, $post_id)) {
            $this->errors[] = "parent: {$parent} must be the id of a page from list-pages, and not the page itself or a page below it. Use 0 for the top level.";

            return [];
        }

        $slug = $input['slug'] ?? $post->post_name ?? '';
        $is_generated = $slug === '';

        if ($is_generated) {
            $slug = sanitize_title($title);
        }

        if ($slug === '') {
            return ['post_parent' => $parent];
        }

        $unique = wp_unique_post_slug($slug, $post_id, 'publish', 'page', $parent);

        if (! $is_generated && $unique !== $slug) {
            $this->errors[] = "slug: \"{$slug}\" is reserved or already used under this parent. Use another slug, for example \"{$unique}\".";
        }

        return ['post_parent' => $parent, 'post_name' => $unique];
    }

    private static function is_valid_parent(int $parent, int $post_id): bool
    {
        if ($parent === 0) {
            return true;
        }

        $page = get_post($parent);

        return $page instanceof \WP_Post
            && $page->post_type === 'page'
            && in_array($page->post_status, PageReader::STATUSES, true)
            && current_user_can('edit_post', $parent)
            && $parent !== $post_id
            && ! in_array($post_id, get_post_ancestors($page), true);
    }

    /**
     * Parsed blocks without the whitespace between them. The position in this list is the index in get-page.
     *
     * @return list<array<string, mixed>>
     */
    private static function top_level_blocks(\WP_Post $post): array
    {
        return array_values(array_filter(
            parse_blocks($post->post_content),
            static fn (array $block): bool => $block['blockName'] !== null || trim($block['innerHTML']) !== ''
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private static function result(int $post_id): array
    {
        $post = get_post($post_id);

        return [
            'id'          => $post_id,
            'title'       => html_entity_decode($post->post_title, ENT_QUOTES),
            'modified'    => $post->post_modified_gmt,
            'status'      => $post->post_status,
            'slug'        => $post->post_name,
            'parent'      => $post->post_parent,
            'final_url'   => PageReader::final_url($post),
            'edit_url'    => admin_url("post.php?post={$post_id}&action=edit"),
            'preview_url' => (string) get_preview_post_link($post_id),
        ];
    }

    /**
     * WordPress runs KSES over block attributes as if plain text were HTML, which stores "&" as "&amp;".
     * Every new value is already sanitized for its own field type, so that pass is skipped for this one save.
     *
     * @param array<string, mixed> $post
     */
    private static function save(array $post): int|\WP_Error
    {
        $had_kses = remove_filter('content_save_pre', 'wp_filter_post_kses');

        try {
            return isset($post['ID'])
                ? wp_update_post(wp_slash($post), true)
                : wp_insert_post(wp_slash($post), true);
        } finally {
            if ($had_kses) {
                add_filter('content_save_pre', 'wp_filter_post_kses');
            }
        }
    }

    /**
     * @param list<array{index?: int, name?: string, fields?: array<string, mixed>}> $blocks
     * @param array<string, list<array<string, mixed>>>                              $catalog Catalog fields per block name.
     * @param list<array<string, mixed>>                                             $stored  Current blocks of the page.
     */
    private function content(array $blocks, array $catalog, array $stored = []): string
    {
        $content = [];
        $used = [];

        foreach ($blocks as $position => $block) {
            if (isset($block['index']) === isset($block['name'])) {
                $this->errors[] = "blocks[{$position}]: give either the index of a current block or the name of a new block.";
                continue;
            }

            $current = null;

            if (isset($block['index'])) {
                $current = $stored[$block['index']] ?? null;

                if ($current === null || in_array($block['index'], $used, true)) {
                    $this->errors[] = "blocks[{$position}]: index {$block['index']} does not exist or is used twice.";
                    continue;
                }
                $used[] = $block['index'];

                if (empty($block['fields'])) {
                    $content[] = serialize_block($current);
                    continue;
                }
            }

            $name = $current['blockName'] ?? $block['name'] ?? 'core/freeform';
            $path = "blocks[{$position}] {$name}";

            if (! isset($catalog[$name])) {
                $this->errors[] = "{$path}: unknown block. Use a name from list-blocks.";
                continue;
            }

            $fields = [];
            foreach (acf_get_field_groups(['block' => $name]) as $group) {
                array_push($fields, ...(acf_get_fields($group) ?: []));
            }

            $stored_data = $current === null ? null : ($current['attrs']['data'] ?? []);
            $data = $this->values($fields, $block['fields'] ?? [], $catalog[$name], $path, $stored_data);

            // ACF only saves cloned fields when they are nested under the clone field, as the editor sends them.
            foreach ($fields as $field) {
                if (! empty($field['_clone']) && array_key_exists($field['key'], $data)) {
                    $data[$field['_clone']][$field['key']] = $data[$field['key']];
                    unset($data[$field['key']]);
                }
            }

            if ($current !== null) {
                $current['attrs']['data'] = self::merge($stored_data, $data, array_keys($block['fields']));
                $content[] = serialize_block($current);
                continue;
            }

            // ACF converts data keyed by field key to its own storage format when the post is saved.
            $content[] = serialize_block([
                'blockName'    => $name,
                'attrs'        => [
                    'name' => $name,
                    'data' => $data,
                    'mode' => 'preview',
                ],
                'innerBlocks'  => [],
                'innerHTML'    => '',
                'innerContent' => [],
            ]);
        }

        return implode("\n\n", $content);
    }

    /**
     * @param list<array<string, mixed>> $fields  ACF fields.
     * @param array<string, mixed>       $input   Values by field name.
     * @param list<array<string, mixed>> $catalog Fields the client may fill in. The others get their default value.
     * @param array<string, mixed>|null  $stored  Data of the block that is changed. Only the given fields are returned then.
     * @return array<string, mixed> Values by field key.
     */
    private function values(array $fields, array $input, array $catalog, string $path, ?array $stored = null): array
    {
        $catalog = array_column($catalog, null, 'name');
        $fields = array_filter($fields, static fn (array $field): bool => $field['name'] !== '');

        foreach (array_diff(array_keys($input), array_keys($catalog)) as $unknown) {
            $this->errors[] = "{$path}.{$unknown}: unknown field. Use one of: " . implode(', ', array_keys($catalog)) . '.';
        }
        $given = array_intersect_key($input, $catalog);
        $input = array_filter($given, static fn (mixed $value): bool => ! self::is_empty($value));

        // An empty value for a given field clears it, a field that is not given keeps its stored value.
        $base = [];
        foreach ($fields as $field) {
            $default = $field['default_value'] ?? '';
            $base[$field['key']] = array_key_exists($field['name'], $given) ? $default : ($stored[$field['name']] ?? $default);
        }

        // Conditions of cloned fields point to the original key.
        $current = [];
        foreach ($fields as $field) {
            $value = $input[$field['name']] ?? $base[$field['key']];
            $current[$field['key']] = $value;
            $current[$field['__key'] ?? $field['key']] = $value;
        }

        $values = [];
        foreach ($fields as $field) {
            $name = $field['name'];
            $visible = self::is_visible($field, $current);
            $values[$field['key']] = $base[$field['key']];

            if (isset($input[$name])) {
                if ($visible) {
                    $values[$field['key']] = $this->value($field, $input[$name], $catalog[$name], "{$path}.{$name}");
                } else {
                    $this->errors[] = "{$path}.{$name}: not used with these settings, see show_if in list-blocks.";
                }
            } elseif ($visible && ! empty($field['required']) && self::is_empty($values[$field['key']])) {
                $this->errors[] = "{$path}.{$name}: is required.";
            }
        }

        if ($stored === null) {
            return $values;
        }

        $given_keys = array_column(array_filter($fields, static fn (array $field): bool => array_key_exists($field['name'], $given)), 'key');

        return array_intersect_key($values, array_flip($given_keys));
    }

    /**
     * Replace only the given fields in the stored block data, so settings made in the editor stay as they are.
     *
     * @param array<string, mixed> $stored Data as ACF stores it, by field name.
     * @param array<string, mixed> $values New values by field key.
     * @param list<string>         $names  Names of the given fields.
     * @return array<string, mixed>
     */
    private static function merge(array $stored, array $values, array $names): array
    {
        // Repeater rows are stored as separate "name_0_subfield" entries, so old rows have to go too.
        foreach ($names as $name) {
            $stored = array_filter(
                $stored,
                static fn (string $key): bool => ! preg_match('/^_?' . preg_quote($name, '/') . '(_\d+_.+)?$/', $key),
                ARRAY_FILTER_USE_KEY
            );
        }

        $block_id = wp_unique_id('block_pixel_core_ai_');
        $new = acf_setup_meta($values, $block_id);
        acf_reset_meta($block_id);

        return array_merge($stored, $new);
    }

    private static function is_empty(mixed $value): bool
    {
        return $value === null || $value === [] || (is_string($value) && trim($value) === '');
    }

    /**
     * @param array<string, mixed> $field
     * @param array<string, mixed> $current Values by field key.
     */
    private static function is_visible(array $field, array $current): bool
    {
        if (empty($field['conditional_logic'])) {
            return true;
        }

        foreach ($field['conditional_logic'] as $rules) {
            $matches = array_filter($rules, static function (array $rule) use ($current): bool {
                $value = $current[$rule['field']] ?? '';
                $equal = is_scalar($value) && (string) $value === (string) ($rule['value'] ?? '');

                return match ($rule['operator']) {
                    '=='      => $equal,
                    '!='      => ! $equal,
                    '==empty' => self::is_empty($value),
                    '!=empty' => ! self::is_empty($value),
                    default   => true,
                };
            });

            if (count($matches) === count($rules)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $field
     * @param array<string, mixed> $catalog_field
     */
    private function value(array $field, mixed $value, array $catalog_field, string $path): mixed
    {
        return match ($field['type']) {
            'text', 'textarea', 'wysiwyg'   => $this->text($field, $value, $path),
            'url'                           => $this->url($value, $path),
            'link'                          => $this->link($value, $path),
            'number'                        => $this->number($field, $value, $path),
            'select', 'button_group'        => $this->choice($field, $value, $path),
            'image', 'file'                 => $this->attachment($field, $value, $path),
            'gallery', 'relationship'       => $this->ids($field, $value, $path),
            'post_object'                   => empty($field['multiple']) ? $this->post($field, $value, $path) : $this->ids($field, $value, $path),
            'ninja_forms_field'             => $this->form($value, $path),
            'repeater'                      => $this->rows($field, $value, $catalog_field, $path),
            default                         => $this->fail($path, 'this field can only be filled in by an editor, leave it out.'),
        };
    }

    private function fail(string $path, string $problem): string
    {
        $this->errors[] = "{$path}: {$problem}";

        return '';
    }

    private function text(array $field, mixed $value, string $path): string
    {
        if (! is_scalar($value)) {
            return $this->fail($path, 'must be text.');
        }

        $text = match ($field['type']) {
            'wysiwyg'  => wp_kses((string) $value, self::WYSIWYG_TAGS),
            'textarea' => sanitize_textarea_field((string) $value),
            default    => sanitize_text_field((string) $value),
        };

        if (! empty($field['required']) && trim($text) === '') {
            return $this->fail($path, 'is required.');
        }

        $max = (int) ($field['maxlength'] ?? 0);
        if ($max > 0 && mb_strlen($text) > $max) {
            return $this->fail($path, sprintf('is %d characters, the maximum is %d.', mb_strlen($text), $max));
        }

        return $text;
    }

    private function url(mixed $value, string $path): string
    {
        $url = is_string($value) ? esc_url_raw($value, ['http', 'https']) : '';

        return wp_parse_url($url, PHP_URL_HOST) ? $url : $this->fail($path, 'must be a full http(s) url.');
    }

    private function link(mixed $value, string $path): array|string
    {
        $title = is_array($value) && is_string($value['title'] ?? null) ? sanitize_text_field($value['title']) : '';
        $url = is_array($value) && is_string($value['url'] ?? null) ? esc_url_raw($value['url']) : '';

        if ($title === '' || $url === '') {
            return $this->fail($path, 'must be an object with a title and a valid url.');
        }

        return ['title' => $title, 'url' => $url, 'target' => ($value['target'] ?? '') === '_blank' ? '_blank' : ''];
    }

    private function number(array $field, mixed $value, string $path): int|float|string
    {
        if (! is_numeric($value)) {
            return $this->fail($path, 'must be a number.');
        }

        $number = $value + 0;
        if (is_numeric($field['min'] ?? '') && $number < $field['min']) {
            return $this->fail($path, "must be at least {$field['min']}.");
        }
        if (is_numeric($field['max'] ?? '') && $number > $field['max']) {
            return $this->fail($path, "must be at most {$field['max']}.");
        }

        return $number;
    }

    private function choice(array $field, mixed $value, string $path): array|string
    {
        $choices = array_map('strval', array_keys($field['choices'] ?? []));
        $selected = empty($field['multiple']) ? [$value] : (array) $value;

        foreach ($selected as $choice) {
            if (! is_scalar($choice) || ! in_array((string) $choice, $choices, true)) {
                return $this->fail($path, 'must be one of: ' . implode(', ', $choices) . '.');
            }
        }

        $selected = array_map('strval', array_values($selected));

        return empty($field['multiple']) ? $selected[0] : $selected;
    }

    private static function id(mixed $value): int
    {
        return (int) filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    }

    private function attachment(array $field, mixed $value, string $path): int|string
    {
        $id = self::id($value);

        if ($id === 0 || get_post_type($id) !== 'attachment') {
            return $this->fail($path, 'must be a media id from list-media.');
        }

        if ($field['type'] !== 'file') {
            return wp_attachment_is_image($id) ? $id : $this->fail($path, "media {$id} is not an image.");
        }

        $allowed = array_filter(array_map('trim', explode(',', strtolower((string) ($field['mime_types'] ?? '')))));
        $extension = strtolower(pathinfo((string) get_attached_file($id), PATHINFO_EXTENSION));

        return $allowed === [] || in_array($extension, $allowed, true)
            ? $id
            : $this->fail($path, "media {$id} must be one of these file types: " . implode(', ', $allowed) . '.');
    }

    private function post(array $field, mixed $value, string $path): int|string
    {
        $id = self::id($value);
        $types = array_filter((array) ($field['post_type'] ?? []));

        if ($id === 0 || get_post_status($id) !== 'publish' || ($types !== [] && ! in_array(get_post_type($id), $types, true))) {
            return $this->fail($path, 'must be the id of a published item from list-content' . ($types === [] ? '.' : ' with type ' . implode(' or ', $types) . '.'));
        }

        return $id;
    }

    private function form(mixed $value, string $path): int|string
    {
        $id = self::id($value);

        return isset(ContentFinder::forms()[$id]) ? $id : $this->fail($path, 'must be a form id from list-content with type form.');
    }

    /**
     * @return list<int|string>
     */
    private function ids(array $field, mixed $value, string $path): array
    {
        if (! $this->is_list($field, $value, $path)) {
            return [];
        }

        $ids = [];
        foreach ($value as $index => $id) {
            $ids[] = $field['type'] === 'gallery'
                ? $this->attachment($field, $id, "{$path}[{$index}]")
                : $this->post($field, $id, "{$path}[{$index}]");
        }

        return $ids;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(array $field, mixed $value, array $catalog_field, string $path): array
    {
        if (! $this->is_list($field, $value, $path)) {
            return [];
        }

        $rows = [];
        foreach ($value as $index => $row) {
            if (! is_array($row)) {
                $this->fail("{$path}[{$index}]", 'must be an object with field values.');
                continue;
            }
            $rows[] = $this->values($field['sub_fields'], $row, $catalog_field['sub_fields'] ?? [], "{$path}[{$index}]");
        }

        return $rows;
    }

    private function is_list(array $field, mixed $value, string $path): bool
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $this->fail($path, 'must be a list.');

            return false;
        }

        $min = (int) ($field['min'] ?? 0);
        $max = (int) ($field['max'] ?? 0);

        if (count($value) < $min || ($max > 0 && count($value) > $max)) {
            $this->fail($path, sprintf('has %d items, allowed is %d to %s.', count($value), $min, $max > 0 ? $max : 'unlimited'));

            return false;
        }

        return true;
    }
}
