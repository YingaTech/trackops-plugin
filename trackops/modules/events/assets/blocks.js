// TrackOps events loop, in the editor: the block, and the "TrackOps event" binding source.
// The first event's blocks can be edited; the others are previews of the same blocks with their own
// event, and clicking one makes it the editable one (as core's Query Loop does). No build step.
(function (wp) {
  const { createElement: el, Fragment, useEffect, useState, memo } = wp.element;
  const { registerBlockType, registerBlockBindingsSource } = wp.blocks;
  const {
    useBlockProps, useInnerBlocksProps, InnerBlocks, InspectorControls, BlockContextProvider,
    __experimentalUseBlockPreview: useBlockPreview, store: blockEditorStore,
  } = wp.blockEditor;
  const { PanelBody, RangeControl, SelectControl, TextControl, ToggleControl, Notice } = wp.components;
  const { useSelect } = wp.data;
  const apiFetch = wp.apiFetch;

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
    const { count, repeat, emptyText, search } = attributes;
    const [entries, setEntries] = useState(null);
    const [error, setError] = useState(false);
    const [activeKey, setActiveKey] = useState(null);
    const blocks = useSelect(select => select(blockEditorStore).getBlocks(clientId), [clientId]);

    useEffect(() => {
      let live = true;
      apiFetch({ path: `/trackops/v1/events-loop?count=${count}&repeat=${repeat}` })
        .then(list => { if (live) { setEntries(list); setError(false); } })
        .catch(() => { if (live) { setEntries([]); setError(true); } });
      return () => { live = false; };
    }, [count, repeat]);

    // Until the events arrive (or when there are none) the blocks are edited against sample values.
    const list = entries && entries.length ? entries : [null];
    const keyOf = entry => (entry ? entry.key : 'sample');
    const active = list.some(e => keyOf(e) === activeKey) ? activeKey : keyOf(list[0]);

    const inspector = el(InspectorControls, null,
      el(PanelBody, { title: 'Events' },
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
        !search && el(TextControl, { label: 'When there are no events', value: emptyText, onChange: v => setAttributes({ emptyText: v }), help: 'Leave blank to show nothing.', __next40pxDefaultSize: true })
      )
    );

    return el(Fragment, null,
      inspector,
      error && el(Notice, { status: 'warning', isDismissible: false }, 'Events can’t be loaded from TrackOps right now, so sample values are shown. Check the Railway ID under Settings → TrackOps.'),
      entries && !entries.length && !error && el(Notice, { status: 'info', isDismissible: false }, 'No upcoming events in TrackOps. Visitors will see: “' + (emptyText || 'nothing') + '”.'),
      // Core hands the layout (grid, gap) classes over for the block to place, as Post Template does.
      el('ul', useBlockProps({ className: layoutClassNames }), list.map(entry => el(BlockContextProvider, { key: keyOf(entry), value: { [KEY]: entry } },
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
