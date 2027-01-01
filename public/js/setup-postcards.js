// Admin only: the postcard shop's price, stock and orders.
import { api, me, esc, showMsg } from '/js/common.js';

const $ = (id) => document.getElementById(id);
const form = $('f-shop');
const msg = form.querySelector('.msg');
const day = (t) => new Date(t * 1000).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
const pounds = (p) => (p === null ? '' : (p / 100).toFixed(2));
let stock = '';

function show(d) {
  const s = d.settings;
  const pay = '<a href="/setup-payments/">Card payments</a>';
  let text;
  if (!d.stripe) text = `The shop is closed. Card payments aren't connected yet: do that first on ${pay}.`;
  else if (!s.open) text = 'The shop is closed. The page says "On sale soon" and collects email addresses.';
  else if (d.stripe !== 'live') text = `Stripe is in test mode, so only you can see the Buy button. To start selling, paste your live key on ${pay}.`;
  else if (!d.stock) text = 'The shop is open but sold out.';
  else text = `The shop is open. ${d.stock} left to sell, ${d.sold} sold.`;
  $('s-state').innerHTML = `<p class="msg ${s.open && d.stripe === 'live' && d.stock ? 'ok' : ''}">${text}</p>`;
  form.elements.price.value = pounds(s.price);
  form.elements.postage.value = pounds(s.postage);
  for (const k of ['about', 'dispatch', 'seller']) form.elements[k].value = s[k];
  form.elements.open.checked = s.open;
  form.elements.stock.value = stock = String(d.stock);

  $('s-orders').innerHTML = d.orders.length ? d.orders.map((o) => `<article class="pc-order">
      <div><b>Order ${o.id}: ${o.qty} ${o.qty === 1 ? 'set' : 'sets'}, £${pounds(o.total)}</b>${o.live ? '' : ' <span class="badge">Test</span>'}
        <div class="small muted">Paid ${day(o.paidAt)}${o.postedAt ? `, posted ${day(o.postedAt)}` : ''}${o.status === 'refunded' ? ', refunded' : ''}</div>
        ${o.address ? `<address>${esc(o.name)}\n${esc(o.address)}</address><a class="small" href="mailto:${esc(o.email)}">${esc(o.email)}</a>` : ''}</div>
      <div class="row-btns">${o.status === 'paid' ? `<button class="btn small green" data-id="${o.id}" data-to="posted">Mark posted</button>` : ''}
        ${o.status !== 'refunded' ? `<button class="btn small ghost" data-id="${o.id}" data-to="refunded">Mark refunded</button>` : ''}</div>
    </article>`).join('') : '<p class="muted">No orders yet.</p>';

  const n = d.interest.length;
  $('s-interest').innerHTML = n ? `<p>${n} ${n === 1 ? 'person has' : 'people have'} asked to know when the postcards are on sale. Email them once, putting the addresses in Bcc so they can't see each other, then delete the list.</p>
    <textarea readonly rows="3" aria-label="Email addresses">${esc(d.interest.join(', '))}</textarea>
    <div class="form-actions"><button class="btn small ghost" id="s-clear" type="button">Delete the list</button></div>` : '<p class="muted">Nobody yet.</p>';
  $('s-clear')?.addEventListener('click', async () => {
    if (!confirm('Delete these email addresses? This can\'t be undone.')) return;
    try { await api('admin/postcards/interest', { method: 'DELETE' }); await load(); } catch (err) { alert(err.message); }
  });
}
const load = async () => show(await api('admin/postcards'));

const u = await me();
if (!u || !u.admin) {
  $('gate').innerHTML = u ? '<p>Only the admin account can see this page.</p>' : '<p>Sign in with the admin account.</p><a class="btn green" href="/account/?next=/setup-postcards/">Sign in</a>';
} else {
  await load();
  $('gate').remove();
  $('shop').classList.remove('hidden');
}

$('s-orders').addEventListener('click', async (e) => {
  const b = e.target.closest('button[data-to]');
  if (!b) return;
  if (!confirm(b.dataset.to === 'posted' ? 'Mark it posted? We\'ll email the buyer to say it\'s on its way.' : 'Have you refunded it in Stripe? This only marks it here.')) return;
  b.disabled = true;
  try { await api(`admin/postcards/orders/${b.dataset.id}`, { method: 'POST', body: { status: b.dataset.to } }); await load(); }
  catch (err) { b.disabled = false; alert(err.message); }
});

form.addEventListener('submit', async (e) => {
  e.preventDefault();
  const body = Object.fromEntries(new FormData(form));
  body.open = form.elements.open.checked;
  if (body.stock.trim() === stock) delete body.stock;
  const btn = form.querySelector('button[type=submit]');
  btn.disabled = true;
  try { await api('admin/postcards', { method: 'POST', body }); await load(); showMsg(msg, 'Saved.', true); }
  catch (err) { showMsg(msg, err.message); }
  btn.disabled = false;
});
