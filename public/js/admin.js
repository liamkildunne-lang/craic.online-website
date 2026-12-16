// Admin page: who has signed up (with their marketing choice), and the audit log.
import { api, me, esc, showMsg } from '/js/common.js';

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
} else if (!u.admin) {
  $('gate').innerHTML = '<p>Only the admin account can see this page.</p>';
} else {
  $('gate').remove();
  $('admin').classList.remove('hidden');
  $('admin-menu').classList.remove('hidden');
  start();
}

function start() {
  const tabs = document.querySelectorAll('#admin-menu [data-tab]');
  // The section you're in shows in the heading and on the menu button; picking one closes the menu.
  const where = (t) => {
    const name = t.firstChild.textContent.trim();
    $('admin-title').textContent = name;
    $('admin-where').textContent = name;
    document.title = `${name} · Admin · Craic Online`;
  };
  where(tabs[0]);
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
      if (t.dataset.tab === 'analytics') loadAnalytics();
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
  $('n-new').onclick = () => editPost(null);
  $('n-cancel').onclick = () => $('n-form').classList.add('hidden');
  $('n-form').onsubmit = async (e) => {
    e.preventDefault();
    const f = e.target.elements;
    const btn = e.target.querySelector('[type=submit]');
    btn.disabled = true;
    try {
      let { post } = await api('admin/news', { method: 'POST', body: { id: +f.id.value || 0, title: f.elements.title.value, summary: f.summary.value, body: f.body.value, published: f.published.checked } });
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
    f.outreach.innerHTML = '<option value="">Status: any</option><option value="none">Not contacted</option><option value="any">Contacted (any)</option>' + Object.entries(d.outreach).map(([k, v]) => `<option value="${k}">${esc(v)}</option>`).join('');
  }
  const st = d.stats;
  const tile = (n, label, set) => `<button type="button" class="pb-tile" data-set='${JSON.stringify(set)}'><b>${n.toLocaleString('en-GB')}</b><span>${label}</span></button>`;
  $('pb-stats').innerHTML = tile(st.all, 'pubs', {}) + tile(st.noWebsite, 'no website', { website: 'no' }) + tile(st.email, 'with an email', { email: 'yes' })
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
    <td><a href="/track/?pub=${encodeURIComponent(p.id)}" target="_blank" rel="noopener"><b>${esc(p.name)}</b></a>${p.hidden ? ' <span class="pill gold">Off the map</span>' : ''}
      <div class="small muted">${esc([p.town, p.area, p.country].filter((x, i, a) => x && a.indexOf(x) === i).join(', '))}</div>
      ${p.ratings ? `<div class="small muted">${p.ratings} rating${p.ratings === 1 ? '' : 's'}</div>` : ''}</td>
    <td class="small">${email}${owners}${p.phone ? `<div><a href="tel:${esc(p.phone.replace(/[^0-9+]/g, ''))}">${esc(p.phone)}</a></div>` : ''}
      ${p.facebook ? `<a href="${esc(p.facebook)}" target="_blank" rel="noopener">Facebook</a> ` : ''}${p.instagram ? `<a href="${esc(p.instagram)}" target="_blank" rel="noopener">Instagram</a>` : ''}
      ${!email && !owners && !p.phone && !p.facebook ? '<span class="muted">Nothing yet</span>' : ''}
      <div><button class="linkish small" type="button" data-edit-pub="${esc(p.id)}">Change details</button></div></td>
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
function wirePubs() {
  const f = $('pb-filter');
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
  el.innerHTML = `<div class="st-grid">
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
