(() => {
  const $ = selector => document.querySelector(selector);
  const theme = $('#theme');
  const root = document.documentElement;
  const syncTheme = () => {
    theme.title = root.dataset.theme === 'dark' ? 'Включить светлую тему' : 'Включить тёмную тему';
    theme.setAttribute('aria-label', theme.title);
  };
  syncTheme();
  theme.onclick = () => {
    root.dataset.theme = root.dataset.theme === 'dark' ? 'light' : 'dark';
    try { localStorage.setItem('lf.theme', root.dataset.theme); } catch { /* session only */ }
    syncTheme();
  };

  const menu = $('.menu');
  const closeMenu = () => {
    $('#sections').classList.remove('open');
    menu.setAttribute('aria-expanded', 'false');
  };
  menu.onclick = () => menu.setAttribute('aria-expanded', $('#sections').classList.toggle('open'));
  document.addEventListener('keydown', e => { if (e.key === 'Escape') closeMenu(); });
  document.addEventListener('click', e => { if (!e.target.closest('.header')) closeMenu(); });

  $('#toggleFilters')?.addEventListener('click', event => {
    const filters = $('#filters');
    filters.hidden = !filters.hidden;
    event.currentTarget.setAttribute('aria-expanded', !filters.hidden);
  });
  $('#sort')?.addEventListener('change', () => $('#search').requestSubmit());
  $('#search')?.addEventListener('formdata', e => {
    for (const [key, value] of [...e.formData]) {
      if (!value || (key === 'type' && value === 'all') || (key === 'sort' && value === 'newest')) e.formData.delete(key);
    }
  });

  let timer;
  function notify(message) {
    const el = $('#toast');
    el.textContent = message;
    el.hidden = false;
    clearTimeout(timer);
    timer = setTimeout(() => { el.hidden = true; }, 3400);
  }

  const errorText = error => error instanceof TypeError ? 'Проверьте соединение и попробуйте ещё раз.' : error.message;
  document.querySelectorAll('[data-save]').forEach(button => {
    button.onclick = async () => {
      button.disabled = true;
      const saved = button.getAttribute('aria-pressed') === 'true';
      try {
        await LF.request('items/' + button.dataset.save + '/favorite', saved ? 'DELETE' : 'POST');
        button.setAttribute('aria-pressed', String(!saved));
        button.title = saved ? 'В избранное' : 'Убрать из избранного';
        button.setAttribute('aria-label', button.title);
        if (saved && location.pathname === '/favorites') {
          if (document.querySelectorAll('.card').length === 1) location.assign('/favorites');
          else location.reload();
          return;
        }
        notify(saved ? 'Убрано из избранного' : 'Добавлено в избранное');
      } catch (error) { notify(errorText(error)); }
      finally { button.disabled = false; }
    };
  });

  $('[data-contact]')?.addEventListener('click', async event => {
    const button = event.currentTarget;
    button.disabled = true;
    try {
      const data = await LF.request('items/' + button.dataset.contact + '/contact');
      const output = $('#contact');
      output.textContent = (data.contact_method === 'telegram' ? '@' : '') + data.value;
      output.hidden = false;
      button.hidden = true;
    } catch (error) { notify(errorText(error)); button.disabled = false; }
  });
  $('#share')?.addEventListener('click', async () => {
    try {
      await navigator.clipboard.writeText(location.origin + location.pathname);
      notify('Ссылка скопирована');
    } catch { window.prompt('Скопируйте ссылку', location.origin + location.pathname); }
  });

  // One submit handler for the API forms, with field-specific 422 feedback.
  document.querySelectorAll('form[data-api]').forEach(form => {
    form.onsubmit = async event => {
      event.preventDefault();
      const button = event.submitter || form.querySelector('[type=submit]');
      if (form.getAttribute('aria-busy') === 'true' || button.disabled) return;
      const question = button.dataset.confirm || form.dataset.confirm;
      if (question && !window.confirm(question)) return;
      const box = form.querySelector('[role=alert]');
      box.hidden = true;
      form.querySelectorAll('[aria-invalid]').forEach(field => field.removeAttribute('aria-invalid'));
      const fields = new FormData(form, button);
      form.setAttribute('aria-busy', 'true');
      button.disabled = true;
      fields.delete('_token'); // LF.request sends the latest XSRF cookie in a header.
      try {
        const response = await LF.request(form.dataset.api, form.dataset.method || 'POST', fields);
        if (form.dataset.api === 'auth/forgot-password') {
          form.hidden = true;
          $('#sent').hidden = false;
        } else if (form.dataset.api === 'items') {
          location.assign('/items/' + response.id);
        } else {
          location.assign(form.dataset.next || '/');
        }
      } catch (error) {
        const key = Object.keys(error.errors || {})[0]?.split('.')[0];
        const control = form.elements.namedItem(key) || form.elements.namedItem(key + '[]');
        control?.setAttribute?.('aria-invalid', 'true');
        control?.focus?.();
        box.textContent = errorText(error);
        box.hidden = false;
        form.removeAttribute('aria-busy');
        box.scrollIntoView({ block: 'nearest' });
        button.disabled = false;
      }
    };
  });

  // Keep old bookmarked hash links usable after switching to server routes.
  function legacy() {
    if (!location.hash.startsWith('#/')) return;
    const [page, query] = location.hash.slice(2).split('?');
    const params = new URLSearchParams(query);
    const routes = { search: '/catalog', auth: '/login', create: '/create', profile: '/profile',
      forgot: '/forgot-password', reset: '/reset-password', matches: '/matches' };
    let path = Object.hasOwn(routes, page) ? routes[page] : '/';
    if (/^item\/\d+$/.test(page)) path = '/items/' + page.split('/')[1];
    if (page === 'matches' && /^\d+$/.test(params.get('item'))) path += '/' + params.get('item');
    location.replace(path + (query ? '?' + params : ''));
  }
  window.addEventListener('hashchange', legacy);
  window.addEventListener('pageshow', event => { if (event.persisted) location.reload(); });
  legacy();
})();
