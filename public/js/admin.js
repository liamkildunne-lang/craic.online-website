// Admin page: who has signed up (with their marketing choice), and the audit log.
import { api, me, esc, showMsg } from '/js/common.js';
import { paintedMap } from '/js/paint-map.js';

const $ = (id) => document.getElementById(id);
const day = (t) => (t ? new Date(t * 1000).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '');
const when = (t) => (t ? new Date(t * 1000).toLocaleString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '');
// Page wording is shown as plain text (DOMParser never runs scripts).
const plain = (h) => new DOMParser().parseFromString(String(h), 'text/html').body.textContent;
// State for the tabs (declared before start() runs, which happens straight after sign-in is checked).
let sites = [];
let allPubs = null;
let pickedPub = null;
let pubsData = null;
let pubPage = 1;
let newsPosts = [];
const debounce = (fn, ms = 300) => { let t; return () => { clearTimeout(t); t = setTimeout(fn, ms); }; };

const u = await me();
if (!u) {
  $('gate').innerHTML = '<p>Sign in with the admin account to see this page.</p><a class="btn green" href="/account/?next=/admin/">Sign in</a>';
} else if (!u.admin && !u.editor) {
  $('gate').innerHTML = '<p>Only admins and editors can see this page.</p>';
} else {
  // Editors only see the website parts: pages, pictures, news and wording.
  if (!u.admin) document.querySelectorAll('#admin-menu [data-tab]:not([data-editor]), #admin-menu a, #admin-menu .nav-head:last-of-type, #admin-menu .nav-head:first-of-type').forEach((el) => el.remove());
  if (!u.admin) $('tab-home').classList.add('hidden');
  $('gate').remove();
  $('admin').classList.remove('hidden');
  $('admin-menu').classList.remove('hidden');
  start();
}

function start() {
  const tabs = document.querySelectorAll('#admin-menu [data-tab]');
  // The section you're in shows in the heading and on the menu button; picking one closes the menu.
  const LEDE = {
    home: 'How the site is doing today, and what still needs doing.',
    users: 'Everyone who has signed up, and who helps run the site.',
    pubs: 'Every pub on the map: add one, fix its details, and find ones to offer a website to.',
    sites: 'Pub websites at craic.online/pub-name, and who has paid.',
    reports: 'Pubs people have said are closed, wrong or not Irish.',
    emails: 'Send an email to everyone who said yes to hearing from you.',
    builder: 'Make new pages from blocks, and add sections to the main pages.',
    media: 'Every picture on the site. Upload once, use anywhere.',
    news: 'Write and publish news and blog posts.',
    pages: 'Change the wording on the main pages.',
    audit: 'Every change made in admin: who, what and when.',
    settings: 'Your announcement bar, social links, and everything connected to the site.',
    seo: 'How the site shows up on Google and when it\'s shared.',
    analytics: 'Visitors, pages and where they came from. No cookies.',
  };
  const where = (t) => {
    const name = t.firstChild.textContent.trim();
    $('admin-title').textContent = name;
    $('admin-lede').textContent = LEDE[t.dataset.tab] || '';
    $('admin-where').textContent = name;
    document.title = `${name} · Admin · Craic Online`;
  };
  where(tabs[0]);
  if (!u.admin) setTimeout(() => { if (!location.hash) tabs[0].click(); }, 0);
  for (const t of tabs) {
    t.addEventListener('click', () => {
      where(t);
      document.querySelector('.admin-nav').classList.remove('open');
      document.querySelector('.menu-btn').setAttribute('aria-expanded', 'false');
      window.scrollTo(0, 0);
      for (const o of tabs) {
        o.setAttribute('aria-selected', String(o === t));
        $('tab-' + o.dataset.tab).classList.toggle('hidden', o !== t);
      }
      if (t.dataset.tab === 'audit' && !auditLoaded) loadAudit();
      if (t.dataset.tab === 'emails') loadEmails();
      if (t.dataset.tab === 'reports') loadReports();
      if (t.dataset.tab === 'news') loadNews();
      if (t.dataset.tab === 'sites') loadSites();
      if (t.dataset.tab === 'pubs') loadPubs();
      if (t.dataset.tab === 'settings') loadSettings();
      if (t.dataset.tab === 'seo') loadSeo();
      if (t.dataset.tab === 'media') loadMedia();
      if (t.dataset.tab === 'builder') loadBuilder();
      if (t.dataset.tab === 'analytics') loadAnalytics();
      if (t.dataset.tab === 'home') loadHome();
      history.replaceState(null, '', '#' + t.dataset.tab);
    });
  }
  const fromHash = document.querySelector(`#admin-menu [data-tab="${location.hash.slice(1).replace(/[^a-z]/g, '')}"]`);
  // After start() has set everything up, so any tab can be opened from the address (#pubs, #audit...).
  if (fromHash && location.hash.length > 1) setTimeout(() => fromHash.click(), 0);
  window.addEventListener('hashchange', () => {
    const t = document.querySelector(`#admin-menu [data-tab="${location.hash.slice(1).replace(/[^a-z]/g, '')}"]`);
    if (t && t.getAttribute('aria-selected') !== 'true') t.click();
  });
  wireNews();
  wireSites();
  wirePubs();
  wireOffer();
  wireAnalytics();
  wireMedia();
  wireBuilder();
  if (!u.admin) return;
  loadReports();
  if (!location.hash || location.hash === '#home') loadHome();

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
      $('u-table').innerHTML = '<thead><tr><th>Name</th><th>Role</th><th>Email</th><th>Account</th><th>Where</th><th>Joined</th><th>Last sign-in</th><th>Marketing emails</th><th>Activity</th></tr></thead><tbody>'
        + (d.users.length ? d.users.map((r) => `<tr>
          <td>${esc(r.name)}</td>
          <td>${roleCell(r)}</td>
          <td>${esc(r.email)}${r.emailConfirmed ? '' : ' <span class="pill gold">not confirmed</span>'}</td>
          <td>${r.type === 'owner' ? 'Pub' : 'Drinker'}</td>
          <td>${esc([r.town, r.area].filter(Boolean).join(', '))}</td>
          <td>${day(r.joined)}</td>
          <td>${day(r.lastLogin) || '<span class="muted">never</span>'}</td>
          <td>${r.marketing ? '<b class="yes">Yes</b>' : '<span class="muted">No</span>'}${r.marketingChanged ? `<div class="small muted">${day(r.marketingChanged)}</div>` : r.privacyAgreed ? '' : '<div class="small muted">joined before the question</div>'}</td>
          <td class="small">${r.visits} visits, ${r.ratings} ratings</td></tr>`).join('')
          : '<tr><td colspan="9" class="muted">Nobody matches.</td></tr>') + '</tbody>';
    } catch (err) { $('u-table').innerHTML = `<tr><td class="err">${esc(err.message)}</td></tr>`; }
  };
  $('u-table').addEventListener('change', async (e) => {
    const sel = e.target.closest('select[data-role]');
    if (!sel) return;
    const id = +sel.dataset.role, role = sel.value, name = sel.dataset.name;
    const what = role === 'admin' ? `make ${name} an admin (they can do everything here)` : role === 'editor' ? `make ${name} an editor (news, pages and pictures)` : `take ${name}'s role away`;
    const pw = await askPassword(`You're about to ${what}.`);
    if (pw === null) { loadUsers(); return; }
    try { await api(`admin/users/${id}/role`, { method: 'POST', body: { role, password: pw } }); } catch (err) { alert(err.message); }
    loadUsers();
  });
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
    'gigs-act-added': 'Added a band', 'act-request-no': 'Said no to an artist request', 'gigs-act-removed': 'Took a band off', 'gigs-act-style': 'Changed a band\'s style',
    'gigs-page-saved': 'Added gigs from a band\'s page', 'gigs-page-removed': 'Took a band\'s page off', 'gig-link-changed': 'Changed a gig\'s link', 'act-about-changed': 'Changed a band\'s blurb', 'session-approved': 'Added a trad session', 'gig-taken-off': 'Took a gig off', 'gig-fix-undone': 'Undid a gig change',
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
  $('r-dot').classList.toggle('hidden', !waiting);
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
  $('n-insert').onclick = async () => {
    const picked = await pickMedia({ multiple: true });
    if (!picked.length) return;
    const ta = $('n-body');
    const at = ta.selectionStart ?? ta.value.length;
    const lines = picked.map((m) => `![${(m.alt || '').replace(/[\[\]\n]/g, ' ')}](${m.url})`).join('\n\n');
    ta.value = ta.value.slice(0, at).replace(/\n*$/, '\n\n') + lines + '\n\n' + ta.value.slice(at).replace(/^\n*/, '');
    ta.focus();
  };
  $('n-image-lib').onclick = async () => {
    const id = +$('n-form').elements.id.value;
    if (!id) return showMsg($('n-msg'), 'Save the post first, then choose its picture.');
    const [m] = await pickMedia();
    if (!m) return;
    try {
      const res = await fetch(`/api/admin/news/${id}/image`, { method: 'POST', credentials: 'same-origin', headers: { 'X-Craic': '1', 'Content-Type': 'application/json' }, body: JSON.stringify({ media: m.file }) });
      const data = await res.json();
      if (!res.ok) throw new Error(data.error || 'That didn\'t work.');
      editPost(data.post); loadNews();
    } catch (err) { showMsg($('n-msg'), err.message); }
  };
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

/* ----- pub websites: make them, set them live or free, send the payment link ----- */
const money = (t) => (t ? day(t) : '');
function siteState(s) {
  if (s.visible) return s.free ? '<span class="pill green">Live, free</span>' : '<span class="pill green">Live, paid</span>';
  if (s.status !== 'live') return `<span class="pill grey">Draft</span>${s.paid ? ' <span class="small muted">paid</span>' : ''}`;
  return '<span class="pill gold">Not paid</span>';
}
async function loadSites() {
  const el = $('s-list');
  let d;
  try { d = await api('admin/sites'); } catch (err) { el.innerHTML = `<p class="msg err">${esc(err.message)}</p>`; return; }
  sites = d.sites;
  $('s-pay-state').innerHTML = d.payments
    ? `Card payments are connected${d.mode === 'test' ? ' in <b>test mode</b> (no real money moves)' : ''}.`
    : 'Card payments aren\'t connected yet, so pubs can\'t pay. <a href="/setup-payments/">Connect Stripe</a>. You can still make websites and mark them free.';
  el.innerHTML = sites.length ? `<div class="table-wrap"><table class="admin-table"><thead><tr><th>Pub</th><th>Status</th><th>Paid until</th><th></th></tr></thead><tbody>${sites.map((s) => `<tr>
      <td><b>${esc(s.pubName)}</b>${s.town ? `<br><span class="small muted">${esc(s.town)}</span>` : ''}<br><a class="small" href="${esc(s.url)}" target="_blank" rel="noopener">${esc(s.url.replace(/^https?:\/\//, ''))}</a></td>
      <td>${siteState(s)}${s.subStatus && !['active', 'trialing'].includes(s.subStatus) ? `<br><span class="small muted">Stripe: ${esc(s.subStatus.replace('_', ' '))}</span>` : ''}${s.billingEmail ? `<br><span class="small muted">${esc(s.billingEmail)}</span>` : ''}</td>
      <td class="small">${s.free ? 'Free' : esc(money(s.paidUntil)) || '<span class="muted">Not yet</span>'}</td>
      <td class="site-acts">
        <a class="btn small green" href="/site-editor/?id=${s.id}">Edit</a>
        <button class="linkish small" type="button" data-live="${s.id}">${s.status === 'live' ? 'Back to draft' : 'Set live'}</button>
        <button class="linkish small" type="button" data-free="${s.id}">${s.free ? 'Charge for it' : 'Make free'}</button>
        <button class="linkish small" type="button" data-link="${s.id}">Copy payment link</button>
        <button class="linkish small" type="button" data-slug="${s.id}">Change address</button>
        <button class="linkish small danger" type="button" data-sdel="${s.id}">Delete</button>
      </td></tr>`).join('')}</tbody></table></div>`
    : '<p class="muted">No pub websites yet. Pick a pub above to make the first one.</p>';
}
async function setSite(id, body) {
  try { await api(`admin/sites/${id}`, { method: 'POST', body }); loadSites(); } catch (err) { alert(err.message); }
}
function wireSites() {
  const q = $('s-q');
  const results = $('s-results');
  const msg = $('s-msg');
  const search = debounce(async () => {
    const t = q.value.trim().toLowerCase();
    if (t.length < 2) { results.innerHTML = ''; return; }
    // The server's list knows about websites found in the imported contact details as well as the map's.
    let d;
    try { d = await api(`admin/pubs?q=${encodeURIComponent(t)}`); } catch (err) { results.innerHTML = `<p class="msg err">${esc(err.message)}</p>`; return; }
    const hits = d.pubs.slice(0, 12);
    allPubs = hits;
    results.innerHTML = hits.length ? hits.map((p) => `<button type="button" class="pick" data-pick="${esc(p.id)}"${p.site || p.website ? ' disabled' : ''}>
        <b>${esc(p.name)}</b> <span class="muted small">${esc([p.town, p.area, p.address].filter(Boolean).join(' · '))}</span>
        ${p.site ? '<span class="small muted">has a website here already</span>' : p.website ? `<span class="small muted">has its own website: ${esc(p.website.replace(/^https?:\/\/(www\.)?/, '').replace(/\/$/, ''))}</span>` : '<span class="small green-text">no website</span>'}</button>`).join('')
      : '<p class="muted small">No pubs match.</p>';
  });
  q.addEventListener('input', search);
  results.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-pick]');
    if (!b) return;
    pickedPub = allPubs.find((p) => p.id === b.dataset.pick);
    try {
      const d = await api(`admin/sites?suggest=${encodeURIComponent(pickedPub.id)}`);
      $('s-slug').value = d.slug;
    } catch (err) { showMsg(msg, err.message); return; }
    $('s-picked-name').innerHTML = `<b>${esc(pickedPub.name)}</b> <span class="muted">${esc(pickedPub.town || '')}</span>`;
    $('s-picked').classList.remove('hidden');
    results.innerHTML = '';
    q.value = '';
    $('s-slug').focus();
  });
  $('s-cancel').onclick = () => { pickedPub = null; $('s-picked').classList.add('hidden'); };
  $('s-new').onsubmit = async (e) => {
    e.preventDefault();
    if (!pickedPub) return showMsg(msg, 'Pick a pub first.');
    try {
      const { site } = await api('admin/sites', { method: 'POST', body: { pubId: pickedPub.id, slug: $('s-slug').value.trim() } });
      location.href = `/site-editor/?id=${site.id}&new=1`;
    } catch (err) { showMsg(msg, err.message); }
  };
  $('s-list').addEventListener('click', async (e) => {
    const t = e.target.closest('button');
    if (!t) return;
    const find = (k) => sites.find((s) => s.id === +t.dataset[k]);
    if (t.dataset.live) { const s = find('live'); setSite(s.id, { status: s.status === 'live' ? 'draft' : 'live' }); }
    if (t.dataset.free) { const s = find('free'); setSite(s.id, { free: !s.free }); }
    if (t.dataset.slug) {
      const s = find('slug');
      const v = prompt(`New web address for ${s.pubName}. Links people already have to the old one will stop working.\n\ncraic.online/`, s.slug);
      if (v && v.trim() !== s.slug) setSite(s.id, { slug: v.trim() });
    }
    if (t.dataset.link) {
      const s = find('link');
      try { await navigator.clipboard.writeText(s.payLink); t.textContent = 'Copied'; setTimeout(() => { t.textContent = 'Copy payment link'; }, 2000); }
      catch { prompt('Copy this link and send it to the pub:', s.payLink); }
    }
    if (t.dataset.sdel) {
      const s = find('sdel');
      if (!confirm(`Delete the website for ${s.pubName}?${s.hasBilling && !s.free ? ' Its monthly payment is cancelled straight away.' : ''} This can't be undone.`)) return;
      try { await api(`admin/sites/${s.id}`, { method: 'DELETE' }); loadSites(); } catch (err) { alert(err.message); }
    }
  });
}

/* ----- every pub: contact details, owners, websites and who to sell a website to ----- */
const STATUS = { contacted: 'Contacted', interested: 'Interested', not_interested: 'Not interested', signed_up: 'Signed up', do_not_contact: 'Do not contact' };
const shortUrl = (u) => u.replace(/^https?:\/\/(www\.)?/, '').replace(/\/$/, '');
function pubQuery(extra = {}) {
  const f = $('pb-filter');
  const qs = new URLSearchParams();
  for (const el of f.elements) {
    if (!el.name) continue;
    const v = el.type === 'checkbox' ? (el.checked ? '1' : '') : el.value.trim();
    if (v) qs.set(el.name, v);
  }
  for (const [k, v] of Object.entries(extra)) qs.set(k, v);
  return qs;
}
async function loadPubs(keepPage = false) {
  if (!keepPage) pubPage = 1;
  const el = $('pb-list');
  let d;
  try { d = await api('admin/pubs?' + pubQuery({ page: pubPage })); } catch (err) { el.innerHTML = `<p class="msg err">${esc(err.message)}</p>`; return; }
  const first = !pubsData;
  pubsData = d;
  $('pb-csv').href = '/api/admin/pubs?' + pubQuery({ format: 'csv' });
  if (offerLoaded) offerSampleNote();
  if (first) {
    const f = $('pb-filter');
    f.country.innerHTML = '<option value="">All countries</option>' + Object.entries(d.countries).map(([c, v]) => `<option value="${esc(c)}">${esc(c)} (${v.n})</option>`).join('');
    // "Edit this pub" on Craic Track comes here as /admin/?pub={id}#pubs
    const want = new URLSearchParams(location.search).get('pub');
    if (want) api('admin/pubs?' + new URLSearchParams({ id: want })).then((r) => { if (r.pubs[0]) openPubForm(r.pubs[0]); }).catch(() => {});
    f.outreach.innerHTML = '<option value="">Status: any</option><option value="none">Not contacted</option><option value="any">Contacted (any)</option>' + Object.entries(d.outreach).map(([k, v]) => `<option value="${k}">${esc(v)}</option>`).join('');
  }
  const st = d.stats;
  const tile = (n, label, set) => `<button type="button" class="pb-tile" data-set='${JSON.stringify(set)}'><b>${n.toLocaleString('en-GB')}</b><span>${label}</span></button>`;
  $('pb-stats').innerHTML = tile(st.all, 'pubs', {}) + tile(st.honorary, 'may as well be Irish', { list: 'honorary' }) + tile(st.added, 'added by us', { list: 'added' }) + tile(st.noWebsite, 'no website', { website: 'no' }) + tile(st.email, 'with an email', { email: 'yes' })
    + tile(st.prospects, 'prospects', { prospects: '1' }) + tile(st.sites, 'craic.online sites', { site: 'yes' }) + tile(st.owners, 'with an owner', { owner: 'yes' }) + tile(st.contacted, 'contacted', { outreach: 'any', sort: 'outreach' });
  $('pb-count').innerHTML = `${d.total.toLocaleString('en-GB')} pub${d.total === 1 ? '' : 's'} match.` + (d.contacts.n ? '' : ' <b>No contact details imported yet</b>: add the contacts file on the Settings tab to see emails.');
  el.innerHTML = d.pubs.length ? `<div class="table-wrap"><table class="admin-table pb-table"><thead><tr><th>Pub</th><th>Contact</th><th>Website</th><th>Status</th></tr></thead><tbody>${d.pubs.map(pubRow).join('')}</tbody></table></div>` : '<p class="muted">No pubs match.</p>';
  $('pb-pager').innerHTML = d.pages > 1 ? `<button class="btn small ghost" type="button" data-pg="${d.page - 1}"${d.page <= 1 ? ' disabled' : ''}>Previous</button> <span class="small">Page ${d.page} of ${d.pages}</span> <button class="btn small ghost" type="button" data-pg="${d.page + 1}"${d.page >= d.pages ? ' disabled' : ''}>Next</button>` : '';
}
function pubRow(p) {
  const email = p.email ? `<a href="mailto:${esc(p.email)}">${esc(p.email)}</a>` : '';
  const owners = p.owners.map((o) => `<div class="small">Owner: ${esc(o.name)} <a href="mailto:${esc(o.email)}">${esc(o.email)}</a></div>`).join('');
  const web = p.site ? `<a href="${esc(p.site.url)}" target="_blank" rel="noopener">${esc(shortUrl(p.site.url))}</a> <span class="pill ${p.site.visible ? 'green' : 'grey'}">${p.site.visible ? 'Live' : 'Draft'}</span>`
    : p.website ? `<a href="${esc(p.website)}" target="_blank" rel="noopener">${esc(shortUrl(p.website).slice(0, 40))}</a>`
      : `<span class="muted small">None</span><br><button class="linkish small" type="button" data-mksite="${esc(p.id)}">Make a craic.online site</button>`;
  return `<tr data-id="${esc(p.id)}">
    <td><a href="/track/?pub=${encodeURIComponent(p.id)}" target="_blank" rel="noopener"><b>${esc(p.name)}</b></a>${p.hidden ? ' <span class="pill gold">Off the map</span>' : ''}${p.added ? ' <span class="pill green">Added</span>' : ''}
      <div class="small muted">${esc([p.town, p.area, p.country].filter((x, i, a) => x && a.indexOf(x) === i).join(', '))}</div>
      ${p.ratings ? `<div class="small muted">${p.ratings} rating${p.ratings === 1 ? '' : 's'}</div>` : ''}
      <div class="pb-acts"><button class="btn small ghost-dark" type="button" data-details="${esc(p.id)}">Edit pub</button>
      <button class="btn small honorary-btn" type="button" data-honorary="${esc(p.id)}" aria-pressed="${p.honorary}">May as well be Irish</button></div></td>
    <td class="small">${email}${owners}${p.phone ? `<div><a href="tel:${esc(p.phone.replace(/[^0-9+]/g, ''))}">${esc(p.phone)}</a></div>` : ''}
      ${p.facebook ? `<a href="${esc(p.facebook)}" target="_blank" rel="noopener">Facebook</a> ` : ''}${p.instagram ? `<a href="${esc(p.instagram)}" target="_blank" rel="noopener">Instagram</a>` : ''}
      ${!email && !owners && !p.phone && !p.facebook ? '<span class="muted">Nothing yet</span>' : ''}
      <div><button class="linkish small" type="button" data-edit-pub="${esc(p.id)}">Change contact details</button></div></td>
    <td class="small">${web}</td>
    <td><select class="pb-status" data-status="${esc(p.id)}" aria-label="Status for ${esc(p.name)}"><option value="">Not contacted</option>${Object.entries(STATUS).map(([k, v]) => `<option value="${k}"${p.outreach === k ? ' selected' : ''}>${v}</option>`).join('')}</select>
      <textarea class="pb-note" data-note="${esc(p.id)}" rows="1" maxlength="1000" placeholder="Note" aria-label="Note for ${esc(p.name)}">${esc(p.note || '')}</textarea>
      ${p.outreachAt ? `<div class="small muted">${day(p.outreachAt)}</div>` : ''}</td></tr>`;
}
function editPubForm(p) {
  return `<tr class="pb-edit" data-for="${esc(p.id)}"><td colspan="4"><form class="pb-edit-form" novalidate>
    <div class="grid2">
      <div><label>Email</label><input name="email" type="email" value="${esc(p.email || '')}"></div>
      <div><label>Phone</label><input name="phone" value="${esc(p.phone || '')}"></div>
      <div><label>Website <span class="muted small">(clear it if the pub has none, or it's dead)</span></label><input name="website" value="${esc(p.website || '')}"></div>
      <div><label>Facebook</label><input name="facebook" value="${esc(p.facebook || '')}"></div>
      <div><label>Instagram</label><input name="instagram" value="${esc(p.instagram || '')}"></div>
    </div>
    <div class="form-actions"><button class="btn small green" type="submit">Save</button><button class="btn small ghost" type="button" data-close>Cancel</button></div>
    <p class="msg hidden"></p></form></td></tr>`;
}
/* ----- the pub form: name, town, area, pin on the map. Used to change a pub and to add one. ----- */
let pubMap = null;
function closePubForm() {
  pubMap?.remove();
  pubMap = null;
  $('pb-form').classList.add('hidden');
  $('pb-form').innerHTML = '';
}
function openPubForm(p = null) {
  closePubForm();
  const box = $('pb-form');
  const v = p || { name: '', town: '', address: '', region: '', mapPhone: '', mapWebsite: '', honorary: false };
  const input = (name, label, val, extra = '') => `<div><label for="pf-${name}">${label}</label><input id="pf-${name}" name="${name}" value="${esc(val || '')}" ${extra}></div>`;
  box.innerHTML = `<form class="pub-form" novalidate>
    <h3>${p ? `Edit ${esc(p.name)}` : 'Add a pub'}</h3>
    <label for="pf-find">${p ? 'Moved, or in the wrong place? Search for the address' : 'Find it by name, address or postcode'}</label>
    <div class="pf-find"><input id="pf-find" type="search" placeholder="e.g. Duffy's Bar, Chorlton" autocomplete="off"><button class="btn small green" type="button" data-find>Search</button></div>
    <div class="pf-found" aria-live="polite"></div>
    <div class="pf-map" id="pf-map"></div>
    <p class="hint">Tap the map or drag the pin to put it exactly where the pub is.</p>
    <div class="grid2">
      ${input('name', 'Name', v.name, 'maxlength="100"')}
      ${input('town', 'Town or area <span class="muted small">(shown under the name)</span>', v.town, 'maxlength="80" placeholder="e.g. Chorlton"')}
      ${input('address', 'Full address', v.address, 'maxlength="200"')}
      <div><label for="pf-region">Part of the map it's listed in</label><select id="pf-region" name="region">${p ? '' : '<option value="">Same as the nearest pub</option>'}${Object.entries(pubsData.areas).map(([k, l]) => `<option value="${esc(k)}"${k === v.region ? ' selected' : ''}>${esc(l)}</option>`).join('')}</select></div>
      ${input('phone', 'Phone', v.mapPhone, 'type="tel"')}
      ${input('website', 'Website', v.mapWebsite, 'inputmode="url"')}
    </div>
    <label class="check"><input type="checkbox" name="honorary"${v.honorary ? ' checked' : ''}> <span><b>May as well be Irish.</b> It isn't an Irish pub, but it belongs on the map.</span></label>
    <div class="form-actions"><button class="btn green" type="submit">${p ? 'Save' : 'Add to the map'}</button><button class="btn ghost" type="button" data-cancel>Cancel</button>
      ${p ? `<span class="spacer"></span>${p.edited ? '<button class="linkish small" type="button" data-reset>Put back the original details</button>' : ''}
      ${p.added ? '<button class="linkish small danger" type="button" data-delete>Delete this pub</button>' : `<button class="linkish small ${p.hidden ? '' : 'danger'}" type="button" data-off>${p.hidden ? 'Put it back on the map' : 'Take it off the map'}</button>`}` : ''}</div>
    <p class="msg hidden" role="status"></p></form>`;
  box.classList.remove('hidden');
  const form = box.querySelector('form');
  const msg = form.querySelector('.msg');
  const found = form.querySelector('.pf-found');
  let places = [];

  pubMap = L.map('pf-map').setView(p ? [p.lat, p.lon] : [53.6, -4.5], p ? 16 : 6);
  paintedMap().addTo(pubMap);
  let pin = null;
  const place = (at) => {
    if (pin) pin.setLatLng(at);
    else pin = L.marker(at, { draggable: true, title: 'The pub', icon: L.divIcon({ className: '', html: '<div class="pub-pin big"></div>', iconSize: [26, 26], iconAnchor: [13, 13] }) }).addTo(pubMap);
  };
  if (p) place([p.lat, p.lon]);
  pubMap.on('click', (e) => place(e.latlng));

  const find = async () => {
    const q = form.querySelector('#pf-find').value.trim();
    if (q.length < 3) return;
    found.innerHTML = '<p class="small muted">Searching…</p>';
    try { places = (await api(`admin/pubs/find?q=${encodeURIComponent(q)}`)).places; } catch (err) { found.innerHTML = `<p class="small msg err">${esc(err.message)}</p>`; return; }
    found.innerHTML = places.length ? `<div class="pick-list">${places.map((x, i) => `<button type="button" class="pick" data-place="${i}"><b>${esc(x.name || x.address)}</b><span class="small muted">${esc([x.name && x.address, x.country].filter(Boolean).join(', '))}</span></button>`).join('')}</div>`
      : '<p class="small muted">Nothing found. Try its postcode, or put the pin on the map by hand.</p>';
  };
  form.querySelector('#pf-find').addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); find(); } });
  form.addEventListener('click', async (e) => {
    if (e.target.closest('[data-find]')) find();
    if (e.target.closest('[data-cancel]')) closePubForm();
    const hit = e.target.closest('[data-place]');
    if (hit) {
      const x = places[+hit.dataset.place];
      const el = form.elements;
      place([x.lat, x.lon]);
      pubMap.setView([x.lat, x.lon], 17);
      if (!p && x.name) el.name.value = x.name;
      if (x.address) el.address.value = x.address;
      // The local name (Chorlton) says more than the city (Manchester).
      if (x.near || x.town) el.town.value = x.near || x.town;
      found.innerHTML = x.near && x.town ? `<p class="small">Town or area set to <b>${esc(x.near)}</b>. <button type="button" class="linkish" data-town="${esc(x.town)}">Use ${esc(x.town)} instead</button></p>` : x.code ? '<p class="small">That\'s the middle of the postcode. Drag the pin onto the pub, and type its name below.</p>' : '';
    }
    const t = e.target.closest('[data-town]');
    if (t) { form.elements.town.value = t.dataset.town; found.innerHTML = ''; }
    try {
      if (e.target.closest('[data-delete]') && confirm(`Delete ${p.name}? It comes off the map and the list straight away.`)) { await api(`admin/pubs/${encodeURIComponent(p.id)}`, { method: 'DELETE' }); done(); }
      if (e.target.closest('[data-reset]') && confirm(`Put back the original details for ${p.name}?`)) { await api(`admin/pubs/${encodeURIComponent(p.id)}/reset`, { method: 'POST', body: {} }); done(); }
      if (e.target.closest('[data-off]') && (p.hidden || confirm(`Take ${p.name} off the map?`))) { await api('admin/flags', { method: 'POST', body: { pubId: p.id, action: p.hidden ? 'restore' : 'remove' } }); done(); }
    } catch (err) { showMsg(msg, err.message); }
  });
  const done = () => { closePubForm(); loadPubs(true); };
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const el = form.elements;
    const at = pin?.getLatLng().wrap();
    const body = { name: el.name.value, town: el.town.value, address: el.address.value, region: el.region.value, phone: el.phone.value, website: el.website.value, honorary: el.honorary.checked, lat: at?.lat, lon: at?.lng };
    const send = (extra = {}) => api(p ? `admin/pubs/${encodeURIComponent(p.id)}/details` : 'admin/pubs/add', { method: 'POST', body: { ...body, ...extra } });
    const btn = form.querySelector('[type=submit]');
    btn.disabled = true;
    try {
      let r;
      try { r = await send(); } catch (err) {
        if (err.status !== 409 || !confirm(`${err.message} Add this one as well?`)) throw err;
        r = await send({ force: true });
      }
      closePubForm();
      if (p) await loadPubs(true); else { $('pb-filter').reset(); $('pb-filter').q.value = r.pub.name; await loadPubs(); }
      const row = $('pb-list').querySelector(`tr[data-id="${CSS.escape(r.pub.id)}"]`);
      row?.classList.add('saved');
      row?.scrollIntoView({ block: 'center' });
      setTimeout(() => row?.classList.remove('saved'), 1500);
    } catch (err) { showMsg(msg, err.message); btn.disabled = false; }
  });
  box.scrollIntoView({ block: 'start' });
}
function wirePubs() {
  const f = $('pb-filter');
  $('pb-add').addEventListener('click', () => { if (pubsData) openPubForm(); });
  f.addEventListener('input', debounce(() => loadPubs()));
  f.addEventListener('submit', (e) => { e.preventDefault(); loadPubs(); });
  f.country.addEventListener('change', () => {
    const areas = pubsData?.countries[f.country.value]?.areas || {};
    f.region.innerHTML = '<option value="">All areas</option>' + Object.entries(areas).map(([k, v]) => `<option value="${esc(k)}">${esc(v)}</option>`).join('');
  });
  $('pb-stats').addEventListener('click', (e) => {
    const t = e.target.closest('[data-set]');
    if (!t) return;
    f.reset();
    const set = JSON.parse(t.dataset.set);
    for (const [k, v] of Object.entries(set)) { if (f[k].type === 'checkbox') f[k].checked = true; else f[k].value = v; }
    loadPubs();
  });
  $('pb-pager').addEventListener('click', (e) => { const b = e.target.closest('[data-pg]'); if (b) { pubPage = +b.dataset.pg; loadPubs(true); $('tab-pubs').scrollIntoView(); } });
  const list = $('pb-list');
  const saveOutreach = async (id) => {
    const row = list.querySelector(`tr[data-id="${CSS.escape(id)}"]`);
    try { await api(`admin/pubs/${encodeURIComponent(id)}/outreach`, { method: 'POST', body: { status: row.querySelector('.pb-status').value, note: row.querySelector('.pb-note').value } }); row.classList.add('saved'); setTimeout(() => row.classList.remove('saved'), 900); }
    catch (err) { alert(err.message); }
  };
  list.addEventListener('change', (e) => {
    if (e.target.dataset.status) saveOutreach(e.target.dataset.status);
    if (e.target.dataset.note) saveOutreach(e.target.dataset.note);
  });
  list.addEventListener('click', async (e) => {
    const det = e.target.closest('[data-details]');
    if (det) openPubForm(pubsData.pubs.find((x) => x.id === det.dataset.details));
    const hon = e.target.closest('[data-honorary]');
    if (hon) {
      hon.disabled = true;
      try {
        const { pub } = await api(`admin/pubs/${encodeURIComponent(hon.dataset.honorary)}/honorary`, { method: 'POST', body: { on: hon.getAttribute('aria-pressed') !== 'true' } });
        pubsData.pubs[pubsData.pubs.findIndex((x) => x.id === pub.id)] = pub;
        hon.closest('tr').outerHTML = pubRow(pub);
      } catch (err) { alert(err.message); hon.disabled = false; }
    }
    const ed = e.target.closest('[data-edit-pub]');
    if (ed) {
      const p = pubsData.pubs.find((x) => x.id === ed.dataset.editPub);
      list.querySelector('.pb-edit')?.remove();
      ed.closest('tr').insertAdjacentHTML('afterend', editPubForm(p));
      list.querySelector('.pb-edit input').focus();
    }
    if (e.target.closest('[data-close]')) e.target.closest('.pb-edit').remove();
    const mk = e.target.closest('[data-mksite]');
    if (mk) {
      const p = pubsData.pubs.find((x) => x.id === mk.dataset.mksite);
      try {
        const sug = await api(`admin/sites?suggest=${encodeURIComponent(p.id)}`);
        const slug = prompt(`Make a craic.online website for ${p.name}?\n\nWeb address: craic.online/`, sug.slug);
        if (!slug) return;
        const { site } = await api('admin/sites', { method: 'POST', body: { pubId: p.id, slug: slug.trim() } });
        location.href = `/site-editor/?id=${site.id}&new=1`;
      } catch (err) { alert(err.message); }
    }
  });
  list.addEventListener('submit', async (e) => {
    e.preventDefault();
    const form = e.target;
    const id = form.closest('.pb-edit').dataset.for;
    const body = Object.fromEntries(['email', 'phone', 'website', 'facebook', 'instagram'].map((k) => [k, form.elements[k].value]));
    try {
      const { pub } = await api(`admin/pubs/${encodeURIComponent(id)}`, { method: 'POST', body });
      const i = pubsData.pubs.findIndex((x) => x.id === id);
      pubsData.pubs[i] = pub;
      form.closest('.pb-edit').remove();
      list.querySelector(`tr[data-id="${CSS.escape(id)}"]`).outerHTML = pubRow(pub);
    } catch (err) { showMsg(form.querySelector('.msg'), err.message); }
  });
}

/* ----- settings: how everything is set up, in one place ----- */
async function loadSettings() {
  const el = $('st-body');
  let d;
  try { d = await api('admin/settings'); } catch (err) { el.innerHTML = `<p class="msg err card">${esc(err.message)}</p>`; return; }
  const ok = (good, yes, no) => `<span class="pill ${good ? 'green' : 'gold'}">${good ? yes : no}</span>`;
  const c = d.counts;
  el.innerHTML = `<h2 class="st-group">Your site</h2>
    <section class="card st-site" id="st-site"><p class="muted">Loading…</p></section>
    <h2 class="st-group">Connected services</h2>
    <div class="st-grid">
    <section class="card"><h2>Email</h2>
      <p>${ok(d.email.ready, 'Connected', 'Not connected')}</p>
      ${d.email.from ? `<p class="small">Sends from <b>${esc(d.email.from)}</b>. Replies and alerts go to <b>${esc(d.email.support)}</b>.</p>` : ''}
      <p class="small"><a href="/setup-mail/">Send a test email</a></p></section>
    <section class="card"><h2>Card payments</h2>
      <p>${ok(d.payments.ready, d.payments.mode === 'live' ? 'Live: real payments' : 'Test mode', 'Not connected')}</p>
      ${d.payments.account ? `<p class="small">Stripe account: <b>${esc(d.payments.account)}</b>${d.payments.since ? `, since ${day(d.payments.since)}` : ''}.</p>` : ''}
      <p class="small">Pub websites are £${d.payments.price} a month. If a payment fails, the website stays up for ${d.payments.graceDays} days.</p>
      <p class="small"><a href="/setup-payments/">${d.payments.ready ? 'Change or disconnect' : 'Connect Stripe'}</a></p></section>
    <section class="card"><h2>Gigs</h2>
      <p>${ok(d.gigs.ticketmaster, 'Ticketmaster on', 'Ticketmaster off')} ${ok(d.gigs.skiddle, 'Skiddle on', 'Skiddle off')}</p>
      <p class="small">${d.gigs.acts} acts on the list · ${d.gigs.gigs} gigs found${d.gigs.updated ? `, last checked ${when(d.gigs.updated)}` : ''}.</p>
      <p class="small"><a href="/setup-gigs/">Bands and keys</a></p></section>
    <section class="card"><h2>Pub contact details</h2>
      <p class="small">${c.contacts.toLocaleString('en-GB')} pubs have an email address. Emails, phones, websites and social links come from OpenStreetMap and Overture Maps; they're kept on the server, not in the public map file.</p>
      <label for="st-contacts" class="small"><b>Import a contacts file</b> (the .json file Claude made). It never overwrites details you typed in yourself.</label>
      <input id="st-contacts" type="file" accept=".json,application/json">
      <p class="msg hidden" id="st-contacts-msg"></p></section>
    <section class="card"><h2>The app</h2>
      <p class="small">The update message in the app shows when someone's version is older than <b>${esc(d.app.latest || '?')}</b>; below <b>${esc(d.app.minimum || '?')}</b> they have to update.</p>
      ${d.app.message ? `<p class="small muted">Message: ${esc(d.app.message)}</p>` : ''}
      <p class="small muted">Changed in public/app-version.json when a new version is released.</p></section>
    </div>
    <h2 class="st-group">Security and the system</h2>
    <div class="st-grid">
    <section class="card"><h2>Admin accounts</h2>
      <p class="small">${d.admins.map(esc).join('<br>')}</p>
      <p class="small muted">An admin account must have confirmed its email. Changed in the server's config.php.</p></section>
    <section class="card"><h2>Security</h2>
      ${(() => { const s = d.security; const files = Object.entries(s.files); return `
      <ul class="sec-list">
        <li>${ok(s.https, 'On', 'Off')} HTTPS for every page</li>
        <li>${ok(s.dataPrivate, 'Private', 'Check')} The database and keys are outside the website's public folder</li>
        ${files.map(([f, good]) => `<li>${ok(good, 'Locked', 'Open')} ${esc(f)} can only be read by the server</li>`).join('')}
        <li>${ok(s.failed24h < 20, `${s.failed24h} today`, `${s.failed24h} today`)} Failed sign-ins (${s.failed7d} this week). Repeated tries are slowed down automatically.</li>
      </ul>
      ${s.adminLogins.length ? `<p class="small"><b>Last admin sign-ins</b><br>${s.adminLogins.map((l) => `${esc(l.who)} · ${when(l.at)}`).join('<br>')}</p>` : ''}
      <p class="small muted">Every admin change is in the <a href="#audit">Audit log</a>. Signed in somewhere you shouldn't be? Use "Sign out everywhere" on your <a href="/account/">account page</a>.</p>`; })()}</section>
    <section class="card"><h2>SEO and analytics</h2>
      <p class="small">How the site shows up on Google, and who's visiting.</p>
      <p class="small"><a href="#seo">SEO: titles, descriptions and Google</a><br><a href="#analytics">Analytics: visitors, pages and where they came from</a></p></section>
    <section class="card st-wide"><h2>In numbers</h2>
      <div class="pb-stats">${[[c.users, 'sign-ups'], [c.pubs, 'pubs on the map'], [c.owners, 'pubs with an owner'], [c.pendingClaims, 'claims to check'], [c.sites, 'craic.online sites'], [c.news, 'news posts']].map(([n, l]) => `<div class="pb-tile"><b>${n.toLocaleString('en-GB')}</b><span>${l}</span></div>`).join('')}</div>
      <p class="small muted">Server time ${esc(d.server.time)} · PHP ${esc(d.server.php)} · database ${d.server.database} MB</p></section>
  </div>`;
  loadSiteSettings();
  $('st-contacts').addEventListener('change', async (e) => {
    const file = e.target.files[0];
    const msg = $('st-contacts-msg');
    if (!file) return;
    showMsg(msg, 'Importing…', true);
    try {
      const res = await fetch('/api/admin/pubs/import', { method: 'POST', credentials: 'same-origin', headers: { 'X-Craic': '1', 'Content-Type': 'application/json' }, body: file });
      const data = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(data.error || 'The import didn\'t work. Try again.');
      showMsg(msg, `Done: contact details for ${data.imported.toLocaleString('en-GB')} pubs. See them on the Pubs tab.`, true);
      pubsData = null;
    } catch (err) { showMsg(msg, err.message); }
    e.target.value = '';
  });
}

/* ----- the website offer email (on the Pubs tab) ----- */
let offerLoaded = false;
const offerSample = () => pubsData?.pubs?.[0] || null;
function offerSampleNote() {
  const p = offerSample();
  $('of-preview').href = p ? `/api/admin/offer/preview?pub=${encodeURIComponent(p.id)}` : '#';
  $('of-sample').textContent = p ? `Preview and test use the first pub in the list below: ${p.name}.` : 'Preview and test use the first pub in the list below.';
}
function offerStats(c, d = {}) {
  $('of-stats').innerHTML = `<span class="pill grey">Queued ${c.queued}</span><span class="pill green">Sent ${c.sent}</span>${c.failed ? `<span class="pill gold">Failed ${c.failed}</span>` : ''}${c.skipped ? `<span class="pill grey">Skipped ${c.skipped}</span>` : ''}`
    + (d.emailReady === false ? ' <span class="small">Email isn\'t connected, so nothing can send.</span>' : '');
  $('of-stop').classList.toggle('hidden', !c.queued);
}
async function loadOffer() {
  if (offerLoaded) return offerSampleNote();
  try {
    const d = await api('admin/offer');
    $('of-subject').value = d.offer.subject;
    $('of-body').value = d.offer.body;
    offerStats(d.counts, d);
    offerLoaded = true;
    offerSampleNote();
  } catch (err) { showMsg($('of-msg'), err.message); }
}
function wireOffer() {
  const msg = $('of-msg');
  $('offer-box').addEventListener('toggle', (e) => { if (e.target.open) loadOffer(); });
  $('offer-form').onsubmit = async (e) => {
    e.preventDefault();
    try { await api('admin/offer', { method: 'POST', body: { subject: $('of-subject').value, body: $('of-body').value } }); showMsg(msg, 'Saved.', true); }
    catch (err) { showMsg(msg, err.message); }
  };
  $('of-reset').onclick = async () => {
    if (!confirm('Put the email back to the original wording?')) return;
    const d = await api('admin/offer', { method: 'POST', body: { reset: true } });
    $('of-subject').value = d.offer.subject; $('of-body').value = d.offer.body; showMsg(msg, 'Back to the original.', true);
  };
  $('of-preview').addEventListener('click', (e) => { if (!offerSample()) { e.preventDefault(); showMsg(msg, 'Wait for the list to load, then try again.'); } });
  $('of-test').onclick = async () => {
    const p = offerSample();
    if (!p) return showMsg(msg, 'Wait for the list to load, then try again.');
    try { const r = await api('admin/offer/test', { method: 'POST', body: { pubId: p.id } }); showMsg(msg, `Test sent to ${r.sentTo}, as if to ${p.name}. Save first if you changed the wording.`, true); }
    catch (err) { showMsg(msg, err.message); }
  };
  $('of-send').onclick = async () => {
    const filter = Object.fromEntries(pubQuery());
    try {
      const dry = await api('admin/offer/send', { method: 'POST', body: { filter, dryRun: true } });
      if (!dry.wouldSend) return showMsg(msg, `None of the ${dry.matching} pubs in this list can get the offer (no email, a website, said no, or emailed in the last 60 days).`);
      const typed = prompt(`Send the website offer to ${dry.wouldSend} pub${dry.wouldSend === 1 ? '' : 's'}?\n\n${dry.matching} match the list; the rest have no email, have a website, said no, or were emailed in the last 60 days. They go out about 180 an hour, and each pub is marked Contacted.\n\nTo send, type the number of pubs: ${dry.wouldSend}`);
      if (typed === null) return;
      if (parseInt(typed, 10) !== dry.wouldSend) return showMsg(msg, 'The number didn\'t match, so nothing was sent.');
      const r = await api('admin/offer/send', { method: 'POST', body: { filter, confirm: dry.wouldSend } });
      offerStats(r.counts);
      showMsg(msg, `Queued ${r.queued}. They'll go out over the next while; you can stop them below.`, true);
    } catch (err) { showMsg(msg, err.message); }
  };
  $('of-stop').onclick = async () => {
    if (!confirm('Stop sending? Emails already sent can\'t be taken back.')) return;
    try { const r = await api('admin/offer/stop', { method: 'POST' }); offerStats(r.counts); showMsg(msg, `Stopped. ${r.stopped} weren't sent.`, true); }
    catch (err) { showMsg(msg, err.message); }
  };
}


/* ----- SEO: how the public pages show up on Google and when shared ----- */
let seoData = null;
const count = (n, lo, hi) => `<span class="seo-count ${n === 0 ? '' : n < lo || n > hi ? 'warn' : 'good'}">${n} characters</span>`;
function seoSnippet(p, base) {
  return `<div class="seo-snip"><div class="seo-snip-url">${esc((base + p.path).replace(/^https?:\/\//, ''))}</div>
    <div class="seo-snip-title">${esc(p.title.length > 60 ? p.title.slice(0, 58) + '…' : p.title)}</div>
    <div class="seo-snip-desc">${esc(p.description.length > 160 ? p.description.slice(0, 157) + '…' : p.description) || '<i>No description</i>'}</div></div>`;
}
function seoPageCard(p) {
  const d = seoData;
  const issues = p.issues.length
    ? `<ul class="seo-issues">${p.issues.map(([lvl, t]) => `<li><span class="pill ${lvl === 'bad' ? 'gold' : 'grey'}">${lvl === 'bad' ? 'Fix' : 'Tip'}</span> ${esc(t)}</li>`).join('')}</ul>`
    : '<p class="small"><span class="pill green">Looks good</span></p>';
  return `<section class="card seo-page" data-path="${esc(p.path)}">
    <div class="seo-page-head"><h2>${esc(p.name)}</h2><a class="small" href="${esc(p.path)}" target="_blank" rel="noopener">${esc(p.path)}</a>
      ${p.changed.length ? '<span class="pill green">Your wording</span>' : '<span class="pill grey">From the page</span>'}</div>
    <p class="small muted">How it looks on Google</p>
    <div class="seo-snip-wrap">${seoSnippet(p, d.base)}</div>
    ${issues}
    <details><summary>Change the title, description or share picture</summary>
      <form class="seo-form">
        <label>Title ${count(p.title.length, 30, 60)}<input name="title" maxlength="90" value="${esc(p.title)}"></label>
        <label>Description ${count(p.description.length, 120, 160)}<textarea name="description" rows="3" maxlength="300">${esc(p.description)}</textarea></label>
        <label>Share picture (shows on WhatsApp, Facebook and X)
          <select name="image"><option value="">The page's own${p.original.image ? ` (${esc(p.original.image.split('/').pop())})` : ': none'}</option>
          ${d.images.map((i) => `<option value="${esc(i)}"${p.changed.includes('image') && i === p.image ? ' selected' : ''}>${esc(i)}</option>`).join('')}</select></label>
        <img class="seo-img${p.image ? '' : ' hidden'}" alt="" src="${esc(p.image || '')}">
        <div class="row-btns"><button class="btn green" type="submit">Save</button>
          ${p.changed.length ? '<button class="btn ghost seo-reset" type="button">Put back the page\'s own wording</button>' : ''}</div>
        <p class="msg hidden"></p>
      </form></details></section>`;
}
function wireSeoPage(card) {
  const path = card.dataset.path;
  const f = card.querySelector('.seo-form');
  const msg = f.querySelector('.msg');
  const snap = () => {
    const p = { path, title: f.elements.title.value.trim(), description: f.elements.description.value.trim() };
    card.querySelector('.seo-snip-wrap').innerHTML = seoSnippet(p, seoData.base);
    f.querySelectorAll('.seo-count')[0].outerHTML = count(p.title.length, 30, 60);
    f.querySelectorAll('.seo-count')[1].outerHTML = count(p.description.length, 120, 160);
    const page = seoData.pages.find((x) => x.path === path);
    const img = f.elements.image.value || page.original.image;
    const el = f.querySelector('.seo-img');
    el.classList.toggle('hidden', !img); if (img) el.src = img;
  };
  f.addEventListener('input', snap);
  const save = async (body, done) => {
    try {
      const r = await api('admin/seo', { method: 'POST', body: { page: path, ...body } });
      seoData.pages = r.pages;
      const fresh = document.createElement('div');
      fresh.innerHTML = seoPageCard(r.pages.find((x) => x.path === path));
      card.replaceWith(fresh.firstElementChild);
      const nc = document.querySelector(`.seo-page[data-path="${CSS.escape(path)}"]`);
      wireSeoPage(nc);
      seoSummary();
      showMsg(nc.querySelector('.msg'), done, true);
      nc.querySelector('details').open = true;
    } catch (err) { showMsg(msg, err.message); }
  };
  f.addEventListener('submit', (e) => {
    e.preventDefault();
    const page = seoData.pages.find((x) => x.path === path);
    // Only keep what's different from the page's own wording, so later changes to the page still come through.
    const t = f.elements.title.value.trim(), dsc = f.elements.description.value.trim();
    save({ title: t === page.original.title ? '' : t, description: dsc === page.original.description ? '' : dsc, image: f.elements.image.value }, 'Saved. Google picks up the change next time it visits the page.');
  });
  f.querySelector('.seo-reset')?.addEventListener('click', () => save({ title: '', description: '', image: '' }, 'Back to the page\'s own wording.'));
}
function seoSummary() {
  const d = seoData;
  const fixes = d.pages.reduce((n, p) => n + p.issues.filter((i) => i[0] === 'bad').length, 0);
  const tips = d.pages.reduce((n, p) => n + p.issues.filter((i) => i[0] !== 'bad').length, 0);
  const good = d.pages.filter((p) => !p.issues.length).length;
  document.getElementById('seo-tiles').innerHTML = [[good + ' / ' + d.pages.length, 'pages look good'], [fixes, 'things to fix'], [tips, 'tips'], [d.sitemap.count, 'addresses in the sitemap']]
    .map(([n, l]) => `<div class="pb-tile"><b>${n}</b><span>${l}</span></div>`).join('');
}
async function loadSeo() {
  const el = $('seo-body');
  try { seoData = await api('admin/seo'); } catch (err) { el.innerHTML = `<p class="msg err card">${esc(err.message)}</p>`; return; }
  const d = seoData;
  const ok = (good, yes, no) => `<span class="pill ${good ? 'green' : 'gold'}">${good ? yes : no}</span>`;
  el.innerHTML = `
    <section class="card"><div class="pb-stats" id="seo-tiles"></div></section>
    <div class="st-grid">
      <section class="card"><h2>Google and Bing</h2>
        <p class="small">${ok(d.google, 'Google: added', 'Google: not added yet')} ${ok(d.bing, 'Bing: added', 'Bing: not added yet')}</p>
        <ol class="small seo-steps">
          <li>Open <a href="https://search.google.com/search-console" target="_blank" rel="noopener">Google Search Console</a>, add a property, pick <b>URL prefix</b> and type <b>${esc(d.base)}</b>.</li>
          <li>Choose the <b>HTML tag</b> way to prove it's yours, copy the tag and paste it below. Save, then press Verify on Google.</li>
          <li>Then in Search Console, under Sitemaps, add <b>sitemap.xml</b>.</li>
        </ol>
        <form id="seo-verify">
          <label>Google code<input id="seo-google" value="${esc(d.google)}" placeholder="Paste the code or the whole <meta> tag" autocomplete="off"></label>
          <label>Bing code (optional, <a href="https://www.bing.com/webmasters" target="_blank" rel="noopener">Bing Webmaster Tools</a>)<input id="seo-bing" value="${esc(d.bing)}" autocomplete="off"></label>
          <button class="btn green" type="submit">Save</button> <p class="msg hidden" id="seo-verify-msg"></p>
        </form></section>
      <section class="card"><h2>Sitemap</h2>
        <p class="small">${ok(true, 'Made automatically', '')} ${ok(d.robotsOk, 'robots.txt OK', 'Check robots.txt')}</p>
        <p class="small">The sitemap tells search engines every page to look at. It's made fresh each time: the main pages, ${d.sitemap.news} news post${d.sitemap.news === 1 ? '' : 's'} and every live pub website, so new ones are found without you doing anything.</p>
        <p class="small"><a href="/sitemap.xml" target="_blank" rel="noopener">${esc(d.sitemap.url)}</a></p>
        <p class="small muted">Private pages (accounts, admin, payments) are kept out of search results.</p></section>
    </div>
    <h2 class="seo-h">Your pages</h2>
    <p class="small muted">Titles 30 to 60 characters and descriptions 120 to 160 show in full on Google. News posts take their title and summary from the News tab.</p>
    <div id="seo-pages">${d.pages.map(seoPageCard).join('')}</div>`;
  seoSummary();
  document.querySelectorAll('.seo-page').forEach(wireSeoPage);
  $('seo-verify').onsubmit = async (e) => {
    e.preventDefault();
    try {
      await api('admin/seo', { method: 'POST', body: { google: $('seo-google').value, bing: $('seo-bing').value } });
      showMsg($('seo-verify-msg'), 'Saved. Now press Verify in Google Search Console.', true);
    } catch (err) { showMsg($('seo-verify-msg'), err.message); }
  };
}

/* ----- Analytics ----- */
let anDays = 30;
const num = (n) => Number(n).toLocaleString('en-GB');
function change(now, before) {
  if (!before) return now ? '<span class="an-chg">new</span>' : '';
  const pct = Math.round(((now - before) / before) * 100);
  return `<span class="an-chg ${pct >= 0 ? 'up' : 'down'}">${pct >= 0 ? '▲' : '▼'} ${Math.abs(pct)}%</span>`;
}
function anList(title, rows, opts = {}) {
  const max = Math.max(1, ...rows.map((r) => r.people));
  const body = rows.length ? rows.map((r) => `<li title="${num(r.views)} page views">
      <span class="an-bar" style="width:${Math.max(2, (r.people / max) * 100)}%"></span>
      <span class="an-name">${opts.link ? `<a href="${esc(r.name)}" target="_blank" rel="noopener">${esc(r.name)}</a>` : esc(opts.label ? opts.label(r.name) : r.name)}${r.site ? ' <span class="pill green">pub site</span>' : ''}</span>
      <span class="an-n">${num(r.people)}</span></li>`).join('')
    : `<li class="muted small">${opts.empty || 'Nothing yet.'}</li>`;
  return `<section class="card an-list"><h2>${title}</h2><div class="an-cols small muted"><span>${opts.what || ''}</span><span>Visitors</span></div><ul>${body}</ul>${opts.foot || ''}</section>`;
}
function anChart(daily, width = 760) {
  const W = Math.max(300, Math.round(width)), H = W < 500 ? 200 : 220, L = 40, R = 8, T = 12, B = 26;
  const max = Math.max(4, ...daily.map((d) => d.people));
  const step = Math.pow(10, Math.floor(Math.log10(max)));
  const top = Math.ceil(max / step) * step;
  const n = daily.length;
  const bw = (W - L - R) / n;
  const y = (v) => T + (H - T - B) * (1 - v / top);
  const lab = (d) => new Date(d + 'T12:00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short' });
  const every = Math.ceil(n / (W < 500 ? 4 : 7));
  let g = '';
  for (const v of [0, top / 2, top]) g += `<line x1="${L}" x2="${W - R}" y1="${y(v)}" y2="${y(v)}" class="an-grid"/><text x="${L - 6}" y="${y(v) + 4}" class="an-ax" text-anchor="end">${num(Math.round(v))}</text>`;
  daily.forEach((d, i) => {
    const x = L + i * bw;
    const w = Math.max(1, bw - 2);
    const h = Math.max(0, y(0) - y(d.people));
    const r = Math.min(4, w / 2, h);
    if (h > 0) g += `<path class="an-col" d="M${x + 1},${y(0)} v${-(h - r)} q0,${-r} ${r},${-r} h${w - 2 * r} q${r},0 ${r},${r} v${h - r} z"/>`;
    g += `<rect class="an-hit" x="${x}" y="${T}" width="${bw}" height="${H - T - B}" data-i="${i}"/>`;
    if (i % every === 0 || n === 1) g += `<text x="${x + bw / 2}" y="${H - 8}" class="an-ax" text-anchor="middle">${lab(d.day)}</text>`;
  });
  return `<div class="an-chart"><svg viewBox="0 0 ${W} ${H}" role="img" aria-label="Visitors each day">${g}</svg><div class="an-tip hidden" role="status"></div></div>`;
}
async function loadAnalytics() {
  const el = $('an-body');
  let d;
  try { d = await api('admin/analytics?days=' + anDays); } catch (err) { el.innerHTML = `<p class="msg err card">${esc(err.message)}</p>`; return; }
  const t = d.totals;
  const per = t.people ? (t.views / t.people).toFixed(1) : '0';
  const tiles = [
    [num(t.people), 'visitors', change(t.people, t.prevPeople)],
    [num(t.views), 'page views', change(t.views, t.prevViews)],
    [per, 'pages per visitor', ''],
    [num(t.live), 'here in the last 5 minutes', t.live ? '<span class="pulse an-live" aria-hidden="true"></span>' : ''],
  ];
  const range = { 1: 'today', 7: 'the last 7 days', 30: 'the last 30 days', 90: 'the last 90 days', 365: 'the last year' }[d.days];
  const refs = d.referrers;
  el.innerHTML = `
    <section class="card"><div class="pb-stats an-tiles">${tiles.map(([n, l, c]) => `<div class="pb-tile"><b>${n} ${c}</b><span>${l}</span></div>`).join('')}</div>
      <p class="small muted">Visitors in ${range}, compared with the ${d.days === 1 ? 'day' : d.days + ' days'} before. Someone who comes back on another day counts again.</p></section>
    ${d.days > 1 ? `<section class="card"><h2>Visitors each day</h2>${anChart(d.daily, el.clientWidth - 56)}
      <details class="small"><summary>See the numbers</summary><table class="an-table"><thead><tr><th>Day</th><th>Visitors</th><th>Page views</th></tr></thead>
      <tbody>${d.daily.slice().reverse().map((r) => `<tr><td>${esc(r.day)}</td><td>${num(r.people)}</td><td>${num(r.views)}</td></tr>`).join('')}</tbody></table></details></section>` : ''}
    <div class="an-grid2">
      ${anList('Top pages', d.pages, { link: true, what: 'Page' })}
      ${anList('Where they came from', refs, { what: 'Website', empty: 'No links from other websites yet.', foot: `<p class="small muted">${num(d.direct)} came straight in (typed the address, a bookmark, or the app).</p>` })}
      ${anList('Campaigns', d.sources, { what: 'utm_source', empty: 'None yet. Links with ?utm_source=name show here: the website offer email uses offer-email.' })}
      ${anList('Devices', d.devices, { what: 'Device', label: (s) => s[0].toUpperCase() + s.slice(1) })}
      ${anList('Places', d.places, { what: 'From their time zone', empty: 'Nothing yet.' })}
    </div>
    <p class="small muted">${d.since ? `Counting since ${esc(d.since)}. ` : ''}Kept for ${d.keepDays} days. People whose browser asks not to be tracked aren't counted, and neither are search engine robots.</p>`;
  const chart = el.querySelector('.an-chart');
  if (chart) {
    const tip = chart.querySelector('.an-tip');
    chart.querySelectorAll('.an-hit').forEach((r) => {
      const show = () => {
        const row = d.daily[+r.dataset.i];
        chart.querySelectorAll('.an-hit.on').forEach((o) => o.classList.remove('on'));
        r.classList.add('on');
        tip.innerHTML = `<b>${new Date(row.day + 'T12:00:00').toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short' })}</b><br>${num(row.people)} visitors · ${num(row.views)} page views`;
        const box = chart.getBoundingClientRect(), rb = r.getBoundingClientRect();
        tip.classList.remove('hidden');
        tip.style.left = Math.min(box.width - tip.offsetWidth, Math.max(0, rb.left - box.left + rb.width / 2 - tip.offsetWidth / 2)) + 'px';
      };
      r.addEventListener('mouseenter', show);
      r.addEventListener('click', show);
    });
    chart.addEventListener('mouseleave', () => { tip.classList.add('hidden'); chart.querySelectorAll('.an-hit.on').forEach((o) => o.classList.remove('on')); });
  }
}
function wireAnalytics() {
  document.querySelectorAll('.an-range button').forEach((b) => b.addEventListener('click', () => {
    anDays = +b.dataset.days;
    document.querySelectorAll('.an-range button').forEach((o) => o.setAttribute('aria-pressed', String(o === b)));
    loadAnalytics();
  }));
}

/* ----- the team: roles on the Sign-ups tab ----- */
function roleCell(r) {
  if (r.role === 'owner') return '<span class="pill green">Owner</span>';
  if (r.id === u.id) return r.role ? `<span class="pill green">${r.role === 'admin' ? 'Admin' : 'Editor'}</span>` : '';
  if (!r.emailConfirmed) return r.role ? `<span class="pill gold">${esc(r.role)}</span>` : '<span class="small muted">confirm email first</span>';
  const owner = u.role === 'owner';
  const canAdmin = owner || r.role !== 'admin';
  if (!canAdmin) return '<span class="pill green">Admin</span>';
  return `<select class="role-sel" data-role="${r.id}" data-name="${esc(r.name)}" aria-label="Role for ${esc(r.name)}">
    <option value=""${!r.role ? ' selected' : ''}>No role</option>
    <option value="editor"${r.role === 'editor' ? ' selected' : ''}>Editor</option>
    ${owner || r.role === 'admin' ? `<option value="admin"${r.role === 'admin' ? ' selected' : ''}>Admin</option>` : ''}</select>`;
}
/** Asks for the admin's password in a proper password box. Resolves to the password, or null if cancelled. */
function askPassword(text) {
  const dlg = $('pw-dlg');
  $('pw-text').textContent = text;
  $('pw-input').value = '';
  dlg.showModal();
  $('pw-input').focus();
  return new Promise((done) => {
    dlg.addEventListener('close', () => done(dlg.returnValue === 'ok' && $('pw-input').value ? $('pw-input').value : null), { once: true });
  });
}

/* ----- pictures: the library ----- */
let mediaList = [];
const kb = (n) => (n > 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.round(n / 1024) + ' KB');
/** Makes a picture smaller in the browser first (big phone photos upload faster), then sends it. */
async function uploadMedia(file) {
  let src;
  try { src = await createImageBitmap(file, { imageOrientation: 'from-image' }); }
  catch { throw new Error(`${file.name} couldn't be opened. Try a JPG or PNG.`); }
  const k = Math.min(1, 2400 / Math.max(src.width, src.height));
  const c = document.createElement('canvas');
  c.width = Math.round(src.width * k); c.height = Math.round(src.height * k);
  c.getContext('2d').drawImage(src, 0, 0, c.width, c.height);
  const type = /png|gif|webp/.test(file.type) ? 'image/webp' : 'image/jpeg';
  let blob = await new Promise((ok) => c.toBlob(ok, type, 0.9));
  if (blob.size > 6_500_000) blob = await new Promise((ok) => c.toBlob(ok, 'image/jpeg', 0.75));
  const alt = file.name.replace(/\.[a-z0-9]+$/i, '').replace(/[-_]+/g, ' ').replace(/\b(img|dsc|pxl|image)\s*\d+.*$/i, '').trim().slice(0, 200);
  const res = await fetch('/api/admin/media?alt=' + encodeURIComponent(alt), { method: 'POST', credentials: 'same-origin', headers: { 'X-Craic': '1', 'Content-Type': blob.type }, body: blob });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data.error || `${file.name} didn't upload. Try again.`);
  return data.media;
}
async function uploadMany(files, msg) {
  const done = [];
  let i = 0;
  for (const f of files) {
    i++;
    showMsg(msg, `Uploading ${i} of ${files.length}…`, true);
    try { done.push(await uploadMedia(f)); } catch (err) { showMsg(msg, err.message); return done; }
  }
  showMsg(msg, `${done.length} picture${done.length === 1 ? '' : 's'} added.`, true);
  return done;
}
async function fetchMedia(qq = '') {
  const d = await api('admin/media' + (qq ? '?q=' + encodeURIComponent(qq) : ''));
  if (!qq) mediaList = d.media;
  return d.media;
}
async function loadMedia() {
  const grid = $('md-grid');
  let list;
  try { list = await fetchMedia($('md-q').value.trim()); } catch (err) { grid.innerHTML = `<p class="msg err">${esc(err.message)}</p>`; return; }
  grid.innerHTML = list.length ? list.map((m) => `<button type="button" class="md-item" data-id="${m.id}"><img src="${esc(m.thumb)}" alt="${esc(m.alt)}" loading="lazy"><span>${esc(m.alt || 'No description')}</span></button>`).join('')
    : '<p class="muted card">No pictures yet. Upload some to use them around the site.</p>';
}
function mediaDetail(m) {
  const box = document.createElement('div');
  box.className = 'md-detail card';
  box.innerHTML = `<img src="${esc(m.url)}" alt="">
    <div><p class="small muted">${m.w} × ${m.h} · ${kb(m.bytes)}${m.by ? ` · added by ${esc(m.by)}` : ''} · ${day(m.at)}</p>
    <label>Describe the picture <span class="small muted">(read out to blind visitors, and helps Google)</span><input class="md-alt" maxlength="200" value="${esc(m.alt)}"></label>
    <div class="row-btns"><button type="button" class="btn green small md-save">Save</button>
      <button type="button" class="btn ghost small md-copy">Copy link</button>
      <a class="btn ghost small" href="${esc(m.url)}" target="_blank" rel="noopener">Open</a>
      <button type="button" class="btn ghost small md-del">Delete</button>
      <button type="button" class="linkish small md-close">Close</button></div>
    <p class="msg hidden"></p></div>`;
  const msg = box.querySelector('.msg');
  box.querySelector('.md-save').onclick = async () => {
    try { const r = await api(`admin/media/${m.id}`, { method: 'POST', body: { alt: box.querySelector('.md-alt').value } }); Object.assign(m, r.media); showMsg(msg, 'Saved.', true); }
    catch (err) { showMsg(msg, err.message); }
  };
  box.querySelector('.md-copy').onclick = async () => { await navigator.clipboard?.writeText(location.origin + m.url).catch(() => {}); showMsg(msg, 'Link copied: ' + location.origin + m.url, true); };
  box.querySelector('.md-close').onclick = () => box.remove();
  box.querySelector('.md-del').onclick = async () => {
    if (!confirm('Delete this picture? This can\'t be undone.')) return;
    const del = (force) => fetch(`/api/admin/media/${m.id}${force ? '?force=1' : ''}`, { method: 'DELETE', credentials: 'same-origin', headers: { 'X-Craic': '1' } });
    let res = await del(false);
    const d = await res.json().catch(() => ({}));
    if (res.status === 409) {
      if (!confirm(`This picture is used on:\n\n${d.used.join('\n')}\n\nDelete it anyway? It will disappear from those places.`)) return;
      res = await del(true);
    }
    if (!res.ok && res.status !== 409) return showMsg(msg, d.error || 'Couldn\'t delete it.');
    box.remove();
    loadMedia();
  };
  return box;
}
function wireMedia() {
  const msg = $('md-msg');
  const go = async (files) => { if (files.length) { await uploadMany([...files], msg); loadMedia(); } };
  $('md-file').addEventListener('change', (e) => { go(e.target.files); e.target.value = ''; });
  const drop = $('md-drop');
  ['dragenter', 'dragover'].forEach((t) => drop.addEventListener(t, (e) => { e.preventDefault(); drop.classList.add('on'); }));
  ['dragleave', 'drop'].forEach((t) => drop.addEventListener(t, (e) => { e.preventDefault(); drop.classList.remove('on'); }));
  drop.addEventListener('drop', (e) => go([...e.dataTransfer.files].filter((f) => f.type.startsWith('image/'))));
  $('md-q').addEventListener('input', debounce(loadMedia));
  $('md-grid').addEventListener('click', async (e) => {
    const b = e.target.closest('.md-item');
    if (!b) return;
    const list = await fetchMedia($('md-q').value.trim());
    const m = list.find((x) => x.id === +b.dataset.id);
    document.querySelector('.md-detail')?.remove();
    if (m) { const d = mediaDetail(m); $('md-grid').before(d); d.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
  });
  // the picker
  $('pick-close').onclick = () => $('pick-dlg').close('');
  $('pick-file').addEventListener('change', async (e) => {
    const added = await uploadMany([...e.target.files], $('pick-msg'));
    e.target.value = '';
    await drawPicker();
    for (const m of added) pickState.chosen.add(m.file);
    drawPicker();
    if (!pickState.multiple && added.length) { pickState.done([added[0]]); $('pick-dlg').close(''); }
  });
}
const pickState = { multiple: false, chosen: new Set(), done: () => {} };
async function drawPicker() {
  const list = await fetchMedia();
  $('pick-grid').innerHTML = list.length ? list.map((m) => `<button type="button" class="md-item${pickState.chosen.has(m.file) ? ' on' : ''}" data-file="${esc(m.file)}"><img src="${esc(m.thumb)}" alt="${esc(m.alt)}" loading="lazy"><span>${esc(m.alt || 'No description')}</span></button>`).join('')
    : '<p class="muted">No pictures yet. Press Upload to add some.</p>';
  $('pick-bar').classList.toggle('hidden', !pickState.multiple || !pickState.chosen.size);
  $('pick-count').textContent = `${pickState.chosen.size} chosen`;
}
/** Opens the picture library to choose one picture (or several). Resolves to the chosen pictures ([] if closed). */
function pickMedia({ multiple = false } = {}) {
  return new Promise((resolve) => {
    let settled = false;
    const finish = (v) => { if (!settled) { settled = true; resolve(v); } };
    Object.assign(pickState, { multiple, chosen: new Set(), done: finish });
    $('pick-h').textContent = multiple ? 'Choose pictures' : 'Choose a picture';
    $('pick-msg').classList.add('hidden');
    drawPicker();
    const dlg = $('pick-dlg');
    dlg.showModal();
    dlg.addEventListener('close', () => finish([]), { once: true });
    $('pick-grid').onclick = (e) => {
      const b = e.target.closest('.md-item');
      if (!b) return;
      const m = mediaList.find((x) => x.file === b.dataset.file);
      if (!multiple) { finish([m]); dlg.close(''); return; }
      pickState.chosen.has(m.file) ? pickState.chosen.delete(m.file) : pickState.chosen.add(m.file);
      b.classList.toggle('on');
      $('pick-bar').classList.toggle('hidden', !pickState.chosen.size);
      $('pick-count').textContent = `${pickState.chosen.size} chosen`;
    };
    $('pick-done').onclick = () => { finish(mediaList.filter((m) => pickState.chosen.has(m.file))); dlg.close(''); };
  });
}

/* ----- pages: the block builder ----- */
const BLOCKS = {
  hero: { name: 'Big picture with words', hint: 'A full-width picture with a heading, words and a button on it.' },
  text: { name: 'Text', hint: 'Paragraphs, headings, lists, links and pictures, written like a news post.' },
  image: { name: 'Picture', hint: 'One picture, with an optional caption and link.' },
  gallery: { name: 'Gallery', hint: 'A grid of pictures.' },
  media_text: { name: 'Picture beside words', hint: 'A picture on one side and words on the other.' },
  cards: { name: 'Cards', hint: 'Boxes with a picture, a title and a few words: good for links to other pages.' },
  button: { name: 'Button', hint: 'A button linking anywhere.' },
  quote: { name: 'Quote', hint: 'A big quote, from a customer or a review.' },
  spacer: { name: 'Space or line', hint: 'Some space between blocks, with an optional line.' },
};
const BG = [['none', 'No background'], ['cream', 'Cream'], ['white', 'White'], ['green', 'Green'], ['dark', 'Dark']];
let bState = null; // { kind: 'page'|'area', page?, area?, blocks }
const thumbOf = (file) => (file ? `/uploads/t-${file}` : '');

function fieldImg(key, file, label = 'Picture') {
  return `<div class="bf-img"><span class="bf-label">${label}</span>${file ? `<img src="${esc(thumbOf(file))}" alt="">` : '<span class="bf-noimg">No picture</span>'}
    <button type="button" class="btn small ghost" data-pick="${key}">${file ? 'Change' : 'Choose'}</button>${file ? `<button type="button" class="linkish small" data-unpick="${key}">Remove</button>` : ''}</div>`;
}
const fIn = (key, val, label, max, ph = '') => `<label class="bf">${label}<input data-k="${key}" maxlength="${max}" value="${esc(val ?? '')}" placeholder="${esc(ph)}"></label>`;
const fTa = (key, val, label, max, rows = 5, ph = '') => `<label class="bf">${label}<textarea data-k="${key}" maxlength="${max}" rows="${rows}" placeholder="${esc(ph)}">${esc(val ?? '')}</textarea></label>`;
const fSel = (key, val, label, opts) => `<label class="bf bf-sel">${label}<select data-k="${key}">${opts.map(([v, t]) => `<option value="${v}"${String(val) === String(v) ? ' selected' : ''}>${t}</option>`).join('')}</select></label>`;
const MD_HINT = '<p class="small muted bf-hint">Blank line = new paragraph. ## heading, - list, &gt; quote, **bold**, [words](https://link). <button type="button" class="linkish small" data-mdimg>Add a picture</button></p>';

function blockForm(b, i) {
  let f = '';
  switch (b.type) {
    case 'hero': f = fieldImg('image', b.image, 'Background picture') + fIn('heading', b.heading, 'Heading', 120) + fTa('text', b.text, 'Words', 600, 3)
      + `<div class="bf-row">${fIn('buttonText', b.buttonText, 'Button words', 40, 'e.g. Find a pub')}${fIn('buttonUrl', b.buttonUrl, 'Button link', 500, '/track/ or https://…')}</div>`
      + fSel('height', b.height || 'medium', 'Height', [['short', 'Short'], ['medium', 'Medium'], ['tall', 'Tall (most of the screen)']]); break;
    case 'text': f = fTa('md', b.md, 'Text', 20000, 8) + MD_HINT + fSel('align', b.align || 'left', 'Line up', [['left', 'Left'], ['center', 'Centre']]); break;
    case 'image': f = fieldImg('image', b.image) + fIn('caption', b.caption, 'Caption (optional)', 200) + `<div class="bf-row">${fSel('size', b.size || 'normal', 'Size', [['normal', 'Normal'], ['wide', 'Wide'], ['full', 'Edge to edge']])}${fIn('link', b.link, 'Link when tapped (optional)', 500)}</div>`; break;
    case 'gallery': f = `<div class="bf-gal">${(b.images || []).map((file, j) => `<span class="bf-gal-i"><img src="${esc(thumbOf(file))}" alt=""><button type="button" data-galdel="${j}" aria-label="Remove">×</button></span>`).join('')}</div>
      <button type="button" class="btn small ghost" data-galadd>Add pictures</button>` + fSel('columns', b.columns || 3, 'Pictures across', [[2, '2'], [3, '3'], [4, '4']]); break;
    case 'media_text': f = fieldImg('image', b.image) + fTa('md', b.md, 'Words', 5000, 6) + MD_HINT
      + `<div class="bf-row">${fSel('side', b.side || 'left', 'Picture on the', [['left', 'Left'], ['right', 'Right']])}${fIn('buttonText', b.buttonText, 'Button words (optional)', 40)}${fIn('buttonUrl', b.buttonUrl, 'Button link', 500)}</div>`; break;
    case 'cards': f = fIn('heading', b.heading, 'Heading above the cards (optional)', 120) + (b.items || []).map((it, j) => `<div class="bf-card" data-card="${j}">
        <div class="bf-card-top"><b>Card ${j + 1}</b><button type="button" class="linkish small" data-carddel="${j}">Remove card</button></div>
        ${fieldImg(`items.${j}.image`, it.image)}${fIn(`items.${j}.title`, it.title, 'Title', 80)}${fTa(`items.${j}.text`, it.text, 'Words', 300, 2)}${fIn(`items.${j}.url`, it.url, 'Link (optional)', 500)}</div>`).join('')
      + ((b.items || []).length < 8 ? '<button type="button" class="btn small ghost" data-cardadd>Add a card</button>' : ''); break;
    case 'button': f = `<div class="bf-row">${fIn('buttonText', b.buttonText, 'Button words', 40)}${fIn('buttonUrl', b.buttonUrl, 'Link', 500, '/track/ or https://…')}</div><div class="bf-row">${fSel('style', b.style || 'gold', 'Colour', [['gold', 'Gold'], ['green', 'Green'], ['outline', 'Outline']])}${fSel('align', b.align || 'left', 'Line up', [['left', 'Left'], ['center', 'Centre']])}</div>`; break;
    case 'quote': f = fTa('text', b.text, 'Quote', 500, 3) + fIn('who', b.who, 'Who said it (optional)', 80); break;
    case 'spacer': f = `<div class="bf-row">${fSel('size', b.size || 'medium', 'Space', [['small', 'Small'], ['medium', 'Medium'], ['large', 'Large']])}${fSel('line', b.line ? '1' : '', 'Line', [['', 'No line'], ['1', 'A thin line']])}</div>`; break;
  }
  const bg = b.type === 'hero' || b.type === 'spacer' ? '' : fSel('bg', b.bg || 'none', 'Background', BG);
  return `<div class="bblock" data-i="${i}">
    <div class="bblock-head"><b>${esc(BLOCKS[b.type].name)}</b>
      <span class="bblock-tools"><button type="button" data-mv="-1" aria-label="Move up" ${i === 0 ? 'disabled' : ''}>↑</button><button type="button" data-mv="1" aria-label="Move down" ${i === bState.blocks.length - 1 ? 'disabled' : ''}>↓</button>
      <button type="button" data-dup aria-label="Copy">Copy</button><button type="button" data-del aria-label="Delete">Delete</button></span></div>
    <div class="bblock-body">${f}${bg}</div></div>`;
}
function setPath(obj, path, val) {
  const ks = path.split('.');
  let o = obj;
  while (ks.length > 1) { const k = ks.shift(); o = o[/^\d+$/.test(k) ? +k : k]; }
  o[ks[0]] = val;
}
function drawBlocks() {
  const el = $('bb-blocks');
  el.innerHTML = bState.blocks.length ? bState.blocks.map(blockForm).join('') : '<p class="muted bb-empty">No blocks yet. Add one below.</p>';
}
function addBlockMenu() {
  return `<div class="bb-add"><p class="small"><b>Add a block</b></p><div class="bb-add-grid">${Object.entries(BLOCKS).map(([k, v]) => `<button type="button" class="bb-add-btn" data-add="${k}"><b>${esc(v.name)}</b><span>${esc(v.hint)}</span></button>`).join('')}</div></div>`;
}
const NEW_BLOCK = {
  hero: () => ({ type: 'hero', image: '', heading: '', text: '', buttonText: '', buttonUrl: '', height: 'medium' }),
  text: () => ({ type: 'text', md: '', align: 'left', bg: 'none' }),
  image: () => ({ type: 'image', image: '', caption: '', size: 'normal', link: '', bg: 'none' }),
  gallery: () => ({ type: 'gallery', images: [], columns: 3, bg: 'none' }),
  media_text: () => ({ type: 'media_text', image: '', md: '', side: 'left', buttonText: '', buttonUrl: '', bg: 'none' }),
  cards: () => ({ type: 'cards', heading: '', items: [{ image: '', title: '', text: '', url: '' }, { image: '', title: '', text: '', url: '' }, { image: '', title: '', text: '', url: '' }], bg: 'cream' }),
  button: () => ({ type: 'button', buttonText: '', buttonUrl: '', style: 'gold', align: 'left', bg: 'none' }),
  quote: () => ({ type: 'quote', text: '', who: '', bg: 'none' }),
  spacer: () => ({ type: 'spacer', size: 'medium', line: false }),
};
function openEditor(state) {
  bState = state;
  $('pb-list-view').classList.add('hidden');
  const v = $('pb-edit-view');
  v.classList.remove('hidden');
  const p = state.page;
  v.innerHTML = `<div class="card">
    <div class="md-head"><h2 style="margin:0">${state.kind === 'area' ? esc(state.label) : p.id ? 'Change page' : 'New page'}</h2><button type="button" class="linkish" id="bb-back">Back to Pages</button></div>
    ${state.kind === 'page' ? `<form id="bb-settings" class="bb-settings" novalidate>
      ${fIn('title', p.title, 'Page title', 120, 'e.g. About us')}
      <label class="bf">Address<span class="bb-slug"><span>craic.online/</span><input data-k="slug" maxlength="60" value="${esc(p.slug || '')}" placeholder="made from the title"></span></label>
      ${fTa('description', p.description, 'Short description (for Google and when shared)', 300, 2)}
      ${fieldImg('pageimage', p.image, 'Share picture (optional: the first picture on the page is used if empty)')}
      <div class="bb-checks"><label class="check"><input type="checkbox" data-k="inMenu" ${p.inMenu ? 'checked' : ''}> Show in the menu</label>
      <label class="check"><input type="checkbox" data-k="inFooter" ${p.inFooter ? 'checked' : ''}> Show in the footer</label></div>
    </form>` : `<p class="small muted">These blocks show on <a href="${esc(state.pageUrl)}" target="_blank" rel="noopener">${esc(state.pageUrl)}</a>. Save, then open the page to see them.</p>`}
  </div>
  <div id="bb-blocks" class="bb-blocks"></div>
  ${addBlockMenu()}
  <div class="bb-bar">
    <p class="msg hidden" id="bb-msg"></p>
    ${state.kind === 'page' ? `<span class="pill ${p.status === 'published' ? 'green' : 'grey'}" id="bb-status">${p.status === 'published' ? 'Published' : 'Draft'}</span>
      <button type="button" class="btn ghost" data-save="draft">${p.status === 'published' ? 'Save and hide (draft)' : 'Save draft'}</button>
      <button type="button" class="btn green" data-save="published">${p.status === 'published' ? 'Save' : 'Publish'}</button>
      <a class="btn ghost ${p.id ? '' : 'hidden'}" id="bb-view" href="/${esc(p.slug || '')}" target="_blank" rel="noopener">Open the page</a>`
    : `<button type="button" class="btn green" data-save="area">Save</button><a class="btn ghost" href="${esc(state.pageUrl)}" target="_blank" rel="noopener">Open the page</a>`}
  </div>`;
  drawBlocks();
  window.scrollTo(0, 0);
}
function readSettings() {
  const f = $('bb-settings');
  const val = (k) => f.querySelector(`[data-k="${k}"]`);
  return { title: val('title').value, slug: val('slug').value.trim(), description: val('description').value, inMenu: val('inMenu').checked, inFooter: val('inFooter').checked };
}
async function saveBuilder(mode) {
  const msg = $('bb-msg');
  try {
    if (bState.kind === 'area') {
      const r = await api(`admin/pages/area/${bState.area}`, { method: 'POST', body: { blocks: bState.blocks } });
      bState.blocks = r.blocks; drawBlocks();
      return showMsg(msg, 'Saved. It\'s on the page now.', true);
    }
    const body = { ...bState.page, ...readSettings(), image: bState.page.image || '', status: mode, blocks: bState.blocks };
    const r = await api('admin/pages', { method: 'POST', body });
    const keep = window.scrollY;
    openEditor({ kind: 'page', page: r.page, blocks: r.page.blocks });
    bState.blocks = r.page.blocks; drawBlocks();
    window.scrollTo(0, keep);
    showMsg($('bb-msg'), mode === 'published' ? `Published at ${r.page.url}` : 'Saved as a draft. Only admins and editors can see it.', true);
  } catch (err) { showMsg(msg, err.message); }
}
async function loadBuilder() {
  $('pb-edit-view').classList.add('hidden');
  $('pb-list-view').classList.remove('hidden');
  let d;
  try { d = await api('admin/pages'); } catch (err) { $('bp-pages').innerHTML = `<p class="msg err">${esc(err.message)}</p>`; return; }
  $('bp-pages').innerHTML = d.pages.length ? `<div class="table-wrap"><table class="admin-table"><thead><tr><th>Page</th><th>Status</th><th>Shows in</th><th></th></tr></thead><tbody>${d.pages.map((p) => `<tr>
      <td><b>${esc(p.title)}</b><div class="small muted">craic.online/${esc(p.slug)} · changed ${day(p.updated)}</div></td>
      <td>${p.status === 'published' ? '<span class="pill green">Published</span>' : '<span class="pill grey">Draft</span>'}</td>
      <td class="small">${[p.inMenu && 'Menu', p.inFooter && 'Footer'].filter(Boolean).join(', ') || '<span class="muted">Link only</span>'}</td>
      <td style="white-space:nowrap"><button class="linkish small" data-pedit="${p.id}">Change</button> · <a class="small" href="/${esc(p.slug)}" target="_blank" rel="noopener">Open</a> · <button class="linkish small" data-pdel="${p.id}" data-title="${esc(p.title)}">Delete</button></td></tr>`).join('')}</tbody></table></div>`
    : '<p class="muted">No pages yet. Press "New page" to make one.</p>';
  $('bp-areas').innerHTML = d.areas.map((a) => `<div class="bp-area"><div><b>${esc(a.label)}</b><div class="small muted">${a.blocks ? `${a.blocks} block${a.blocks === 1 ? '' : 's'}${a.updated ? ', changed ' + day(a.updated) : ''}` : 'Empty'}</div></div>
    <button type="button" class="btn small ${a.blocks ? 'ghost' : 'green'}" data-aedit="${esc(a.area)}" data-page="${esc(a.page)}" data-label="${esc(a.label)}">${a.blocks ? 'Change' : 'Add blocks'}</button></div>`).join('');
}
function wireBuilder() {
  $('bp-new').onclick = () => openEditor({ kind: 'page', page: { title: '', slug: '', description: '', image: '', status: 'draft', inMenu: false, inFooter: false }, blocks: [NEW_BLOCK.hero(), NEW_BLOCK.text()] });
  $('tab-builder').addEventListener('click', async (e) => {
    const t = e.target;
    if (t.closest('#bb-back')) { if (confirm('Go back? Anything you haven\'t saved will be lost.')) loadBuilder(); return; }
    const pe = t.closest('[data-pedit]');
    if (pe) { const { page } = await api(`admin/pages/${pe.dataset.pedit}`); openEditor({ kind: 'page', page, blocks: page.blocks }); bState.blocks = page.blocks; drawBlocks(); return; }
    const pd = t.closest('[data-pdel]');
    if (pd) { if (confirm(`Delete the page "${pd.dataset.title}"? Its address will stop working.`)) { await api(`admin/pages/${pd.dataset.pdel}`, { method: 'DELETE' }); loadBuilder(); } return; }
    const ae = t.closest('[data-aedit]');
    if (ae) { const d = await api(`admin/pages/area/${ae.dataset.aedit}`); openEditor({ kind: 'area', area: d.area, label: d.label, pageUrl: d.page, blocks: d.blocks }); bState.blocks = d.blocks; drawBlocks(); return; }
    const add = t.closest('[data-add]');
    if (add) { bState.blocks.push(NEW_BLOCK[add.dataset.add]()); drawBlocks(); $('bb-blocks').lastElementChild.scrollIntoView({ behavior: 'smooth', block: 'center' }); return; }
    const sv = t.closest('[data-save]');
    if (sv) { saveBuilder(sv.dataset.save); return; }
    // the page's share picture
    if (t.closest('#bb-settings [data-pick="pageimage"]')) { const [m] = await pickMedia(); if (m) { Object.assign(bState.page, readSettings(), { image: m.file }); redrawSettings(); } return; }
    if (t.closest('#bb-settings [data-unpick="pageimage"]')) { Object.assign(bState.page, readSettings(), { image: '' }); redrawSettings(); return; }
    const blockEl = t.closest('.bblock');
    if (!blockEl) return;
    const i = +blockEl.dataset.i;
    const b = bState.blocks[i];
    const mv = t.closest('[data-mv]');
    if (mv) { const j = i + +mv.dataset.mv; [bState.blocks[i], bState.blocks[j]] = [bState.blocks[j], bState.blocks[i]]; drawBlocks(); return; }
    if (t.closest('[data-dup]')) { bState.blocks.splice(i + 1, 0, structuredClone(b)); drawBlocks(); return; }
    if (t.closest('[data-del]')) { if (confirm(`Delete this ${BLOCKS[b.type].name.toLowerCase()} block?`)) { bState.blocks.splice(i, 1); drawBlocks(); } return; }
    const pk = t.closest('[data-pick]');
    if (pk) { const [m] = await pickMedia(); if (m) { setPath(b, pk.dataset.pick, m.file); drawBlocks(); } return; }
    const up = t.closest('[data-unpick]');
    if (up) { setPath(b, up.dataset.unpick, ''); drawBlocks(); return; }
    if (t.closest('[data-galadd]')) { const ms = await pickMedia({ multiple: true }); b.images = [...(b.images || []), ...ms.map((m) => m.file)].slice(0, 30); drawBlocks(); return; }
    const gd = t.closest('[data-galdel]');
    if (gd) { b.images.splice(+gd.dataset.galdel, 1); drawBlocks(); return; }
    if (t.closest('[data-cardadd]')) { b.items.push({ image: '', title: '', text: '', url: '' }); drawBlocks(); return; }
    const cd = t.closest('[data-carddel]');
    if (cd) { b.items.splice(+cd.dataset.carddel, 1); drawBlocks(); return; }
    if (t.closest('[data-mdimg]')) {
      const ms = await pickMedia({ multiple: true });
      if (!ms.length) return;
      b.md = (b.md ? b.md.replace(/\n*$/, '\n\n') : '') + ms.map((m) => `![${(m.alt || '').replace(/[[\]\n]/g, ' ')}](${m.url})`).join('\n\n');
      drawBlocks();
    }
  });
  // typing in a block's fields updates the block straight away
  $('tab-builder').addEventListener('input', (e) => {
    const k = e.target.dataset?.k;
    const blockEl = e.target.closest('.bblock');
    if (!k || !blockEl) return;
    const b = bState.blocks[+blockEl.dataset.i];
    let v = e.target.value;
    if (k === 'columns') v = +v;
    if (k === 'line') v = v === '1';
    setPath(b, k, v);
  });
  $('tab-builder').addEventListener('change', (e) => { if (e.target.tagName === 'SELECT') e.target.dispatchEvent(new Event('input', { bubbles: true })); });
}
function redrawSettings() {
  const keepBlocks = bState.blocks;
  openEditor({ ...bState, page: bState.page });
  bState.blocks = keepBlocks;
  drawBlocks();
}

/* ----- Dashboard: today's numbers, getting set up, quick actions and recent changes ----- */
const ago = (t) => {
  const s = Math.max(0, Date.now() / 1000 - t);
  if (s < 60) return 'just now';
  if (s < 3600) return `${Math.floor(s / 60)} min ago`;
  if (s < 86400) return `${Math.floor(s / 3600)} h ago`;
  if (s < 7 * 86400) return `${Math.floor(s / 86400)} d ago`;
  return day(t);
};
const ACTION_WORDS = {
  'site-settings': 'changed the site settings', 'role-changed': 'changed someone\'s role', 'signup': 'signed up',
  'section-saved': 'changed a page section', 'media-uploaded': 'uploaded a picture', 'media-deleted': 'deleted a picture', 'site-paid': 'paid for a pub website',
  'site-created': 'made a pub website', 'site-saved': 'changed a pub website', 'site-cancelled': 'cancelled a pub website',
  'payments-connected': 'connected card payments', 'payments-disconnected': 'disconnected card payments', 'seo-page-saved': 'changed a page\'s SEO',
  'seo-verification-saved': 'saved the Google code', 'page-text-edited': 'changed page wording', 'pub-claimed': 'claimed a pub',
  'pub-reported': 'reported a pub', 'photo-added': 'added a pub photo', 'news-deleted': 'deleted a news post', 'page-deleted': 'deleted a page',
  'page-published': 'published a page', 'page-saved': 'saved a draft page', 'news-published': 'published a news post', 'news-saved': 'saved a news draft',
};
const actionText = (a) => ACTION_WORDS[a] || a.replace(/-/g, ' ');

function spark(points) {
  const w = 120, h = 34, max = Math.max(1, ...points.map((p) => p.n));
  const xy = points.map((p, i) => `${(i / Math.max(1, points.length - 1)) * w},${h - 3 - (p.n / max) * (h - 6)}`).join(' ');
  return `<svg class="dash-spark" viewBox="0 0 ${w} ${h}" preserveAspectRatio="none" aria-hidden="true"><polyline points="0,${h} ${xy} ${w},${h}" class="fill"/><polyline points="${xy}" class="line"/></svg>`;
}

async function loadHome() {
  const el = $('tab-home');
  let d;
  try { d = await api('admin/overview'); } catch (err) { el.innerHTML = `<p class="msg err card">${esc(err.message)}</p>`; return; }
  const n = d.numbers;
  const hour = new Date().getHours();
  const hello = hour < 12 ? 'Good morning' : hour < 18 ? 'Good afternoon' : 'Good evening';
  const done = d.checklist.filter((c) => c.done && !c.warn).length;
  const needs = n.reports + n.claims;
  const money = (v) => '£' + v.toLocaleString('en-GB', { minimumFractionDigits: v % 1 ? 2 : 0 });
  el.innerHTML = `
    <p class="dash-hello">${hello}, ${esc(u.name.split(' ')[0])}.</p>
    <div class="dash-stats">
      <a class="dash-stat" href="#analytics"><span class="dash-label">Visitors today</span><b>${n.visitorsToday.toLocaleString('en-GB')}</b>
        <span class="dash-sub">${n.visitorsWeek.toLocaleString('en-GB')} in the last 7 days</span>${spark(d.visits)}</a>
      <a class="dash-stat" href="#users"><span class="dash-label">New sign-ups this week</span><b>${n.signupsWeek.toLocaleString('en-GB')}</b>
        <span class="dash-sub">${n.users.toLocaleString('en-GB')} people altogether</span></a>
      <a class="dash-stat" href="#sites"><span class="dash-label">Paying pubs</span><b>${n.paying}</b>
        <span class="dash-sub">${money(n.monthly)} a month · ${n.sitesLive} website${n.sitesLive === 1 ? '' : 's'} live</span></a>
      <a class="dash-stat${needs ? ' attn' : ''}" href="${n.reports ? '#reports' : '#pubs'}"><span class="dash-label">Waiting for you</span><b>${needs}</b>
        <span class="dash-sub">${n.reports} pub report${n.reports === 1 ? '' : 's'} · ${n.claims} claim${n.claims === 1 ? '' : 's'} to check</span></a>
    </div>
    <div class="dash-cols">
      <section class="card dash-setup"><div class="dash-head"><h2>Getting set up</h2><span class="small muted">${done} of ${d.checklist.length} done</span></div>
        <div class="dash-bar" role="progressbar" aria-valuemin="0" aria-valuemax="${d.checklist.length}" aria-valuenow="${done}"><span style="width:${Math.round(done / d.checklist.length * 100)}%"></span></div>
        <ul class="dash-check">${d.checklist.map((c) => `<li class="${c.done ? (c.warn ? 'warn' : 'done') : ''}">
          <span class="tick" aria-hidden="true">${c.done && !c.warn ? '<svg><use href="/img/icons.svg#check"/></svg>' : ''}</span>
          <a href="${esc(c.link)}">${esc(c.label)}</a><span class="visually-hidden">${c.done ? (c.warn ? ': nearly done' : ': done') : ': not done yet'}</span></li>`).join('')}</ul></section>
      <div class="dash-side">
        <section class="card"><h2>Quick actions</h2>
          <div class="dash-actions">
            <a href="#news" data-go="news">Write a news post</a>
            <a href="#builder">Make a page</a>
            <a href="#media">Upload pictures</a>
            <a href="#sites">Make a pub website</a>
            <a href="#emails">Send an email</a>
            <a href="#settings">Announcement bar</a>
          </div></section>
        <section class="card"><div class="dash-head"><h2>Recent changes</h2><a class="small" href="#audit">See all</a></div>
          ${d.recent.length ? `<ul class="dash-feed">${d.recent.map((r) => `<li><span><b>${esc(r.who || 'The site')}</b> ${esc(actionText(r.action))}${r.target ? ` <span class="muted">· ${esc(r.target)}</span>` : ''}</span><time class="small muted">${ago(r.at)}</time></li>`).join('')}</ul>` : '<p class="small muted">Nothing yet.</p>'}
        </section>
      </div>
    </div>`;
}

/* ----- Settings -> Your site: the announcement bar and social links ----- */
async function loadSiteSettings() {
  const el = $('st-site');
  let d;
  try { d = await api('admin/site'); } catch (err) { el.innerHTML = `<p class="msg err">${esc(err.message)}</p>`; return; }
  const a = d.announce;
  el.innerHTML = `<form id="ss-form" novalidate>
    <div class="ss-cols">
      <fieldset class="ss-block"><legend>Announcement bar</legend>
        <p class="small muted">A thin strip across the top of every page. Good for a big match, a new feature or an offer. Visitors can close it.</p>
        <label class="switch"><input type="checkbox" id="ss-on"${a.on ? ' checked' : ''}><span>Show it on the site</span></label>
        <label for="ss-text">What it says</label>
        <input id="ss-text" maxlength="160" value="${esc(a.text)}" placeholder="All-Ireland final on Sunday: find a pub showing it">
        <div class="ss-row">
          <div><label for="ss-link">Link (optional)</label><input id="ss-link" value="${esc(a.link)}" placeholder="/track/ or https://..."></div>
          <div><label for="ss-ltext">Link wording</label><input id="ss-ltext" maxlength="30" value="${esc(a.linkText)}" placeholder="Find a pub"></div>
          <div><label for="ss-until">Stop showing after</label><input id="ss-until" type="date" value="${esc(a.until)}"></div>
        </div>
        <p class="small muted">How it looks:</p>
        <div class="announce ss-preview" id="ss-preview"></div>
      </fieldset>
      <fieldset class="ss-block"><legend>Social links</legend>
        <p class="small muted">Shown as buttons in the footer of every page, and told to Google so it knows these accounts are yours. Leave any blank.</p>
        ${Object.entries(d.networks).map(([k, name]) => `<label for="ss-${k}">${esc(name)}</label>
          <input id="ss-${k}" data-social="${k}" inputmode="url" value="${esc(d.social[k] || '')}" placeholder="https://${k === 'x' ? 'x' : k}.com/craiconline">`).join('')}
      </fieldset>
    </div>
    <div class="form-actions"><button class="btn green" type="submit">Save</button><p class="msg hidden" id="ss-msg" role="status"></p></div>
  </form>`;
  const preview = () => {
    const t = $('ss-text').value.trim() || 'Your announcement goes here';
    const l = $('ss-link').value.trim();
    $('ss-preview').innerHTML = `<span>${esc(t)}</span>${l ? ` <a href="#" tabindex="-1">${esc($('ss-ltext').value.trim() || 'Find out more')}</a>` : ''}`;
    $('ss-preview').classList.toggle('off', !$('ss-on').checked);
  };
  preview();
  for (const id of ['ss-text', 'ss-link', 'ss-ltext', 'ss-on']) $(id).addEventListener('input', preview);
  $('ss-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = e.submitter || $('ss-form').querySelector('button');
    btn.disabled = true;
    try {
      const social = {};
      $('ss-form').querySelectorAll('[data-social]').forEach((i) => { social[i.dataset.social] = i.value.trim(); });
      const r = await api('admin/site', { method: 'POST', body: {
        announce: { on: $('ss-on').checked, text: $('ss-text').value, link: $('ss-link').value, linkText: $('ss-ltext').value, until: $('ss-until').value },
        social,
      } });
      for (const [k, v] of Object.entries(r.social)) { const i = $('ss-' + k); if (i) i.value = v; }
      showMsg($('ss-msg'), 'Saved. It shows on the site within two minutes.', true);
    } catch (err) { showMsg($('ss-msg'), err.message); }
    btn.disabled = false;
  });
}
