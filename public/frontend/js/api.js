/** Same-origin Sanctum session. A mutation always uses the latest CSRF cookie. */
window.LF = {
  async request(path, method = 'GET', body = null) {
    const headers = { Accept: 'application/json' };
    if (method !== 'GET') {
      const csrf = () => document.cookie.split('; ').find(part => part.startsWith('XSRF-TOKEN='));
      if (!csrf()) await fetch('/sanctum/csrf-cookie', { credentials: 'same-origin' });
      headers['X-XSRF-TOKEN'] = decodeURIComponent((csrf() || '').slice('XSRF-TOKEN='.length));
    }
    const response = await fetch('/api/' + path, { method, headers, body, credentials: 'same-origin' });
    if (response.status === 204) return null;
    const json = await response.json().catch(() => null);
    if (!response.ok || !json) {
      const errors = json?.errors || {};
      const message = response.status === 419 ? 'Сессия истекла. Обновите страницу и повторите действие.'
        : Object.values(errors).flat()[0] || json?.message || 'Не удалось получить ответ сервера.';
      throw Object.assign(new Error(message), { errors, status: response.status });
    }
    return json.data;
  },
};
