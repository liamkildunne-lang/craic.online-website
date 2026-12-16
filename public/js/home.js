// Home page: the film behind the headline, and the contact form.
import { api, showMsg } from '/js/common.js';

const film = document.querySelector('.hero-bg');
const pauseBtn = document.querySelector('.hero-pause');
if (film && pauseBtn) {
  const setPaused = (paused) => {
    if (paused) film.pause(); else film.play().catch(() => {});
    pauseBtn.setAttribute('aria-pressed', String(paused));
    pauseBtn.setAttribute('aria-label', paused ? 'Play the video' : 'Pause the video');
  };
  // People who ask their phone or computer for less motion get the still picture.
  if (matchMedia('(prefers-reduced-motion: reduce)').matches) { film.removeAttribute('autoplay'); setPaused(true); }
  pauseBtn.addEventListener('click', () => setPaused(!film.paused));
}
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
