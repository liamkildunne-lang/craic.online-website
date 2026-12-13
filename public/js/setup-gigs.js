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
