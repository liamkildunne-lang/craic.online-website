// Shared by every page: the API helper, the header's sign-in state and the mobile menu.
export async function api(path, { method = 'GET', body } = {}) {
  const res = await fetch('/api/' + path, {
    method,
    credentials: 'same-origin',
    headers: body !== undefined || method !== 'GET' ? { 'Content-Type': 'application/json', 'X-Craic': '1' } : {},
    body: body !== undefined ? JSON.stringify(body) : undefined,
  });
  let data = {};
  try { data = await res.json(); } catch { /* not JSON */ }
  if (!res.ok) {
    const err = new Error(data.error || (res.status >= 500 ? 'The server had a problem. Try again in a minute.' : 'Something went wrong.'));
    err.status = res.status;
    throw err;
  }
  return data;
}

let mePromise = null;
export function me() {
  if (!mePromise) mePromise = api('me').then((d) => d.user).catch(() => null);
  return mePromise;
}

export const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

export function showMsg(el, text, ok = false) {
  el.textContent = text;
  el.className = 'msg ' + (ok ? 'ok' : 'err');
  el.classList.toggle('hidden', !text);
}

// header: mobile menu + "Sign in" / name
const menuBtn = document.querySelector('.menu-btn');
const nav = document.querySelector('.nav');
menuBtn?.addEventListener('click', () => {
  const open = nav.classList.toggle('open');
  menuBtn.setAttribute('aria-expanded', String(open));
});

const authLink = document.getElementById('nav-auth');
if (authLink) {
  me().then((u) => {
    if (u) {
      authLink.textContent = `👤 ${u.name}`;
      authLink.href = '/account/';
    }
  });
}

const year = document.getElementById('year');
if (year) year.textContent = new Date().getFullYear();
