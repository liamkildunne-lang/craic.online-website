// Admin only: connect Stripe so pubs can pay for their websites. The key goes to the server once and is never shown again.
import { api, me, esc, showMsg } from '/js/common.js';

const $ = (id) => document.getElementById(id);
const form = $('f-pay');
const msg = form.querySelector('.msg');
const day = (t) => new Date(t * 1000).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });

function state(d) {
  $('pay-state').innerHTML = d.connected
    ? `<p class="msg ok">Connected${d.account ? ` to <b>${esc(d.account)}</b>` : ''} in <b>${d.mode === 'live' ? 'live mode: real payments' : 'test mode: no real money'}</b>, with the key ending ${esc(d.keyEnds)}${d.since ? ` (since ${day(d.since)})` : ''}. To switch between test and live, paste the other key.</p>`
    : '<p class="msg">Not connected yet: pubs can\'t pay until it is.</p>';
  $('p-off').classList.toggle('hidden', !d.connected);
}

const u = await me();
if (!u || !u.admin) {
  $('gate').innerHTML = u ? '<p>Only the admin account can see this page.</p>' : '<p>Sign in with the admin account.</p><a class="btn green" href="/account/?next=/setup-payments/">Sign in</a>';
} else {
  $('gate').remove();
  form.classList.remove('hidden');
  state(await api('payments-setup'));
}

form.querySelector('.show-pw').addEventListener('click', (e) => {
  const input = form.elements.key;
  input.type = input.type === 'password' ? 'text' : 'password';
  e.target.textContent = input.type === 'password' ? 'Show' : 'Hide';
});

form.addEventListener('submit', async (e) => {
  e.preventDefault();
  const key = form.elements.key.value.trim();
  if (!key) return showMsg(msg, 'Paste the secret key from Stripe.');
  const btn = form.querySelector('button[type=submit]');
  btn.disabled = true;
  showMsg(msg, 'Checking the key with Stripe…', true);
  try {
    const d = await api('payments-setup', { method: 'POST', body: { key } });
    form.elements.key.value = '';
    state(d);
    showMsg(msg, 'Connected. Pubs can now pay for their websites.', true);
  } catch (err) {
    showMsg(msg, err.message);
  }
  btn.disabled = false;
});

$('p-off').addEventListener('click', async () => {
  if (!confirm('Disconnect Stripe? Pubs already paying keep paying, but the site stops hearing about payments until you connect again.')) return;
  try { await api('payments-setup', { method: 'DELETE' }); state(await api('payments-setup')); showMsg(msg, 'Disconnected, and the key was deleted from the server.', true); }
  catch (err) { showMsg(msg, err.message); }
});
