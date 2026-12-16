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

export const AREAS = [
  ['manchester', 'Greater Manchester'],
  ['antrim', 'Co. Antrim'],
  ['ireland', 'Elsewhere in Ireland'],
  ['uk', 'Elsewhere in the UK'],
  ['world', 'Elsewhere in the world'],
];
export const areaLabel = (k) => (AREAS.find((a) => a[0] === k) || [])[1] || '';

export const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

export function showMsg(el, text, ok = false) {
  el.textContent = text;
  el.className = 'msg ' + (ok ? 'ok' : 'err');
  el.classList.toggle('hidden', !text);
}

// header: the same menu on every page, the menu button for phones, and "Sign in" / name.
// Pages written with a short menu get the full one here; the admin page has its own (data-nav="admin").
const NAV = [['/#apps', 'Apps'], ['/track/', 'Craic Track'], ['/craic-gaa-27/', 'Craic GAA 27'], ['/news/', 'News']];
const nav = document.querySelector('.site-head .nav');
if (nav && !nav.dataset.nav && !nav.querySelector('a[href="/news/"]')) {
  const auth = nav.querySelector('#nav-auth');
  nav.querySelectorAll('a:not(#nav-auth)').forEach((a) => a.remove());
  for (const [href, label] of NAV) {
    const a = Object.assign(document.createElement('a'), { href, textContent: label });
    if (href !== '/#apps' && location.pathname.startsWith(href)) a.setAttribute('aria-current', 'page');
    nav.insertBefore(a, auth);
  }
  if (auth) auth.classList.add('btn');
}
let menuBtn = document.querySelector('.site-head .menu-btn');
if (nav && !menuBtn) {
  menuBtn = Object.assign(document.createElement('button'), { className: 'menu-btn', type: 'button', textContent: '☰' });
  menuBtn.setAttribute('aria-label', 'Menu');
  menuBtn.setAttribute('aria-expanded', 'false');
  nav.before(menuBtn);
}
const closeMenu = () => { nav?.classList.remove('open'); menuBtn?.setAttribute('aria-expanded', 'false'); };
menuBtn?.addEventListener('click', (e) => {
  e.stopPropagation();
  const open = nav.classList.toggle('open');
  menuBtn.setAttribute('aria-expanded', String(open));
});
document.addEventListener('click', (e) => { if (nav?.classList.contains('open') && !nav.contains(e.target)) closeMenu(); });
document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && nav?.classList.contains('open')) { closeMenu(); menuBtn.focus(); } });

/** A round avatar: the profile picture, or the person's initials. */
export function avatarHtml(u, cls = '') {
  if (u && u.avatar) return `<img class="avatar ${cls}" src="${esc(u.avatar)}" alt="">`;
  const initials = String(u?.name || '?').trim().split(/\s+/).slice(0, 2).map((w) => w[0]).join('').toUpperCase();
  return `<span class="avatar ${cls}" aria-hidden="true">${esc(initials)}</span>`;
}

const authLink = document.getElementById('nav-auth');
if (authLink) {
  me().then((u) => {
    if (u) {
      authLink.classList.add('who');
      authLink.innerHTML = `${avatarHtml(u)}<span>${esc(u.name.split(' ')[0])}</span>`;
      authLink.href = '/account/';
      authLink.setAttribute('aria-label', 'Your profile');
    }
  });
}

const year = document.getElementById('year');
if (year) year.textContent = new Date().getFullYear();
