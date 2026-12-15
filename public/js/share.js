// Share buttons: plain links to WhatsApp, Facebook, X and email (no outside scripts, nothing tracks anyone),
// a "Copy link" button, and the phone's own share menu where there is one.
import { esc } from '/js/common.js';

/** The share row for a link, for pages made in the browser. Call wireShare() after adding it to the page. */
export function shareHtml(url, title) {
  const u = encodeURIComponent(url);
  const t = encodeURIComponent(title);
  return `<div class="share-row" data-share-url="${esc(url)}" data-share-title="${esc(title)}"><span class="share-label">Share</span>
    <a class="share-btn" href="https://wa.me/?text=${t}%20${u}" target="_blank" rel="noopener">WhatsApp</a>
    <a class="share-btn" href="https://www.facebook.com/sharer/sharer.php?u=${u}" target="_blank" rel="noopener">Facebook</a>
    <a class="share-btn" href="https://x.com/intent/tweet?text=${t}&amp;url=${u}" target="_blank" rel="noopener">X</a>
    <a class="share-btn" href="mailto:?subject=${t}&amp;body=${u}">Email</a>
    <button class="share-btn" type="button" data-share-copy>Copy link</button></div>`;
}

/** Makes "Copy link" work, and adds a "More…" button for the phone's own share menu. */
export function wireShare(root = document) {
  for (const row of root.querySelectorAll('.share-row:not([data-wired])')) {
    row.dataset.wired = '1';
    const url = row.dataset.shareUrl;
    const title = row.dataset.shareTitle;
    row.querySelector('[data-share-copy]')?.addEventListener('click', async (e) => {
      const b = e.currentTarget;
      try { await navigator.clipboard.writeText(url); b.textContent = 'Copied'; } catch { prompt('Copy this link:', url); }
      setTimeout(() => { b.textContent = 'Copy link'; }, 2000);
    });
    if (navigator.share) {
      const more = document.createElement('button');
      more.type = 'button';
      more.className = 'share-btn';
      more.textContent = 'More…';
      more.onclick = () => navigator.share({ title, url }).catch(() => {});
      row.appendChild(more);
    }
  }
}

wireShare();
