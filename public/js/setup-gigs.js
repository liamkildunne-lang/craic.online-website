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
  const any = d.keys.ticketmaster || d.keys.skiddle;
  const by = s.bySource ? Object.entries(s.bySource).map(([k, n]) => `${SITES[k]?.name || k}: ${n}`).join(', ') : '';
  const state = !any ? '' : d.pending ? '<p><b>Fetching gig dates…</b> This starts within 10 minutes and takes a few more. Reload the page to check.</p>'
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
    ${any ? '<div class="form-actions"><button class="btn" type="button" id="refresh">Refresh gigs now</button></div>' : ''}`;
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
      <td><b>${esc(a.name)}</b>${a.pinned ? ' <span class="small muted" title="Matched to a chosen artist on the ticket site">(picked)</span>' : ''}</td>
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
    showMsg(addMsg, `${name} added. Their gigs show after the next refresh (within about 10 minutes, if a ticket site key is saved).`, true);
    addForm.reset();
    $('b-results').innerHTML = '';
    picked = { ticketmaster: '', skiddle: '' };
    loadBands();
  } catch (err) { showMsg(addMsg, err.message); }
});

loadBands();
