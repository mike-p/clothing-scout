// Forms on the page, and again on the part that is swapped in once a list is finished.
const wire = (root) => {
  root.querySelectorAll('.no-toggle').forEach((button) => {
    button.addEventListener('click', () => {
      const box = button.closest('form')?.querySelector('.no-box');
      if (box) {
        box.hidden = !box.hidden;
        const input = box.querySelector('input[name="reason"]');
        if (input && !box.hidden) input.focus();
      }
    });
  });

  // Goes to the note box below the cards, ready to type, clear of the sticky header.
  root.querySelectorAll('.note-link').forEach((link) => {
    link.addEventListener('click', (event) => {
      const input = document.getElementById('scout-note');
      if (!input) return;
      event.preventDefault();
      input.focus({ preventScroll: true });
      input.scrollIntoView({ block: 'center' });
    });
  });

  root.querySelectorAll('.no-box input[name="reason"]').forEach((input) => {
    input.addEventListener('keydown', (event) => {
      if (event.key === 'Enter') {
        event.preventDefault();
        input.form.requestSubmit(input.closest('.no-box').querySelector('button[value="no"]'));
      }
    });
  });

  root.querySelectorAll('form[data-busy]').forEach((form) => {
    form.addEventListener('submit', (event) => {
      if (answerCard(form, event)) return;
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
};

// Answering a card: confirm on it, slide it off, then bring the next one into its place.
const ANSWERS = {
  yes: ['Saved to Shortlist', 1],
  good: ['Good pick', 1],
  no: ['Not for me', -1],
  unlike: ['Removed', -1],
};
const still = window.matchMedia('(prefers-reduced-motion: reduce)');
const wait = (ms) => new Promise((done) => { setTimeout(done, ms); });
let sending = 0;
let latest = 0;
let fresh = null;

const toast = (text) => {
  document.querySelector('.toast')?.remove();
  const box = document.createElement('p');
  box.className = 'toast';
  box.setAttribute('role', 'status');
  box.textContent = text;
  document.body.appendChild(box);
  setTimeout(() => box.remove(), 6000);
};

const closeGap = (card) => {
  const grid = card.parentElement;
  const others = [...grid.children].filter((other) => other !== card);
  const before = new Map(others.map((other) => [other, other.getBoundingClientRect()]));
  const next = card.nextElementSibling;
  const oneColumn = getComputedStyle(grid).gridTemplateColumns.split(' ').length === 1;
  const startAtTop = oneColumn && card.getBoundingClientRect().top < 0;
  card.remove();
  // The buttons are at the bottom of a tall card, so start the next one from its top.
  if (startAtTop && next) window.scrollBy({ top: next.getBoundingClientRect().top - 12, behavior: 'instant' });
  if (still.matches) return;
  others.forEach((other) => {
    const from = before.get(other);
    const to = other.getBoundingClientRect();
    const x = from.left - to.left;
    const y = from.top - to.top;
    if (x || y) other.animate([{ transform: `translate(${x}px, ${y}px)` }, { transform: 'none' }], { duration: 420, easing: 'cubic-bezier(.2, .9, .3, 1)' });
  });
};

// The reply is the whole page again, so take the count, the badges and any message from it.
const settle = () => {
  if (!fresh) return;
  const head = '.panel .row > div > p';
  const count = fresh.querySelector(head);
  if (count && document.querySelector(head)) document.querySelector(head).textContent = count.textContent;
  document.querySelectorAll('nav[data-status] a').forEach((link) => {
    const now = [...fresh.querySelectorAll('nav[data-status] a')].find((other) => other.getAttribute('href') === link.getAttribute('href'));
    if (now) { link.innerHTML = now.innerHTML; link.className = now.className; }
  });
  if (sending || document.querySelector('.grid .card')) return;
  const main = document.querySelector('main');
  main.replaceChildren(...fresh.querySelector('main').childNodes);
  // Its contents have moved into this page, so it cannot be used twice.
  fresh = null;
  main.querySelector('.flash')?.remove();
  wire(main);
  window.scrollTo({ top: 0, behavior: 'instant' });
};

const sendAnswer = async (data) => {
  sending += 1;
  latest += 1;
  const turn = latest;
  try {
    const response = await fetch(window.location.href, { method: 'POST', body: new URLSearchParams(data), keepalive: true });
    const page = new DOMParser().parseFromString(await response.text(), 'text/html');
    if (!response.ok || !page.querySelector('nav[data-status]')) throw new Error('Not saved');
    if (turn === latest) fresh = page;
    const message = page.querySelector('.flash')?.textContent ?? '';
    // The card has already said the rest.
    if (data.get('reason') || message.startsWith('That ')) toast(message);
  } finally {
    sending -= 1;
  }
};

const answerCard = (form, event) => {
  const card = form.closest('.grid > .card');
  const data = new FormData(form, event.submitter);
  const answer = ANSWERS[data.get('action') === 'decide' ? data.get('decision') : data.get('action')];
  if (!card || !answer || !form.classList.contains('decide')) return false;
  event.preventDefault();
  if (card.classList.contains('answered')) return true;
  const [text, way] = answer;
  const label = document.createElement('div');
  label.className = 'answer';
  label.setAttribute('role', 'status');
  label.textContent = text;
  label.style.height = `${Math.min(form.offsetHeight, 96)}px`;
  form.hidden = true;
  form.after(label);
  card.classList.add('answered');
  card.classList.toggle('left', way < 0);

  const grid = card.parentElement;
  const place = card.nextElementSibling;
  const saved = sendAnswer(data).then(() => true, () => false);
  const moved = (async () => {
    await wait(500);
    const away = still.matches
      ? [{ opacity: 1 }, { opacity: 0 }]
      : [{ transform: 'none' }, { transform: `translateX(${way * (way > 0 ? window.innerWidth - card.getBoundingClientRect().left + 40 : card.getBoundingClientRect().right + 40)}px) rotate(${way * 4}deg)` }];
    card.style.zIndex = 1;
    card.style.position = 'relative';
    // The time limit is for a tab that is not being drawn, where an animation never ends.
    await Promise.race([card.animate(away, { duration: 280, easing: 'ease-in', fill: 'forwards' }).finished, wait(600)]);
    closeGap(card);
  })();
  Promise.all([saved, moved]).then(([worked]) => {
    if (worked) {
      settle();
      return;
    }
    // Put it back, so nothing looks saved when it was not.
    label.remove();
    form.hidden = false;
    card.classList.remove('answered', 'left');
    card.getAnimations().forEach((animation) => animation.cancel());
    card.removeAttribute('style');
    grid.insertBefore(card, place?.parentElement === grid ? place : null);
    toast('That was not saved. Check your connection and try again.');
  });
  return true;
};

wire(document);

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
  let reviewing = nav.dataset.reviewing === '1';
  let timer = null;

  const shortlist = nav.querySelector('[data-shortlist-tab]');
  const feedback = nav.querySelector('[data-feedback-tab]');
  const profile = nav.querySelector('[data-profile-tab]');

  // Errors show on Profile at every width. A phone has no Feedback tab, so Profile counts the tweaks there too.
  const countProfile = (status) => {
    if (!profile) return;
    profile.querySelectorAll('.new-count').forEach((b) => b.remove());
    profile.classList.toggle('has-new', status.errors > 0);
    [[status.errors, 'wide-only'], [status.tweaks + status.errors, 'phone-only']].forEach(([value, width]) => {
      if (!value) return;
      const badge = document.createElement('span');
      badge.className = `new-count ${width}`;
      badge.textContent = value;
      badge.setAttribute('aria-label', `${value} new`);
      profile.appendChild(badge);
    });
  };

  const count = (link, value, label) => {
    if (!link) return;
    link.querySelector('.new-count')?.remove();
    link.classList.toggle('has-new', value > 0);
    if (value > 0) {
      const badge = document.createElement('span');
      badge.className = 'new-count';
      badge.textContent = value;
      badge.setAttribute('aria-label', `${value} ${label}`);
      link.appendChild(badge);
    }
  };

  const paint = (status) => {
    count(shortlist, status.drops, 'price drops');
    count(feedback, status.tweaks, 'suggested tweaks');
    countProfile(status);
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
    const busy = document.querySelector('.no-box:not([hidden]), .card.answered, button:disabled, .row-actions details[open]')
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
        if (reviewing && !status.reviewing && document.querySelector('[data-reviewing-panel]')) finished();
        running = status.running;
        reviewing = status.reviewing;
      }
    } catch (error) {
      // Try again on the next check.
    }
    if (running || reviewing) timer = setTimeout(check, 4000);
  };

  if (running || reviewing) timer = setTimeout(check, 3000);
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') check();
  });
  window.addEventListener('pageshow', (event) => {
    if (event.persisted) check();
  });
}
