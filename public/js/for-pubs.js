// The website offer page. Opened from the offer email, it shows the pub's own name and the address it would get.
import { api, showMsg } from '/js/common.js';

const $ = (id) => document.getElementById(id);
const qs = new URLSearchParams(location.search);
const p = qs.get('p') || '';
const k = qs.get('k') || '';

if (p && k) {
  api(`offer/pub?p=${encodeURIComponent(p)}&k=${encodeURIComponent(k)}`).then((d) => {
    if (!d.pub) return;
    $('fp-title').innerHTML = '';
    $('fp-title').append('A website for ', Object.assign(document.createElement('span'), { className: 'gold-text', textContent: d.pub.name }));
    $('fp-address').textContent = d.pub.address;
    $('fp-mock-url').textContent = d.pub.address;
    $('fp-mock-name').textContent = d.pub.name;
    $('fp-mock-town').textContent = d.pub.town || '';
    $('fp-pub').value = d.pub.name;
  }).catch(() => {});
}

const form = $('fp-form');
form.addEventListener('submit', async (e) => {
  e.preventDefault();
  const msg = form.querySelector('.msg');
  const body = Object.fromEntries(new FormData(form));
  if (!body.pubName.trim() || !body.name.trim() || !body.email.trim()) return showMsg(msg, 'Fill in the pub name, your name and your email.');
  const btn = form.querySelector('button[type=submit]');
  btn.disabled = true;
  try {
    await api('offer/interest', { method: 'POST', body: { ...body, p, k } });
    form.querySelectorAll('input, textarea').forEach((el) => { el.disabled = true; });
    showMsg(msg, 'Thanks! We\'ll be in touch soon, usually within a day.', true);
  } catch (err) {
    showMsg(msg, err.message);
    btn.disabled = false;
  }
});
