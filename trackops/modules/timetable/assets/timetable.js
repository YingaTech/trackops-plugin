/*
 * TrackOps timetable: month calendar with fares beside it; clicking a day opens its full timetable in a modal.
 * Reads the TrackOps public API straight from the browser. No build step and no dependencies.
 *
 * Mount: <div class="trackops-timetable" data-trackops-timetable data-api="…/v1" data-railway="4" data-book="…">
 * Parts switch on and off with data-fares, data-opening-times, data-good-to-know, data-loco-roster and
 * data-train-locos ("1" or "0"; opening times default off, the rest on).
 */
(function () {
  'use strict';

  /* ---------- helpers ---------- */
  // Every widget class goes through cx() so it's always trackops-prefixed.
  const cx = (...names) => names.join(' ').split(/\s+/).filter(Boolean).map(n => 'trackops-' + n).join(' ');
  const PRIMARY = 'var(--trackops-primary)';
  const MOBILE_MAX = 640; // matches the narrow container query in timetable.css
  const pad = n => String(n).padStart(2, '0');
  const iso = (y, m, d) => `${y}-${pad(m + 1)}-${pad(d)}`;
  const parse = s => { const [y, m, d] = s.split('-').map(Number); return new Date(y, m - 1, d); };
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const fmt = (s, o) => parse(s).toLocaleDateString('en-GB', o);
  const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
  const DOW = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
  const monthIdx = (y, m) => y * 12 + m;
  const todayIso = () => { const d = new Date(); return iso(d.getFullYear(), d.getMonth(), d.getDate()); };
  const colour = c => /^#[0-9a-f]{3,8}$/i.test(c || '') ? c : '';

  const SPARKLE = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9.94 15.5a2 2 0 0 0-1.44-1.44l-6.13-1.58a.5.5 0 0 1 0-.96L8.5 9.94A2 2 0 0 0 9.94 8.5l1.58-6.14a.5.5 0 0 1 .96 0l1.58 6.14a2 2 0 0 0 1.44 1.44l6.13 1.58a.5.5 0 0 1 0 .96l-6.13 1.58a2 2 0 0 0-1.44 1.44l-1.58 6.14a.5.5 0 0 1-.96 0z"/><path d="M20 3v4M22 5h-4M4 17v2M5 18H3"/></svg>';
  // Stand-in for a loco with no photo in TrackOps.
  const PHOTO_ICON = '<svg viewBox="0 0 24 24" width="28" height="28" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="9" cy="10" r="1.6"/><path d="m21 16-5-5-8 8"/></svg>';
  const arrowSvg = d => `<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="${d}"/></svg>`;
  const isHex6 = hex => /^#[0-9a-f]{6}$/i.test(hex || '');
  const rgb = hex => [1, 3, 5].map(n => parseInt(hex.slice(n, n + 2), 16));
  const lum = c => { const [r, g, b] = c.map(v => v / 255).map(v => v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4); return 0.2126 * r + 0.7152 * g + 0.0722 * b; };
  // Readable text on an event colour: white unless the colour is too pale for it, e.g. amber.
  const ink = hex => isHex6(hex) && lum(rgb(hex)) > 0.4 ? '#1f1f1f' : '#fff';
  // Pill text is the timetable colour mixed with black (see .trackops-tt-pill). 70% colour suits most; pale ones
  // (yellow, amber) need more black to reach 4.5:1 on the pill's own tint, so this finds the share that does.
  function pillTone(hex) {
    if (!isHex6(hex)) return '';
    const c = rgb(hex), bg = lum(c.map(v => v * 0.14 + 255 * 0.86));
    let s = 70;
    while (s > 20 && (bg + 0.05) / (lum(c.map(v => v * s / 100)) + 0.05) < 4.5) s -= 5;
    return s === 70 ? '' : `;--trackops-tone:${s}%`;
  }
  const pill = t => `<span class="${cx('tt-pill')}" style="--trackops-c:${colour(t.color) || PRIMARY}${pillTone(t.color)}"><i></i><span>${esc(t.name)}</span></span>`;

  // Loading wireframes: the calendar (same markup as the server prints in module.php) and a day's timetable.
  const skeleton = fares => `<div class="trackops-frame"><div class="trackops-skel${fares ? '' : ' trackops-solo'}" aria-busy="true" aria-label="Loading timetable">
    <div class="trackops-skel-main trackops-cal-main"><div class="trackops-skel-head"><i></i><b></b><b></b></div>
    <div class="trackops-skel-grid">${'<i></i>'.repeat(35)}</div></div>
    ${fares ? `<div class="trackops-skel-side"><i></i>${'<b></b>'.repeat(7)}</div>` : ''}</div></div>`;
  const dayRows = n => `<div class="trackops-skel-table">${'<b></b>'.repeat(n)}</div>`;
  const DAY_SKELETON = `<div class="trackops-skel trackops-skel-day" aria-busy="true" aria-label="Loading timetable">
    <div class="trackops-skel-main"><i class="trackops-skel-label"></i>${dayRows(8)}<i class="trackops-skel-label"></i>${dayRows(8)}</div>
    <div class="trackops-skel-side"><i></i>${'<b></b>'.repeat(4)}<i></i>${'<b></b>'.repeat(3)}</div></div>`;

  // Marks sections with no TrackOps data behind them yet.
  const PH = `<span class="${cx('ph')}">Placeholder</span>`;

  async function getJson(url) {
    const res = await fetch(url, { headers: { Accept: 'application/json' } });
    if (!res.ok) throw new Error(`${res.status} ${url}`);
    return res.json();
  }

  // Railway branding from TrackOps, in a cascade layer so a theme's own --trackops-* overrides still win.
  // Repeats the layer order in case this <style> is parsed before timetable.css (which loads in the footer).
  const branded = new Set();
  function applyBranding(railway, b) {
    if (!b || branded.has(railway)) return;
    branded.add(railway);
    const vars = [['primary', b.primary], ['secondary', b.secondary], ['accent', b.accent], ['text', b.text]]
      .filter(([, v]) => colour(v)).map(([k, v]) => `--trackops-${k}:${v}`).join(';');
    if (!vars) return;
    const style = document.createElement('style');
    style.textContent = `@layer trackops-defaults, trackops-brand, trackops-settings; @layer trackops-brand { .trackops-timetable[data-railway="${railway}"] { ${vars} } }`;
    document.head.appendChild(style);
  }

  // Timing point types collapse to the two rows a public timetable shows.
  const kindOf = t => (t === 'ARRIVE' || t === 'SET_DOWN_ONLY') ? 'ARRIVE' : 'DEPART';

  /* ---------- one widget instance ---------- */
  function mount(root) {
    const railway = root.dataset.railway;
    const base = `${(root.dataset.api || '').replace(/\/+$/, '')}/railways/${encodeURIComponent(railway)}`;
    const bookUrl = root.dataset.book || '';
    const eventsUrl = root.dataset.events || '';
    const show = {
      fares: root.dataset.fares !== '0',
      open: root.dataset.openingTimes === '1',
      notes: root.dataset.goodToKnow !== '0',
      roster: root.dataset.locoRoster !== '0',
      trainLocos: root.dataset.trainLocos !== '0',
    };
    const TODAY = todayIso();
    const now = parse(TODAY);

    const state = {
      y: now.getFullYear(), m: now.getMonth(), first: monthIdx(now.getFullYear(), now.getMonth()), last: null,
      full: null, mobileView: 'cal', mobile: false,
      loading: true, error: false,
      stations: [], currency: '£', donationLabel: 'Donation', fares: null,
      byDate: {}, events: {}, days: {}, dayErrors: {}, notes: {},
    };
    let modalEl = null;
    let dirSeq = 0;

    /* ---------- data ---------- */
    async function loadIndex() {
      // Paged by date cursor; a year ahead is plenty for a public calendar.
      let from = TODAY;
      for (let page = 0; page < 3 && from; page++) {
        const d = await getJson(`${base}/timetables/dates?from=${from}&limit=366`);
        Object.assign(state.events, d.events || {});
        (d.dates || []).forEach(x => { state.byDate[x.date] = x; });
        from = d.nextFrom || null;
      }
    }

    async function load() {
      const [cfg, fares] = await Promise.all([
        getJson(`${base}/ticketing/config`).catch(() => null),
        getJson(`${base}/ticketing/fares`).catch(() => null),
        loadIndex(),
      ]);
      if (cfg) {
        state.stations = (cfg.stations || []).map(s => s.name);
        state.currency = cfg.currencySymbol || state.currency;
        state.donationLabel = cfg.copy?.donationLabel || state.donationLabel;
        // Off by default: the site's own look (Settings → TrackOps → Appearance) is usually what's wanted.
        if (root.dataset.branding === '1') applyBranding(railway, cfg.branding);
      }
      // Point-to-point fares ("matrix") are priced per journey, so a single sidebar price would be wrong; leave them out.
      const flat = (fares?.ticketTypes || []).filter(t => t.pricingMode !== 'matrix');
      state.fares = flat.length ? flat : null;
      const dates = Object.keys(state.byDate).sort().filter(d => info(d));
      if (dates.length) {
        const l = parse(dates[dates.length - 1]);
        state.last = Math.max(state.first, monthIdx(l.getFullYear(), l.getMonth()));
        // Open on the first month with something running; earlier months stay a click back.
        const f = parse(dates[0]);
        state.y = f.getFullYear(); state.m = f.getMonth();
      } else state.last = state.first;
    }

    async function loadDay(date) {
      if (state.days[date] || state.dayErrors[date]) return;
      try {
        const d = await getJson(`${base}/timetables/dates/${date}`);
        // An event's timetable goes by the event's name: the timetable's own is often an internal variant name.
        // When the event has more than one timetable that day, each adds its own name so the headings differ.
        const evName = t => typeof t.event?.name === 'string' ? t.event.name.trim() : '';
        const evKey = t => t.event?.id ?? evName(t);
        const perEvent = new Map();
        (d.timetables || []).forEach(t => { if (evName(t)) perEvent.set(evKey(t), (perEvent.get(evKey(t)) || 0) + 1); });
        const ttName = t => !evName(t) ? t.name : perEvent.get(evKey(t)) > 1 && t.name ? `${evName(t)} - ${t.name}` : evName(t);
        // Loco photos ride on the formation's vehicles; the roster matches them to its locos by display name.
        const photos = tr => (Array.isArray(tr.formation?.vehicles) ? tr.formation.vehicles : [])
          .filter(v => typeof v?.displayName === 'string' && typeof v.photo === 'string' && /^(https?:)?\/\//i.test(v.photo))
          .map(v => [v.displayName, v.photo]);
        state.days[date] = (d.timetables || []).map(t => ({
          name: ttName(t), ownName: t.name || '', description: t.description || '', color: colour(t.color) || PRIMARY, event: t.event || null,
          trains: (t.trains || []).map(tr => ({
            from: tr.from || (tr.times || []).find(x => x.time)?.name || '',
            dir: tr.direction, dirLabel: String(tr.directionLabel || (tr.direction === 'UP' ? 'Up' : 'Down')), dep: tr.departure, name: tr.name, locos: tr.locomotives || [],
            photos: photos(tr),
            times: (tr.times || []).filter(x => x.time).map(x => [x.name, kindOf(x.type), x.time]),
          })),
        }));
        (d.events || []).forEach(e => { state.events[e.id] = { ...state.events[e.id], ...e }; });
        // Good to know: each timetable's notes in timetable order, then each event's. Timetables from the same
        // template (or an event's and the base one) carry the same notes, so a repeat is shown once.
        const seen = new Set();
        state.notes[date] = [...(d.timetables || []), ...(d.events || [])].flatMap(x => Array.isArray(x.notes) ? x.notes : [])
          .filter(n => typeof n?.text === 'string' && n.text.trim())
          .map(n => ({ title: typeof n.title === 'string' ? n.title.trim() : '', text: n.text.trim() }))
          .filter(n => { const k = n.title + '\n' + n.text; return !seen.has(k) && seen.add(k); });
      } catch (e) {
        state.dayErrors[date] = true;
      }
    }

    /* ---------- model ---------- */
    function info(date) {
      const d = state.byDate[date];
      if (!d) return null;
      const base = (d.timetables || []).filter(t => !t.event);
      const events = (d.eventIds || []).map(id => ({ id, ...state.events[id] })).filter(e => e.name);
      if (!base.length && !events.length) return null;
      const color = colour(base[0]?.color) || colour(events[0]?.color) || PRIMARY;
      return { date, base, events, color };
    }

    function weeks(y, m) {
      const lead = (new Date(y, m, 1).getDay() + 6) % 7;
      const days = new Date(y, m + 1, 0).getDate();
      const cells = [];
      for (let i = 0; i < lead; i++) cells.push({ out: true });
      for (let d = 1; d <= days; d++) { const date = iso(y, m, d); cells.push({ date, day: d, info: date < TODAY ? null : info(date) }); }
      while (cells.length % 7) cells.push({ out: true });
      // Weeks that are entirely in the past are dropped rather than shown empty.
      const gone = c => c.out || c.date < TODAY;
      return cells.filter((c, n, all) => !all.slice(n - n % 7, n - n % 7 + 7).every(gone));
    }

    function monthLegend(y, m) {
      const tts = new Map();
      let ev = false;
      for (const c of weeks(y, m)) {
        if (!c.info) continue;
        c.info.base.forEach(t => tts.set(t.name, colour(t.color) || PRIMARY));
        if (c.info.events.length) ev = true;
      }
      return { tts: [...tts], ev };
    }

    // Day state modifiers (unprefixed; cx() prefixes them).
    function flags(c) {
      if (c.out) return 'out';
      const f = [c.date < TODAY ? 'past' : c.info ? 'run' : 'off'];
      if (c.date === TODAY) f.push('today');
      return f.join(' ');
    }

    // Screen reader name for a running day: the date and what runs, e.g. "Saturday 2 January: Winter Steam Gala".
    const dayLabel = c => `${fmt(c.date, { weekday: 'long', day: 'numeric', month: 'long' })}: ${[...c.info.base, ...c.info.events].map(x => x.name).join(', ')}`;

    const canPrev = () => monthIdx(state.y, state.m) > state.first;
    const canNext = () => monthIdx(state.y, state.m) < state.last;
    function shift(n) {
      const t = Math.min(Math.max(monthIdx(state.y, state.m) + n, state.first), state.last);
      state.y = Math.floor(t / 12); state.m = t % 12;
      render();
    }

    const money = p => state.currency + (p / 100).toFixed(2);
    const bookLink = (date, eventId) => bookUrl
      ? `${bookUrl.split('#')[0]}#date=${date}${eventId ? `&event=${encodeURIComponent(eventId)}` : ''}`
      : '';

    /* ---------- desktop month (grid + fares sidebar) ---------- */
    function monthGrid(y, m) {
      const cells = weeks(y, m);
      const any = cells.some(c => c.info);
      return `${any ? '' : `<p class="${cx('month-note')}">No trains running in ${MONTHS[m]}.</p>`}
        <div class="${cx('dow')}">${DOW.map(d => `<span>${d}</span>`).join('')}</div>
        <div class="${cx('grid')}">${cells.map(pillCell).join('')}</div>`;
    }

    function desktopMonth() {
      // Buttons name the month they go to; the end you can't go past is hidden, not greyed.
      const adj = n => MONTHS[(state.m + n + 12) % 12];
      const side = faresCard();
      return `<div class="${cx('cal-wrap', side ? '' : 'solo')}"><div class="${cx('cal-main')}">
          <div class="${cx('tt-head')}">
            <h2 class="${cx('tt-title')}">${MONTHS[state.m]} ${state.y}</h2>
            <div class="${cx('month-nav')}">
              <button type="button" class="${cx('month-prev')}" data-shift="-1" ${canPrev() ? '' : 'disabled'}><span aria-hidden="true">‹</span> ${adj(-1)}</button>
              <button type="button" class="${cx('month-next')}" data-shift="1" ${canNext() ? '' : 'disabled'}>${adj(1)} <span aria-hidden="true">›</span></button>
            </div>
          </div>
          ${monthGrid(state.y, state.m)}
        </div>
        ${side ? `<div class="${cx('side-stack')}">${side}</div>` : ''}
      </div>`;
    }

    // Card per day with timetable pill and event chips; opens the full timetable.
    function pillCell(c) {
      if (c.out) return `<div class="${cx('cell out')}"></div>`;
      const i = c.info;
      const action = i ? `data-full="${c.date}" aria-label="${esc(dayLabel(c))}"` : 'disabled';
      return `<button type="button" class="${cx('cell', flags(c))}" ${action}${i ? ` style="--trackops-c:${i.color}"` : ''}>
        <span class="${cx('cell-top')}"><span class="${cx('num')}">${c.day}</span></span>
        ${i ? i.base.map(pill).join('') : ''}
        ${i ? i.events.map(e => `<span class="${cx('ev-chip')}" style="--trackops-c:${colour(e.color) || 'var(--trackops-secondary)'};--trackops-ink:${ink(e.color)}"><span>${SPARKLE}${esc(e.name)}</span></span>`).join('') : ''}
      </button>`;
    }

    // Sidebar: fares straight from the API's ticket types.
    function faresCard() {
      if (!show.fares || !state.fares) return '';
      const types = state.fares;
      const groups = {};
      types.forEach(t => (groups[t.group || ''] ||= []).push(t));
      const hasDonation = types.some(t => t.donationPrice);
      return `<div class="${cx('side-card')}"><h4>Fares</h4>
        <table class="${cx('fares')}">
          ${hasDonation ? `<thead><tr><th></th><th>Standard</th><th>${esc(state.donationLabel)}</th></tr></thead>` : ''}
          ${Object.entries(groups).map(([g, ts]) => `<tbody>
            ${g ? `<tr class="${cx('fares-group')}"><th colspan="3">${esc(g)}</th></tr>` : ''}
            ${ts.map(t => `<tr><td>${esc(t.label.trim())}</td>${!t.price ? `<td colspan="2">Free</td>` : `<td>${money(t.price)}</td><td>${t.donationPrice ? money(t.donationPrice) : ''}</td>`}</tr>`).join('')}
          </tbody>`).join('')}
        </table>
      </div>`;
    }

    /* ---------- mobile month ---------- */
    function mobileTop() {
      const adj = n => MONTHS[(state.m + n + 12) % 12];
      return `<div class="${cx('m-top')}">
        <div class="${cx('m-head')}"><button type="button" class="${cx('m-arrow')}" data-shift="-1" ${canPrev() ? '' : 'disabled'} aria-label="${adj(-1)}">${arrowSvg('M15 5l-7 7 7 7')}</button>
          <h2>${MONTHS[state.m]} ${state.y}</h2>
          <button type="button" class="${cx('m-arrow')}" data-shift="1" ${canNext() ? '' : 'disabled'} aria-label="${adj(1)}">${arrowSvg('M9 5l7 7-7 7')}</button></div>
        <div class="${cx('m-switch')}"><button type="button" data-mview="cal" class="${cx(state.mobileView === 'cal' ? 'on' : '')}">Calendar</button><button type="button" data-mview="list" class="${cx(state.mobileView === 'list' ? 'on' : '')}">List</button></div>
      </div>`;
    }

    function mobileCal() {
      const cells = weeks(state.y, state.m);
      const { tts, ev } = monthLegend(state.y, state.m);
      return `<div class="${cx('m-pad')}">
        <div class="${cx('m-grid')}">${DOW.map(d => `<span class="${cx('m-dow')}">${d[0]}</span>`).join('')}
        ${cells.map(c => {
          if (c.out) return `<span class="${cx('m-cell out')}"></span>`;
          const i = c.info;
          // Filled with the timetable colour(s), or the event's on an event-only day.
          const cols = i ? (i.base.length ? i.base.map(t => t.color) : i.events.map(e => e.color)).map(colour).filter(Boolean) : [];
          return `<button type="button" class="${cx('m-cell', flags(c), cols.length > 1 ? 'split' : '', i?.events.length ? 'ev' : '')}" ${i ? `data-full="${c.date}" aria-label="${esc(dayLabel(c))}"` : 'disabled'} style="--trackops-c:${cols[0] || PRIMARY};--trackops-c2:${cols[1] || cols[0] || PRIMARY};--trackops-ink:${ink(cols[0])}">${c.day}</button>`;
        }).join('')}</div>
        <div class="${cx('m-legend')}">${tts.map(([n, c]) => `<span class="${cx('chip')}" style="--trackops-c:${c}"><i></i>${esc(n)}</span>`).join('')}${ev ? `<span class="${cx('chip evk')}"><i></i>Special event</span>` : ''}</div>
        ${faresCard()}
      </div>`;
    }

    function mobileList() {
      const cells = weeks(state.y, state.m).filter(c => c.info && c.date >= TODAY);
      let html = '', wk = null;
      for (const c of cells) {
        const dt = parse(c.date);
        const mon = new Date(dt); mon.setDate(dt.getDate() - ((dt.getDay() + 6) % 7));
        if (mon.toDateString() !== wk) { wk = mon.toDateString(); html += `<div class="${cx('ag-wk')}">Week of ${mon.toLocaleDateString('en-GB', { day: 'numeric', month: 'short' })}</div>`; }
        const i = c.info;
        html += `<button type="button" class="${cx('ag-row')}" data-full="${c.date}">
          <span class="${cx('ag-date')}" style="--trackops-c:${i.color};--trackops-ink:${ink(i.color)}"><small>${DOW[(dt.getDay() + 6) % 7]}</small><b>${c.day}</b></span>
          <span class="${cx('ag-main')}">
            ${c.date === TODAY ? `<span class="${cx('ag-today')}">Today</span>` : ''}
            ${i.base.map(pill).join('')}
            ${i.events.map(e => `<span class="${cx('ag-ev')}" style="--trackops-c:${colour(e.color) || 'var(--trackops-secondary)'}">${e.thumb ? `<img src="${esc(e.thumb)}" alt="">` : SPARKLE}${esc(e.name)}</span>`).join('')}
          </span></button>`;
      }
      return `<div class="${cx('ag-list')}">${html || `<div class="${cx('ag-empty')}">No trains scheduled this month yet.</div>`}</div>`;
    }

    /* ---------- full day timetable (modal) ---------- */
    // "Friday, 16 October 2026" — if it has to wrap, it wraps after the weekday.
    const dateTitle = date => `<span class="${cx('nowrap')}">${fmt(date, { weekday: 'long' })},</span> <span class="${cx('nowrap')}">${fmt(date, { day: 'numeric', month: 'long', year: 'numeric' })}</span>`;

    // Station order for a set of trains: the railway's own list when it covers them, else the longest UP run.
    function stationOrder(trains) {
      const used = new Set(trains.flatMap(t => t.times.map(x => x[0])));
      if (state.stations.length && [...used].every(s => state.stations.includes(s))) return state.stations;
      const up = trains.filter(t => t.dir === 'UP').sort((a, b) => b.times.length - a.times.length)[0];
      const order = up ? [...new Set(up.times.map(x => x[0]))] : [];
      used.forEach(s => order.includes(s) || order.push(s));
      return order;
    }

    function dirTable(trains, dir, color, ttNames, S) {
      const list = trains.filter(t => t.dir === dir).sort((a, b) => a.dep.localeCompare(b.dep));
      if (!list.length) return '';
      const order = dir === 'UP' ? S : [...S].reverse();
      const pos = st => order.indexOf(st);
      // Per train: first/last call position, and time per station+type.
      const tr = list.map(t => {
        const calls = {};
        t.times.forEach(([st, type, time]) => calls[st + '|' + type] = time);
        const ps = t.times.map(x => pos(x[0]));
        return { t, calls, first: Math.min(...ps), last: Math.max(...ps) };
      });
      const rows = [];
      order.forEach((st, p) => {
        const types = new Set(list.flatMap(t => t.times.filter(x => x[0] === st).map(x => x[1])));
        if (!types.size) return;
        const kinds = types.has('ARRIVE') && types.has('DEPART') ? ['ARRIVE', 'DEPART'] : [...types];
        kinds.forEach((k, n) => rows.push({ st, p, k, sub: n > 0, span: kinds.length }));
      });
      const body = rows.map(r => `<tr>
          ${r.sub ? '' : `<th class="${cx('tt-station')}" scope="row" rowspan="${r.span}">${esc(r.st)}</th>`}
          <th class="${cx('tt-kind', r.span > 1 || r.k === 'ARRIVE' ? '' : 'tt-kind-plain')}" scope="row">${r.k === 'ARRIVE' ? `Arr<span class="${cx('long')}">ive</span>` : `Dep<span class="${cx('long')}">art</span>`}</th>
          ${tr.map(x => {
            const v = x.calls[r.st + '|' + r.k];
            if (v) return `<td class="${cx('tt-time')}">${esc(v)}</td>`;
            const stops = x.t.times.some(y => y[0] === r.st);
            if (!stops && r.p > x.first && r.p < x.last) return `<td class="${cx('tt-time pass')}">pass</td>`;
            return `<td class="${cx('tt-time')}"></td>`;
          }).join('')}<td class="${cx('tt-fill')}"></td></tr>`).join('');
      // Only show per-train names when they add something beyond the timetable's name (shown or own).
      const note = t => t.name && !ttNames.some(n => n.toLowerCase().startsWith(t.name.toLowerCase())) ? t.name : '';
      // And the train's loco(s), small underneath, unless switched off.
      const locos = t => show.trainLocos ? t.locos.join(' & ') : '';
      const th = t => `${note(t) ? `<span class="${cx('tt-train')}">${esc(note(t))}</span>` : ''}${locos(t) ? `<span class="${cx('tt-loco')}">${esc(locos(t))}</span>` : ''}`;
      const head = tr.some(x => th(x.t)) ? `<thead><tr><td class="${cx('tt-station')}"></td><td class="${cx('tt-kind')}"></td>${tr.map(x => `<th scope="col">${th(x.t)}</th>`).join('')}<td class="${cx('tt-fill')}"></td></tr></thead>` : '';
      // Label from where these trains actually start and go (furthest call), not the line ends.
      const calls = list.flatMap(t => t.times.map(x => pos(x[0])));
      const label = `Starting at ${esc(order[Math.min(...calls)])}, ${esc(list[0].dirLabel.toLowerCase())} to ${esc(order[Math.max(...calls)])}`;
      // Train columns are sized as if there are at least 3, so quiet days line up with busy ones.
      // The label is the table's caption for screen readers; the visible copy sits outside the scroller so it stays
      // centred and still while the trains scroll. The scroller is a labelled region so a keyboard can scroll it.
      const id = `trackops-dir-${++dirSeq}`;
      return `<div><div class="${cx('f-dir')}" id="${id}" aria-hidden="true">${label}</div><div class="${cx('tt-wrap')}" style="--trackops-ink:${ink(color)}">${nudge(-1)}<div class="${cx('scroll')}" role="region" aria-labelledby="${id}" tabindex="0"><table class="${cx('tt')}" style="--trackops-c:${color};--trackops-tw:${(76 / Math.max(tr.length, 3)).toFixed(2)}%"><caption class="${cx('sr-only')}">${label}</caption>${head}<tbody>${body}</tbody></table></div>${nudge(1)}</div></div>`;
    }

    // Arrow buttons over the edge fades; each shows only while there's more to see that way. Out of the tab order:
    // the scroller itself is focusable and scrolls with the arrow keys.
    const nudge = d => `<button type="button" class="${cx('tt-nudge', d < 0 ? 'prev' : 'next')}" data-nudge="${d}" tabindex="-1" aria-label="${d < 0 ? 'Earlier' : 'Later'} trains">${arrowSvg(d < 0 ? 'M15 5l-7 7 7 7' : 'M9 5l7 7-7 7')}</button>`;

    // Event-only days get the wide card with the 3:1 banner crop; cards beside a timetable use the 16:9 thumb.
    const evImg = (e, wide) => {
      const src = wide ? e.image || e.thumb : e.thumb;
      return src ? `<img src="${esc(src)}" alt="">` : '';
    };
    // An event's page (events module). Only the id matters to the server; the name is for reading.
    const eventLink = e => eventsUrl && e.id
      ? `${eventsUrl}${[e.name.normalize('NFKD').replace(/\p{M}/gu, '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, ''), e.id].filter(Boolean).join('-')}/`
      : '';
    const evActions = (e, date) => {
      const href = e.comingSoon ? '' : bookLink(date, e.id);
      const more = eventLink(e);
      return e.comingSoon || href || more ? `<div class="${cx('ev-actions')}">${e.comingSoon ? `<span class="${cx('ev-soon')}">Tickets coming soon</span>` : ''}${href ? `<a class="${cx('ev-book')}" href="${esc(href)}">Book</a>` : ''}${more ? `<a class="${cx('ev-more')}" href="${esc(more)}">More about this event</a>` : ''}</div>` : '';
    };

    // Placeholder until opening times come from TrackOps.
    function openSection(S) {
      const rows = [
        { name: 'Station café', where: S[0] || 'Main station', hours: '09:30 – 16:30' },
        { name: 'Gift shop', where: S[0] || 'Main station', hours: '10:00 – 16:00' },
      ];
      return `<section class="${cx('f-sec')}"><h3>Opening times${PH}</h3>
        ${rows.map(f => `<div class="${cx('open-row')}"><div><b>${esc(f.name)}</b><span>${esc(f.where)}</span></div><em>${esc(f.hours)}</em></div>`).join('')}
      </section>`;
    }

    // Plain text from TrackOps: a blank line starts a new paragraph, a single line break stays one.
    const paras = text => text.replace(/\r\n?/g, '\n').split(/\n\s*\n/).map(p => `<p>${esc(p.trim()).replace(/\n/g, '<br>')}</p>`).join('');

    // The day's notes from its timetables and events. Every untitled note goes under one "Good to know", where the
    // first of them falls; titled notes in a row with the same heading share it.
    function notesSection(date) {
      const groups = [];
      let untitled = null;
      (show.notes && state.notes[date] || []).forEach(n => {
        if (!n.title && untitled) return untitled.texts.push(n.text);
        const title = n.title || 'Good to know';
        const last = groups[groups.length - 1];
        if (last?.title === title) last.texts.push(n.text);
        else groups.push({ title, texts: [n.text] });
        if (!n.title) untitled = groups[groups.length - 1];
      });
      return groups.map(g => `<section class="${cx('f-sec')}"><h3>${esc(g.title)}</h3><div class="${cx('notes')}">${g.texts.map(paras).join('')}</div></section>`).join('');
    }

    function fullDay(date) {
      const i = info(date);
      const loaded = state.days[date];
      const failed = state.dayErrors[date];
      const sub = i ? [...i.base.map(t => t.name), ...(i.base.length ? [] : i.events.map(e => e.name))].join(' + ') : 'No trains running';
      const head = `<header class="${cx('f-head pelmet')}"${i ? ` style="--trackops-c:${i.color};--trackops-ink:${ink(i.color)}"` : ''}>
          <button type="button" class="${cx('back')}" data-close>✕ Close</button>
          <div class="${cx('f-title')}"><h2 id="trackops-modal-title">${dateTitle(date)}</h2><p>${esc(sub)}</p></div></header>`;

      if (!loaded) {
        const body = failed
          ? `<div class="${cx('f-body solo')}"><div class="${cx('f-main')}"><div class="${cx('f-none')}">Sorry, this day’s timetable couldn’t be loaded. Please try again later.</div></div></div>`
          : `<div class="${cx('f-body')}">${DAY_SKELETON}</div>`;
        return `<article class="${cx('full')}">${head}${body}</article>`;
      }

      // Only timetables with public trains get a table. One without trains could mean many things (facilities-only
      // day, times still to come, ...) and the API doesn't say which, so we never guess: we show the railway's own
      // description of it if there is one, then what's open and good to know; with none of those, only that there are
      // no times to show.
      const day = loaded.filter(t => t.trains.length);
      if (!day.length && !i?.events.length) {
        const descs = loaded.filter(t => t.description).map(t => `<section class="${cx('f-sec')}" style="--trackops-c:${t.color}">
            <h3><i></i>${esc(t.name)}</h3><p class="${cx('tt-desc')}">${esc(t.description)}</p></section>`).join('');
        const extra = descs + (show.open ? openSection(state.stations) : '') + notesSection(date);
        const body = !loaded.length ? `<div class="${cx('f-none')}">Sorry, there are no trains running on this date.</div>`
          : extra || `<div class="${cx('f-none')}">There are no train times to show for this date.</div>`;
        return `<article class="${cx('full')}">${head}<div class="${cx('f-body solo', loaded.length ? 'quiet' : '')}"><div class="${cx('f-main')}">${body}</div></div></article>`;
      }
      const noTimetable = i && !day.length;
      const S = stationOrder(day.flatMap(t => t.trains));
      const events = i?.events.length ? `<section class="${cx('f-sec f-evsec')}"><h3>Special events</h3><div class="${cx('f-evs', noTimetable ? 'wide' : '')}">${i.events.map(e => `
          <div class="${cx('f-ev')}" style="--trackops-c:${colour(e.color) || PRIMARY}">${evImg(e, noTimetable)}<div>
            ${e.tag ? `<span class="${cx('tag')}">${esc(e.tag)}</span>` : ''}<b>${esc(e.name)}</b>${e.summary ? `<p>${esc(e.summary)}</p>` : ''}${evActions(e, date)}</div></div>`).join('')}</div></section>` : '';

      const tables = day.map(t => `<section class="${cx('f-sec')}" style="--trackops-c:${t.color}">
          ${day.length > 1 ? `<h3><i></i>${esc(t.name)}</h3>` : ''}
          <div class="${cx('f-dirs')}">${dirTable(t.trains, 'UP', t.color, [t.name, t.ownName], S)}${dirTable(t.trains, 'DOWN', t.color, [t.name, t.ownName], S)}</div>
        </section>`).join('');

      // Engine roster: each loco with every departure it hauls, grouped by the station it leaves from, stations in
      // line order: "Kidderminster 10:15 & 14:00", then "Bridgnorth 12:10" on the next line.
      const locos = new Map();
      day.forEach(t => t.trains.forEach(tr => tr.locos.forEach(l => {
        if (!locos.has(l)) locos.set(l, new Map());
        const from = locos.get(l);
        if (tr.from && tr.dep) from.set(tr.from, (from.get(tr.from) || new Set()).add(tr.dep));
      })));
      const photos = new Map();
      day.forEach(t => t.trains.forEach(tr => tr.photos.forEach(([n, src]) => photos.has(n) || photos.set(n, src))));
      const locoImg = l => photos.has(l) ? `<img src="${esc(photos.get(l))}" alt="${esc(l)}" loading="lazy">` : PHOTO_ICON;
      const lineOrder = st => { const n = S.indexOf(st); return n < 0 ? S.length : n; };
      const andList = xs => xs.length > 1 ? `${xs.slice(0, -1).join(', ')} & ${xs[xs.length - 1]}` : xs[0];
      const departures = from => from.size
        ? [...from].sort((a, b) => lineOrder(a[0]) - lineOrder(b[0]))
          .map(([st, ts]) => `<span><span class="${cx('loco-from')}">${esc(st)}</span> ${esc(andList([...ts].sort()))}</span>`).join('')
        : '<span>Running today</span>';
      const roster = !show.roster ? '' : locos.size ? `<section class="${cx('f-sec')}"><h3>Loco Roster</h3><div class="${cx('roster')}">${[...locos].map(([l, from]) =>
          `<div class="${cx('loco')}"><span class="${cx('loco-img')}">${locoImg(l)}</span><div><b>${esc(l)}</b><span class="${cx('loco-deps')}">${departures(from)}</span></div></div>`
        ).join('')}</div></section>`
        : (day.length ? `<section class="${cx('f-sec')}"><h3>Loco Roster</h3><p class="${cx('p-none')}">The loco roster for this date hasn't been released yet.</p></section>` : '');

      const book = bookLink(date);
      // With nothing for the sidebar (no booking link, parts switched off), the timetables take the full width.
      const side = `${book && day.length ? `<a class="${cx('btn solid')}" href="${esc(book)}">Book tickets for ${fmt(date, { day: 'numeric', month: 'short' })}</a>` : ''}${events}${day.length && show.open ? openSection(S) : ''}${roster}${notesSection(date)}`;
      return `<article class="${cx('full')}">${head}
        ${noTimetable ? `<div class="${cx('f-body solo')}"><div class="${cx('f-main')}">${events}${notesSection(date)}</div></div>` : `<div class="${cx('f-body', side ? '' : 'solo')}">
          <div class="${cx('f-main')}">${day.length ? tables : `<div class="${cx('f-none')}">Sorry, there are no trains running on this date.</div>`}</div>
          ${side ? `<aside class="${cx('f-side')}">${side}</aside>` : ''}
        </div>`}
      </article>`;
    }

    /* ---------- render ---------- */
    function render() {
      // The server already printed the wireframe; only draw it if it isn't there (e.g. a mount added later).
      if (state.loading) { if (!root.querySelector('.trackops-skel')) root.innerHTML = skeleton(show.fares); return; }
      if (state.error) { root.innerHTML = `<div class="${cx('frame')}"><p class="${cx('loading')}">Sorry, the timetable couldn’t be loaded. Please try again later.</p></div>`; return; }
      root.innerHTML = `<div class="${cx('frame')}">${state.mobile ? mobileTop() + (state.mobileView === 'cal' ? mobileCal() : mobileList()) : desktopMonth()}</div>`;
    }

    function renderModal() {
      if (!state.full) {
        if (modalEl) { edges.disconnect(); modalEl.remove(); modalEl = null; document.documentElement.classList.remove('trackops-modal-open'); }
        return;
      }
      if (!modalEl) {
        // Its own widget root on <body>, so theme containers (overflow, transforms) can't clip it.
        modalEl = document.createElement('div');
        modalEl.className = `trackops-timetable ${cx('modal-bg')}`;
        modalEl.dataset.railway = railway;
        modalEl.dataset.bg = '';
        modalEl.setAttribute('role', 'dialog');
        modalEl.setAttribute('aria-modal', 'true');
        modalEl.setAttribute('aria-labelledby', 'trackops-modal-title');
        modalEl.addEventListener('click', onClick);
        document.body.appendChild(modalEl);
        document.documentElement.classList.add('trackops-modal-open');
      }
      edges.disconnect();
      modalEl.innerHTML = fullDay(state.full);
      // Resizes (window, fonts landing, layout switch) change what overflows, so re-measure on each.
      modalEl.querySelectorAll(`.${cx('scroll')}`).forEach(el => { edges.observe(el); edges.observe(el.firstElementChild); });
      modalEl.querySelector('[data-close]')?.focus({ preventScroll: true });
    }

    let opener = null;
    async function openFull(date, from) {
      opener = from || null;
      state.full = date;
      renderModal();
      if (!state.days[date]) {
        await loadDay(date);
        if (state.full === date) renderModal();
      }
    }
    function closeFull() {
      state.full = null;
      renderModal();
      opener?.focus?.({ preventScroll: true });
    }

    function onClick(e) {
      if (e.target.matches?.('[data-bg]')) return closeFull();
      const t = e.target.closest('button, a');
      if (!t) return;
      const ds = t.dataset;
      if (ds.shift) shift(Number(ds.shift));
      else if (ds.mview) { state.mobileView = ds.mview; render(); }
      else if (ds.full) openFull(ds.full, t);
      else if ('close' in ds) closeFull();
      else if (ds.nudge) nudgeScroll(t.parentElement.querySelector(`.${cx('scroll')}`), Number(ds.nudge));
    }

    root.addEventListener('click', onClick);
    document.addEventListener('keydown', e => {
      if (!state.full || !modalEl) return;
      if (e.key === 'Escape') closeFull();
      else if (e.key === 'Tab') trapFocus(e, modalEl);
    });

    // Mobile layout follows the widget's own width, not the viewport, so it suits whatever column it's in.
    new ResizeObserver(() => {
      const mobile = root.clientWidth <= MOBILE_MAX;
      if (mobile !== state.mobile) { state.mobile = mobile; render(); }
    }).observe(root);
    state.mobile = root.clientWidth <= MOBILE_MAX;

    // Watches the open modal's scrollers.
    const edges = new ResizeObserver(es => es.forEach(x => measureEdges(x.target.closest(`.${cx('scroll')}`))));

    root.dataset.trackopsMounted = '';
    load()
      .catch(() => { state.error = true; })
      .finally(() => { state.loading = false; render(); });
    render();
  }

  // Timetable scroller edges: a fade on the right while more trains are hidden, and one beside the frozen station
  // column once scrolled. Neither shows when every train fits.
  function syncEdges(el) {
    const wrap = el.parentElement;
    wrap.classList.toggle('trackops-scrolled', el.scrollLeft > 1);
    wrap.classList.toggle('trackops-more', el.scrollLeft + el.clientWidth < el.scrollWidth - 1);
  }
  // Frozen column widths (Arrive/Depart sticks just right of the station names, however wide they are) and the
  // scrollbar's height, so the fades stop above it. Only a scroller that overflows is a tab stop.
  function measureEdges(el) {
    if (!el?.isConnected) return;
    const wrap = el.parentElement;
    const st = el.querySelector('tbody .trackops-tt-station'), kind = el.querySelector('tbody .trackops-tt-kind');
    if (st && kind) {
      wrap.style.setProperty('--trackops-st', st.offsetWidth + 'px');
      wrap.style.setProperty('--trackops-frozen', st.offsetWidth + kind.offsetWidth + 'px');
    }
    wrap.style.setProperty('--trackops-sb', el.offsetHeight - el.clientHeight + 'px');
    el.tabIndex = el.scrollWidth > el.clientWidth + 1 ? 0 : -1;
    syncEdges(el);
  }
  document.addEventListener('scroll', e => e.target.classList?.contains('trackops-scroll') && syncEdges(e.target), true);

  // Scroll most of a screen of trains, keeping one in view for context.
  function nudgeScroll(el, dir) {
    if (!el) return;
    const frozen = parseFloat(getComputedStyle(el.parentElement).getPropertyValue('--trackops-frozen')) || 0;
    const smooth = !matchMedia('(prefers-reduced-motion: reduce)').matches;
    el.scrollBy({ left: dir * Math.max(80, (el.clientWidth - frozen) * 0.8), behavior: smooth ? 'smooth' : 'auto' });
  }

  // Tab and Shift+Tab cycle through the open modal rather than escaping to the page behind it.
  function trapFocus(e, box) {
    const f = [...box.querySelectorAll('a[href], button:not([disabled]):not([tabindex="-1"]), [tabindex="0"]')].filter(x => x.getClientRects().length);
    if (!f.length) return;
    const first = f[0], last = f[f.length - 1], at = document.activeElement;
    if (!box.contains(at) || (e.shiftKey && at === first) || (!e.shiftKey && at === last)) {
      e.preventDefault();
      (e.shiftKey ? last : first).focus();
    }
  }

  // Viewport width without the scrollbar, for the full-width breakout in timetable.css.
  const setVw = () => document.documentElement.style.setProperty('--trackops-vw', document.documentElement.clientWidth + 'px');
  // Observing <html> also catches the scrollbar appearing as the page grows, which fires no resize event.
  new ResizeObserver(setVw).observe(document.documentElement);
  setVw();

  function init() {
    document.querySelectorAll('[data-trackops-timetable]:not([data-trackops-mounted])').forEach(mount);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();
