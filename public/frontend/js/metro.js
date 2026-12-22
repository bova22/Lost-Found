// Ordinary links remain usable without JavaScript. Enhance only the diagram itself.
(() => {
  const panel = document.getElementById('metro');
  if (!panel) return;
  let pending;

  function centerStation() {
    const viewport = panel.querySelector('.map-canvas');
    const active = panel.querySelector('.stop[aria-current] .target');
    if (!active) return;
    const rect = active.getBoundingClientRect();
    const box = viewport.getBoundingClientRect();
    viewport.scrollBy(rect.left - box.left + (rect.width - box.width) / 2,
      rect.top - box.top + (rect.height - box.height) / 2);
  }

  async function loadStation(url, keepFocus, fromHistory = false) {
    pending?.abort();
    const task = new AbortController();
    pending = task;
    panel.setAttribute('aria-busy', 'true');
    try {
      const response = await fetch(url, { signal: task.signal, credentials: 'same-origin' });
      if (!response.ok) throw new Error();
      const parsed = new DOMParser().parseFromString(await response.text(), 'text/html');
      const next = parsed.getElementById('metro');
      if (task.signal.aborted) return;
      if (!next) return location.assign(url);
      panel.replaceChildren(...next.children);
      if (!fromHistory) history.pushState(null, '', url);
      centerStation();
      if (keepFocus) panel.querySelector(keepFocus)?.focus({ preventScroll: true });
    } catch (error) {
      if (!task.signal.aborted) location.assign(url);
    } finally {
      if (!task.signal.aborted) panel.removeAttribute('aria-busy');
    }
  }

  panel.addEventListener('click', event => {
    const link = event.target.closest('[data-map-link]');
    if (!link || event.button || event.ctrlKey || event.shiftKey || event.altKey || event.metaKey) return;
    event.preventDefault();
    const focus = link.matches('.stop') ? '.stop[aria-current]' : '.tabs [aria-current]';
    loadStation(link.getAttribute('href'), focus);
  });
  panel.addEventListener('change', event => {
    const form = event.target.closest('#chooseStation');
    if (form) loadStation(form.action + '?' + new URLSearchParams(new FormData(form)), 'select');
  });
  window.addEventListener('popstate', () => loadStation(location.href, null, true));
  centerStation();
})();
