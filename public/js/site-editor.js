// Change a pub's website (craic.online/{slug}): the admin, or the pub's approved owner.
import { api, me, esc, showMsg } from '/js/common.js';

const $ = (id) => document.getElementById(id);
const form = $('f-site');
const msg = $('e-msg');
const id = parseInt(new URLSearchParams(location.search).get('id') || '0', 10);
const day = (t) => new Date(t * 1000).toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric' });
const FIELDS = ['headline', 'about', 'hours', 'phone', 'email', 'bookingUrl', 'menuUrl', 'facebook', 'instagram'];
let site = null;

function state(s, admin) {
  let t;
  if (s.visible) t = `<span class="pill green">Live</span> Everyone can see it${s.free ? ' (free)' : s.paidUntil ? `. Paid until ${day(s.paidUntil)}` : ''}.`;
  else if (s.status !== 'live') t = `<span class="pill grey">Draft</span> Only you can see it for now.${admin ? ' Set it live on the <a href="/admin/#sites">admin page</a> when it\'s ready.' : ' We\'ll put it live when it\'s ready.'}`;
  else t = '<span class="pill gold">Not paid</span> It\'s not on show until the monthly payment is made.';
  if (!s.free && !s.visible) t += ` <a href="/pay/?s=${s.id}${s.payLink ? '&k=' + esc(new URL(s.payLink).searchParams.get('k')) : ''}">Pay for it</a>.`;
  $('e-state').innerHTML = t;
}

function heroNow(s) {
  $('e-hero').innerHTML = s.hero
    ? `<img src="${esc(s.heroThumb)}" alt=""><button class="linkish small" type="button" id="e-hero-rm">Remove this photo</button>`
    : 'No photo of its own yet.';
  const rm = $('e-hero-rm');
  if (rm) rm.onclick = async () => { try { site = (await upload(null)).site; heroNow(site); } catch (err) { showMsg(msg, err.message); } };
}

function fill(s, themes) {
  site = s;
  $('e-title').textContent = s.pubName + (s.town ? `, ${s.town}` : '');
  $('e-view').href = s.url;
  $('e-view').textContent = s.url.replace(/^https?:\/\//, '');
  $('e-track').href = `/track/?pub=${encodeURIComponent(s.pubId)}`;
  for (const f of FIELDS) form.elements[f].value = s[f] || '';
  $('e-themes').innerHTML = Object.entries(themes).map(([k, t]) => `<label><input type="radio" name="theme" value="${esc(k)}"${s.theme === k ? ' checked' : ''}><i style="background:${esc(t.color)}"></i>${esc(t.name)}</label>`).join('');
  heroNow(s);
}

async function upload(file) {
  let blob = null;
  if (file) {
    let src;
    try { src = await createImageBitmap(file, { imageOrientation: 'from-image' }); }
    catch { throw new Error('That photo couldn\'t be opened. Try a JPG or PNG.'); }
    const k = Math.min(1, 2000 / Math.max(src.width, src.height));
    const c = document.createElement('canvas');
    c.width = Math.round(src.width * k); c.height = Math.round(src.height * k);
    c.getContext('2d').drawImage(src, 0, 0, c.width, c.height);
    blob = await new Promise((ok) => c.toBlob(ok, 'image/jpeg', 0.85));
  }
  const res = await fetch(`/api/sites/${id}/hero`, { method: 'POST', credentials: 'same-origin', headers: { 'X-Craic': '1', 'Content-Type': 'image/jpeg' }, body: blob || '' });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data.error || 'The photo didn\'t upload. Try again.');
  return data;
}

const u = await me();
if (!u) {
  $('gate').innerHTML = `<p>Sign in to change your pub's website.</p><a class="btn green" href="/account/?next=${encodeURIComponent(location.pathname + location.search)}">Sign in</a>`;
} else {
  try {
    const d = await api(`sites/${id}`);
    $('gate').remove();
    form.classList.remove('hidden');
    fill(d.site, d.themes);
    state(d.site, d.admin);
    if (new URLSearchParams(location.search).get('new')) showMsg(msg, 'Website made. Fill it in and save; it stays a draft until you set it live.', true);
  } catch (err) {
    $('gate').innerHTML = `<p class="msg err">${esc(err.message)}</p>`;
  }
}

$('e-hero-file').addEventListener('change', async (e) => {
  const file = e.target.files[0];
  if (!file) return;
  showMsg(msg, 'Uploading the photo…', true);
  try { site = (await upload(file)).site; heroNow(site); showMsg(msg, 'Photo saved.', true); }
  catch (err) { showMsg(msg, err.message); }
  e.target.value = '';
});

form.addEventListener('submit', async (e) => {
  e.preventDefault();
  const body = { theme: form.elements.theme?.value || 'green' };
  for (const f of FIELDS) body[f] = form.elements[f].value;
  const btn = form.querySelector('button[type=submit]');
  btn.disabled = true;
  try {
    const d = await api(`sites/${id}`, { method: 'POST', body });
    for (const f of FIELDS) form.elements[f].value = d.site[f] || '';
    showMsg(msg, 'Saved. It\'s on the website now.', true);
  } catch (err) { showMsg(msg, err.message); }
  btn.disabled = false;
});
