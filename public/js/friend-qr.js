// Your friend QR code: someone points their phone's camera at it and your add-me link opens.
// The link only ever sends a request, so nobody becomes a friend until they're accepted.
// Also remembers a link someone opened before they had an account, so signing up doesn't lose it.
import { api, esc, avatarHtml } from '/js/common.js';
import qrcode from '/vendor/qrcode/qrcode.js';

const QUIET = 4; // the white border scanners need, in squares

function squares(link) {
  const qr = qrcode(0, 'M');
  qr.addData(link);
  qr.make();
  return qr;
}

function qrSvg(link, name) {
  const qr = squares(link);
  const n = qr.getModuleCount();
  let path = '';
  for (let y = 0; y < n; y++) for (let x = 0; x < n; x++) if (qr.isDark(y, x)) path += `M${x + QUIET} ${y + QUIET}h1v1h-1z`;
  const size = n + QUIET * 2;
  return `<svg class="qr-code" viewBox="0 0 ${size} ${size}" shape-rendering="crispEdges" role="img" aria-label="QR code to add ${esc(name)} as a friend"><path fill="#fff" d="M0 0h${size}v${size}H0z"/><path fill="#0b3d2e" d="${path}"/></svg>`;
}

/** The code as a picture to save, print or send, with the person's name under it. */
function qrPicture(link, name) {
  const qr = squares(link);
  const n = qr.getModuleCount();
  const box = Math.floor(900 / (n + QUIET * 2));
  const w = box * (n + QUIET * 2);
  const c = Object.assign(document.createElement('canvas'), { width: w, height: w + 150 });
  const g = c.getContext('2d');
  g.fillStyle = '#fff';
  g.fillRect(0, 0, c.width, c.height);
  g.fillStyle = '#0b3d2e';
  for (let y = 0; y < n; y++) for (let x = 0; x < n; x++) if (qr.isDark(y, x)) g.fillRect((x + QUIET) * box, (y + QUIET) * box, box, box);
  g.textAlign = 'center';
  g.font = '800 54px Vollkorn, Georgia, serif';
  g.fillText(`Add ${name}`, w / 2, w + 30, w - 80);
  g.font = '32px system-ui, sans-serif';
  g.fillText('on Craic Track · craic.online', w / 2, w + 88, w - 80);
  return new Promise((ok, no) => c.toBlob((b) => (b ? ok(b) : no(new Error('Couldn\'t make the picture. Take a screenshot instead.'))), 'image/png'));
}

/** Open the code full size. user: {name, avatar}. */
export async function showFriendQr(user) {
  const { link } = await api('friends');
  const dlg = document.createElement('dialog');
  dlg.className = 'qr-dlg';
  dlg.setAttribute('aria-labelledby', 'qr-title');
  dlg.innerHTML = `
    ${avatarHtml(user, 'lg')}
    <h2 id="qr-title">Add ${esc(user.name)}</h2>
    <p class="small muted">Get your friend to open their camera and point it here. They tap the link, and you say yes to their request.</p>
    ${qrSvg(link, user.name)}
    <div class="qr-acts">${navigator.share ? '<button type="button" class="btn green small" data-qr="share">Share link</button>' : ''}<button type="button" class="btn ghost small" data-qr="save">Save picture</button><button type="button" class="btn ghost small" data-qr="close">Close</button></div>
    <p class="msg err hidden" role="status"></p>
    <p class="small muted">Only show it to people you know. You can <a href="/friends/">get a new one</a> at any time, and this one stops working.</p>`;
  dlg.addEventListener('click', async (e) => {
    const act = e.target === dlg ? 'close' : e.target.closest('[data-qr]')?.dataset.qr;
    if (act === 'close') dlg.close();
    try {
      if (act === 'share') await navigator.share({ title: 'Craic Track', text: `Add ${user.name} on Craic Track`, url: link });
      if (act === 'save') {
        const a = Object.assign(document.createElement('a'), { href: URL.createObjectURL(await qrPicture(link, user.name)), download: 'my-craic-qr-code.png' });
        a.click();
        setTimeout(() => URL.revokeObjectURL(a.href), 10000);
      }
    } catch (err) {
      if (err.name === 'AbortError') return; // closed the share sheet
      const m = dlg.querySelector('.msg');
      m.textContent = err.message;
      m.classList.remove('hidden');
    }
  });
  dlg.addEventListener('close', () => dlg.remove());
  document.body.append(dlg);
  dlg.showModal();
}

/** Make a button open the code. getUser: () => {name, avatar}. */
export function wireQrButton(btn, getUser) {
  btn.addEventListener('click', async () => {
    btn.disabled = true;
    try { await showFriendQr(getUser()); } catch (err) { alert(err.message); } finally { btn.disabled = false; }
  });
}

/* ---------- a friend link opened before signing up (kept on this device for a week) ---------- */
const KEY = 'craic-add-friend';
export function rememberInvite(code) {
  try { localStorage.setItem(KEY, JSON.stringify({ code, at: Date.now() })); } catch { /* private mode */ }
}
export function forgetInvite() {
  try { localStorage.removeItem(KEY); } catch { /* private mode */ }
}
/** The friends page address that finishes adding them, or null. */
export function pendingInvite() {
  try {
    const v = JSON.parse(localStorage.getItem(KEY));
    if (v?.code && Date.now() - v.at < 7 * 86400e3) return '/friends/?add=' + encodeURIComponent(v.code);
  } catch { /* nothing kept */ }
  return null;
}
