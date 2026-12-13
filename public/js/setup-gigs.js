import { api, esc, showMsg } from './common.js';

// Admin page: add the Ticketmaster key for "Irish acts on tour" and see how the last refresh went.
const body = document.getElementById('g-body');
const msg = document.querySelector('#gigs .msg');
const when = (t) => new Date(t * 1000).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });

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
  const state = !d.hasKey ? '' : d.pending ? '<p><b>Fetching gig dates…</b> This takes a couple of minutes. Reload the page to check.</p>'
    : s.ok === false ? `<p class="msg err">Last try failed (${esc(when(s.at))}): ${esc(s.error)}</p>`
    : s.ok ? `<p><b>${s.gigs} gigs</b> from ${s.actsWithGigs} of ${d.acts} acts. Last updated ${esc(when(s.at))}.</p>
      ${s.notOnTicketmaster?.length ? `<details><summary class="small">${s.notOnTicketmaster.length} acts not found on Ticketmaster</summary><p class="small muted">${s.notOnTicketmaster.map(esc).join(', ')}</p></details>` : ''}`
    : '<p>Waiting for the first fetch (within 10 minutes).</p>';
  body.innerHTML = `${state}
    <form id="f-key" novalidate>
      <label for="k">${d.hasKey ? 'Change the' : 'Your'} Ticketmaster key</label>
      <input id="k" name="key" autocomplete="off" spellcheck="false" placeholder="Consumer Key" required>
      <p class="small muted">Get one free at <a href="https://developer.ticketmaster.com/" target="_blank" rel="noopener">developer.ticketmaster.com</a>: create an account, open "My Apps", and copy the <b>Consumer Key</b>. It's checked with Ticketmaster before it's saved, and only the server keeps it.</p>
      <div class="form-actions"><button class="btn green" type="submit">Save key</button>
      ${d.hasKey ? '<button class="btn" type="button" id="refresh">Refresh gigs now</button>' : ''}</div>
    </form>`;
  document.getElementById('f-key').addEventListener('submit', async (e) => {
    e.preventDefault();
    const key = e.target.elements.key.value.trim();
    if (!key) return showMsg(msg, 'Paste the key first.');
    showMsg(msg, 'Checking the key with Ticketmaster…', true);
    try {
      await api('tours/key', { method: 'POST', body: { key } });
      showMsg(msg, 'Key saved. Gig dates will appear in Craic Track within about 10 minutes.', true);
      load();
    } catch (err) { showMsg(msg, err.message); }
  });
  document.getElementById('refresh')?.addEventListener('click', async () => {
    try { await api('tours/refresh', { method: 'POST' }); showMsg(msg, 'Refreshing within 10 minutes.', true); load(); }
    catch (err) { showMsg(msg, err.message); }
  });
}
load();
