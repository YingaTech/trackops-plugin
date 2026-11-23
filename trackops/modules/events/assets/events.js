// TrackOps events listing: switch between list and grid without a reload, and keep the URL tidy.
// The page works without this: the layout links and the search form are plain links and a GET form.
document.querySelectorAll('.trackops-events-list').forEach(root => {
  const form = root.querySelector('.trackops-ev-filter');
  const viewInput = form?.querySelector('input[name="view"]');
  const from = form?.querySelector('input[name="from"]');
  const to = form?.querySelector('input[name="to"]');
  const links = root.querySelectorAll('[data-view-link]');

  links.forEach(link => link.addEventListener('click', e => {
    if (e.metaKey || e.ctrlKey || e.shiftKey || e.button) return;
    e.preventDefault();
    const view = link.dataset.viewLink;
    root.dataset.view = view;
    links.forEach(l => l === link ? l.setAttribute('aria-current', 'true') : l.removeAttribute('aria-current'));
    if (viewInput) {
      viewInput.value = view;
      viewInput.disabled = view === root.dataset.defaultView;
    }
    history.replaceState(history.state, '', link.href);
  }));

  // "To" can't be before "From".
  from?.addEventListener('change', () => {
    if (!to) return;
    to.min = from.value || from.min;
    if (to.value && from.value && to.value < from.value) to.value = from.value;
  });

  // Leave empty fields out of the URL: ?q=santa, not ?q=santa&from=&to=.
  form?.addEventListener('submit', () => {
    form.querySelectorAll('input[name]').forEach(input => { if (!input.value) input.disabled = true; });
  });
  // Coming back to the page from the browser cache: undo that.
  window.addEventListener('pageshow', () => {
    form?.querySelectorAll('input[name]:not([name="view"])').forEach(input => { input.disabled = false; });
  });
});
