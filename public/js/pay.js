// The page a pub uses to pay £10 a month for its website (from a link we send, or from Your pub), or to change its card.
import { api, esc } from '/js/common.js';

const box = document.getElementById('pay');
const qs = new URLSearchParams(location.search);
const id = parseInt(qs.get('s') || '0', 10);
const k = qs.get('k') || '';
let tries = 0;
const day = (t) => new Date(t * 1000).toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric' });

async function go(kind, btn) {
  btn.disabled = true;
  const old = btn.textContent;
  btn.textContent = 'Opening the secure payment page…';
  try {
    const { url } = await api(`sites/${id}/${kind}`, { method: 'POST', body: { k } });
    location.href = url;
  } catch (err) {
    btn.disabled = false;
    btn.textContent = old;
    box.querySelector('.msg').textContent = err.message;
    box.querySelector('.msg').classList.remove('hidden');
  }
}

async function load() {
  let d;
  try { d = await api(`sites/${id}/pay?k=${encodeURIComponent(k)}`); }
  catch (err) {
    box.innerHTML = `<h2>Pay for your pub website</h2><p class="msg err">${esc(err.status === 404 ? 'That website isn\'t here any more.' : err.message)}</p><p class="small muted">Questions? Email <a href="mailto:support@craic.online">support@craic.online</a>.</p>`;
    return;
  }
  const s = d.site;
  const justPaid = qs.get('paid') === '1';
  const active = s.hasBilling && ['active', 'trialing', 'past_due', 'unpaid', 'incomplete'].includes(s.subStatus);
  let body;
  if (s.free) body = '<p>This website is free. There\'s nothing to pay.</p>';
  else if (justPaid && !s.paid) body = '<p class="msg ok">Thanks! Your payment went through. It can take a minute to show here, and we\'ll email you a receipt.</p>';
  else if (active) {
    body = (s.subStatus === 'past_due' || s.subStatus === 'unpaid'
      ? '<p class="msg err">The last payment didn\'t go through. Check the card or change it, or the website will go offline.</p>'
      : `<p class="msg ok">Paid${justPaid ? ': thank you' : ''}. £${d.price} a month is taken automatically${s.paidUntil ? `; next on ${day(s.paidUntil)}` : ''}.</p>`)
      + '<button class="btn" type="button" data-go="portal">Change card, see receipts or cancel</button>';
  } else {
    body = `<p class="price-big"><b>£${d.price}</b> a month</p>
      <ul class="small"><li>Your own page at <b>${esc(s.url.replace(/^https?:\/\//, ''))}</b>, kept up to date with what's on.</li><li>Paid by card each month. Cancel whenever you like.</li><li>Payments are handled by Stripe: we never see your card number.</li></ul>
      ${d.payments ? '<button class="btn green" type="button" data-go="checkout">Pay by card</button>' : '<p class="msg">Card payments aren\'t switched on yet. Email support@craic.online.</p>'}`
      + (s.hasBilling ? ' <button class="btn ghost small" type="button" data-go="portal">See past receipts</button>' : '');
  }
  box.innerHTML = `<h2>${esc(s.pubName)}${s.town ? `<span class="muted">, ${esc(s.town)}</span>` : ''}</h2>
    <p class="muted">Website: <a href="${esc(s.url)}">${esc(s.url.replace(/^https?:\/\//, ''))}</a>${s.visible ? '' : ' (not on show yet)'}</p>
    ${body}
    <p class="msg err hidden" role="status"></p>
    ${s.canEdit ? `<p class="small"><a href="/site-editor/?id=${s.id}">Change what the website says</a></p>` : ''}
    <p class="small muted">Questions? Email <a href="mailto:support@craic.online">support@craic.online</a>. <a href="/privacy/#payments">How payments are handled</a>.</p>`;
  box.querySelectorAll('[data-go]').forEach((b) => b.addEventListener('click', () => go(b.dataset.go, b)));
  if (justPaid && !s.paid && !s.free && ++tries < 15) setTimeout(load, 4000);
}

if (!id) box.innerHTML = '<h2>Pay for your pub website</h2><p class="msg err">That link isn\'t complete. Copy the whole link from the email.</p>';
else load();
