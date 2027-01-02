// Account page: sign in, create account, password reset, and the signed-in profile
// (picture, details, pub claims, security, delete).
import { api, me, esc, showMsg, avatarHtml, AREAS, areaLabel } from '/js/common.js';
import { wireQrButton, pendingInvite } from '/js/friend-qr.js';
import { loadPubList } from '/js/pubs.js';
import { paintDialog, savePicture, canPaint } from '/js/profile-pic.js';

const $ = (id) => document.getElementById(id);
const params = new URLSearchParams(location.search);
const nextUrl = (() => {
  const n = params.get('next');
  return n && n.startsWith('/') && !n.startsWith('//') ? n : null;
})();
let user = null;

/* ---------- shared bits ---------- */

for (const sel of document.querySelectorAll('.area-select')) {
  sel.innerHTML = '<option value="">Choose…</option>' + AREAS.map(([k, v]) => `<option value="${k}">${esc(v)}</option>`).join('');
}

// Show / Hide on password fields
document.addEventListener('click', (e) => {
  const b = e.target.closest('.show-pw');
  if (!b) return;
  const input = b.parentElement.querySelector('input');
  const show = input.type === 'password';
  input.type = show ? 'text' : 'password';
  b.textContent = show ? 'Hide' : 'Show';
});

// A rough strength bar. The server does the real check (length, breached-password list, name/email).
function strength(pw) {
  if (!pw) return 0;
  let score = Math.min(pw.length, 20) / 20 * 60;
  score += [/[a-z]/, /[A-Z]/, /\d/, /[^\w]/, /\s/].filter((r) => r.test(pw)).length * 8;
  if (new Set(pw).size < 5) score = Math.min(score, 20);
  if (pw.length < 10) score = Math.min(score, 35);
  return Math.min(100, Math.round(score));
}
for (const input of document.querySelectorAll('input[autocomplete="new-password"]')) {
  const bar = input.closest('.pw-wrap')?.nextElementSibling?.querySelector('i');
  input.addEventListener('input', () => {
    const v = strength(input.value);
    if (!bar) return;
    bar.style.width = v + '%';
    bar.style.background = v < 40 ? 'var(--red)' : v < 70 ? 'var(--gold)' : 'var(--green-2)';
  });
}

function setBusy(form, busy) {
  for (const b of form.querySelectorAll('button[type=submit]')) b.disabled = busy;
}
function wire(form, handler) {
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const out = form.querySelector('.msg');
    out?.classList.add('hidden');
    if (!form.checkValidity()) {
      const bad = form.querySelector(':invalid');
      bad?.focus();
      const v = bad?.validity || {};
      showMsg(out, bad?.type === 'checkbox' ? (bad.name === 'privacy' ? 'Tick the box to agree to the privacy policy.' : 'Please tick the box to confirm you\'re 18 or over.')
        : v.tooShort ? `Your password needs at least ${bad.minLength} characters. A few random words works well.`
        : v.typeMismatch ? 'Enter a valid email address.'
        : 'Please fill in the highlighted field.');
      return;
    }
    setBusy(form, true);
    try { await handler(Object.fromEntries(new FormData(form)), out); }
    catch (err) { showMsg(out, err.message); }
    finally { setBusy(form, false); }
  });
}

/* ---------- pub search (sign-up and "claim a pub") ---------- */
let pubsPromise = null;
const pubs = () => (pubsPromise ||= loadPubList().then((l) => l.pubs));

function pubPicker(form) {
  const input = form.querySelector('.pub-search');
  const hidden = form.querySelector('input[name=pubId]');
  const box = form.querySelector('.suggest');
  const nameWrap = form.querySelector('.pub-name-wrap');
  input.addEventListener('input', async () => {
    hidden.value = '';
    const q = input.value.trim().toLowerCase();
    if (q.length < 2) { box.classList.add('hidden'); return; }
    const list = (await pubs()).filter((p) => `${p.name} ${p.town}`.toLowerCase().includes(q)).slice(0, 8);
    box.innerHTML = list.length
      ? list.map((p) => `<button type="button" data-id="${esc(p.id)}" data-name="${esc(p.name)}">${esc(p.name)} <small>${esc(p.town || p.address || '')}</small></button>`).join('')
      : '<div class="hint" style="padding:9px 12px">No match. Use "My pub isn\'t on the list".</div>';
    box.classList.remove('hidden');
  });
  box.addEventListener('click', (e) => {
    const b = e.target.closest('button[data-id]');
    if (!b) return;
    hidden.value = b.dataset.id;
    input.value = b.dataset.name;
    box.classList.add('hidden');
  });
  form.querySelector('.not-listed').addEventListener('click', () => {
    nameWrap.classList.remove('hidden');
    hidden.value = '';
    nameWrap.querySelector('input').focus();
  });
}

/* ---------- signed out ---------- */

function showForm(id) {
  for (const f of ['f-signin', 'f-signup', 'f-forgot']) $(f).classList.toggle('hidden', f !== id);
  $('t-signin').setAttribute('aria-selected', String(id === 'f-signin'));
  $('t-signup').setAttribute('aria-selected', String(id === 'f-signup'));
}
$('t-signin').onclick = () => showForm('f-signin');
$('t-signup').onclick = () => showForm('f-signup');
$('to-forgot').onclick = () => showForm('f-forgot');
$('back-signin').onclick = () => showForm('f-signin');

// drinker / owner
const signup = $('f-signup');
for (const r of signup.querySelectorAll('input[name=type]')) {
  r.addEventListener('change', () => signup.querySelector('.owner-only').classList.toggle('hidden', signup.elements.type.value !== 'owner'));
}
pubPicker(signup);
// An optional picture: painted now, saved once the account is made.
let newPicture = null;
$('su-pic').addEventListener('change', async (e) => {
  const file = e.target.files[0];
  e.target.value = '';
  if (!file) return;
  const out = $('su-pic-out');
  out.textContent = '';
  try {
    const painting = await paintDialog(file);
    if (!painting) return;
    newPicture = painting;
    $('su-pic-show').innerHTML = `<img class="avatar lg" src="${URL.createObjectURL(painting)}" alt="Your picture, painted">`;
    $('su-pic-label').textContent = 'Change picture';
  } catch (err) { out.textContent = err.message; }
});

wire($('f-signin'), async (d) => {
  const r = await api('login', { method: 'POST', body: d });
  done(r.user);
});
wire(signup, async (d) => {
  const body = { ...d, over18: !!d.over18, privacy: !!d.privacy, marketing: !!d.marketing };
  if (body.type === 'owner' && !body.pubId && !body.pubName) throw new Error('Pick your pub from the list, or tap "My pub isn\'t on the list".');
  const r = await api('signup', { method: 'POST', body });
  let sorry = '';
  if (newPicture) try { r.user = await savePicture(newPicture); newPicture = null; } catch { sorry = ' Your picture didn\'t save, so add it again below.'; }
  const note = !r.emailReady ? 'Welcome! Your account is ready.'
    : r.emailSent ? `Welcome! We've sent a link to ${r.user.email} to confirm it's you. Check your spam folder if it hasn't arrived in a couple of minutes.`
    : 'Your account is ready, but the confirmation email didn\'t send. Use "Resend" below in a minute.';
  done(r.user, (body.type === 'owner' ? note + ' We\'ll check your pub claim and let you know.' : note) + sorry);
});
wire($('f-forgot'), async (d, out) => {
  await api('forgot', { method: 'POST', body: d });
  showMsg(out, 'If there\'s an account with that email, a reset link is on its way. It works for 1 hour.', true);
});
wire($('f-reset'), async (d) => {
  const r = await api('reset', { method: 'POST', body: { ...d, token: params.get('reset') } });
  history.replaceState(null, '', '/account/');
  done(r.user, 'Password changed. You\'re signed in, and any other devices have been signed out.');
});

function done(u, note) {
  if (nextUrl && !note) { location.href = nextUrl; return; }
  showProfile(u, note);
}

/* ---------- signed in ---------- */

let lastNote = null;
function showProfile(u, note) {
  user = u;
  lastNote = note;
  loadDash();
  $('v-auth').classList.add('hidden');
  $('f-reset').classList.add('hidden');
  $('v-profile').classList.remove('hidden');
  document.title = `${u.name} · Craic Online`;
  const navAuth = $('nav-auth');
  navAuth.classList.add('who');
  navAuth.innerHTML = `${avatarHtml(u)}<span>${esc(u.name.split(' ')[0])}</span>`;

  $('p-avatar').innerHTML = avatarHtml(u, 'lg');
  $('p-name').textContent = u.name;
  const where = [u.town, areaLabel(u.area)].filter(Boolean).join(', ');
  const owner = u.claims.find((c) => c.status === 'approved');
  $('p-pills').innerHTML = [
    u.admin && '<span class="pill gold">Admin</span>',
    owner ? `<span class="pill green">${esc(owner.role[0].toUpperCase() + owner.role.slice(1))}, ${esc(pubName(owner))}</span>`
      : u.type === 'owner' ? '<span class="pill gold">Pub owner (being checked)</span>' : '<span class="pill">Drinker</span>',
    where && `<span class="pill grey">${esc(where)}</span>`,
    `<span class="pill grey">Joined ${new Date(u.joined * 1000).toLocaleDateString('en-GB', { month: 'short', year: 'numeric' })}</span>`,
  ].filter(Boolean).join('');
  $('p-bio').textContent = u.bio || '';
  $('s-pubs').textContent = u.stats.pubs;
  $('s-visits').textContent = u.stats.visits;
  $('s-ratings').textContent = u.stats.ratings;

  const f = $('f-profile');
  f.elements.name.value = u.name;
  f.elements.town.value = u.town || '';
  f.elements.area.value = u.area || '';
  f.elements.bio.value = u.bio || '';
  $('b-rm-photo').classList.toggle('hidden', !u.avatar);
  $('b-paint').classList.toggle('hidden', !canPaint(u.avatar)); // from before pictures were painted

  renderClaims();
  $('sec-email').innerHTML = esc(u.email) + (u.verified ? '' : ' <span class="pill gold">not confirmed</span> <button class="linkish small" id="b-resend" type="button">Resend link</button>');
  $('b-resend')?.addEventListener('click', resend);
  const adminBox = $('p-admin');
  adminBox.classList.toggle('hidden', !u.adminPending && !u.admin);
  if (u.admin) {
    adminBox.innerHTML = `<b>Admin</b>
      <p class="small" style="margin:4px 0 10px">See who has signed up, the audit log, and how to change the wording on the site.</p>
      <a class="btn green small" href="/admin/">Open admin</a> <a class="btn ghost small" href="/setup-gigs/">Gigs setup</a>`;
  } else if (u.adminPending) {
    adminBox.innerHTML = `<b>Switch on admin</b>
      <p class="small" style="margin:4px 0 10px">This is the support@craic.online account. We'll email a link to that inbox: open it and this account becomes admin.</p>
      <button class="btn green small" id="b-admin" type="button">Send the admin link</button> <span class="small" id="admin-out"></span>`;
    $('b-admin').addEventListener('click', async () => {
      try {
        const r = await api('admin-confirm', { method: 'POST' });
        $('admin-out').textContent = r.already ? 'Admin is already on.' : 'Sent. Open the email in the support@ inbox and tap the button.';
      } catch (err) { $('admin-out').textContent = err.message; }
    });
  }
  $('mk-on').checked = !!u.marketing;
  $('mk-when').textContent = u.marketing ? 'You said yes to these emails.' : 'You\'re not getting these emails.';
  $('sec-pw').textContent = u.passwordChanged ? `Last changed ${new Date(u.passwordChanged * 1000).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' })}` : 'Set when you signed up';

  const n = $('p-notice');
  if (note) showMsg(n, note, true);
  else if (!u.verified) showMsg(n, `Confirm your email to rate pubs: check ${u.email} for a link from noreply@craic.online.`);
  else n.classList.add('hidden');
  // They opened someone's friend link or QR code before they had an account: take them back to it.
  const invite = u.verified && pendingInvite();
  $('p-invite').classList.toggle('hidden', !invite);
  if (invite) $('p-invite-go').href = invite;
}
wireQrButton($('b-qr'), () => user);

// The dashboard: gigs you're going to, and your favourite bands with their next dates.
const PAINT = new Set(['trad', 'ballads', 'folkpop', 'rock', 'punk', 'country', 'show', 'alt', 'session', 'music', 'dj']);
const pic = (x) => `<img src="${esc(x.pic || `/img/music/${PAINT.has(x.style) ? x.style : 'music'}.webp`)}" alt="" width="72" height="72" loading="lazy"${x.pic ? ' class="face"' : ''}>`;
const day = (d) => new Date(d + 'T12:00:00').toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short' });
const clock = (t) => { const [h, m] = t.split(':').map(Number); return `${h % 12 || 12}${m ? ':' + String(m).padStart(2, '0') : ''}${h < 12 ? 'am' : 'pm'}`; };
let dashed = false;
async function loadDash() {
  if (dashed) return;
  dashed = true;
  const fill = (id, html) => { const s = $(id); s.querySelectorAll(':scope > :not(h2)').forEach((n) => n.remove()); s.insertAdjacentHTML('beforeend', html); };
  let d;
  try { d = await api('dashboard'); } catch (err) { for (const id of ['d-going', 'd-bands']) fill(id, `<p class="small">${esc(err.message)}</p>`); dashed = false; return; }
  const gigs = () => {
    fill('d-going', d.going.length ? `<ul class="dash-list">${d.going.map((g) => {
      const link = g.slug ? `/band/${g.slug}` : g.pubId ? `/track/?pub=${encodeURIComponent(g.pubId)}` : null;
      return `<li>${pic(g)}<div><b>${link ? `<a href="${esc(link)}">${esc(g.act || g.title)}</a>` : esc(g.act || g.title)}</b><span class="when">${esc(day(g.day))}${g.time ? ` · ${esc(clock(g.time))}` : ''}</span><span class="small muted">${esc([g.venue, g.city].filter(Boolean).join(', '))}</span></div><button class="linkish small" type="button" data-not="${esc(g.key)}">Not going</button></li>`;
    }).join('')}</ul><p class="small muted">Friends can see these. <a href="/friends/">Your friends</a></p>`
      : '<p class="small muted">Tap "I\'m going" on any gig and it shows here.</p><a class="btn ghost small" href="/live/">Find a gig</a>');
  };
  gigs();
  $('d-going').onclick = async (e) => {
    const b = e.target.closest('[data-not]');
    if (!b) return;
    b.disabled = true;
    try { await api('going', { method: 'POST', body: { key: b.dataset.not, going: false } }); d.going = d.going.filter((g) => g.key !== b.dataset.not); gigs(); }
    catch (err) { alert(err.message); b.disabled = false; }
  };
  fill('d-bands', d.bands.length ? `<ul class="dash-list">${d.bands.map((a) => `<li>${pic(a)}<div><b><a href="/band/${esc(a.slug)}">${esc(a.name)}</a></b>${a.next ? `<span class="when">${a.near ? 'In your area' : 'Next'}: ${esc(day(a.next.day))}</span><span class="small muted">${esc([a.next.venue, a.next.city].filter(Boolean).join(', '))}${a.dates > 1 ? ` · ${a.dates} dates in all` : ''}</span>` : '<span class="small muted">No dates just now</span>'}</div></li>`).join('')}</ul>
      <div class="form-actions"><a class="btn ghost small" href="/live/?view=favourites">${d.alerts ? 'Change your ticket emails' : 'Get an email when tickets come out'}</a><a class="btn ghost small" href="/live/?view=artists">Add more</a></div>`
    : '<p class="small muted">Pick your favourites to see their next gigs here and get an email when tickets come up in your area.</p><a class="btn ghost small" href="/live/?view=artists">Find your favourites</a>');
}

const pubNames = new Map();
pubs().then((list) => { for (const p of list) pubNames.set(p.id, p.name); if (user) showProfile(user, lastNote); });
const pubName = (c) => c.pubName || pubNames.get(c.pubId) || 'your pub';

function renderClaims() {
  const list = user.claims;
  $('claims').innerHTML = list.length
    ? list.map((c) => `<div class="claim"><div><b>${esc(pubName(c))}</b><div class="small muted">${esc(c.role[0].toUpperCase() + c.role.slice(1))}${c.pubId && c.status === 'approved' ? ` · <a href="/my-pub/?id=${encodeURIComponent(c.pubId)}">How it's doing</a> · <a href="/track/?pub=${encodeURIComponent(c.pubId)}">Post what's on</a>` : ''}</div></div>
        <span class="pill ${c.status === 'approved' ? 'green' : c.status === 'pending' ? 'gold' : 'grey'}">${c.status === 'approved' ? 'Approved' : c.status === 'pending' ? 'Being checked' : 'Not approved'}</span></div>`).join('')
    : '<p class="small muted">Run a pub? Claim it to be shown as its owner or staff, and post what\'s on, like trad nights and match screenings.</p>';
}

$('b-claim').onclick = () => { $('f-claim').classList.toggle('hidden'); $('cl-pub').focus(); };
pubPicker($('f-claim'));
wire($('f-claim'), async (d) => {
  if (!d.pubId && !d.pubName) throw new Error('Pick your pub from the list, or tap "My pub isn\'t on the list".');
  const r = await api('claims', { method: 'POST', body: d });
  $('f-claim').reset();
  $('f-claim').classList.add('hidden');
  showProfile(r.user, 'Thanks! We\'ll check your claim and you\'ll show as approved here once it\'s done.');
});

wire($('f-profile'), async (d, out) => {
  const r = await api('profile', { method: 'POST', body: d });
  showProfile(r.user);
  showMsg(out, 'Saved.', true);
});

// profile picture: painted here as a watercolour, and only the painting is sent
async function changePicture(src) {
  const n = $('p-notice');
  try {
    const painting = await paintDialog(src);
    if (!painting) return;
    showMsg(n, 'Saving…', true);
    showProfile(await savePicture(painting), 'Picture updated.');
  } catch (err) { showMsg(n, err.message); }
}
$('p-file').addEventListener('change', (e) => {
  const file = e.target.files[0];
  e.target.value = '';
  if (file) changePicture(file);
});
$('b-paint').onclick = () => changePicture(user.avatar);
$('b-rm-photo').onclick = async () => {
  const r = await api('avatar', { method: 'DELETE' });
  showProfile(r.user, 'Picture removed.');
};

// security
for (const b of document.querySelectorAll('[data-open]')) {
  b.addEventListener('click', () => { const f = $(b.dataset.open); f.classList.toggle('hidden'); f.querySelector('input')?.focus(); });
}
wire($('f-email'), async (d, out) => {
  const r = await api('email', { method: 'POST', body: d });
  $('f-email').reset();
  $('f-email').classList.add('hidden');
  showProfile(r.user, r.emailReady ? `Email changed. We've sent a confirmation link to ${r.user.email}.` : 'Email changed.');
});
wire($('f-password'), async (d) => {
  const r = await api('password', { method: 'POST', body: d });
  $('f-password').reset();
  $('f-password').classList.add('hidden');
  showProfile(r.user, 'Password changed. Any other phones or computers have been signed out.');
});
$('b-others').onclick = async () => {
  try { await api('logout-others', { method: 'POST' }); showMsg($('sec-msg'), 'Done. You\'re signed out everywhere except here.', true); }
  catch (err) { showMsg($('sec-msg'), err.message); }
};
async function resend() {
  try { await api('resend', { method: 'POST' }); showMsg($('p-notice'), 'Sent! Check your inbox (and spam).', true); }
  catch (err) { showMsg($('p-notice'), err.message); }
}
$('b-signout').onclick = async () => { await api('logout', { method: 'POST' }); location.href = '/'; };
$('b-delete').onclick = async () => {
  if (!confirm('Delete your account and everything you\'ve added? This can\'t be undone.')) return;
  try { await api('account', { method: 'DELETE' }); location.href = '/'; }
  catch (err) { showMsg($('del-msg'), err.message); }
};

/* ---------- start ---------- */
(async () => {
  if (params.get('verify')) {
    try {
      const r = await api('verify', { method: 'POST', body: { token: params.get('verify') } });
      history.replaceState(null, '', '/account/');
      showProfile(r.user, 'Email confirmed. You\'re all set.');
    } catch (err) {
      const u = await me();
      if (u) { showProfile(u); showMsg($('p-notice'), err.message); }
      else { $('v-auth').classList.remove('hidden'); showForm('f-signin'); showMsg($('f-signin').querySelector('.msg'), err.message); }
    }
    return;
  }
  if (params.get('reset')) { $('f-reset').classList.remove('hidden'); return; }
  const u = await me();
  if (u) { showProfile(u); return; }
  $('v-auth').classList.remove('hidden');
  showForm(params.get('mode') === 'signup' ? 'f-signup' : 'f-signin');
})();

// Marketing emails: on or off, any time.
$('mk-on').addEventListener('change', async (e) => {
  const on = e.target.checked;
  e.target.disabled = true;
  try {
    const r = await api('marketing', { method: 'POST', body: { on } });
    if (r.user) user = r.user;
    $('mk-when').textContent = on ? 'Done: you\'ll get our emails. Untick this to stop them.' : 'Done: you won\'t get these emails.';
  } catch (err) {
    e.target.checked = !on;
    $('mk-when').textContent = err.message;
  } finally { e.target.disabled = false; }
});
