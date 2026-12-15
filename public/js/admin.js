// Admin page: who has signed up (with their marketing choice), and the audit log.
import { api, me, esc, showMsg } from '/js/common.js';

const $ = (id) => document.getElementById(id);
const day = (t) => (t ? new Date(t * 1000).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '');
const when = (t) => (t ? new Date(t * 1000).toLocaleString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '');
// Page wording is shown as plain text (DOMParser never runs scripts).
const plain = (h) => new DOMParser().parseFromString(String(h), 'text/html').body.textContent;
const debounce = (fn, ms = 300) => { let t; return () => { clearTimeout(t); t = setTimeout(fn, ms); }; };

const u = await me();
if (!u) {
  $('gate').innerHTML = '<p>Sign in with the admin account to see this page.</p><a class="btn green" href="/account/?next=/admin/">Sign in</a>';
} else if (!u.admin) {
  $('gate').innerHTML = '<p>Only the admin account can see this page.</p>';
} else {
  $('gate').remove();
  $('admin').classList.remove('hidden');
  start();
}

function start() {
  const tabs = document.querySelectorAll('.admin-tabs [data-tab]');
  for (const t of tabs) {
    t.addEventListener('click', () => {
      for (const o of tabs) {
        o.setAttribute('aria-selected', String(o === t));
        $('tab-' + o.dataset.tab).classList.toggle('hidden', o !== t);
      }
      if (t.dataset.tab === 'audit' && !auditLoaded) loadAudit();
      if (t.dataset.tab === 'emails') loadEmails();
      if (t.dataset.tab === 'reports') loadReports();
      if (t.dataset.tab === 'news') loadNews();
    });
  }
  if (location.hash === '#reports') document.querySelector('.admin-tabs [data-tab="reports"]').click();
  if (location.hash === '#news') document.querySelector('.admin-tabs [data-tab="news"]').click();
  wireNews();
  loadReports();

  /* ----- sign-ups ----- */
  const loadUsers = async () => {
    const qs = new URLSearchParams({ q: $('u-q').value.trim() });
    if ($('u-mk').checked) qs.set('marketing', '1');
    try {
      const d = await api('admin/users?' + qs);
      const t = d.totals;
      $('u-totals').innerHTML = [
        [t.all, 'accounts'], [t.marketing, 'said yes to emails'], [t.week, 'new this week'], [t.month, 'new in 30 days'], [t.owners, 'pub accounts'],
      ].map(([n, l]) => `<div><b>${n}</b><span class="small">${l}</span></div>`).join('');
      $('u-table').innerHTML = '<thead><tr><th>Name</th><th>Email</th><th>Account</th><th>Where</th><th>Joined</th><th>Last sign-in</th><th>Marketing emails</th><th>Activity</th></tr></thead><tbody>'
        + (d.users.length ? d.users.map((r) => `<tr>
          <td>${esc(r.name)}</td>
          <td>${esc(r.email)}${r.emailConfirmed ? '' : ' <span class="pill gold">not confirmed</span>'}</td>
          <td>${r.type === 'owner' ? 'Pub' : 'Drinker'}</td>
          <td>${esc([r.town, r.area].filter(Boolean).join(', '))}</td>
          <td>${day(r.joined)}</td>
          <td>${day(r.lastLogin) || '<span class="muted">never</span>'}</td>
          <td>${r.marketing ? '<b class="yes">Yes</b>' : '<span class="muted">No</span>'}${r.marketingChanged ? `<div class="small muted">${day(r.marketingChanged)}</div>` : r.privacyAgreed ? '' : '<div class="small muted">joined before the question</div>'}</td>
          <td class="small">${r.visits} visits, ${r.ratings} ratings</td></tr>`).join('')
          : '<tr><td colspan="8" class="muted">Nobody matches.</td></tr>') + '</tbody>';
    } catch (err) { $('u-table').innerHTML = `<tr><td class="err">${esc(err.message)}</td></tr>`; }
  };
  $('u-q').addEventListener('input', debounce(loadUsers));
  $('u-mk').addEventListener('change', loadUsers);
  loadUsers();

  /* ----- send an email ----- */
  const ef = $('e-form');
  const eMsg = ef.querySelector('.msg');
  let audience = 0;
  let emailTimer = null;
  const draft = () => Object.fromEntries(new FormData(ef));
  async function loadEmails() {
    clearTimeout(emailTimer);
    try {
      const d = await api('admin/emails');
      audience = d.audience;
      $('e-who').innerHTML = !d.mailReady ? '<b>Email isn\'t set up on the server yet</b>, so nothing can be sent.'
        : `This goes to <b>${d.audience} ${d.audience === 1 ? 'person' : 'people'}</b>: everyone who said yes to emails and has confirmed their address.`
          + (d.unconfirmed ? ` ${d.unconfirmed} more said yes but haven't confirmed their email, so they're left out.` : '')
          + ` Emails go out at about ${d.perHour} an hour so the mail provider doesn't block them.`;
      $('e-send').textContent = `Send to ${d.audience} ${d.audience === 1 ? 'person' : 'people'}`;
      $('e-send').disabled = !d.mailReady || !d.audience;
      $('e-list').innerHTML = d.campaigns.length ? '<div class="table-wrap"><table class="admin-table"><thead><tr><th>Sent</th><th>Subject</th><th>Progress</th><th></th></tr></thead><tbody>'
        + d.campaigns.map((c) => `<tr><td class="small">${when(c.at)}<div class="muted">${esc(c.by || '')}</div></td><td>${esc(c.subject)}</td>
          <td class="small">${c.status === 'sending' ? `<b>Sending:</b> ${c.sent} of ${c.total}` : c.status === 'cancelled' ? `<b>Stopped</b> after ${c.sent}` : `<b>Done:</b> ${c.sent} sent`}
          ${c.failed ? ` · <span class="err">${c.failed} failed</span>` : ''}${c.skipped ? ` · ${c.skipped} skipped` : ''}</td>
          <td>${c.status === 'sending' ? `<button class="linkish small" data-stop="${c.id}">Stop</button>` : `<button class="linkish small" data-reuse="${c.id}">Copy into the form</button>`}</td></tr>`).join('')
        + '</tbody></table></div><p class="small muted">"Skipped" means they unsubscribed or deleted their account before it reached them.</p>'
        : '<p class="muted">Nothing sent yet.</p>';
      $('e-list').onclick = async (e) => {
        const stop = e.target.closest('[data-stop]');
        const reuse = e.target.closest('[data-reuse]');
        if (stop && confirm('Stop sending this email? People who already got it keep it.')) { await api('admin/emails/cancel', { method: 'POST', body: { id: +stop.dataset.stop } }); loadEmails(); }
        if (reuse) {
          const c = d.campaigns.find((x) => x.id === +reuse.dataset.reuse);
          ef.elements.subject.value = c.subject; ef.elements.body.value = c.body;
          ef.elements.buttonText.value = c.buttonText || ''; ef.elements.buttonUrl.value = c.buttonUrl || '';
          ef.scrollIntoView({ behavior: 'smooth' });
        }
      };
      if (d.campaigns.some((c) => c.status === 'sending')) emailTimer = setTimeout(loadEmails, 15000);
    } catch (err) { $('e-who').textContent = err.message; }
  }
  $('e-preview').addEventListener('click', async () => {
    try {
      const r = await api('admin/emails/preview', { method: 'POST', body: draft() });
      // Shown in a shadow root so the email's own styles don't mix with the page's (the HTML is built on the server).
      const box = $('e-frame');
      const root = box.shadowRoot || box.attachShadow({ mode: 'open' });
      root.innerHTML = r.html.replace(/^[\s\S]*?<body[^>]*>|<\/body>[\s\S]*$/g, '');
      $('e-preview-box').classList.remove('hidden');
      eMsg.classList.add('hidden');
    } catch (err) { showMsg(eMsg, err.message); }
  });
  $('e-test').addEventListener('click', async (e) => {
    e.target.disabled = true;
    try {
      const r = await api('admin/emails/test', { method: 'POST', body: draft() });
      showMsg(eMsg, `Test sent to ${r.to}. Check it looks right (and your spam folder) before sending to everyone.`, true);
    } catch (err) { showMsg(eMsg, err.message); } finally { e.target.disabled = false; }
  });
  ef.addEventListener('submit', async (e) => {
    e.preventDefault();
    const d = draft();
    if (!confirm(`Send "${d.subject}" to ${audience} ${audience === 1 ? 'person' : 'people'}? This can't be undone once they've gone.`)) return;
    $('e-send').disabled = true;
    try {
      const r = await api('admin/emails/send', { method: 'POST', body: { ...d, expect: audience } });
      showMsg(eMsg, `Sending to ${r.to} ${r.to === 1 ? 'person' : 'people'}. You can leave this page: it carries on in the background.`, true);
      ef.reset();
      $('e-preview-box').classList.add('hidden');
    } catch (err) { showMsg(eMsg, err.message); }
    loadEmails();
  });

  /* ----- audit log ----- */
  const LABEL = {
    signup: 'Signed up', login: 'Signed in', 'login-failed': 'Sign-in failed', logout: 'Signed out',
    'marketing-opt-in': 'Said yes to emails', 'marketing-opt-out': 'Stopped emails',
    'page-text-edited': 'Changed page wording', 'page-text-reset': 'Put page wording back', 'users-exported': 'Downloaded sign-ups',
    'gigs-act-added': 'Added a band', 'gigs-act-removed': 'Took a band off', 'gigs-act-style': 'Changed a band\'s style',
    'email-campaign-started': 'Started sending an email', 'email-campaign-finished': 'Email finished sending', 'email-campaign-stopped': 'Stopped an email', 'email-test-sent': 'Sent a test email',
  };
  let auditLoaded = false;
  let oldest = 0;
  const actionSel = $('a-action');
  const detailText = (e) => {
    const d = e.detail || {};
    if (e.action === 'page-text-edited' || e.action === 'page-text-reset') {
      return `<div class="small"><span class="muted">was:</span> ${d.was ? esc(plain(d.was)) : '<i>original wording</i>'}</div>`
        + (e.action === 'page-text-edited' ? `<div class="small"><span class="muted">now:</span> ${esc(plain(d.now || ''))}${d.link ? ` <span class="muted">(goes to ${esc(d.link)})</span>` : ''}</div>` : '<div class="small muted">now: original wording</div>');
    }
    return Object.entries(d).map(([k, v]) => `<span class="small muted">${esc(k)}:</span> <span class="small">${esc(typeof v === 'object' ? JSON.stringify(v) : String(v))}</span>`).join(' &nbsp; ');
  };
  const row = (e) => `<tr><td class="small">${when(e.at)}</td><td>${esc(LABEL[e.action] || e.action.replace(/-/g, ' '))}</td>
    <td>${esc(e.name || '')}<div class="small muted">${esc(e.who || '')}</div></td><td class="small">${esc(e.target || '')}</td>
    <td>${detailText(e)}</td><td class="small muted">${esc(e.ip || '')}</td></tr>`;
  async function loadAudit(more = false) {
    auditLoaded = true;
    const qs = new URLSearchParams({ action: actionSel.value, q: $('a-q').value.trim() });
    if (more) qs.set('before', String(oldest));
    try {
      const d = await api('admin/audit?' + qs);
      if (actionSel.options.length === 1) actionSel.innerHTML += d.actions.map((a) => `<option value="${esc(a)}">${esc(LABEL[a] || a.replace(/-/g, ' '))}</option>`).join('');
      const head = '<thead><tr><th>When</th><th>What</th><th>Who</th><th>On</th><th>Details</th><th>IP</th></tr></thead><tbody></tbody>';
      if (!more) $('a-table').innerHTML = head;
      $('a-table').tBodies[0].insertAdjacentHTML('beforeend', d.entries.length ? d.entries.map(row).join('') : (more ? '' : '<tr><td colspan="6" class="muted">Nothing yet.</td></tr>'));
      if (d.entries.length) oldest = d.entries[d.entries.length - 1].id;
      $('a-more').classList.toggle('hidden', d.entries.length < 100);
    } catch (err) { $('a-table').innerHTML = `<tr><td class="err">${esc(err.message)}</td></tr>`; }
  }
  actionSel.addEventListener('change', () => loadAudit());
  $('a-q').addEventListener('input', debounce(() => loadAudit()));
  $('a-more').addEventListener('click', () => loadAudit(true));
}

/* ----- pub reports: keep, remove or put back ----- */
async function loadReports() {
  const el = $('r-list');
  let d;
  try { d = await api('admin/flags'); } catch (err) { el.innerHTML = `<p class="msg err">${esc(err.message)}</p>`; return; }
  const waiting = d.pubs.filter((p) => p.status === 'hidden').length;
  $('r-count').textContent = waiting || d.pubs.filter((p) => !p.status).length || '';
  $('r-count').classList.toggle('hidden', !$('r-count').textContent);
  const label = { hidden: 'Off the map, waiting for you', removed: 'Removed' };
  el.innerHTML = d.pubs.length ? d.pubs.map((p) => `<div class="card report-card" data-pub="${esc(p.pubId)}">
      <div style="display:flex;gap:12px;justify-content:space-between;flex-wrap:wrap">
        <div><a href="/track/?pub=${encodeURIComponent(p.pubId)}" target="_blank" rel="noopener"><b>${esc(p.name)}</b></a> <span class="muted small">${esc(p.town || '')} · ${esc(p.region || '')}</span>
          ${p.status ? ` <span class="pill${p.status === 'hidden' ? '' : ' green'}">${label[p.status]}</span>` : ''}</div>
        <div class="form-actions" style="margin:0">
          ${p.status === 'removed' ? '<button class="btn small" data-act="restore">Put it back</button>'
            : `<button class="btn small green" data-act="keep">It's fine, keep it</button><button class="btn small ghost" data-act="remove">Remove it</button>`}
        </div>
      </div>
      ${p.reports.length ? `<ul class="small" style="margin:8px 0 0;padding-left:18px">${p.reports.map((r) => `<li><b>${esc(r.reason)}</b>${r.note ? ': ' + esc(r.note) : ''} <span class="muted">· ${esc(r.name)} (${esc(r.email)}) · ${day(r.at)}</span></li>`).join('')}</ul>` : ''}
    </div>`).join('') : '<p class="muted">No reports. All quiet.</p>';
  el.onclick = async (e) => {
    const b = e.target.closest('[data-act]');
    if (!b) return;
    const pubId = b.closest('[data-pub]').dataset.pub;
    if (b.dataset.act === 'remove' && !confirm('Take this pub off the map for good? (You can put it back later.)')) return;
    try { await api('admin/flags', { method: 'POST', body: { pubId, action: b.dataset.act } }); loadReports(); }
    catch (err) { alert(err.message); }
  };
}

/* ----- news: write, publish and change posts ----- */
let newsPosts = [];
async function loadNews() {
  const el = $('n-list');
  try { newsPosts = (await api('admin/news')).posts; } catch (err) { el.innerHTML = `<p class="msg err">${esc(err.message)}</p>`; return; }
  el.innerHTML = newsPosts.length ? `<div class="table-wrap"><table class="admin-table"><thead><tr><th>Post</th><th>Status</th><th></th></tr></thead><tbody>${newsPosts.map((p) => `<tr>
      <td><b>${esc(p.title)}</b>${p.summary ? `<div class="small muted">${esc(p.summary)}</div>` : ''}</td>
      <td>${p.published ? `<span class="pill green">Published ${day(p.published)}</span>` : '<span class="pill">Draft</span>'}</td>
      <td style="white-space:nowrap"><button class="linkish small" data-edit="${p.id}">Change</button> · <a class="small" href="${esc(p.url)}" target="_blank" rel="noopener">Open</a> · <button class="linkish small" data-del="${p.id}">Delete</button></td></tr>`).join('')}</tbody></table></div>`
    : '<p class="muted">No posts yet. Click "New post" to write the first one.</p>';
}
function editPost(p) {
  const f = $('n-form');
  f.classList.remove('hidden');
  f.elements.id.value = p?.id || '';
  f.elements.title.value = p?.title || '';
  f.elements.summary.value = p?.summary || '';
  f.elements.body.value = p?.body || '';
  f.elements.published.checked = !!p?.published;
  $('n-image').value = '';
  $('n-image-now').innerHTML = p?.thumb ? `<img src="${esc(p.thumb)}" alt="" style="height:70px;border-radius:8px;vertical-align:middle"> <button class="linkish" type="button" id="n-img-del">Take the picture off</button>` : '';
  $('n-view').classList.toggle('hidden', !p);
  if (p) $('n-view').href = p.url;
  $('n-msg').classList.add('hidden');
  f.scrollIntoView({ behavior: 'smooth' });
  $('n-img-del')?.addEventListener('click', async () => {
    try { const r = await uploadNewsImage(p.id, null); editPost(r.post); loadNews(); } catch (err) { showMsg($('n-msg'), err.message); }
  });
}
async function uploadNewsImage(id, file) {
  let blob = new Blob([]);
  if (file) {
    let src;
    try { src = await createImageBitmap(file, { imageOrientation: 'from-image' }); }
    catch { throw new Error('That picture couldn\'t be opened. Try a JPG or PNG.'); }
    const k = Math.min(1, 2000 / Math.max(src.width, src.height));
    const c = document.createElement('canvas');
    c.width = Math.round(src.width * k); c.height = Math.round(src.height * k);
    c.getContext('2d').drawImage(src, 0, 0, c.width, c.height);
    blob = await new Promise((ok) => c.toBlob(ok, 'image/jpeg', 0.85));
  }
  const res = await fetch(`/api/admin/news/${id}/image`, { method: 'POST', credentials: 'same-origin', headers: { 'X-Craic': '1', 'Content-Type': 'image/jpeg' }, body: blob });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data.error || 'The picture didn\'t upload. Try again.');
  return data;
}
function wireNews() {
  $('n-new').onclick = () => editPost(null);
  $('n-cancel').onclick = () => $('n-form').classList.add('hidden');
  $('n-form').onsubmit = async (e) => {
    e.preventDefault();
    const f = e.target.elements;
    const btn = e.target.querySelector('[type=submit]');
    btn.disabled = true;
    try {
      let { post } = await api('admin/news', { method: 'POST', body: { id: +f.id.value || 0, title: f.title.value, summary: f.summary.value, body: f.body.value, published: f.published.checked } });
      const file = $('n-image').files[0];
      if (file) post = (await uploadNewsImage(post.id, file)).post;
      editPost(post);
      showMsg($('n-msg'), post.published ? 'Saved and published.' : 'Saved as a draft. Tick "Published" when it\'s ready.', true);
      loadNews();
    } catch (err) { showMsg($('n-msg'), err.message); }
    btn.disabled = false;
  };
  $('n-list').onclick = async (e) => {
    const ed = e.target.closest('[data-edit]');
    const del = e.target.closest('[data-del]');
    if (ed) editPost(newsPosts.find((p) => p.id === +ed.dataset.edit));
    if (del) {
      const p = newsPosts.find((x) => x.id === +del.dataset.del);
      if (!confirm(`Delete "${p.title}"? This can't be undone.`)) return;
      try { await api(`admin/news/${p.id}`, { method: 'DELETE' }); $('n-form').classList.add('hidden'); loadNews(); } catch (err) { alert(err.message); }
    }
  };
}
