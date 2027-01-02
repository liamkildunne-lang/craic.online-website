// Choosing a profile picture: pick a photo, move it about in the circle, and it's painted as a watercolour (paint-photo.js).
import { paintPhoto } from '/js/paint-photo.js';

const isPainted = (url) => /\/u\d+-p[0-9a-f]{16}\.webp$/.test(url || '');
export const canPaint = (url) => !!url && !isPainted(url);

/** Shows `src` (a photo they picked, or the address of a picture) in the painter. Gives back the painting, or null if they cancel. */
export async function paintDialog(src) {
  let img;
  try {
    const file = typeof src === 'string' ? await (await fetch(src)).blob() : src;
    if (!file.type.startsWith('image/')) throw new Error();
    img = await createImageBitmap(file);
  } catch { throw new Error('That photo couldn\'t be opened. Try a JPG or PNG.'); }
  const small = Math.min(img.width, img.height);
  // Faces are usually in the top half of a tall photo.
  const at = { zoom: 1, x: img.width / 2, y: small / 2 + (img.height - small) * 0.25 };
  const dlg = document.createElement('dialog');
  dlg.className = 'pic-dlg';
  dlg.setAttribute('aria-label', 'Your picture');
  dlg.innerHTML = `<h2>Your picture</h2>
    <p class="small muted">We paint it like our pub postcards. Drag it to move it.</p>
    <div class="pic-round"><canvas width="480" height="480"></canvas><span class="pic-busy">Painting…</span></div>
    <label class="small" for="pic-zoom">Zoom in</label><input id="pic-zoom" type="range" min="1" max="4" step="0.05" value="1">
    <div class="form-actions"><button class="btn green" type="button" data-use>Use this picture</button><button class="btn ghost" type="button" data-cancel>Cancel</button></div>`;
  document.body.append(dlg);
  const canvas = dlg.querySelector('canvas'), use = dlg.querySelector('[data-use]');
  const crop = () => {
    const side = small / at.zoom;
    at.x = Math.min(img.width - side / 2, Math.max(side / 2, at.x));
    at.y = Math.min(img.height - side / 2, Math.max(side / 2, at.y));
    return { x: at.x - side / 2, y: at.y - side / 2, side };
  };
  let timer = 0;
  // While it's moving you see the photo; the paint goes on when it stops.
  const show = (wait) => {
    const c = crop();
    canvas.getContext('2d').drawImage(img, c.x, c.y, c.side, c.side, 0, 0, canvas.width, canvas.height);
    use.disabled = true;
    dlg.classList.add('busy');
    clearTimeout(timer);
    timer = setTimeout(() => { paintPhoto(canvas, img, crop()); dlg.classList.remove('busy'); use.disabled = false; }, wait);
  };
  let held = null;
  canvas.addEventListener('pointerdown', (e) => { held = [e.clientX, e.clientY]; canvas.setPointerCapture(e.pointerId); });
  canvas.addEventListener('pointermove', (e) => {
    if (!held) return;
    const k = small / at.zoom / canvas.clientWidth;
    at.x -= (e.clientX - held[0]) * k;
    at.y -= (e.clientY - held[1]) * k;
    held = [e.clientX, e.clientY];
    show(400);
  });
  for (const t of ['pointerup', 'pointercancel']) canvas.addEventListener(t, () => { held = null; });
  dlg.querySelector('#pic-zoom').addEventListener('input', (e) => { at.zoom = +e.target.value; show(300); });
  dlg.showModal();
  show(60);
  return new Promise((ok) => {
    let out = null;
    dlg.querySelector('[data-cancel]').onclick = () => dlg.close();
    use.onclick = () => canvas.toBlob((b) => { out = b; dlg.close(); }, 'image/jpeg', 0.92);
    dlg.addEventListener('close', () => { clearTimeout(timer); dlg.remove(); img.close(); ok(out); });
  });
}

/** Saves the painting as the signed-in person's picture. Gives back their account. */
export async function savePicture(blob) {
  const res = await fetch('/api/avatar?painted=1', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'image/jpeg', 'X-Craic': '1' }, body: blob });
  const d = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(d.error || 'Upload failed. Try again.');
  return d.user;
}
