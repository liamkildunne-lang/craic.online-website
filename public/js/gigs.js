// Gigs and weekly nights: the cards, the add form, posters and "I'm going". Shared by Craic Track (pub pages) and Craic Live.
import { api, esc } from '/js/common.js';

export const KINDS = { music: 'Live music', trad: 'Trad session', dj: 'DJ', quiz: 'Quiz', sport: 'Sport on TV', comedy: 'Comedy', other: 'Other' };
export const MUSIC = ['music', 'trad', 'dj'];
export const DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
export const icon = (n) => `<svg class="i" aria-hidden="true"><use href="/img/icons.svg?v=3#${n}"/></svg>`;

export function km(a, b) {
  const r = (d) => (d * Math.PI) / 180;
  const h = Math.sin(r(b.lat - a.lat) / 2) ** 2 + Math.cos(r(a.lat)) * Math.cos(r(b.lat)) * Math.sin(r(b.lon - a.lon) / 2) ** 2;
  return 2 * 6371 * Math.asin(Math.sqrt(h));
}
export const ymd = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
export const today = () => ymd(new Date());
export const inDays = (n) => { const d = new Date(); d.setDate(d.getDate() + n); return ymd(d); };
export const dayLabel = (d) => (d === today() ? 'Tonight' : d === inDays(1) ? 'Tomorrow'
  : new Date(d + 'T12:00:00').toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long' }));
export const timeLabel = (t) => { if (!t) return ''; const [h, m] = t.split(':').map(Number); return `${h % 12 || 12}${m ? ':' + String(m).padStart(2, '0') : ''}${h < 12 ? 'am' : 'pm'}`; };
export const monthLabel = (d) => new Date(d + 'T12:00:00').toLocaleDateString('en-GB', { month: 'long', year: 'numeric' });
export const shortDay = (d) => new Date(d + 'T12:00:00').toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short' });
// Ticket links: one per site that sells the gig (older data had a single url).
export const ticketLinks = (e) => (e.tickets?.length ? e.tickets : e.url ? [{ source: 'Ticketmaster', url: e.url }] : []).filter((t) => /^https:\/\//.test(t.url));

// state: the page's own (pubs, byId, user, here, going...). openPub(id): what tapping a pub does.
// added(): a gig went on, so show it. stats(): a pub's main photo changed, so load the pubs' scores and pictures again.
export function gigTools({ state, openPub, added, stats = async () => {} }) {
const $ = (id) => document.getElementById(id);
/** Just finds where you are (for "Near me" gigs), without moving the map. */
function locateMe(quiet = false) {
  return new Promise((ok, no) => {
    if (!navigator.geolocation) return no(new Error('No location'));
    navigator.geolocation.getCurrentPosition((pos) => { state.here = { lat: pos.coords.latitude, lon: pos.coords.longitude }; ok(); },
      () => { if (!quiet) alert('Couldn\'t get your location. Check your browser lets this site see it.'); no(new Error('No location')); }, { timeout: 10000 });
  });
}

/* ---------- live music: gig cards, the add form, photos ---------- */
// "I'm going": saved to your passport (it counts as been once the date has passed); friends see it too.
function goingHtml(key) {
  if (!state.user) return `<a class="btn small" href="/account/?next=${encodeURIComponent(location.pathname + location.search)}" aria-label="Sign in to say you're going">I'm going</a>`;
  const on = state.going?.mine.has(key);
  const friends = state.going?.friends[key] || [];
  const who = friends.length ? `<span class="going-who">${esc(friends[0].name)}${friends.length > 1 ? ` and ${friends.length - 1} more` : ''} going</span>` : '';
  return `<button class="btn small going-btn${on ? ' on' : ''}" data-going="${esc(key)}" aria-pressed="${on}">${on ? icon('check') + ' Going' : 'I\'m going'}</button>${who}`;
}
async function loadGoing() {
  if (!state.user || state.going) return;
  try { const d = await api('going'); state.going = { mine: new Set(d.mine), friends: d.friends || {} }; } catch { state.going = { mine: new Set(), friends: {} }; }
}
/* ---------- weekly nights ---------- */
function regularHtml(r, u, showPub = false) {
  const p = state.byId.get(r.pubId);
  const checked = Math.round((Date.now() / 1000 - r.checked) / 86400);
  return `<div class="regular" data-reg="${r.id}">
    <div class="when"><b>${showPub ? '' : 'Every '}${esc(r.day)}</b>${r.time ? ` · ${esc(timeLabel(r.time))}` : ''}</div>
    <div class="what"><b>${esc(r.title)}</b>${r.title !== KINDS[r.kind] ? ` <span class="pill">${esc(KINDS[r.kind] || r.kind)}</span>` : ''}${r.fromPub ? ' <span class="pill green">From the pub</span>' : ''}
      ${showPub && p ? `<div class="small"><button class="linkish" data-open="${esc(p.id)}">${esc(p.name)}</button>${p.town ? ` <span class="muted">· ${esc(p.town)}</span>` : ''}</div>` : ''}
      ${r.details ? `<div class="small muted">${esc(r.details)}</div>` : ''}
      <div class="small muted">${checked < 2 ? 'Checked this week' : checked < 45 ? `Last said to be on ${checked} days ago` : `Not checked for ${Math.round(checked / 30)} months`}${u && u.verified ? ` · <button class="linkish" data-reg-act="still">Still on</button> · <button class="linkish" data-reg-act="gone">Not on any more</button>${r.canDelete ? ' · <button class="linkish" data-reg-act="delete">Delete</button>' : ''}` : ''}</div>
    </div></div>`;
}
async function regularAction(e, after) {
  const o = e.target.closest('[data-open]');
  if (o) { openPub(o.dataset.open); return true; }
  const b = e.target.closest('[data-reg-act]');
  if (!b) return false;
  const id = b.closest('[data-reg]').dataset.reg;
  const act = b.dataset.regAct;
  if (act === 'delete' && !confirm('Delete this weekly night?')) return true;
  try {
    const r = act === 'delete' ? await api(`regulars/${id}`, { method: 'DELETE' }) : await api(`regulars/${id}/${act}`, { method: 'POST', body: {} });
    toast(act === 'still' ? 'Thanks, marked as still on.' : r.removed ? 'Taken off.' : 'Thanks. Once a few people say so, it comes off.');
    state.weekly = {};
    state.music = null;
    await after();
  } catch (err) { alert(err.message); }
  return true;
}

function gigHtml(e, showPub = true) {
  const p = state.byId.get(e.pubId);
  const bits = [showPub ? null : dayLabel(e.day), timeLabel(e.time), KINDS[e.kind]].filter(Boolean).map(esc).join(' · ');
  return `<div class="gig">
    ${e.photo ? `<button class="gig-thumb" data-poster="${esc(e.photo.full)}" aria-label="Open the poster"><img src="${e.photo.thumb}" alt="" loading="lazy"></button>` : `<div class="gig-thumb none">${icon(MUSIC.includes(e.kind) ? 'music' : 'spark')}</div>`}
    <div class="gig-main">
      <div class="gig-title">${esc(e.title)}${e.fromPub ? ' <span class="pill green">From the pub</span>' : ''}</div>
      <div class="small muted">${bits}</div>
      ${showPub && p ? `<button class="linkish gig-pub" data-open="${esc(p.id)}">${icon('pin')} ${esc(p.name)}${p.town ? ', ' + esc(p.town) : ''}</button>` : ''}
      ${e.details ? `<div class="small">${esc(e.details)}</div>` : ''}
      <div class="gig-acts">${goingHtml('pub:' + e.id)}</div>
      <div class="gig-acts small">${e.canDelete ? `<button class="linkish" data-gig-del="${e.id}">Delete</button>` : ''}<button class="linkish muted" data-gig-report="${e.id}">Report</button></div>
    </div>
  </div>`;
}
async function report(type, id) {
  const reason = prompt('What\'s wrong with it? (optional) We\'ll take a look.');
  if (reason === null) return;
  try { await api('report', { method: 'POST', body: { type, id, reason } }); alert('Thanks. We\'ll check it.'); }
  catch (err) { alert(err.message); }
}
// clicks inside a gig card; returns true if it handled the click
async function gigAction(e, after) {
  const going = e.target.closest('[data-going]');
  if (going) {
    await loadGoing();
    const key = going.dataset.going;
    const on = !state.going.mine.has(key);
    going.disabled = true;
    try {
      await api('going', { method: 'POST', body: { key, going: on } });
      if (on) state.going.mine.add(key); else state.going.mine.delete(key);
      for (const b of document.querySelectorAll(`[data-going="${CSS.escape(key)}"]`)) {
        b.classList.toggle('on', on); b.setAttribute('aria-pressed', String(on)); b.innerHTML = on ? icon('check') + ' Going' : 'I\'m going';
      }
    } catch (err) { alert(err.message); }
    going.disabled = false;
    return true;
  }
  const open = e.target.closest('[data-open]');
  if (open) { openPub(open.dataset.open); return true; }
  const poster = e.target.closest('[data-poster]');
  if (poster) { showPhoto({ full: poster.dataset.poster }); return true; }
  const del = e.target.closest('[data-gig-del]');
  if (del) {
    if (confirm('Delete this from the listings?')) {
      try { await api(`events/${del.dataset.gigDel}`, { method: 'DELETE' }); await after(); } catch (err) { alert(err.message); }
    }
    return true;
  }
  const rep = e.target.closest('[data-gig-report]');
  if (rep) { await report('event', +rep.dataset.gigReport); return true; }
  return false;
}

// Shrinks a photo in the browser before upload (phones take huge ones), then sends it.
async function uploadPhoto(pubId, file, kind, caption, cover = false) {
  let src;
  try { src = await createImageBitmap(file, { imageOrientation: 'from-image' }); }
  catch {
    src = await new Promise((ok, bad) => { const i = new Image(); i.onload = () => ok(i); i.onerror = () => bad(new Error('That photo couldn\'t be opened. Try a JPG or PNG.')); i.src = URL.createObjectURL(file); });
  }
  const w = src.width, h = src.height, k = Math.min(1, 2000 / Math.max(w, h));
  const c = document.createElement('canvas');
  c.width = Math.round(w * k); c.height = Math.round(h * k);
  c.getContext('2d').drawImage(src, 0, 0, c.width, c.height);
  const blob = await new Promise((ok) => c.toBlob(ok, 'image/jpeg', 0.85));
  const qs = new URLSearchParams({ kind, caption: caption || '' });
  if (cover) qs.set('cover', '1');
  const res = await fetch(`/api/pubs/${encodeURIComponent(pubId)}/photos?${qs}`, { method: 'POST', credentials: 'same-origin', headers: { 'X-Craic': '1', 'Content-Type': 'image/jpeg' }, body: blob });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data.error || 'The photo didn\'t upload. Try again.');
  return data.photo;
}

const dlg = $('dlg');
dlg.addEventListener('click', (e) => { if (e.target === dlg || e.target.closest('[data-close]')) dlg.close(); });
function showPhoto(ph, after, manage = null) {
  dlg.className = 'dlg photo';
  dlg.innerHTML = `<img src="${esc(ph.full)}" alt="${esc(ph.caption || '')}">
    <div class="ph-bar">${ph.caption ? `<b>${esc(ph.caption)}</b>` : ''}${ph.by ? `<span class="muted small">Added by ${esc(ph.by)}</span>` : ''}
      <span class="sp"></span>${manage ? (manage.isCover ? '<button class="linkish" data-ph-uncover>Remove as main photo</button>' : '<button class="btn small" data-ph-cover>Make this the main photo</button>') + (manage.isCard ? '<button class="linkish" data-ph-uncard>Not a postcard</button>' : '<button class="btn small" data-ph-card>Show as the postcard</button>') : ''}${ph.canDelete ? '<button class="linkish" data-ph-del>Delete</button>' : ''}${ph.id ? '<button class="linkish" data-ph-report>Report</button>' : ''}<button class="btn small" data-close>Close</button></div>`;
  dlg.querySelector('[data-ph-del]')?.addEventListener('click', async () => {
    if (!confirm('Delete this photo?')) return;
    try { await api(`photos/${ph.id}`, { method: 'DELETE' }); dlg.close(); after && after(); } catch (err) { alert(err.message); }
  });
  const setCover = async (photoId, what = 'cover') => {
    try { await api(`pubs/${encodeURIComponent(manage.pubId)}/${what}`, { method: 'POST', body: { photoId } }); dlg.close(); await stats(); after && after(); }
    catch (err) { alert(err.message); }
  };
  dlg.querySelector('[data-ph-cover]')?.addEventListener('click', () => setCover(ph.id));
  dlg.querySelector('[data-ph-card]')?.addEventListener('click', () => setCover(ph.id, 'postcard'));
  dlg.querySelector('[data-ph-uncard]')?.addEventListener('click', () => setCover(null, 'postcard'));
  dlg.querySelector('[data-ph-uncover]')?.addEventListener('click', () => setCover(null));
  dlg.querySelector('[data-ph-report]')?.addEventListener('click', () => report('photo', ph.id));
  dlg.showModal();
}

function nightRow(time = '') {
  return `<div class="night"><input type="date" name="day" min="${today()}" value="" required aria-label="Date">
    <input type="time" name="time" value="${esc(time)}" aria-label="Start time">
    <input name="title" maxlength="80" placeholder="Who's on, e.g. The Lagan Boys" required aria-label="Who's on">
    <button type="button" class="linkish" data-rm aria-label="Remove this night">×</button></div>`;
}
function gigForm(pubId = null) {
  const fixed = pubId && state.byId.get(pubId);
  dlg.className = 'dlg form';
  dlg.innerHTML = `<form method="dialog" id="gig-form" novalidate>
    <h3>Add live music or an event</h3>
    <p class="small muted" style="margin-top:0">Seen a poster? Snap it and add every night on it in one go.</p>
    ${fixed ? `<p><b>${esc(fixed.name)}</b>${fixed.town ? ', ' + esc(fixed.town) : ''}</p>`
      : `<label for="g-pub">Which pub?</label><input id="g-pub" autocomplete="off" placeholder="Start typing the pub's name"><ul class="suggest hidden" id="g-sug"></ul>`}
    <label for="g-kind">What's on</label>
    <select id="g-kind" name="kind">${Object.entries(KINDS).map(([k, l]) => `<option value="${k}">${l}</option>`).join('')}</select>
    <label>The poster (optional)</label>
    <label class="btn small ghost-dark file-btn">${icon('camera')} Snap or choose the poster<input type="file" name="poster" accept="image/*" hidden></label>
    <img id="g-prev" class="hidden poster-prev" alt="">
    <label>Nights</label>
    <div id="g-nights">${nightRow('21:00')}</div>
    <button type="button" class="linkish" id="g-more">+ Add another night</button>
    <label for="g-details">Anything else (optional)</label>
    <textarea id="g-details" name="details" maxlength="500" placeholder="Free in, tickets £10 on the door…" style="min-height:60px"></textarea>
    <div class="msg hidden" id="g-out" role="status"></div>
    <div class="form-actions"><button class="btn green" type="submit">Add to listings</button><button class="linkish" type="button" data-close>Cancel</button></div>
  </form>`;
  const f = $('gig-form');
  let chosen = fixed ? pubId : null;
  if (!fixed) {
    const inp = $('g-pub'), sug = $('g-sug');
    inp.addEventListener('input', () => {
      chosen = null;
      const q = inp.value.trim().toLowerCase();
      const hits = q.length < 2 ? [] : state.pubs.filter((p) => `${p.name} ${p.town}`.toLowerCase().includes(q)).slice(0, 8);
      sug.innerHTML = hits.map((p) => `<li data-id="${esc(p.id)}">${esc(p.name)} <span class="muted small">${esc(p.town || '')}</span></li>`).join('');
      sug.classList.toggle('hidden', !hits.length);
    });
    sug.addEventListener('click', (e) => {
      const li = e.target.closest('li[data-id]');
      if (!li) return;
      chosen = li.dataset.id;
      const p = state.byId.get(chosen);
      inp.value = p.name + (p.town ? ', ' + p.town : '');
      sug.classList.add('hidden');
    });
  }
  f.elements.poster.addEventListener('change', (e) => {
    const file = e.target.files[0];
    $('g-prev').classList.toggle('hidden', !file);
    if (file) $('g-prev').src = URL.createObjectURL(file);
  });
  $('g-more').addEventListener('click', () => {
    const rows = $('g-nights').querySelectorAll('.night');
    if (rows.length >= 20) return;
    const last = rows[rows.length - 1];
    $('g-nights').insertAdjacentHTML('beforeend', nightRow(last?.querySelector('[name=time]').value || ''));
  });
  $('g-nights').addEventListener('click', (e) => {
    const rm = e.target.closest('[data-rm]');
    if (rm && $('g-nights').children.length > 1) rm.closest('.night').remove();
  });
  f.addEventListener('submit', async (e) => {
    e.preventDefault();
    const out = $('g-out');
    if (!chosen) return showOut(out, 'Pick the pub from the list.');
    const nights = [...$('g-nights').querySelectorAll('.night')].map((r) => ({
      day: r.querySelector('[name=day]').value, time: r.querySelector('[name=time]').value, title: r.querySelector('[name=title]').value.trim(),
    })).filter((n) => n.day || n.title);
    if (!nights.length) return showOut(out, 'Add at least one night: the date and who\'s on.');
    const btn = f.querySelector('[type=submit]');
    btn.disabled = true;
    try {
      let photoId = null;
      const file = f.elements.poster.files[0];
      if (file) { showOut(out, 'Uploading the poster…', true); photoId = (await uploadPhoto(chosen, file, 'poster', '')).id; }
      const r = await api('events', { method: 'POST', body: { pubId: chosen, kind: f.elements.kind.value, details: f.elements.details.value, photoId, nights } });
      dlg.close();
      await added();
      toast(`Added ${r.added === 1 ? 'it' : r.added + ' nights'} to the listings.`);
    } catch (err) { showOut(out, err.message); btn.disabled = false; }
  });
  dlg.showModal();
}
function showOut(el, text, ok = false) { el.textContent = text; el.className = 'msg ' + (ok ? 'ok' : 'err'); }
function toast(text) {
  const t = document.createElement('div');
  t.className = 'toast';
  t.textContent = text;
  document.body.append(t);
  setTimeout(() => t.remove(), 3500);
}

// The nearest Irish pub to a venue, for a pint before the gig (within 1.5 km).
function pubNear(e) {
  if (e.lat == null || e.rough) return null;
  let best = null;
  for (const p of state.pubs) {
    const d = km(e, p);
    if (d < 1.5 && (!best || d < best[1])) best = [p, d];
  }
  return best;
}
// Admin only: put a gig's ticket link right (the server opens the new one and checks the gig is on it), or take the gig off.
function fixGig(e, after) {
  if (!e) return;
  const now = ticketLinks(e);
  dlg.className = 'dlg form';
  dlg.innerHTML = `<form novalidate>
    <h3>Change the ticket link</h3>
    <p class="small"><b>${esc(e.act)}</b>, ${esc(shortDay(e.date))}, ${esc(e.venue)}${e.city ? ', ' + esc(e.city) : ''}</p>
    ${now.map((l) => `<p class="small muted fix-now">Now: <a href="${esc(l.url)}" target="_blank" rel="noopener">${esc(l.url)}</a></p>`).join('')}
    <label for="fg-url">The right link</label>
    <input id="fg-url" type="text" inputmode="url" autocapitalize="off" autocorrect="off" spellcheck="false" autocomplete="off" maxlength="600" placeholder="Paste the ticket page's address">
    <p class="small muted">We open it and check this gig is on it before changing anything.</p>
    <div class="msg hidden" role="status"></div>
    <div class="form-actions"><button class="btn green" type="submit">Check and change</button><button class="btn hidden" type="button" data-anyway>Use it anyway</button><button class="linkish" type="button" data-close>Cancel</button></div>
    <p class="fix-off"><button class="linkish small" type="button" data-hide>This gig is wrong, take it off</button></p>
  </form>`;
  const form = dlg.querySelector('form'), out = dlg.querySelector('.msg'), input = $('fg-url'), anyway = dlg.querySelector('[data-anyway]');
  const send = async (more, busy, done) => {
    const btns = form.querySelectorAll('button:not([data-close])');
    for (const b of btns) b.disabled = true;
    anyway.classList.add('hidden');
    showOut(out, busy, true);
    try {
      const r = await api('tours/gig', { method: 'POST', body: { id: e.id, act: e.act, ...more } });
      if (r.ok) { dlg.close(); toast(done(r)); await after(); return; }
      showOut(out, r.say);
      anyway.classList.remove('hidden');
    } catch (err) { showOut(out, err.message); }
    for (const b of btns) b.disabled = false;
  };
  const change = (force) => {
    const url = input.value.trim();
    if (!url) return showOut(out, 'Paste the right link first.');
    send({ url, anyway: force }, 'Checking the link…', (r) => (force ? 'Link changed.' : `Link changed. ${r.say}`));
  };
  input.oninput = () => anyway.classList.add('hidden');
  form.onsubmit = (ev) => { ev.preventDefault(); change(false); };
  anyway.onclick = () => change(true);
  dlg.querySelector('[data-hide]').onclick = () => { if (confirm('Take this gig off the list?')) send({ hide: true }, 'Taking it off…', () => 'Gig taken off.'); };
  dlg.showModal();
}
const ticketLinks = (e) => (e.tickets?.length ? e.tickets : e.url ? [{ source: 'Ticketmaster', url: e.url }] : []).filter((t) => /^https:\/\//.test(t.url));
return { locateMe, goingHtml, loadGoing, regularHtml, regularAction, gigHtml, gigAction, report, uploadPhoto, showPhoto, gigForm, showOut, toast, pubNear, fixGig };
}
