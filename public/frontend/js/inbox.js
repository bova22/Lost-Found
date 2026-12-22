// Refresh only the count while this tab is visible. No message bodies are fetched.
(() => {
  const button = document.querySelector('.inbox-link');
  if (!button) return;
  const badge = button.querySelector('span');
  const prompt = document.getElementById('freshReplies');
  const initial = Number(button.dataset.count);
  let count = initial;
  let timer;
  let running = false;
  let expired = false;

  function schedule() {
    clearTimeout(timer);
    if (!document.hidden && !expired) timer = setTimeout(refresh, 30000);
  }

  async function refresh() {
    if (document.hidden || running || expired) return;
    running = true;
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 8000);
    try {
      const result = await fetch(button.dataset.check, {
        credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
        headers: { Accept: 'text/plain', 'X-Requested-With': 'XMLHttpRequest' },
      });
      if (result.status === 401 || result.redirected) {
        expired = true;
        badge.hidden = true;
        return;
      }
      if (!result.ok) return;
      const text = (await result.text()).trim();
      if (!/^\d+$/.test(text)) return;
      const next = Number(text);
      if (next === count) return;
      badge.hidden = next === 0;
      badge.textContent = next > 99 ? '99+' : String(next);
      button.setAttribute('aria-label', 'Отклики, новых ' + next);
      if (prompt) prompt.hidden = next <= initial;
      if (next > count) {
        const toast = document.getElementById('toast');
        const message = 'У вас новый отклик';
        toast.textContent = message;
        toast.hidden = false;
        setTimeout(() => { if (toast.textContent === message) toast.hidden = true; }, 3500);
      }
      count = next;
    } catch { /* Offline or slow connection. Keep the last known count. */ }
    finally {
      clearTimeout(timeout);
      running = false;
      schedule();
    }
  }

  document.addEventListener('visibilitychange', () => document.hidden ? schedule() : refresh());
  window.addEventListener('online', refresh);
  schedule();
})();
