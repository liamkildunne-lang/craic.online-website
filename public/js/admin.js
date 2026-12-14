// Admin page: who has signed up (with their marketing choice), and the audit log.
import { api, me, esc } from '/js/common.js';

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
    });
  }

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

  /* ----- audit log ----- */
  const LABEL = {
    signup: 'Signed up', login: 'Signed in', 'login-failed': 'Sign-in failed', logout: 'Signed out',
    'marketing-opt-in': 'Said yes to emails', 'marketing-opt-out': 'Stopped emails',
    'page-text-edited': 'Changed page wording', 'page-text-reset': 'Put page wording back', 'users-exported': 'Downloaded sign-ups',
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
