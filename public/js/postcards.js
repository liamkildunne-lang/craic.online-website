// The postcard shop: a Buy button when it's open, and "tell me when" when it isn't or it has sold out.
import { api, esc, showMsg } from '/js/common.js';

const box = document.getElementById('pc-buy');
const qs = new URLSearchParams(location.search);
const gbp = (p) => '£' + (p / 100).toFixed(2);

function askForEmail(title, text) {
  box.innerHTML = `<h2>${title}</h2><p>${text}</p>
    <form novalidate><label for="pc-email">Your email</label><input id="pc-email" type="email" autocomplete="email" maxlength="120">
    <div class="form-actions"><button class="btn green" type="submit">Tell me</button></div>
    <p class="msg hidden" role="status"></p></form>
    <p class="small muted">We'll email you about the postcards and nothing else. <a href="/privacy/#postcards">Privacy</a></p>`;
  const form = box.querySelector('form');
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = form.querySelector('button');
    const input = form.querySelector('input');
    btn.disabled = true;
    try {
      await api('postcards/interest', { method: 'POST', body: { email: input.value } });
      input.disabled = true;
      showMsg(form.querySelector('.msg'), 'Thanks! We\'ll email you when you can buy them.', true);
    } catch (err) {
      btn.disabled = false;
      showMsg(form.querySelector('.msg'), err.message);
    }
  });
}

function buy(d) {
  const options = Array.from({ length: d.max }, (_, i) => `<option>${i + 1}</option>`).join('');
  box.innerHTML = `${d.test ? '<p class="msg">Test mode: only you can see this, and no money is taken.</p>' : ''}
    <p class="pc-price"><b>${gbp(d.price)}</b> a set</p>
    <p>${esc(d.about)}</p>
    <form><label for="pc-qty">How many sets?</label><select id="pc-qty">${options}</select>
    <p class="pc-total" aria-live="polite"></p>
    <button class="btn green" type="submit">Buy now</button>
    <p class="msg hidden" role="status"></p></form>
    <p class="small muted">${d.left <= 10 ? `Only ${d.left} left. ` : ''}We post to UK addresses. You pay by card on the next page.</p>`;
  const form = box.querySelector('form');
  const qty = form.querySelector('select');
  const total = () => {
    form.querySelector('.pc-total').innerHTML = `${d.postage ? `Postage ${gbp(d.postage)}` : 'Free postage'}. <b>Total ${gbp(d.price * qty.value + d.postage)}</b>`;
  };
  qty.addEventListener('change', total);
  total();
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = form.querySelector('button');
    btn.disabled = true;
    btn.textContent = 'Opening the payment page…';
    try {
      location.href = (await api('postcards/checkout', { method: 'POST', body: { qty: Number(qty.value) } })).url;
    } catch (err) {
      btn.disabled = false;
      btn.textContent = 'Buy now';
      showMsg(form.querySelector('.msg'), err.message);
    }
  });
}

// Coming back from the payment page with the browser's Back button shows this page as it was left: start again.
addEventListener('pageshow', (e) => { if (e.persisted) location.reload(); });

if (qs.get('back')) {
  await api('postcards/release', { method: 'POST', body: { order: Number(qs.get('back')), k: qs.get('k') || '' } }).catch(() => {});
  history.replaceState(null, '', '/postcards/');
}
try {
  const d = await api('postcards');
  if (d.open) {
    document.getElementById('pc-post').textContent = `${d.dispatch} UK postage is ${d.postage ? gbp(d.postage) + ' an order, however many sets you buy' : 'free'}.`;
    document.getElementById('pc-seller').textContent = d.seller.replace(/\s*\n\s*/g, ', ').replace(/\.$/, '');
    document.getElementById('pc-info').classList.remove('hidden');
  }
  if (qs.get('thanks')) box.innerHTML = '<h2>Thanks for your order!</h2><p>Your payment went through. We\'ll email you to confirm it, and again when your postcards are in the post.</p><a class="btn green" href="/track/">Find a pub on the map</a>';
  else if (!d.open) askForEmail('On sale soon', 'Leave your email and we\'ll tell you when you can buy a set.');
  else if (!d.left) askForEmail('Sold out', 'Leave your email and we\'ll tell you when there are more.');
  else buy(d);
} catch (err) {
  box.innerHTML = `<p class="msg err">${esc(err.message)}</p>`;
}
