(() => {
  const input = document.getElementById('photos');
  if (input) {
    const preview = document.getElementById('preview');
    let urls = [];
    input.onchange = () => {
      urls.forEach(url => URL.revokeObjectURL(url));
      urls = [];
      preview.replaceChildren();
      const files = Array.from(input.files);
      const error = files.length > Number(input.dataset.limit) ? 'Выберите не более пяти фотографий.'
        : files.some(file => file.size > Number(input.dataset.kb) * 1024) ? 'Каждая фотография должна быть не больше 5 МБ.'
        : files.some(file => !['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) ? 'Выберите изображения JPG, PNG или WebP.' : '';
      input.setCustomValidity(error);
      preview.hidden = Boolean(error) || !files.length;
      if (error) return input.reportValidity();
      files.forEach((file, i) => {
        const image = new Image();
        image.alt = 'Предпросмотр фото ' + (i + 1);
        image.src = URL.createObjectURL(file);
        urls.push(image.src);
        preview.append(image);
      });
    };
    return;
  }
  const main = document.getElementById('zoom');
  const dialog = document.getElementById('lightbox');
  const thumbs = [...document.querySelectorAll('.thumb')];
  let selected = 0;
  function show(index) {
    if (thumbs.length) {
      selected = (index + thumbs.length) % thumbs.length;
      thumbs.forEach((button, i) => button.setAttribute('aria-pressed', i === selected));
      const image = thumbs[selected].firstElementChild.cloneNode(true);
      image.removeAttribute('loading');
      main.replaceChildren(image);
    }
    if (dialog.open) {
      document.getElementById('large').replaceChildren(main.firstElementChild.cloneNode(true));
      document.getElementById('counter').textContent = (selected + 1) + ' из ' + thumbs.length;
    }
  }
  thumbs.forEach((button, index) => { button.onclick = () => show(index); });
  main.onclick = () => {
    document.getElementById('galleryNav').hidden = thumbs.length < 2;
    dialog.showModal();
    show(selected);
  };
  document.getElementById('exitPhoto').onclick = () => dialog.close();
  document.querySelectorAll('[data-shift]').forEach(button => {
    button.onclick = () => show(selected + Number(button.dataset.shift));
  });
  dialog.onkeydown = event => {
    if (event.key === 'ArrowLeft') show(selected - 1);
    if (event.key === 'ArrowRight') show(selected + 1);
  };
})();
