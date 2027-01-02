import { api, esc, showMsg } from './common.js';

// Admin page: add the Ticketmaster and Skiddle keys for "Irish acts on tour" and see how the last refresh went.
const body = document.getElementById('g-body');
const msg = document.querySelector('#gigs .msg');
const when = (t) => new Date(t * 1000).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });

const SITES = {
  ticketmaster: {
    name: 'Ticketmaster',
    how: 'Free at <a href="https://developer.ticketmaster.com/" target="_blank" rel="noopener">developer.ticketmaster.com</a>: create an account, open "My Apps", and copy the <b>Consumer Key</b>.',
  },
  skiddle: {
    name: 'Skiddle',
    how: 'Free at <a href="https://www.skiddle.com/api/join.php" target="_blank" rel="noopener">skiddle.com/api/join.php</a>: fill in the form and the key is emailed to you. Good for smaller UK venues.',
  },
};

async function load() {
  let d;
  try { d = await api('tours/status'); }
  catch (err) {
    body.innerHTML = err.message.includes('Sign in')
      ? '<p>Sign in with the admin account (support@craic.online) first.</p><p><a class="btn green" href="/account/?next=/setup-gigs/">Sign in</a></p>'
      : `<p>${esc(err.message)}</p>`;
    return;
  }
  const s = d.status || {};
  const by = s.bySource ? Object.entries(s.bySource).map(([k, n]) => `${SITES[k]?.name || k}: ${n}`).join(', ') : '';
  const state = d.pending ? '<p><b>Fetching gig dates…</b> This starts within 10 minutes and takes a few more. Reload the page to check.</p>'
    : s.ok === false ? `<p class="msg err">Last try failed (${esc(when(s.at))}): ${esc(s.error)}</p>`
    : s.ok ? `<p><b>${s.gigs} gigs</b> from ${s.actsWithGigs} of ${d.acts} acts${by ? ` (${esc(by)})` : ''}. Last updated ${esc(when(s.at))}.</p>
      ${Object.values(s.errors || {}).map((e) => `<p class="msg err">${esc(e)}</p>`).join('')}
      ${s.notFound?.length ? `<details><summary class="small">${s.notFound.length} acts not found on the ticket sites</summary><p class="small muted">${s.notFound.map(esc).join(', ')}</p></details>` : ''}`
    : '<p>Waiting for the first fetch (within 10 minutes).</p>';
  body.innerHTML = `${state}
    ${Object.entries(SITES).map(([k, site]) => `
    <form data-source="${k}" novalidate style="margin-top:16px">
      <label for="k-${k}">${esc(site.name)} key ${d.keys[k] ? '<span class="small" style="color:var(--green-2)">(saved)</span>' : ''}</label>
      <input id="k-${k}" name="key" autocomplete="off" spellcheck="false" placeholder="${d.keys[k] ? 'Paste a new key to change it' : 'Paste the key'}" required>
      <p class="small muted">${site.how}</p>
      <div class="form-actions"><button class="btn green" type="submit">Save ${esc(site.name)} key</button></div>
    </form>`).join('')}
    <p class="small muted">Keys are checked with the ticket site before they're saved, and only the server keeps them. Either one is enough; with both, gigs on both sites show both ticket links.</p>
    <div class="form-actions"><button class="btn" type="button" id="refresh">Refresh gigs now</button></div>`;
  for (const form of body.querySelectorAll('form[data-source]')) {
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const key = form.elements.key.value.trim();
      const name = SITES[form.dataset.source].name;
      if (!key) return showMsg(msg, 'Paste the key first.');
      showMsg(msg, `Checking the key with ${name}…`, true);
      try {
        await api('tours/key', { method: 'POST', body: { source: form.dataset.source, key } });
        showMsg(msg, `${name} key saved. Gig dates will appear in Craic Track within about 15 minutes.`, true);
        load();
      } catch (err) { showMsg(msg, err.message); }
    });
  }
  document.getElementById('refresh')?.addEventListener('click', async () => {
    try { await api('tours/refresh', { method: 'POST' }); showMsg(msg, 'Refreshing within 10 minutes.', true); load(); }
    catch (err) { showMsg(msg, err.message); }
  });
}
load();

/* ---------- Bands we look for ---------- */

const $ = (id) => document.getElementById(id);
const addForm = $('add-band');
const addMsg = addForm.querySelector('.msg');
let bands = null;
let picked = { ticketmaster: '', skiddle: '' };

const onBadge = (v, site) => v === true ? `<span class="pill green">${site}</span>` : v === false ? `<span class="pill grey" title="Not found on ${site} at the last refresh">not on ${site}</span>` : '';

function drawBands() {
  const q = $('b-q').value.trim().toLowerCase();
  const st = $('b-filter').value;
  const list = bands.acts.filter((a) => (!q || a.name.toLowerCase().includes(q)) && (!st || a.style === st));
  $('b-count').textContent = `${list.length} of ${bands.acts.length} acts`;
  const opts = (sel) => Object.entries(bands.styles).map(([k, v]) => `<option value="${k}"${k === sel ? ' selected' : ''}>${esc(v)}</option>`).join('');
  $('b-table').innerHTML = '<thead><tr><th>Act</th><th>Style</th><th>Upcoming gigs</th><th>Found on</th><th></th></tr></thead><tbody>'
    + (list.length ? list.map((a) => `<tr data-name="${esc(a.name)}">
      <td><b>${esc(a.name)}</b> <button class="linkish small" type="button" data-about>Edit their page</button>${a.pinned ? ' <span class="small muted" title="Matched to a chosen artist on the ticket site">(picked)</span>' : ''}</td>
      <td><select class="b-style" aria-label="Style for ${esc(a.name)}">${opts(a.style)}</select></td>
      <td>${a.gigs || '<span class="muted">0</span>'}</td>
      <td>${onBadge(a.ticketmaster, 'Ticketmaster')} ${onBadge(a.skiddle, 'Skiddle')}</td>
      <td><button class="linkish small danger" type="button" data-remove>Take off</button></td></tr>`).join('')
      : '<tr><td colspan="5" class="muted">No acts match.</td></tr>') + '</tbody>';
}

async function loadBands() {
  try { bands = await api('tours/acts'); } catch { $('bands').classList.add('hidden'); return; }
  const styleOpts = Object.entries(bands.styles).map(([k, v]) => `<option value="${k}">${esc(v)}</option>`).join('');
  if (!$('b-style').options.length) {
    $('b-style').innerHTML = '<option value="">Choose…</option>' + styleOpts;
    $('b-filter').innerHTML += styleOpts;
  }
  $('b-lookup').disabled = !bands.keys.ticketmaster && !bands.keys.skiddle;
  $('b-lookup').title = $('b-lookup').disabled ? 'Add a Ticketmaster or Skiddle key above first' : '';
  drawBands();
}

$('b-q').addEventListener('input', drawBands);
$('b-filter').addEventListener('change', drawBands);
$('b-name').addEventListener('input', () => { picked = { ticketmaster: '', skiddle: '' }; $('b-results').innerHTML = ''; });

// The words and Spotify link for the musicians page.
function editAbout(tr) {
  if (tr.nextElementSibling?.classList.contains('about-row')) { tr.nextElementSibling.remove(); return; }
  const a = bands.acts.find((x) => x.name === tr.dataset.name);
  tr.insertAdjacentHTML('afterend', `<tr class="about-row"><td colspan="5"><form>
    <div class="about-pic">${a.thumb ? `<img src="${esc(a.thumb)}" alt="" width="120" height="120">` : ''}<div>
      <label>${a.thumb ? 'Change the picture' : 'Add a picture'}<input type="file" name="pic" accept="image/*"></label>
      <p class="small muted">A wide painting works best. Only use a picture you made, or have permission to use.</p>${a.thumb ? '<button class="linkish small danger" type="button" data-nopic>Take the picture off</button>' : ''}</div></div>
    <label>About ${esc(a.name)}<textarea name="blurb" rows="4" maxlength="1000">${esc(a.blurb)}</textarea></label>
    ${[['from', 'Where they\'re from', 'Dundalk, Co. Louth'], ['since', 'Going since', '1986'], ['members', 'Who\'s in it', ''], ['songs', 'Songs or albums to start with', '']].map(([k, l, eg]) => `<label>${l} (optional)<input name="${k}" type="text" maxlength="${k === 'since' ? 20 : k === 'from' ? 80 : 300}" value="${esc(a[k])}"${eg ? ` placeholder="e.g. ${eg}"` : ''}></label>`).join('')}
    <label>Spotify link (optional)<input name="spotify" type="text" inputmode="url" autocapitalize="off" value="${esc(a.spotify)}" placeholder="https://open.spotify.com/artist/…"></label>
    <label>YouTube link (optional)<input name="youtube" type="text" inputmode="url" autocapitalize="off" value="${esc(a.youtube)}" placeholder="https://www.youtube.com/@…"></label>
    <label>Instagram link (optional)<input name="instagram" type="text" inputmode="url" autocapitalize="off" value="${esc(a.instagram)}" placeholder="https://www.instagram.com/…"></label>
    <div class="form-actions"><button class="btn green small" type="submit">Save</button><span class="small" role="status"></span></div></form></td></tr>`);
  const f = tr.nextElementSibling.querySelector('form');
  const out = f.querySelector('[role=status]');
  // Shows the new picture, keeping anything typed but not saved yet.
  const again = (r, say) => {
    const typed = [...f.elements].filter((x) => x.name && x.type !== 'file').map((x) => [x.name, x.value]);
    Object.assign(a, r);
    tr.nextElementSibling.remove();
    editAbout(tr);
    const n = tr.nextElementSibling.querySelector('form');
    for (const [k, val] of typed) n.elements[k].value = val;
    n.querySelector('[role=status]').textContent = say;
  };
  f.elements.pic.onchange = async () => {
    const file = f.elements.pic.files[0];
    if (!file) return;
    out.textContent = 'Uploading the picture…';
    try {
      const src = await createImageBitmap(file, { imageOrientation: 'from-image' }).catch(() => { throw new Error('That picture couldn\'t be opened. Try a JPG or PNG.'); });
      const k = Math.min(1, 1600 / Math.max(src.width, src.height)), c = document.createElement('canvas');
      c.width = Math.round(src.width * k); c.height = Math.round(src.height * k);
      c.getContext('2d').drawImage(src, 0, 0, c.width, c.height);
      const blob = await new Promise((ok) => c.toBlob(ok, 'image/webp', 0.9));
      const res = await fetch(`/api/tours/acts/picture?name=${encodeURIComponent(a.name)}`, { method: 'POST', credentials: 'same-origin', headers: { 'X-Craic': '1', 'Content-Type': blob.type }, body: blob });
      const r = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(r.error || 'The picture didn\'t upload. Try again.');
      again(r, 'Picture saved.');
    } catch (err) { out.textContent = err.message; }
  };
  f.querySelector('[data-nopic]')?.addEventListener('click', async () => {
    try { again(await api('tours/acts/nopicture', { method: 'POST', body: { name: a.name } }), 'Picture taken off.'); } catch (err) { out.textContent = err.message; }
  });
  f.onsubmit = async (e) => {
    e.preventDefault();
    try {
      const r = await api('tours/acts/about', { method: 'POST', body: { name: a.name, ...Object.fromEntries(['blurb', 'spotify', 'from', 'since', 'members', 'songs', 'youtube', 'instagram'].map((k) => [k, f.elements[k].value])) } });
      Object.assign(a, r);
      drawBands();
      showMsg($('b-msg'), `Saved what it says about ${a.name}.`, true);
    } catch (err) { f.querySelector('[role=status]').textContent = err.message; }
  };
}
$('b-table').addEventListener('change', async (e) => {
  if (!e.target.classList.contains('b-style')) return;
  const name = e.target.closest('tr').dataset.name;
  try {
    await api('tours/acts/style', { method: 'POST', body: { name, style: e.target.value } });
    bands.acts.find((a) => a.name === name).style = e.target.value;
    showMsg($('b-msg'), `${name} is now under ${bands.styles[e.target.value]}.`, true);
  } catch (err) { showMsg($('b-msg'), err.message); }
});
$('b-table').addEventListener('click', async (e) => {
  if (e.target.closest('[data-about]')) return editAbout(e.target.closest('tr'));
  if (!e.target.closest('[data-remove]')) return;
  const name = e.target.closest('tr').dataset.name;
  if (!confirm(`Take ${name} off the list? Their gigs stop showing straight away.`)) return;
  try {
    await api('tours/acts/remove', { method: 'POST', body: { name } });
    bands.acts = bands.acts.filter((a) => a.name !== name);
    drawBands();
    showMsg($('b-msg'), `${name} taken off.`, true);
  } catch (err) { showMsg($('b-msg'), err.message); }
});

// Artists people asked for on Craic Live.
async function loadRequests() {
  const box = $('ar-list'), say = document.querySelector('#requests .msg');
  let d;
  try { d = await api('act-requests'); } catch { $('requests').classList.add('hidden'); return; }
  const styles = `<option value="">Style…</option>${Object.entries(bands?.styles || {}).map(([k, v]) => `<option value="${k}">${esc(v)}</option>`).join('')}`;
  box.innerHTML = d.requests.length ? d.requests.map((r) => `<div class="ts-pub"><form class="ts-row ar-row" data-id="${r.id}">
      <input name="name" maxlength="80" value="${esc(r.name)}" aria-label="Name">
      <select name="style" aria-label="Style for ${esc(r.name)}">${styles}</select>
      <button class="btn green small" type="submit">Add</button><button class="btn small" type="button" data-no>No</button></form>
      <p class="small muted">${r.n > 1 ? `Asked for ${r.n} times. ` : ''}<a href="https://www.google.com/search?q=${encodeURIComponent(`${r.name} irish music`)}" target="_blank" rel="noopener">Search for them</a>${/^https?:\/\//.test(r.link || '') ? ` · <a href="${esc(r.link)}" target="_blank" rel="noopener nofollow">The link they gave</a>` : ''}</p></div>`).join('') : '<p>None waiting for you.</p>';
  const act = async (form, path, body, done) => {
    for (const b of form.querySelectorAll('button')) b.disabled = true;
    try {
      const r = await api(path, { method: 'POST', body });
      showMsg(say, r.already ? `${body.name} is on the list already, so that request is closed.` : done, true);
      await Promise.all([loadRequests(), loadBands()]);
    } catch (err) { showMsg(say, err.message); for (const b of form.querySelectorAll('button')) b.disabled = false; }
  };
  for (const form of box.querySelectorAll('form')) {
    const id = +form.dataset.id;
    form.onsubmit = (e) => {
      e.preventDefault();
      const name = form.elements.name.value.trim(), style = form.elements.style.value;
      if (!style) return showMsg(say, `Pick a style for ${name} first.`);
      act(form, 'tours/acts/add', { name, style, request: id }, `${name} added. They're on the Artists page now, and we look for their gigs within about 10 minutes.`);
    };
    form.querySelector('[data-no]').onclick = () => act(form, 'act-requests/no', { id }, 'Turned down.');
  }
}

// Look up: the matching artists on each ticket site, so you can pick the right one (or see it isn't there).
$('b-lookup').addEventListener('click', async () => {
  const name = $('b-name').value.trim();
  if (!name) return showMsg(addMsg, 'Type the band\'s name first.');
  $('b-results').innerHTML = '<p class="small muted">Looking up…</p>';
  addMsg.classList.add('hidden');
  try {
    const r = await api('tours/acts/lookup', { method: 'POST', body: { name } });
    const sites = [['ticketmaster', 'Ticketmaster'], ['skiddle', 'Skiddle']].filter(([k]) => r.results[k] || r.results.errors?.[k]);
    picked = { ticketmaster: '', skiddle: '' };
    $('b-results').innerHTML = (r.already ? `<p class="msg err">${esc(name)} is already on the list.</p>` : '') + sites.map(([k, label]) => {
      const list = r.results[k] || [];
      const err = r.results.errors?.[k];
      const exact = list.find((a) => a.exact);
      if (exact) picked[k] = exact.id;
      return `<div class="lookup"><h4>${label}</h4>${err ? `<p class="small err">${esc(err)}</p>`
        : !list.length ? '<p class="small muted">Nothing by that name. Their gigs won\'t come from here unless they\'re added later.</p>'
        : list.map((a) => `<label class="check lookup-row"><input type="radio" name="pick-${k}" value="${esc(a.id)}"${a.id === picked[k] ? ' checked' : ''}>
            <span><b>${esc(a.name)}</b>${a.upcoming != null ? ` <span class="small muted">· ${a.upcoming} upcoming event${a.upcoming === 1 ? '' : 's'} worldwide</span>` : ''}${a.genre ? ` <span class="small muted">· ${esc(a.genre)}</span>` : ''}${a.url ? ` <a class="small" href="${esc(a.url)}" target="_blank" rel="noopener">see it</a>` : ''}</span></label>`).join('')
          + `<label class="check lookup-row"><input type="radio" name="pick-${k}" value=""${picked[k] ? '' : ' checked'}><span class="muted">None of these</span></label>`}</div>`;
    }).join('') + '<p class="small muted">The exact name match is picked for you. Pick a different one if it\'s the wrong act, then press Add band.</p>';
    for (const k of ['ticketmaster', 'skiddle']) {
      for (const radio of $('b-results').querySelectorAll(`input[name=pick-${k}]`)) radio.addEventListener('change', () => { picked[k] = radio.value; });
    }
  } catch (err) { $('b-results').innerHTML = ''; showMsg(addMsg, err.message); }
});

addForm.addEventListener('submit', async (e) => {
  e.preventDefault();
  const name = $('b-name').value.trim();
  const style = $('b-style').value;
  if (!name) return showMsg(addMsg, 'Type the band\'s name.');
  if (!style) return showMsg(addMsg, 'Pick a style.');
  try {
    await api('tours/acts/add', { method: 'POST', body: { name, style, ...picked } });
    showMsg(addMsg, `${name} added. Their gigs show after the next refresh (within about 10 minutes).`, true);
    addForm.reset();
    $('b-results').innerHTML = '';
    picked = { ticketmaster: '', skiddle: '' };
    loadBands();
  } catch (err) { showMsg(addMsg, err.message); }
});

/* ---------- Add gigs from a band's website ---------- */

const tpForm = $('tp-form');
const tpFound = $('tp-found');
const tpMsg = tpForm.querySelector('.msg');
let found = null;
let byText = false;
let forBand = ''; // the band whose address is being changed, if any
let unread = null; // an address that gave no gigs, which can be kept anyway
const gigDay = (d) => new Date(d + 'T12:00:00').toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
const plural = (n, word) => `${n} ${word}${n === 1 ? '' : 's'}`;

function pasteMode(on) {
  byText = on;
  $('tp-by-url').classList.toggle('hidden', on);
  $('tp-by-text').classList.toggle('hidden', !on);
  $('tp-switch').textContent = on ? 'Use the page address instead' : 'Paste the dates instead';
}
$('tp-switch').addEventListener('click', () => { pasteMode(!byText); $(byText ? 'tp-text' : 'tp-url').focus(); });

function changeBand(act) {
  forBand = act;
  $('tp-label').textContent = act ? `The right page for ${act}` : 'Tour page address';
}
// Keeps an address for a band that has no gigs we can read on it, so the wrong site's gigs go.
async function useAnyway(act, url, out) {
  try {
    await api('tours/pages/save', { method: 'POST', body: { name: act, url, gigs: [] } });
    closeFound();
    tpForm.reset();
    pasteMode(false);
    changeBand('');
    unread = null;
    $('tp-anyway').classList.add('hidden');
    showMsg(tpMsg, `Saved as ${act}'s website. We'll read it every night.`, true);
    loadPages();
    loadBands();
  } catch (err) { showMsg(out, err.message); }
}
$('tp-anyway').addEventListener('click', () => unread && useAnyway(unread.act, unread.url, tpMsg));

const canSave = () => {
  const n = found.gigs.filter((g) => g.on).length;
  const b = $('tp-save');
  b.textContent = n ? `Add ${plural(n, 'gig')}` : 'Add gigs';
  b.disabled = !n;
};

function drawFound() {
  const gigs = found.gigs;
  const left = [[found.abroad, 'outside the UK and Ireland'], [found.past, 'already past'], [found.cancelled, 'cancelled']].filter(([n]) => n).map(([n, w]) => `${n} ${w}`).join(', ');
  const styles = Object.entries(bands?.styles || {}).map(([k, v]) => `<option value="${k}"${k === found.style ? ' selected' : ''}>${esc(v)}</option>`).join('');
  tpFound.innerHTML = `
    <h3>${gigs.length ? `Found ${plural(gigs.length, 'gig')}` : 'No UK or Ireland gigs coming up'}</h3>
    ${left ? `<p class="small muted">Left out: ${esc(left)}.</p>` : ''}
    ${gigs.length ? `<p class="small muted">Check the venue and town are right, and untick any you don't want.</p>
    <div class="two">
      <div><label for="tp-act">Band</label><input id="tp-act" maxlength="80" autocomplete="off" list="tp-acts" value="${esc(found.act)}"><datalist id="tp-acts">${(bands?.acts || []).map((a) => `<option value="${esc(a.name)}">`).join('')}</datalist></div>
      <div id="tp-style-box"><label for="tp-style">Style</label><select id="tp-style"><option value="">Choose…</option>${styles}</select></div>
    </div>
    <ul class="tp-list">${gigs.map((g, i) => `<li data-i="${i}" class="${g.on ? '' : 'off'}">
      <label class="check"><input type="checkbox" data-on${g.on ? ' checked' : ''}><span><b>${esc(gigDay(g.date))}</b>${g.time ? ` · ${esc(g.time)}` : ''}${g.guessed ? ' <span class="pill" title="The page doesn\'t say which year">Check the year</span>' : ''}${g.status === 'postponed' ? ' <span class="pill">Postponed</span>' : ''}</span></label>
      <div class="tp-fields">
        <input data-k="venue" maxlength="120" aria-label="Venue, ${esc(gigDay(g.date))}" placeholder="Venue" value="${esc(g.venue)}">
        <input data-k="city" maxlength="120" aria-label="Town, ${esc(gigDay(g.date))}" placeholder="Town" value="${esc(g.city)}">
        <select data-k="country" aria-label="Country, ${esc(gigDay(g.date))}"><option value="">Where?</option><option value="IE"${g.country === 'IE' ? ' selected' : ''}>Ireland</option><option value="GB"${g.country === 'GB' ? ' selected' : ''}>UK</option></select>
      </div>
      <p class="small muted">On the page: ${esc(g.line)}</p></li>`).join('')}</ul>
    ${found.url ? '<p class="small muted">We\'ll read this page again every night and add new UK and Ireland dates by ourselves.</p>' : ''}
    <div class="form-actions"><button class="btn green" type="submit" id="tp-save"></button><button class="linkish small" type="button" id="tp-cancel">Cancel</button></div>`
      : found.url && forBand ? `<div class="form-actions"><button class="btn green" type="button" id="tp-use">Use this page for ${esc(forBand)}</button></div>` : ''}
    <div class="msg hidden" role="status"></div>`;
  tpFound.classList.remove('hidden');
  $('tp-use')?.addEventListener('click', () => useAnyway(forBand, found.url, tpFound.querySelector('.msg')));
  if (!gigs.length) return;
  // The style is only needed for a band that isn't on the list yet.
  const styleBox = () => {
    const a = bands?.acts.find((x) => x.name.toLowerCase() === $('tp-act').value.trim().toLowerCase());
    $('tp-style-box').classList.toggle('hidden', !!a);
  };
  $('tp-act').addEventListener('input', styleBox);
  $('tp-cancel').addEventListener('click', closeFound);
  styleBox();
  canSave();
}
function closeFound() { found = null; tpFound.innerHTML = ''; tpFound.classList.add('hidden'); }

tpFound.addEventListener('change', (e) => {
  const li = e.target.closest('li[data-i]');
  if (!li) return;
  const g = found.gigs[+li.dataset.i];
  if ('on' in e.target.dataset) { g.on = e.target.checked; li.classList.toggle('off', !g.on); canSave(); }
  else if (e.target.dataset.k) { g[e.target.dataset.k] = e.target.value.trim(); g.edited = true; }
});

async function findGigs(body) {
  closeFound();
  unread = null;
  $('tp-anyway').classList.add('hidden');
  const btn = tpForm.querySelector('[type=submit]');
  btn.disabled = true;
  showMsg(tpMsg, 'Looking for gigs. This can take half a minute…', true);
  try {
    const r = await api('tours/pages/find', { method: 'POST', body });
    if (r.problem) {
      // A band whose website is being changed: the address can be kept even if its dates can't be read.
      if (forBand && r.url) {
        unread = { act: forBand, url: r.url };
        $('tp-anyway').classList.remove('hidden');
        showMsg(tpMsg, `${r.problem} If it's the right page, you can still use it: any gigs from the old website come off.`);
        return;
      }
      pasteMode(true);
      showMsg(tpMsg, `${r.problem} Open the band's page, copy the dates, and paste them in the box above.`);
      return;
    }
    tpMsg.classList.add('hidden');
    found = r;
    drawFound();
    tpFound.scrollIntoView({ behavior: 'smooth', block: 'start' });
  } catch (err) { showMsg(tpMsg, err.message); }
  finally { btn.disabled = false; }
}
tpForm.addEventListener('submit', (e) => {
  e.preventDefault();
  const v = $(byText ? 'tp-text' : 'tp-url').value.trim();
  if (!v) return showMsg(tpMsg, byText ? 'Paste the dates first.' : 'Paste the address of the band\'s tour page first.');
  findGigs({ ...(byText ? { text: v } : { url: v }), name: forBand });
});
tpFound.addEventListener('submit', async (e) => {
  e.preventDefault();
  const msg = tpFound.querySelector('.msg');
  const btn = $('tp-save');
  btn.disabled = true;
  showMsg(msg, 'Adding the gigs…', true);
  try {
    const r = await api('tours/pages/save', { method: 'POST', body: { name: $('tp-act').value.trim(), style: $('tp-style').value, url: found.url, gigs: found.gigs, years: found.years } });
    closeFound();
    tpForm.reset();
    pasteMode(false);
    changeBand('');
    showMsg(tpMsg, `${plural(r.gigs, 'gig')} added for ${r.act}. They're on Craic Live now.`, true);
    loadPages();
    loadBands();
  } catch (err) { showMsg(msg, err.message); btn.disabled = false; }
});

async function loadPages() {
  let d;
  try { d = await api('tours/pages'); } catch { $('tour-page').classList.add('hidden'); return; }
  const on = d.pages.filter((p) => !p.off);
  const good = on.filter((p) => p.gigs || p.unsure).sort((a, b) => b.gigs - a.gigs);
  const none = on.filter((p) => p.url && !p.gigs && !p.unsure);
  const noSite = on.filter((p) => !p.url && !p.gigs);
  const total = on.reduce((n, p) => n + p.gigs, 0);
  const row = (p) => `<li data-act="${esc(p.act)}" data-url="${esc(p.url)}">
    <div><b>${esc(p.act)}</b> · ${plural(p.gigs, 'gig')}${/^https?:/.test(p.url) ? ` · <a class="small" href="${esc(p.url)}" target="_blank" rel="noopener">their page</a>` : ''}
      ${p.unsure ? `<p class="small">${plural(p.unsure, 'more date')} we weren't sure of. <button class="linkish small" type="button" data-again>Check them</button></p>` : ''}
      ${p.error ? `<p class="small muted">${esc(p.error)}</p>` : ''}</div>
    <div class="tp-acts">${p.url && !p.unsure ? '<button class="linkish small" type="button" data-again>Look again</button>' : ''}<button class="linkish small" type="button" data-change>Wrong website?</button><button class="linkish small danger" type="button" data-drop>Take off</button></div></li>`;
  const list = (ps) => `<ul class="tp-saved">${ps.map(row).join('')}</ul>`;
  $('tp-saved').innerHTML = !d.pages.length ? '<p><b>The first search starts within 10 minutes.</b> It goes through every band and takes about 15 minutes more.</p>'
    : `<p><b>${plural(total, 'gig')}</b> found on the websites of ${plural(on.filter((p) => p.gigs).length, 'band')}.${d.left ? ` ${plural(d.left, 'band')} still to search.` : ''}</p>
    ${good.length ? list(good) : ''}
    ${none.length ? `<details><summary class="small">${plural(none.length, 'website')} with no UK or Ireland gigs we could read</summary>${list(none)}</details>` : ''}
    ${noSite.length ? `<details><summary class="small">${plural(noSite.length, 'band')} we couldn't find a website for</summary><ul class="tp-saved">${noSite.map((p) => `<li data-act="${esc(p.act)}" data-url=""><b>${esc(p.act)}</b><div class="tp-acts"><button class="linkish small" type="button" data-change>Add their page</button></div></li>`).join('')}</ul></details>` : ''}`;
}
$('tp-saved').addEventListener('click', async (e) => {
  const li = e.target.closest('li');
  if (!li) return;
  if (e.target.closest('[data-again]')) { pasteMode(false); changeBand(li.dataset.act); $('tp-url').value = li.dataset.url; $('tp-by-hand').open = true; findGigs({ url: li.dataset.url, name: li.dataset.act }); }
  if (e.target.closest('[data-change]')) {
    closeFound();
    unread = null;
    $('tp-anyway').classList.add('hidden');
    tpMsg.classList.add('hidden');
    pasteMode(false);
    changeBand(li.dataset.act);
    $('tp-url').value = '';
    $('tp-by-hand').open = true;
    $('tp-url').focus();
    $('tp-label').scrollIntoView({ behavior: 'smooth', block: 'center' });
  }
  if (e.target.closest('[data-drop]')) {
    if (!confirm(`Take off the gigs from ${li.dataset.act}'s website? Any on Ticketmaster or Skiddle stay.`)) return;
    try { await api('tours/pages/remove', { method: 'POST', body: { name: li.dataset.act } }); showMsg(tpMsg, `${li.dataset.act}'s website gigs taken off.`, true); loadPages(); loadBands(); }
    catch (err) { showMsg(tpMsg, err.message); }
  }
});

// Ticket links changed and gigs taken off by hand on Craic Track, each with an undo.
async function loadFixes() {
  let d;
  try { d = await api('tours/gig'); } catch { return; }
  const why = { front: 'goes to the venue\'s front page', list: 'goes to a list of all their dates', gone: 'may not open', none: 'has no link' };
  $('tl-check').innerHTML = !d.check.length ? '<p><b>Every gig\'s link opens its own show.</b></p>' : `<p><b>${plural(d.check.length, 'gig')}</b> we couldn't find the show's own page for:</p>
    <ul class="tp-saved">${d.check.map((g) => `<li data-id="${esc(g.id)}" data-act="${esc(g.act)}"><div class="tl-main"><b>${esc(g.act)}</b>, ${esc(gigDay(g.date))}, ${esc(g.venue)}, ${esc(g.city)}
      <p class="small muted">${g.url ? `<a href="${esc(g.url)}" target="_blank" rel="noopener">The link now</a> ${why[g.why] || ''}` : 'No link yet'}</p>
      <form class="tl-form hidden" novalidate><input aria-label="The right link" type="text" inputmode="url" autocapitalize="off" autocorrect="off" spellcheck="false" autocomplete="off" maxlength="600" placeholder="Paste the show's ticket page">
        <div class="form-actions"><button class="btn green small" type="submit">Check and change</button><button class="btn small hidden" type="button" data-anyway>Use it anyway</button></div><div class="msg hidden" role="status"></div></form></div>
      <div class="tp-acts"><button class="linkish small" type="button" data-link>Change link</button></div></li>`).join('')}</ul>`;
  $('tp-fixes').innerHTML = d.fixes.length ? `<details><summary class="small">${plural(d.fixes.length, 'gig')} you've changed by hand</summary><ul class="tp-saved">${d.fixes.map((x) => `<li data-key="${esc(x.key)}">
    <div><b>${esc(x.act)}</b>, ${esc(gigDay(x.date))}, ${esc(x.city)}<p class="small muted">${x.hide ? 'Taken off' : `Link: ${esc(x.url)}`}</p></div>
    <div class="tp-acts"><button class="linkish small" type="button" data-undo>Undo</button></div></li>`).join('')}</ul></details>` : '';
}
async function changeLink(li, anyway) {
  const form = li.querySelector('form'), out = form.querySelector('.msg'), any = form.querySelector('[data-anyway]');
  const url = form.querySelector('input').value.trim();
  if (!url) return showMsg(out, 'Paste the right link first.');
  any.classList.add('hidden');
  showMsg(out, 'Checking the link…', true);
  try {
    const r = await api('tours/gig', { method: 'POST', body: { id: li.dataset.id, act: li.dataset.act, url, anyway } });
    if (r.ok) return loadFixes();
    showMsg(out, r.say);
    any.classList.remove('hidden');
  } catch (err) { showMsg(out, err.message); }
}
$('tl-check').addEventListener('click', (e) => {
  const li = e.target.closest('li');
  if (e.target.closest('[data-link]')) { li.querySelector('form').classList.toggle('hidden'); li.querySelector('input').focus(); }
  if (e.target.closest('[data-anyway]')) changeLink(li, true);
});
$('tl-check').addEventListener('submit', (e) => { e.preventDefault(); changeLink(e.target.closest('li'), false); });
$('tp-fixes').addEventListener('click', async (e) => {
  if (!e.target.closest('[data-undo]')) return;
  try { await api('tours/gig', { method: 'POST', body: { undo: true, key: e.target.closest('li').dataset.key } }); loadFixes(); }
  catch (err) { alert(err.message); }
});

loadPages();
loadBands().then(loadRequests);
loadFixes();

/* ---------- trad sessions found on pubs' websites ---------- */
const WEEK = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
async function loadSessions() {
  const box = document.getElementById('ts-list'), say = document.querySelector('#sessions .msg');
  let d;
  try { d = await api('session-finds'); } catch { box.innerHTML = '<p class="muted">Sign in with the admin account to see these.</p>'; return; }
  const left = d.pubs - d.searched;
  const foot = `<p class="small muted">${d.searched} of ${d.pubs} pub websites looked at${left > 0 ? ', the rest over the next few hours' : ''}. ${d.added} session${d.added === 1 ? '' : 's'} added so far.</p>`;
  const pubs = new Map();
  for (const f of d.finds) { if (!pubs.has(f.pubId)) pubs.set(f.pubId, []); pubs.get(f.pubId).push(f); }
  box.innerHTML = (pubs.size ? [...pubs.values()].map((fs) => `<div class="ts-pub"><h3>${esc(fs[0].pub)}${fs[0].town ? `<span class="muted small">, ${esc(fs[0].town)}</span>` : ''}</h3>
    ${fs.length > 1 ? `<p class="small">From their website: ${fs.length === 7 ? 'sessions every day of the week' : `sessions on ${fs.length} days`}.</p><p><button class="btn green small" type="button" data-all>Add all ${fs.length}</button></p><details><summary class="small">Check or change each day</summary>` : ''}
    ${fs.map((f, i) => `${i && fs[i - 1].line === f.line ? '' : `<p class="small">From their website: ${esc(f.line)} ${/^https?:\/\//.test(f.url) ? `<a href="${esc(f.url)}" target="_blank" rel="noopener">See the page</a>` : ''}</p>`}
      <form class="ts-row" data-id="${f.id}">
        <select name="dow" aria-label="Day">${WEEK.map((w, n) => `<option value="${n}"${n === f.dow ? ' selected' : ''}>${w}</option>`).join('')}</select>
        <input type="time" name="time" value="${esc(f.time || '')}" aria-label="Start time">
        <button class="btn green small" type="submit">Add</button><button class="btn small" type="button" data-no>No</button>
      </form>`).join('')}${fs.length > 1 ? '</details>' : ''}</div>`).join('') : '<p>None waiting for you.</p>') + foot;
  const send = async (form, ok) => {
    for (const b of form.querySelectorAll('button')) b.disabled = true;
    try {
      await api('session-finds', { method: 'POST', body: { id: +form.dataset.id, ok, dow: +form.elements.dow.value, time: form.elements.time.value } });
      showMsg(say, ok ? 'Added. It\'s on Craic Track now.' : 'Turned down. It won\'t come back.', true);
      await loadSessions();
    } catch (err) { showMsg(say, err.message); for (const b of form.querySelectorAll('button')) b.disabled = false; }
  };
  for (const b of box.querySelectorAll('[data-all]')) b.onclick = async () => {
    b.disabled = true;
    try {
      for (const f of b.parentNode.querySelectorAll('.ts-row')) await api('session-finds', { method: 'POST', body: { id: +f.dataset.id, ok: true, dow: +f.elements.dow.value, time: f.elements.time.value } });
      showMsg(say, 'All added. They\'re on Craic Track now.', true);
    } catch (err) { showMsg(say, err.message); }
    loadSessions();
  };
  for (const f of box.querySelectorAll('.ts-row')) {
    f.onsubmit = (e) => { e.preventDefault(); send(f, true); };
    f.querySelector('[data-no]').onclick = () => send(f, false);
  }
}
loadSessions();
