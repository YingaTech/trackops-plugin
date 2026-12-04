<?php
/**
 * Events loop: upcoming TrackOps events on any page, laid out with the site's own blocks.
 *
 * Works like core's Query Loop. The "TrackOps events loop" block repeats the blocks inside it once
 * per event, and those blocks show the event through block bindings: a Paragraph, Heading, Image
 * or Button connected to the "TrackOps event" source (Attributes panel in the editor) takes its
 * text or URL from the current event. So an event card uses the theme's own blocks and block
 * styles (an Eyebrow paragraph, an Event card group) rather than a fixed design.
 *
 *   <!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"trackops/event","args":{"key":"when"}}}}} -->
 *
 * Keys: see TRACKOPS_EVENT_FIELDS. A bound block with nothing to show (no tag, no image) is left out.
 *
 * With "search" on (for a theme's search results template) the loop shows only events matching the
 * site search (?s=), once each, with a "See all" link to the events listing searched for the same
 * words when there are more. With no search or no match it renders nothing, and so does a Group
 * with the class "trackops-hide-if-no-events" around it (a heading above the loop goes too).
 */

defined('ABSPATH') || exit;

/** Event fields a block can be bound to: key => label. Values come from trackops_event_fields(). */
const TRACKOPS_EVENT_FIELDS = [
    'title' => 'Name, linked to its page',
    'name' => 'Name',
    'when' => 'Dates',
    'also' => 'Other dates',
    'summary' => 'Summary',
    'tag' => 'Tag',
    'soon' => 'Ticket status',
    'image' => 'Image (16:9 crop)',
    'banner' => 'Banner (3:1 crop)',
    'url' => 'Event page address',
];

add_action('init', function () {
    [$js, $ver] = trackops_asset('modules/events/assets/blocks.js');
    wp_register_script('trackops-event-blocks', $js, ['wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-data', 'wp-api-fetch'], $ver, true);
    wp_add_inline_script('trackops-event-blocks', 'window.trackopsEventFields = ' . wp_json_encode(TRACKOPS_EVENT_FIELDS) . ';', 'before');
    [$css, $cssVer] = trackops_asset('modules/events/assets/loop.css');
    wp_register_style('trackops-events-loop', $css, [], $cssVer);

    register_block_bindings_source('trackops/event', [
        'label' => 'TrackOps event',
        'uses_context' => ['trackops/event'],
        'get_value_callback' => function (array $args, WP_Block $block) {
            $event = $block->context['trackops/event'] ?? null;

            return is_array($event) ? ($event[$args['key'] ?? ''] ?? null) : null;
        },
    ]);

    register_block_type(__DIR__ . '/blocks/events-loop', ['render_callback' => 'trackops_render_events_loop']);
});

/** The loop's entries: upcoming events, soonest first, as the fields bindings read. */
function trackops_events_loop_entries(int $count, bool $each, string $q = '', ?int &$total = null): array
{
    $total = 0;
    $r = trackops_api_get('ticketing/events');
    if ($r['status'] !== 200) {
        return [];
    }
    $events = trackops_events_matching($r['body']['events'] ?? [], ['q' => $q, 'from' => '', 'to' => '']);
    $all = trackops_event_entries($events, $each);
    $total = count($all);
    $entries = array_slice($all, 0, max(1, min(24, $count)));

    return array_map(fn ($entry) => trackops_event_fields(...$entry), $entries);
}

function trackops_render_events_loop(array $attrs, string $content, WP_Block $block): string
{
    $search = ! empty($attrs['search']);
    $q = $search ? trim(mb_substr((string) get_query_var('s'), 0, 100)) : '';
    if ($search && $q === '') {
        return '';
    }
    // A search lists each matching event once (at its next date), as the events listing's count does.
    $entries = trackops_events_loop_entries((int) ($attrs['count'] ?? 3), ! $search && ($attrs['repeat'] ?? 'once') === 'each', $q, $total);

    if (! $entries && $search) {
        return '';
    }
    if (! $entries) {
        $empty = trim((string) ($attrs['emptyText'] ?? ''));

        return $empty === '' ? '' : '<p ' . get_block_wrapper_attributes(['class' => 'is-empty']) . '>' . esc_html($empty) . '</p>';
    }

    // As core's Post Template does: render the inner blocks through a null wrapper, so each one goes
    // through the full block pipeline (render_block_data and friends). Rendering them one by one
    // skips that, and theme.json block style variations (an "Event card" group) lose their styles.
    $template = $block->parsed_block;
    $template['blockName'] = 'core/null';
    $context = ['postId' => get_the_ID(), 'postType' => get_post_type()];
    $items = '';
    foreach ($entries as $fields) {
        $inner = (new WP_Block($template, $context + ['trackops/event' => $fields]))->render(['dynamic' => false]);
        // The event's Name link stretches over the whole event (loop.css). With no Name link, its Button does.
        if (! str_contains($inner, 'trackops-ev-link')) {
            $tags = new WP_HTML_Tag_Processor($inner);
            if ($tags->next_tag(['tag_name' => 'a', 'class_name' => 'trackops-ev-button'])) {
                $tags->add_class('trackops-ev-link');
                $inner = $tags->get_updated_html();
            }
        }
        $items .= sprintf('<li class="wp-block-trackops-event"%s>%s</li>', $fields['color'] ? ' style="--trackops-event-color:' . esc_attr($fields['color']) . '"' : '', $inner);
    }

    $html = '<ul ' . get_block_wrapper_attributes() . '>' . $items . '</ul>';
    if ($search && $total > count($entries)) {
        $html .= sprintf(
            '<p class="trackops-events-loop-more"><a href="%s">%s</a></p>',
            esc_url(trackops_events_list_url(['q' => $q])),
            esc_html(sprintf('See all %d events matching “%s”', $total, $q))
        );
    }

    return $html;
}

// A Group with the class "trackops-hide-if-no-events" is left out when no event loop inside it shows events.
add_filter('render_block_core/group', function ($html, $parsed) {
    if (! str_contains($parsed['attrs']['className'] ?? '', 'trackops-hide-if-no-events')) {
        return $html;
    }

    return str_contains($html, '<li class="wp-block-trackops-event"') ? $html : '';
}, 10, 2);

// A block bound to an event field that the event doesn't have (no tag, no image) is left out, not shown empty.
// A Button linking to the event's page is marked, so the loop can make it the event's link when it has no Name link.
add_filter('render_block', function ($html, $parsed, $instance) {
    $bindings = $parsed['attrs']['metadata']['bindings'] ?? null;
    if (! is_array($bindings) || ! $instance instanceof WP_Block) {
        return $html;
    }
    foreach ($bindings as $attr => $binding) {
        if (($binding['source'] ?? '') !== 'trackops/event' || ! in_array($attr, ['content', 'url', 'text'], true)) {
            continue;
        }
        $event = $instance->context['trackops/event'] ?? null;
        if (! is_array($event) || (string) ($event[$binding['args']['key'] ?? ''] ?? '') === '') {
            return '';
        }
    }

    $url = $bindings['url'] ?? [];
    if (($parsed['blockName'] ?? '') === 'core/button' && ($url['source'] ?? '') === 'trackops/event' && ($url['args']['key'] ?? '') === 'url') {
        $tags = new WP_HTML_Tag_Processor($html);
        if ($tags->next_tag('a')) {
            $tags->add_class('trackops-ev-button');
            $html = $tags->get_updated_html();
        }
    }

    return $html;
}, 10, 3);

// The editor's preview of the loop: the same entries, read through the plugin's cached API copy.
add_action('rest_api_init', function () {
    register_rest_route('trackops/v1', '/events-loop', [
        'methods' => 'GET',
        'permission_callback' => fn () => current_user_can('edit_posts'),
        'args' => [
            'count' => ['type' => 'integer', 'default' => 3],
            'repeat' => ['type' => 'string', 'enum' => ['once', 'each'], 'default' => 'once'],
        ],
        'callback' => fn (WP_REST_Request $req) => rest_ensure_response(
            trackops_events_loop_entries((int) $req['count'], $req['repeat'] === 'each')
        ),
    ]);
});
