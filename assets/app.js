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

const nav = document.querySelector('nav[data-status]');
const tab = nav?.querySelector('[data-suggestions-tab]');
if (tab) {
  let running = nav.dataset.running === '1';
  let timer = null;

  const shortlist = nav.querySelector('[data-shortlist-tab]');

  const paint = (status) => {
    if (shortlist) {
      shortlist.querySelector('.new-count')?.remove();
      shortlist.classList.toggle('has-new', status.drops > 0);
      if (status.drops > 0) {
        const drops = document.createElement('span');
        drops.className = 'new-count';
        drops.textContent = status.drops;
        drops.setAttribute('aria-label', `${status.drops} price drops`);
        shortlist.appendChild(drops);
      }
    }
    tab.querySelector('.new-count, .searching-dot')?.remove();
    tab.classList.toggle('has-new', status.new > 0);
    tab.classList.toggle('is-searching', status.new === 0 && status.running);
    const badge = document.createElement('span');
    if (status.new > 0) {
      badge.className = 'new-count';
      badge.textContent = status.new;
      badge.setAttribute('aria-label', `${status.new} new`);
      tab.appendChild(badge);
    } else if (status.running) {
      badge.className = 'searching-dot';
      badge.setAttribute('aria-label', 'Searching');
      tab.appendChild(badge);
    }
  };

  const finished = () => {
    const panel = document.querySelector('.searching');
    if (!panel) return;
    const busy = document.querySelector('.no-box:not([hidden]), button:disabled')
      || document.querySelector('.note-form input[name="note"]')?.value;
    if (!busy) {
      window.location.reload();
      return;
    }
    panel.querySelector('p').textContent = 'The search has finished.';
    panel.querySelector('[data-show-new]').hidden = false;
  };

  const check = async () => {
    clearTimeout(timer);
    try {
      const response = await fetch(nav.dataset.status, { cache: 'no-store' });
      if (response.ok && !response.redirected) {
        const status = await response.json();
        paint(status);
        if (running && !status.running) finished();
        running = status.running;
      }
    } catch (error) {
      // Try again on the next check.
    }
    if (running) timer = setTimeout(check, 4000);
  };

  if (running) timer = setTimeout(check, 3000);
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') check();
  });
  window.addEventListener('pageshow', (event) => {
    if (event.persisted) check();
  });
}
