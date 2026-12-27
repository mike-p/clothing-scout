document.querySelectorAll('.no-toggle').forEach((button) => {
  button.addEventListener('click', () => {
    const box = button.parentElement?.querySelector('.no-box');
    if (box) {
      box.hidden = !box.hidden;
      const input = box.querySelector('input[name="reason"]');
      if (input && !box.hidden) input.focus();
    }
  });
});

document.querySelectorAll('.no-box input[name="reason"]').forEach((input) => {
  input.addEventListener('keydown', (event) => {
    if (event.key === 'Enter') {
      event.preventDefault();
      input.form.requestSubmit(input.closest('.no-box').querySelector('button[value="no"]'));
    }
  });
});

document.querySelectorAll('form[data-busy]').forEach((form) => {
  form.addEventListener('submit', (event) => {
    const button = event.submitter || form.querySelector('button[type="submit"]');
    if (!button) return;
    // Keep the submitter's name/value in the request before disabling it.
    if (button.name) {
      const hidden = document.createElement('input');
      hidden.type = 'hidden';
      hidden.name = button.name;
      hidden.value = button.value;
      form.appendChild(hidden);
    }
    button.dataset.label = button.textContent;
    button.textContent = form.dataset.busy;
    setTimeout(() => form.querySelectorAll('button').forEach((b) => { b.disabled = true; }), 0);
  });
});

window.addEventListener('pageshow', (event) => {
  if (!event.persisted) return;
  document.querySelectorAll('form[data-busy] button').forEach((b) => {
    b.disabled = false;
    if (b.dataset.label) b.textContent = b.dataset.label;
  });
});
