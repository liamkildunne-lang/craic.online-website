// 'Edit this page': puts the admin's saved wording onto the page, and gives the admin an edit bar.
// Editable parts are marked data-edit="key" in the HTML; the original wording stays in the HTML,
// so "Undo my change" can always put it back.
import { api, me } from '/js/common.js';

const page = location.pathname.endsWith('/') ? location.pathname : location.pathname + '/';
const els = () => [...document.querySelectorAll('[data-edit]')];
const original = new Map(); // key -> { html, href }
for (const el of els()) original.set(el.dataset.edit, { html: el.innerHTML.trim(), href: el.getAttribute('href') });
let saved = {}; // key -> { html, href }

function apply(content) {
  saved = content || {};
  for (const el of els()) {
    const c = saved[el.dataset.edit];
    const o = original.get(el.dataset.edit);
    el.innerHTML = c ? c.html : o.html;
    if (el.tagName === 'A') el.setAttribute('href', c && c.href ? c.href : o.href || '');
  }
}

const loaded = api('content?page=' + encodeURIComponent(page)).then((d) => apply(d.content)).catch(() => {})
  .finally(() => document.documentElement.classList.remove('cms-wait'));

const u = await me();
if (u && u.admin) {
  await loaded;
  const bar = document.createElement('div');
  bar.className = 'cms-bar';
  document.body.append(bar);
  let editing = false;
  let tip = null;

  const idle = () => {
    bar.innerHTML = '<span>You can change the wording on this page.</span><button class="btn small" data-a="edit">Edit this page</button>';
  };
  const busy = () => {
    bar.innerHTML = '<span class="cms-hint">Click any outlined text to change it. Ctrl+B bold, Ctrl+I italics.</span>'
      + '<span class="cms-msg" role="status"></span>'
      + '<button class="btn small ghost" data-a="cancel">Cancel</button><button class="btn small" data-a="save">Save changes</button>';
  };
  const msg = (t) => { const m = bar.querySelector('.cms-msg'); if (m) m.textContent = t; };

  function start() {
    editing = true;
    document.body.classList.add('cms-editing');
    for (const el of els()) {
      el.contentEditable = 'true';
      el.spellcheck = true;
      if (saved[el.dataset.edit]) el.classList.add('cms-changed');
    }
    busy();
  }
  function stop() {
    editing = false;
    document.body.classList.remove('cms-editing');
    tip?.remove();
    tip = null;
    for (const el of els()) { el.removeAttribute('contenteditable'); el.classList.remove('cms-changed', 'cms-reset'); }
    idle();
  }

  // A small box beside the text being edited: link address for buttons, and "Undo my change".
  document.addEventListener('focusin', (e) => {
    const el = e.target.closest?.('[data-edit]');
    if (!editing || !el) return;
    tip?.remove();
    tip = document.createElement('div');
    tip.className = 'cms-tip';
    const key = el.dataset.edit;
    const linkRow = el.tagName === 'A' ? `<label>Goes to <input type="text" value="${(el.getAttribute('href') || '').replace(/"/g, '&quot;')}"></label>` : '';
    const isChanged = saved[key] || el.innerHTML.trim() !== original.get(key).html;
    tip.innerHTML = linkRow + (isChanged ? '<button type="button" class="linkish">Undo my change (back to the original)</button>' : '');
    if (!tip.innerHTML) { tip = null; return; }
    const r = el.getBoundingClientRect();
    tip.style.top = (window.scrollY + r.bottom + 6) + 'px';
    tip.style.left = Math.max(8, window.scrollX + r.left) + 'px';
    document.body.append(tip);
    tip.querySelector('input')?.addEventListener('input', (ev) => el.setAttribute('href', ev.target.value));
    tip.querySelector('button')?.addEventListener('mousedown', (ev) => {
      ev.preventDefault();
      const o = original.get(key);
      el.innerHTML = o.html;
      if (el.tagName === 'A') el.setAttribute('href', o.href || '');
      el.classList.add('cms-reset');
      tip.remove();
      tip = null;
    });
  });
  // Links inside editable text shouldn't navigate away while editing.
  document.addEventListener('click', (e) => {
    if (editing && e.target.closest('[data-edit]')) e.preventDefault();
  }, true);
  // Enter inside a heading or button would add a stray line: keep it to one line there.
  document.addEventListener('keydown', (e) => {
    const el = e.target.closest?.('[data-edit]');
    if (editing && el && e.key === 'Enter' && /^(H\d|A|SPAN)$/.test(el.tagName)) e.preventDefault();
  });
  // Paste as plain text so formatting from Word or a web page doesn't come along.
  document.addEventListener('paste', (e) => {
    if (!editing || !e.target.closest?.('[data-edit]')) return;
    e.preventDefault();
    document.execCommand('insertText', false, e.clipboardData.getData('text/plain'));
  });

  bar.addEventListener('click', async (e) => {
    const a = e.target.closest('button')?.dataset.a;
    if (a === 'edit') start();
    if (a === 'cancel') { apply(saved); stop(); }
    if (a === 'save') {
      const changes = [];
      for (const el of els()) {
        const key = el.dataset.edit;
        const o = original.get(key);
        const s = saved[key];
        const html = el.innerHTML.trim();
        const href = el.tagName === 'A' ? el.getAttribute('href') : null;
        const sameAsOriginal = html === o.html && (href === null || href === o.href);
        if (sameAsOriginal) { if (s) changes.push({ key, reset: true }); continue; }
        if (s && s.html === html && (href === null || href === s.href)) continue;
        changes.push({ key, html, href, original: o.html });
      }
      if (!changes.length) { stop(); return; }
      msg('Saving…');
      try {
        await api('content', { method: 'POST', body: { page, changes } });
        const d = await api('content?page=' + encodeURIComponent(page));
        apply(d.content);
        stop();
        bar.querySelector('span').textContent = `Saved ${changes.length} change${changes.length === 1 ? '' : 's'}. It's live now.`;
      } catch (err) { msg(err.message); }
    }
  });
  idle();
}
