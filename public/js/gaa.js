// Craic GAA 27 page: the 18+ age check and the screenshot lightbox.
import '/js/common.js';
// age gate: asked once per browser
const KEY = 'craic.age18';
const gate = document.getElementById('gate');
if (localStorage.getItem(KEY) !== 'yes') {
  gate.classList.remove('hidden');
  document.getElementById('content').setAttribute('aria-hidden', 'true');
  document.body.style.overflow = 'hidden';
}
document.getElementById('gate-yes').addEventListener('click', () => {
  localStorage.setItem(KEY, 'yes');
  gate.classList.add('hidden');
  document.getElementById('content').removeAttribute('aria-hidden');
  document.body.style.overflow = '';
});

// lightbox
document.getElementById('gallery').addEventListener('click', (e) => {
  const fig = e.target.closest('figure');
  if (!fig) return;
  const img = fig.querySelector('img');
  const box = document.createElement('div');
  box.className = 'lightbox';
  box.innerHTML = `<div><img src="${img.dataset.full || img.src}" alt=""><p></p></div>`;
  box.querySelector('img').alt = img.alt;
  box.querySelector('p').textContent = fig.querySelector('figcaption').textContent;
  const close = () => { box.remove(); document.removeEventListener('keydown', onKey); };
  const onKey = (ev) => { if (ev.key === 'Escape') close(); };
  box.addEventListener('click', close);
  document.addEventListener('keydown', onKey);
  document.body.append(box);
});
