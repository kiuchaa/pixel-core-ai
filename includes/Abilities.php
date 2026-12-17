<?php

declare(strict_types=1);

namespace PixelCoreAi;

final class Abilities
{
    public const CATEGORY = 'pixel-core';
    public const CAPABILITY = 'edit_pages';

    /**
     * The theme fills this filter with one entry per block:
     * name, title, description, enabled, fields[name, label, type, required, limits?, show_if?, sub_fields?].
     */
    private const CATALOG_FILTER = 'pixel_core_ai_block_catalog';

    /**
     * The theme fills this filter with: site, company, contact, design.
     */
    private const CONTEXT_FILTER = 'pixel_core_ai_site_context';

    private const SLUG_SCHEMA = [
        'type'        => 'string',
        'maxLength'   => 200,
        'pattern'     => '^[a-z0-9]+(-[a-z0-9]+)*$',
        'description' => 'Last part of the url, in lowercase with hyphens, for example "over-ons". Made from the title when a page has none.',
    ];

    private const PARENT_SCHEMA = [
        'type'        => 'integer',
        'minimum'     => 0,
        'description' => 'ID of the page above this one, 0 for the top level.',
    ];

    public static function register(): void
    {
        add_action('wp_abilities_api_categories_init', [self::class, 'register_category']);
        add_action('wp_abilities_api_init', [self::class, 'register_abilities']);
        add_filter('mcp_adapter_default_server_config', [self::class, 'limit_server']);
    }

    public static function register_category(): void
    {
        wp_register_ability_category(self::CATEGORY, [
            'label'       => 'Pixel Core',
            'description' => 'Read a Pixel Core site and create draft pages.',
        ]);
    }

    public static function register_abilities(): void
    {
        // MCP only: no meta.public or show_in_rest, so the abilities stay out of the REST API.
        $meta = [
            'annotations' => [
                'readonly'    => true,
                'destructive' => false,
                'idempotent'  => true,
            ],
            'mcp' => [
                'public' => true,
                'type'   => 'tool',
            ],
        ];

        wp_register_ability('pixel-core/list-blocks', [
            'label'               => 'List blocks',
            'description'         => 'Lists the content blocks you can use on this Pixel Core site: what each block is for and its fields (type, label, required, limits). A field with show_if is only used when one of its groups of rules matches completely.',
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'                 => 'object',
                'default'              => [],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'  => 'array',
                'items' => [
                    'type'       => 'object',
                    'required'   => ['name', 'title', 'description', 'fields'],
                    'properties' => [
                        'name'        => ['type' => 'string'],
                        'title'       => ['type' => 'string'],
                        'description' => ['type' => 'string'],
                        'fields'      => ['type' => 'array'],
                    ],
                ],
            ],
            'execute_callback'    => [self::class, 'catalog'],
            'permission_callback' => [self::class, 'can_read'],
            'meta'                => $meta,
        ]);

        wp_register_ability('pixel-core/get-site-context', [
            'label'               => 'Get site context',
            'description'         => 'Returns who the site belongs to and how it looks: site name and language, what the company does, its audience and writing style, contact details, and the colour surfaces and logo of the house style. Read this first. Empty values are not filled in on this site, so do not guess them.',
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'                 => 'object',
                'default'              => [],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'site'    => ['type' => 'object'],
                    'company' => ['type' => 'object'],
                    'contact' => ['type' => 'object'],
                    'design'  => ['type' => 'object'],
                ],
            ],
            'execute_callback'    => [self::class, 'site_context'],
            'permission_callback' => [self::class, 'can_read'],
            'meta'                => $meta,
        ]);

        wp_register_ability('pixel-core/list-pages', [
            'label'               => 'List pages',
            'description'         => 'Lists the pages of this site, including drafts, with id, title, url, slug, status and parent page id (0 = top level). final_url is the url a page has once it and its parents are published, empty when that is not known yet. created_by_ai and import_key show which pages were made with pixel-core/create-page. Use the id with pixel-core/get-page to read a page.',
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'                 => 'object',
                'default'              => [],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'  => 'array',
                'items' => [
                    'type'       => 'object',
                    'required'   => ['id', 'title', 'url', 'final_url', 'slug', 'status', 'parent', 'front_page', 'created_by_ai', 'import_key'],
                    'properties' => [
                        'id'            => ['type' => 'integer'],
                        'title'         => ['type' => 'string'],
                        'url'           => ['type' => 'string'],
                        'final_url'     => ['type' => 'string'],
                        'slug'          => ['type' => 'string'],
                        'status'        => ['type' => 'string'],
                        'parent'        => ['type' => 'integer'],
                        'front_page'    => ['type' => 'boolean'],
                        'created_by_ai' => ['type' => 'boolean'],
                        'import_key'    => ['type' => 'string'],
                    ],
                ],
            ],
            'execute_callback'    => [PageReader::class, 'list'],
            'permission_callback' => [self::class, 'can_read'],
            'meta'                => $meta,
        ]);

        wp_register_ability('pixel-core/get-page', [
            'label'               => 'Get page',
            'description'         => 'Returns a page as an ordered list of blocks with their field values, without HTML markup. Pass the page id or its url. Field names match pixel-core/list-blocks. Only when editable is true you can change the page with pixel-core/update-page.',
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'id'  => ['type' => 'integer', 'minimum' => 1, 'description' => 'Page ID.'],
                    'url' => ['type' => 'string', 'description' => 'Full page URL. Used when no id is given.'],
                ],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'required'   => ['id', 'title', 'url', 'status', 'modified', 'editable', 'blocks'],
                'properties' => [
                    'id'     => ['type' => 'integer'],
                    'title'  => ['type' => 'string'],
                    'url'    => ['type' => 'string'],
                    'status' => ['type' => 'string'],
                    'modified' => ['type' => 'string'],
                    'editable' => ['type' => 'boolean'],
                    'blocks' => ['type' => 'array'],
                ],
            ],
            'execute_callback'    => static fn (array $input): array|\WP_Error => PageReader::read($input, self::catalog(), self::disabled_blocks()),
            'permission_callback' => [self::class, 'can_read'],
            'meta'                => $meta,
        ]);

        wp_register_ability('pixel-core/list-media', [
            'label'               => 'List media',
            'description'         => 'Lists images from the media library, newest first. Use an id for image and gallery fields. You cannot see the pictures, so choose by title and alt text and tell the user which ones you picked.',
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'                 => 'object',
                'default'              => [],
                'properties'           => [
                    'search' => ['type' => 'string', 'description' => 'Only items that match these words.'],
                    'page'   => ['type' => 'integer', 'minimum' => 1, 'description' => 'Result page, 50 items each.'],
                ],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'required'   => ['items', 'total', 'pages'],
                'properties' => [
                    'items' => ['type' => 'array'],
                    'total' => ['type' => 'integer'],
                    'pages' => ['type' => 'integer'],
                ],
            ],
            'execute_callback'    => [ContentFinder::class, 'media'],
            'permission_callback' => [self::class, 'can_read'],
            'meta'                => $meta,
        ]);

        wp_register_ability('pixel-core/list-content', [
            'label'               => 'List content',
            'description'         => 'Lists published items that block fields refer to by id. For type, use a post_type from the limits of a field in pixel-core/list-blocks, "page", or "form" for a ninja_forms_field.',
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'                 => 'object',
                'required'             => ['type'],
                'properties'           => [
                    'type'   => ['type' => 'string', 'description' => 'Type of content.'],
                    'search' => ['type' => 'string', 'description' => 'Only items that match these words.'],
                    'page'   => ['type' => 'integer', 'minimum' => 1, 'description' => 'Result page, 50 items each.'],
                ],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'required'   => ['items', 'total', 'pages'],
                'properties' => [
                    'items' => ['type' => 'array'],
                    'total' => ['type' => 'integer'],
                    'pages' => ['type' => 'integer'],
                ],
            ],
            'execute_callback'    => static fn (array $input): array|\WP_Error => ContentFinder::content($input, self::catalog()),
            'permission_callback' => [self::class, 'can_read'],
            'meta'                => $meta,
        ]);

        wp_register_ability('pixel-core/create-page', [
            'label'               => 'Create draft page',
            'description'         => 'Creates a new page as a draft, filled with blocks in the given order. It never publishes: a person reviews the draft and publishes it. Read pixel-core/get-site-context and pixel-core/list-blocks first. Then find published pages about the same subject with pixel-core/list-pages, or take the front page if there are none, and read one to three of them with pixel-core/get-page. Match their tone and block use, keep facts consistent with them and do not copy their text. Field values: text as plain text, wysiwyg as HTML with only p, strong, em, a, ul and li, link as {title, url}, select and button_group as a key from choices, image as a media id, file as a media id the user gave you, gallery and relationship as a list of ids, post_object and ninja_forms_field as an id, repeater as a list of objects with its sub_fields. Only use facts from the user or the site, do not make up names, numbers or reviews. For a page below another page, create the parent first and pass its id as parent. Link to other new pages with their final_url. When you make several pages, give each its own import_key: if a page with that key exists, it is returned unchanged with created false. Without import_key every call creates a new page, so do not repeat a call that succeeded. To change a page you made, use pixel-core/update-page. Give the user the edit_url.',
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'                 => 'object',
                'required'             => ['title', 'blocks'],
                'properties'           => [
                    'title'  => ['type' => 'string', 'minLength' => 1, 'description' => 'Page title.'],
                    'slug'   => self::SLUG_SCHEMA,
                    'parent' => self::PARENT_SCHEMA,
                    'import_key' => [
                        'type'        => 'string',
                        'minLength'   => 1,
                        'maxLength'   => 100,
                        'pattern'     => '^[A-Za-z0-9._/-]+$',
                        'description' => 'Your own fixed key for this page, for example the path on the old website. Prevents duplicates when a call is repeated.',
                    ],
                    'blocks' => [
                        'type'     => 'array',
                        'minItems' => 1,
                        'items'    => [
                            'type'                 => 'object',
                            'required'             => ['name'],
                            'properties'           => [
                                'name'   => ['type' => 'string', 'description' => 'Block name from pixel-core/list-blocks.'],
                                'fields' => ['type' => 'object', 'description' => 'Values by field name.'],
                            ],
                            'additionalProperties' => false,
                        ],
                    ],
                ],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'required'   => ['id', 'title', 'modified', 'status', 'slug', 'parent', 'final_url', 'edit_url', 'preview_url', 'created'],
                'properties' => [
                    'id'          => ['type' => 'integer'],
                    'title'       => ['type' => 'string'],
                    'modified'    => ['type' => 'string'],
                    'status'      => ['type' => 'string'],
                    'slug'        => ['type' => 'string'],
                    'parent'      => ['type' => 'integer'],
                    'final_url'   => ['type' => 'string'],
                    'edit_url'    => ['type' => 'string'],
                    'preview_url' => ['type' => 'string'],
                    'created'     => ['type' => 'boolean'],
                ],
            ],
            'execute_callback'    => static fn (array $input): array|\WP_Error => PageWriter::create($input, self::catalog()),
            'permission_callback' => [self::class, 'can_create'],
            'meta'                => array_replace($meta, [
                'annotations' => [
                    'readonly'    => false,
                    'destructive' => false,
                    'idempotent'  => false,
                ],
            ]),
        ]);

        wp_register_ability('pixel-core/update-page', [
            'label'               => 'Update draft page',
            'description'         => 'Changes a draft that was made with pixel-core/create-page. It cannot change published pages or drafts made by people, and it never publishes. Read the page with pixel-core/get-page first and pass its modified value. blocks is the complete new order of the page: {index} keeps a current block as it is, {index, fields} changes only the given fields of that block, {name, fields} adds a new block. A current block that you leave out is removed, so always list every block that has to stay. Leave blocks out to change only the title, slug or parent. A new slug or parent also changes the final_url of the page and the pages below it, so correct links to them. An empty value clears a field. A repeater, gallery or relationship is replaced as a whole. Field values work as in pixel-core/create-page. Tell the user what you changed and give the edit_url.',
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'                 => 'object',
                'required'             => ['id', 'modified'],
                'properties'           => [
                    'id'       => ['type' => 'integer', 'minimum' => 1, 'description' => 'Page ID.'],
                    'modified' => ['type' => 'string', 'description' => 'The modified value from pixel-core/get-page or from your last change.'],
                    'title'    => ['type' => 'string', 'minLength' => 1, 'description' => 'New page title.'],
                    'slug'     => self::SLUG_SCHEMA,
                    'parent'   => self::PARENT_SCHEMA,
                    'blocks'   => [
                        'type'     => 'array',
                        'minItems' => 1,
                        'items'    => [
                            'type'                 => 'object',
                            'properties'           => [
                                'index'  => ['type' => 'integer', 'minimum' => 0, 'description' => 'Index of a current block from pixel-core/get-page.'],
                                'name'   => ['type' => 'string', 'description' => 'Name of a new block from pixel-core/list-blocks.'],
                                'fields' => ['type' => 'object', 'description' => 'Values by field name.'],
                            ],
                            'additionalProperties' => false,
                        ],
                    ],
                ],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'required'   => ['id', 'title', 'modified', 'status', 'slug', 'parent', 'final_url', 'edit_url', 'preview_url'],
                'properties' => [
                    'id'          => ['type' => 'integer'],
                    'title'       => ['type' => 'string'],
                    'modified'    => ['type' => 'string'],
                    'status'      => ['type' => 'string'],
                    'slug'        => ['type' => 'string'],
                    'parent'      => ['type' => 'integer'],
                    'final_url'   => ['type' => 'string'],
                    'edit_url'    => ['type' => 'string'],
                    'preview_url' => ['type' => 'string'],
                ],
            ],
            'execute_callback'    => static fn (array $input): array|\WP_Error => PageWriter::update($input, self::catalog(), self::disabled_blocks()),
            'permission_callback' => [self::class, 'can_create'],
            'meta'                => array_replace($meta, [
                'annotations' => [
                    'readonly'    => false,
                    'destructive' => true,
                    'idempotent'  => false,
                ],
            ]),
        ]);
    }

    public static function can_read(): bool
    {
        return current_user_can(self::CAPABILITY);
    }

    public static function can_create(): bool
    {
        return current_user_can(get_post_type_object('page')->cap->create_posts);
    }

    /**
     * @return list<\WP_Ability>
     */
    public static function all(): array
    {
        return array_values(array_filter(
            wp_get_abilities(),
            static fn (\WP_Ability $ability): bool => $ability->get_category() === self::CATEGORY
        ));
    }

    /**
     * Offer only our abilities, each as its own tool. The adapter's generic execute tool
     * would also reach public abilities of other plugins.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function limit_server(array $config): array
    {
        $config['tools'] = array_map(static fn (\WP_Ability $ability): string => $ability->get_name(), self::all());
        $config['resources'] = [];
        $config['prompts'] = [];

        return $config;
    }

    /**
     * @return array<string, mixed>
     */
    public static function site_context(): array
    {
        $context = apply_filters(self::CONTEXT_FILTER, []);

        return is_array($context) ? $context : [];
    }

    /**
     * Only blocks that are switched on. Clients must not learn which other blocks the theme has.
     *
     * @return list<array<string, mixed>>
     */
    public static function catalog(): array
    {
        $catalog = [];

        foreach (self::theme_catalog() as $block) {
            if (! empty($block['enabled'])) {
                unset($block['enabled']);
                $catalog[] = $block;
            }
        }

        return $catalog;
    }

    /**
     * @return list<string>
     */
    private static function disabled_blocks(): array
    {
        return array_column(
            array_filter(self::theme_catalog(), static fn (array $block): bool => empty($block['enabled'])),
            'name'
        );
    }

    /**
     * @return array<array<string, mixed>>
     */
    private static function theme_catalog(): array
    {
        $catalog = apply_filters(self::CATALOG_FILTER, []);

        return is_array($catalog) ? $catalog : [];
    }
}
