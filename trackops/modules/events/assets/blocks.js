// TrackOps events loop, in the editor: the block, and the "TrackOps event" binding source.
// In the Strip and Grid designs the plugin draws the events itself, previewed from the server. In "Your own
// blocks" the first event's blocks can be edited; the others are previews of the same blocks with their own
// event, and clicking one makes it the editable one (as core's Query Loop does). No build step.
(function (wp) {
  const { createElement: el, Fragment, useEffect, useState, memo } = wp.element;
  const { registerBlockType, registerBlockBindingsSource } = wp.blocks;
  const {
    useBlockProps, useInnerBlocksProps, InnerBlocks, InspectorControls, BlockContextProvider,
    __experimentalUseBlockPreview: useBlockPreview, store: blockEditorStore,
  } = wp.blockEditor;
  const { PanelBody, RangeControl, SelectControl, TextControl, ToggleControl, Notice, FormTokenField } = wp.components;
  const { useSelect } = wp.data;
  const apiFetch = wp.apiFetch;
  const ServerSideRender = wp.serverSideRender;

  const KEY = 'trackops/event';
  const FIELDS = window.trackopsEventFields || {};
  // Shown before the events arrive, and for blocks outside a loop.
  const SAMPLE = {
    title: '<a href="#">Event name</a>', name: 'Event name', when: 'Sat 5 Dec', also: 'Also 12 Dec',
    summary: 'A line or two about the event, from TrackOps.', tag: 'Tag', soon: 'Tickets coming soon', image: '', banner: '', url: '#',
  };

  registerBlockBindingsSource({
    name: KEY,
    usesContext: [KEY],
    getValues({ bindings, context }) {
      const event = context[KEY] || SAMPLE;
      const values = {};
      Object.entries(bindings).forEach(([attr, binding]) => { values[attr] = event[binding.args?.key] ?? ''; });
      return values;
    },
    canUserEditValue: () => false,
    getFieldsList: () => Object.entries(FIELDS).map(([key, label]) => ({ label, type: 'string', args: { key } })),
  });

  const bind = (attr, key) => ({ metadata: { bindings: { [attr]: { source: KEY, args: { key } } } } });
  const TEMPLATE = [
    ['core/group', { layout: { type: 'default' } }, [
      // 16:9: the ratio TrackOps frames the listing crop at.
      ['core/image', { aspectRatio: '16/9', scale: 'cover', ...bind('url', 'image') }],
      ['core/paragraph', { fontSize: 'small', ...bind('content', 'when') }],
      ['core/heading', { level: 3, ...bind('content', 'title') }],
      ['core/paragraph', bind('content', 'summary')],
    ]],
  ];

  function EditableEvent() {
    const props = useInnerBlocksProps({ className: 'wp-block-trackops-event' }, { template: TEMPLATE, __unstableDisableLayoutClassNames: true });
    return el('li', props);
  }

  const EventPreview = memo(function ({ blocks, isHidden, onActivate }) {
    const props = useBlockPreview({ blocks, props: { className: 'wp-block-trackops-event' } });
    return el('li', {
      ...props,
      tabIndex: 0,
      role: 'button',
      style: { display: isHidden ? 'none' : undefined, cursor: 'pointer' },
      onClick: onActivate,
      onKeyDown: e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); onActivate(); } },
    });
  });

  function Edit({ attributes, setAttributes, clientId, __unstableLayoutClassNames: layoutClassNames }) {
    const { design = 'blocks', count, repeat, emptyText, search, searchBox } = attributes;
    const ownBlocks = design === 'blocks';
    const saved = [...(attributes.categories || []), ...(attributes.excludeCategories || [])];
    // The site search ignores categories (its "See all" link opens the listing, which has none).
    const only = search ? '' : (attributes.categories || []).join(',');
    const exclude = search ? '' : (attributes.excludeCategories || []).join(',');
    const [entries, setEntries] = useState(null);
    const [categories, setCategories] = useState([]);
    const [error, setError] = useState(false);
    const [activeKey, setActiveKey] = useState(null);
    const blocks = useSelect(select => select(blockEditorStore).getBlocks(clientId), [clientId]);
    // Core hands the layout (grid, gap) classes over for the block to place, as Post Template does. Only its own-blocks
    // design uses them: the presets lay their events out themselves.
    const blockProps = useBlockProps({ className: ownBlocks ? layoutClassNames : undefined });

    useEffect(() => {
      let live = true;
      const query = new URLSearchParams({ count, repeat, only, exclude });
      apiFetch({ path: `/trackops/v1/events-loop?${query}` })
        .then(res => { if (live) { setEntries(res.entries || []); setCategories(res.categories || []); setError(false); } })
        .catch(() => { if (live) { setEntries([]); setError(true); } });
      return () => { live = false; };
    }, [count, repeat, only, exclude]);

    // Categories are saved by key and shown by label. A key TrackOps no longer sends shows as itself.
    const labelOf = key => (categories.find(c => c.key === key) || {}).label || key;
    const keyFor = token => {
      const label = typeof token === 'string' ? token : token.value;
      return (categories.find(c => c.label === label) || {}).key || (saved.includes(label) ? label : null);
    };
    const categoryField = (label, attr) => el(FormTokenField, {
      label,
      value: (attributes[attr] || []).map(labelOf),
      suggestions: categories.map(c => c.label),
      onChange: tokens => setAttributes({ [attr]: [...new Set(tokens.map(keyFor).filter(Boolean))] }),
      __experimentalExpandOnFocus: true,
      __experimentalShowHowTo: false,
      __experimentalValidateInput: token => categories.some(c => c.label === token),
      __next40pxDefaultSize: true,
      __nextHasNoMarginBottom: true,
    });

    // Until the events arrive (or when there are none) the blocks are edited against sample values.
    const list = entries && entries.length ? entries : [null];
    const keyOf = entry => (entry ? entry.key : 'sample');
    const active = list.some(e => keyOf(e) === activeKey) ? activeKey : keyOf(list[0]);

    const inspector = el(InspectorControls, null,
      el(PanelBody, { title: 'Events' },
        el(SelectControl, {
          label: 'Design', value: design, __next40pxDefaultSize: true,
          options: [
            { label: 'Strip: event colour down the left', value: 'strip' },
            { label: 'Grid: cards, as on the events page', value: 'grid' },
            { label: 'Your own blocks', value: 'blocks' },
          ],
          onChange: v => setAttributes({ design: v }),
          help: ownBlocks ? 'Design one event with the blocks inside the loop; it repeats for each event.' : 'Ready-made, in your TrackOps branding. The pictures drop out on narrow screens. Columns fit the width, so the Layout settings aren’t used.',
        }),
        el(RangeControl, { label: 'How many', min: 1, max: 24, value: count, onChange: v => setAttributes({ count: v || 1 }), __next40pxDefaultSize: true }),
        el(SelectControl, {
          label: 'Events on several dates', value: repeat, __next40pxDefaultSize: true,
          options: [{ label: 'Show once, at the next date', value: 'once' }, { label: 'Show on each date', value: 'each' }],
          onChange: v => setAttributes({ repeat: v }),
          help: repeat === 'once' ? 'Each event appears once; its other dates can be shown with the "Other dates" field.' : 'An event on separate dates appears for each of them. Consecutive days stay together.',
        }),
        el(ToggleControl, {
          label: 'Match the site search', checked: !!search, onChange: v => setAttributes({ search: v }), __nextHasNoMarginBottom: true,
          help: search ? 'For a search results template: only events matching the search are shown, once each, with a link to see them all. Nothing shows when none match.' : 'Shows upcoming events.',
        }),
        !search && el(ToggleControl, {
          label: 'Search box', checked: !!searchBox, onChange: v => setAttributes({ searchBox: v }), __nextHasNoMarginBottom: true,
          help: searchBox ? 'Visitors can search the events in this loop, on this page.' : 'Adds a search box above the events.',
        }),
        !search && el(TextControl, { label: 'When there are no events', value: emptyText, onChange: v => setAttributes({ emptyText: v }), help: 'Leave blank to show nothing.', __next40pxDefaultSize: true })
      ),
      el(PanelBody, { title: 'Categories' },
        search
          ? el('p', null, 'Not used with the site search: every matching event is shown.')
          // Saved filters stay visible (and removable) even when the list can't be loaded.
          : categories.length || saved.length
            ? el(Fragment, null,
              !categories.length && el('p', null, error ? 'Categories can’t be loaded from TrackOps right now.' : 'Loading categories…'),
              categoryField('Show only', 'categories'),
              el('div', { style: { height: 16 } }),
              categoryField('Leave out', 'excludeCategories'),
              el('p', { className: 'components-base-control__help', style: { marginTop: 8 } },
                'Leave both empty to show every event. Categories are set on each event in TrackOps.'))
            : el('p', null, entries === null ? 'Loading categories…' : error ? 'Categories can’t be loaded from TrackOps right now.' : 'TrackOps hasn’t sent any categories yet.')
      )
    );

    if (!ownBlocks) {
      return el(Fragment, null,
        inspector,
        el('div', blockProps, el(ServerSideRender, { block: 'trackops/events-loop', attributes, skipBlockSupportAttributes: true }))
      );
    }

    return el(Fragment, null,
      inspector,
      error && el(Notice, { status: 'warning', isDismissible: false }, 'Events can’t be loaded from TrackOps right now, so sample values are shown. Check the Railway ID under Settings → TrackOps.'),
      entries && !entries.length && !error && el(Notice, { status: 'info', isDismissible: false }, (only || exclude ? 'No upcoming events in these categories.' : 'No upcoming events in TrackOps.') + ' Visitors will see: “' + (emptyText || 'nothing') + '”.'),
      // A look at the search box, not a working one: searching happens on the published page.
      searchBox && !search && entries && entries.length > 0 && el('div', { className: 'trackops-events-loop-search' },
        el('div', { className: 'wp-block-search wp-block-search__button-outside wp-block-search__text-button' },
          el('div', { className: 'wp-block-search__inside-wrapper' },
            el('input', { className: 'wp-block-search__input', type: 'search', placeholder: 'Search events', disabled: true }),
            el('button', { className: 'wp-block-search__button wp-element-button', type: 'button', disabled: true }, 'Search')))),
      el('ul', blockProps, list.map(entry => el(BlockContextProvider, { key: keyOf(entry), value: { [KEY]: entry } },
        keyOf(entry) === active ? el(EditableEvent) : null,
        entry ? el(EventPreview, { blocks, isHidden: keyOf(entry) === active, onActivate: () => setActiveKey(keyOf(entry)) }) : null
      )))
    );
  }

  registerBlockType('trackops/events-loop', {
    edit: Edit,
    save: () => el(InnerBlocks.Content),
  });
})(window.wp);
