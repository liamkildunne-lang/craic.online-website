// Home page: the contact form.
import { api, showMsg } from '/js/common.js';
const f = document.getElementById('contact-form');
const out = document.getElementById('c-out');
f.addEventListener('submit', async (e) => {
  e.preventDefault();
  const btn = f.querySelector('button');
  btn.disabled = true;
  try {
    await api('contact', { method: 'POST', body: Object.fromEntries(new FormData(f)) });
    f.reset();
    showMsg(out, 'Thanks! Your message is on its way to support@craic.online.', true);
  } catch (err) {
    showMsg(out, err.message);
  } finally {
    btn.disabled = false;
  }
});
