(() => {
  const input = document.getElementById('image');
  const label = document.getElementById('drop-label');
  const drop = document.getElementById('drop');
  if (!input || !label || !drop) return;

  input.addEventListener('change', () => {
    const file = input.files && input.files[0];
    label.textContent = file ? file.name : 'Drop a PNG/JPEG 3D render, or click to choose';
  });

  ['dragenter', 'dragover'].forEach((ev) => {
    drop.addEventListener(ev, (e) => {
      e.preventDefault();
      drop.classList.add('over');
    });
  });
  ['dragleave', 'drop'].forEach((ev) => {
    drop.addEventListener(ev, (e) => {
      e.preventDefault();
      drop.classList.remove('over');
    });
  });
  drop.addEventListener('drop', (e) => {
    const files = e.dataTransfer && e.dataTransfer.files;
    if (files && files.length) {
      input.files = files;
      label.textContent = files[0].name;
    }
  });
})();
