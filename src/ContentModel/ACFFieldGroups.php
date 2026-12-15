<?php

namespace abcnorio\CustomFunc\ContentModel;

final class ACFFieldGroups
{
    private const HIDE_TITLE_POST_TYPES = ['page', 'facility'];

    public static function registerHooks(): void
    {
        add_action('acf/init', [self::class, 'register']);
        add_filter('acf/validate_value', [self::class, 'validateFieldMessage'], 10, 4);
        add_filter('acf/validate_value/key=field_event_end', [self::class, 'validateEventEnd'], 10, 4);
        add_filter('acf/prepare_field/key=field_event_venue_id', [self::class, 'prepareEventVenue']);
    }

    public static function prepareEventVenue(array $field): array
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen?->base !== 'post' || $screen->action !== 'add' || !empty($field['value'])) {
            return $field;
        }

        $post = get_post();
        if ($post?->post_type !== 'event' || $post->post_status !== 'auto-draft') {
            return $field;
        }

        $venue = get_page_by_path('abc-no-rio-event-space', OBJECT, ['venue']);
        if ($venue?->post_status === 'publish') {
            $field['value'] = $venue->ID;
        }

        return $field;
    }

    public static function validateEventEnd($valid, $value, array $field, string $input)
    {
        if ($valid !== true || empty($value)) {
            return $valid;
        }

        $start = $_POST['acf']['field_event_start'] ?? '';

        if ($start !== '' && $value <= $start) {
            return __('End must be after start.', 'abcnorio-func');
        }

        return $valid;
    }

    public static function register(): void
    {
        self::registerEventFields();
        self::registerVenueFields();
        self::registerArticleFields();
        self::registerCollectiveFields();
        self::registerPressItemFields();
        self::registerPageFields();
    }

    private static function registerEventFields(): void
    {
        acf_add_local_field_group([
            'key'      => 'group_event_details',
            'title'    => 'Event Details',
            'show_in_rest' => true,
            'position' => 'side',
            'location' => [
                [
                    [
                        'param'    => 'post_type',
                        'operator' => '==',
                        'value'    => 'event',
                    ],
                ],
            ],
            'fields' => [
                [
                    'key'             => 'field_event_start',
                    'name'            => 'event_start_date',
                    'label'           => __('Start', 'abcnorio-func'),
                    'instructions'    => sprintf(__('Times are in the site timezone (%s).', 'abcnorio-func'), wp_timezone_string()),
                    'type'            => 'date_time_picker',
                    'display_format'  => 'd/m/Y g:i a',
                    'return_format'   => 'Y-m-d H:i:s',
                    'first_day'       => 1,
                    'required'        => 1,
                ],
                [
                    'key'             => 'field_event_end',
                    'name'            => 'event_end_date',
                    'label'           => __('End', 'abcnorio-func'),
                    'type'            => 'date_time_picker',
                    'display_format'  => 'd/m/Y g:i a',
                    'return_format'   => 'Y-m-d H:i:s',
                    'first_day'       => 1,
                ],
                [
                    'key'           => 'field_event_venue_id',
                    'name'          => 'event_venue_id',
                    'label'         => __('Venue', 'abcnorio-func'),
                    'type'          => 'post_object',
                    'post_type'     => ['venue'],
                    'post_status'   => ['publish'],
                    'allow_null'    => 1,
                    'multiple'      => 0,
                    'ui'            => 0,
                    'return_format' => 'id',
                ],
                [
                    'key'           => 'field_event_venue_add',
                    'label'         => '',
                    'type'          => 'message',
                    'esc_html'      => 0,
                    'message'       => '<a href="' . esc_url(admin_url('post-new.php?post_type=venue')) . '" target="_blank" rel="noopener">'
                        . esc_html__('Add venue (opens in new tab)', 'abcnorio-func') . '</a>',
                ],
                [
                    'key'           => 'field_event_tickets_url',
                    'name'          => 'event_tickets_url',
                    'label'         => __('Tickets URL', 'abcnorio-func'),
                    'type'          => 'text',
                    'default_value' => '',
                    'placeholder'   => 'https://example.com/tickets',
                ],
                [
                    'key'           => 'field_event_tickets_cta',
                    'name'          => 'tickets-cta',
                    'label'         => __('Tickets CTA', 'abcnorio-func'),
                    'type'          => 'text',
                    'default_value' => 'Get tickets',
                ],
            ],
        ]);
    }

    private static function registerVenueFields(): void
    {
        acf_add_local_field_group([
            'key'      => 'group_venue_details',
            'title'    => 'Venue Details',
            'show_in_rest' => true,
            'position' => 'normal',
            'location' => [
                [
                    [
                        'param'    => 'post_type',
                        'operator' => '==',
                        'value'    => 'venue',
                    ],
                ],
            ],
            'fields' => [
                [
                    'key'   => 'field_venue_details',
                    'name'  => 'venue_details',
                    'label' => __('Venue Details', 'abcnorio-func'),
                    'type'  => 'text',
                ],
                [
                    'key'   => 'field_venue_additional_details',
                    'name'  => 'venue_additional_details',
                    'label' => __('Additional Details', 'abcnorio-func'),
                    'type'  => 'textarea',
                    'rows'  => 4,
                ],
            ],
        ]);
    }

    private static function registerArticleFields(): void
    {
        acf_add_local_field_group([
            'key'      => 'group_article_details',
            'title'    => 'Article Details',
            'show_in_rest' => true,
            'position' => 'side',
            'location' => [
                [
                    [
                        'param'    => 'post_type',
                        'operator' => '==',
                        'value'    => 'article',
                    ],
                ],
            ],
            'fields' => [
                [
                    'key'             => 'article_date',
                    'name'            => 'article_date',
                    'label'           => __('Date', 'abcnorio-func'),
                    'type'            => 'date_picker',
                    'display_format'  => 'd/m/Y',
                    'return_format'   => 'Y-m-d',
                    'first_day'       => 1,
                    'required'        => 1,
                    'validation_message' => __('Please update Article Details -> Date (article_date).', 'abcnorio-func'),
                ],
            ],
        ]);
    }

    private static function registerCollectiveFields(): void
    {
        acf_add_local_field_group([
            'key' => 'group_collective_details',
            'title' => 'Collective Details',
            'show_in_rest' => true,
            'position' => 'side',
            'location' => [
                [
                    [
                        'param' => 'post_type',
                        'operator' => '==',
                        'value' => 'facility',
                    ],
                ],
            ],
            'fields' => [
                [
                    'key' => 'field_collective_city',
                    'name' => 'collective_city',
                    'label' => __('City', 'abcnorio-func'),
                    'type' => 'text',
                ],
                [
                    'key' => 'field_collective_email',
                    'name' => 'collective_email',
                    'label' => __('Email', 'abcnorio-func'),
                    'type' => 'email',
                ],
                [
                    'key' => 'field_collective_website',
                    'name' => 'collective_website',
                    'label' => __('Website', 'abcnorio-func'),
                    'type' => 'url',
                ],
                [
                    'key' => 'field_collective_since_year',
                    'name' => 'collective_since_year',
                    'label' => __('Active since (year)', 'abcnorio-func'),
                    'type' => 'number',
                    'default_value' => 0,
                    'min' => 0,
                    'step' => 1,
                ],
            ],
        ]);
    }

    private static function registerPressItemFields(): void
    {
        acf_add_local_field_group([
            'key'          => 'group_press_item_details',
            'title'        => 'Press Item Details',
            'show_in_rest' => true,
            'position'     => 'side',
            'location'     => [
                [
                    [
                        'param'    => 'post_type',
                        'operator' => '==',
                        'value'    => 'press_item',
                    ],
                ],
            ],
            'fields' => [
                [
                    'key'   => 'field_press_item_url',
                    'name'  => 'press_item_url',
                    'label' => __('URL', 'abcnorio-func'),
                    'type'  => 'url',
                ],
                [
                    'key'   => 'field_press_item_source',
                    'name'  => 'press_item_source',
                    'label' => __('Source', 'abcnorio-func'),
                    'type'  => 'text',
                ],
                [
                    'key'            => 'field_press_item_date',
                    'name'           => 'press_item_date',
                    'label'          => __('Date', 'abcnorio-func'),
                    'type'           => 'date_picker',
                    'display_format' => 'd/m/Y',
                    'return_format'  => 'Y-m-d',
                    'first_day'      => 1,
                ],
                [
                    'key'   => 'field_press_item_fallback_date_string',
                    'name'  => 'press_item_fallback_date_string',
                    'label' => __('Fallback Date String', 'abcnorio-func'),
                    'type'  => 'text',
                ],
            ],
        ]);
    }

    private static function registerPageFields(): void
    {
        $location = [];

        foreach (self::HIDE_TITLE_POST_TYPES as $postType) {
            $location[] = [
                [
                    'param'    => 'post_type',
                    'operator' => '==',
                    'value'    => $postType,
                ],
            ];
        }

        acf_add_local_field_group([
            'key'          => 'group_page_details',
            'title'        => __('Page Details', 'abcnorio-func'),
            'show_in_rest' => true,
            'position'     => 'side',
            'location'     => $location,
            'fields'       => [
                [
                    'key'           => 'field_page_hide_title',
                    'name'          => 'hide_page_title',
                    'label'         => __('Hide page title', 'abcnorio-func'),
                    'type'          => 'true_false',
                    'ui'            => 1,
                    'default_value' => 0,
                ],
            ],
        ]);
    }

    /**
     * @param true|string $valid
     * @param mixed $value
     * @param array<string, mixed> $field
     * @param string $input
     * @return true|string
     */
    public static function validateFieldMessage($valid, $value, array $field, string $input)
    {
        unset($input);

        if ($valid !== true) {
            return $valid;
        }

        if (empty($field['required']) || empty($field['validation_message'])) {
            return $valid;
        }

        $isEmpty = $value === null
            || (is_string($value) && trim($value) === '')
            || (is_array($value) && $value === []);

        if (! $isEmpty) {
            return $valid;
        }

        return (string) $field['validation_message'];
    }
}