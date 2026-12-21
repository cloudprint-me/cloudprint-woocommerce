(() => {
  const button = document.querySelector('#cpwoo_layout [data-cpwoo-preview]');
  if (!button) return;
  const form = button.form;
  const frame = form.querySelector('iframe');
  const open = form.querySelector('[data-cpwoo-open]');
  // Let browsers without an embedded viewer open PDFs with their native application.
  if (!navigator.pdfViewerEnabled) return;
  button.formTarget = frame.name;
  let timer;
  form.addEventListener('submit', event => {
    clearTimeout(timer);
    if (event.submitter === button) {
      frame.hidden = false;
      open.hidden = false;
    }
  });
  form.addEventListener('change', () => {
    if (frame.hidden) return;
    clearTimeout(timer);
    timer = setTimeout(() => form.requestSubmit(button), 350);
  });
})();
