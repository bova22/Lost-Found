// Apply the saved palette before the stylesheet loads.
(() => {
  let theme;
  try { theme = localStorage.getItem('lf.theme'); } catch { /* private browsing */ }
  document.documentElement.dataset.theme = ['light', 'dark'].includes(theme)
    ? theme : matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
})();
