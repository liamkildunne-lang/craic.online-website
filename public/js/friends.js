// Friends: your add-me link, requests, your friends, and what they've been up to.
import { api, me, esc, avatarHtml, showMsg } from '/js/common.js';
import { wireQrButton, rememberInvite, forgetInvite } from '/js/friend-qr.js';

const $ = (id) => document.getElementById(id);
const gate = $('gate');
const dash = $('dash');
const params = new URLSearchParams(location.search);
const addCode = params.get('add');
let me_ = null;
const day = (d) => new Date(d + 'T12:00').toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short' });

function feedItem(x) {
  const who = `<a href="/passport/?u=${x.who.id}">${esc(x.who.name)}</a>`;
  if (x.type === 'visit') return `${who} was at <a href="/track/?pub=${encodeURIComponent(x.pubId)}">${esc(x.pub)}</a>${x.town ? `, ${esc(x.town)}` : ''}`;
  const what = x.pubId ? `<a href="/track/?pub=${encodeURIComponent(x.pubId)}">${esc(x.title)}</a>` : esc(x.title);
  const where = [x.venue, x.city].filter(Boolean).join(', ');
  return `${who} ${x.type === 'going' ? 'is going to' : 'went to'} ${what}${where ? ` at ${esc(where)}` : ''}`;
}

async function draw() {
  const d = await api('friends');
  dash.innerHTML = `
    <section class="pp-head"><div><div class="eyebrow">Craic Track</div><h1>Friends</h1>
      <p class="muted">Friends see each other's <a href="/passport/">pub passports</a>, the pubs they've been to lately and the gigs they're going to. Nobody else does.</p></div></section>

    ${d.incoming.length ? `<section class="card pp-block"><h2>Want to be your friend</h2><ul class="fr-list">${d.incoming.map((f) => `
      <li>${avatarHtml(f)}<div class="fr-name"><b>${esc(f.name)}</b>${f.town ? `<div class="muted small">${esc(f.town)}</div>` : ''}</div>
      <button class="btn green small" data-accept="${f.id}">Yes</button><button class="btn ghost small" data-remove="${f.id}">No</button><button class="linkish small" data-block="${f.id}" data-name="${esc(f.name)}">Block</button></li>`).join('')}</ul>
      <p class="muted small">Only say yes to people you know. If you say no, they aren't told.</p></section>` : ''}

    <section class="card pp-block">
      <h2>Add a friend</h2>
      <p>With them now? Show your QR code and they can scan it with their phone's camera.</p>
      <button class="btn green" type="button" id="fr-qr">Show my QR code</button>
      <p style="margin-top:16px">Or send your link to people you know. Opening it sends you a request, and nobody is your friend until you say yes.</p>
      <div class="fr-link"><input id="fr-link" readonly value="${esc(d.link)}" aria-label="Your friend link"><button class="btn small" id="fr-copy">Copy</button></div>
      <p class="small muted" style="margin:6px 0 0">Shared it somewhere you shouldn't have? <button class="linkish" id="fr-reset">Get a new link</button> and the old link and QR code stop working.</p>
      ${me_ && !me_.verified ? '<p class="small muted">Confirm your email address to send friend requests.</p>' : `<form id="fr-email" class="fr-link" novalidate><input type="email" name="email" placeholder="Or their email address" aria-label="Their email address" required><button class="btn green small">Send request</button></form>`}
      <p id="fr-msg" class="msg hidden"></p>
      ${d.outgoing.length ? `<p class="muted small">Waiting for: ${d.outgoing.map((f) => `${esc(f.name)} <button class="linkish" data-remove="${f.id}">cancel</button>`).join(', ')}</p>` : ''}
    </section>

    <section class="card pp-block">
      <h2>Your friends</h2>
      ${d.friends.length ? `<ul class="fr-list">${d.friends.map((f) => `
        <li>${avatarHtml(f)}<div class="fr-name"><b>${esc(f.name)}</b>${f.town ? `<div class="muted small">${esc(f.town)}</div>` : ''}</div>
        <a class="btn small" href="/passport/?u=${f.id}">Passport</a><button class="linkish small" data-remove="${f.id}" data-name="${esc(f.name)}">Remove</button><button class="linkish small" data-block="${f.id}" data-name="${esc(f.name)}">Block</button></li>`).join('')}</ul>`
        : '<p class="muted">No friends on here yet. Send someone your link.</p>'}
    </section>

    <section class="card pp-block">
      <h2>Lately</h2>
      ${d.feed.length ? `<ul class="pp-list">${d.feed.map((x) => `<li><div class="pp-date">${esc(day(x.day))}</div><div>${feedItem(x)}</div></li>`).join('')}</ul>`
        : '<p class="muted">When your friends visit Irish pubs or say they\'re going to a gig, it shows here.</p>'}
    </section>

    ${d.blocked.length ? `<section class="card pp-block"><h2>Blocked</h2><p class="muted small">They can't send you friend requests, and they aren't told.</p><ul class="fr-list">${d.blocked.map((f) => `
      <li>${avatarHtml(f)}<div class="fr-name"><b>${esc(f.name)}</b></div><button class="btn small" data-unblock="${f.id}">Unblock</button></li>`).join('')}</ul></section>` : ''}`;
  gate.classList.add('hidden');
  dash.classList.remove('hidden');

  wireQrButton($('fr-qr'), () => me_);
  $('fr-copy').onclick = async () => {
    try { await navigator.clipboard.writeText(d.link); $('fr-copy').textContent = 'Copied'; } catch { $('fr-link').select(); }
  };
  $('fr-reset').onclick = async () => {
    if (!confirm('Get a new friend link? Your old link and QR code will stop working. Friends you already have stay your friends.')) return;
    try { await api('friends/reset-link', { method: 'POST' }); await draw(); } catch (err) { alert(err.message); }
  };
  if ($('fr-email')) $('fr-email').onsubmit = async (e) => {
    e.preventDefault();
    const email = e.target.email.value.trim();
    try {
      await api('friends', { method: 'POST', body: { email } });
      e.target.reset();
      showMsg($('fr-msg'), 'Done. If they have a Craic Track account, they\'ll get your request. If not, send them your link.', true);
    } catch (err) { showMsg($('fr-msg'), err.message); }
  };
}

dash.addEventListener('click', async (e) => {
  const acc = e.target.closest('[data-accept]');
  const rem = e.target.closest('[data-remove]');
  const blk = e.target.closest('[data-block]');
  const unb = e.target.closest('[data-unblock]');
  try {
    if (blk) {
      if (!confirm(`Block ${blk.dataset.name}? You won't be friends, and they won't be able to send you requests. They aren't told.`)) return;
      await api(`friends/${blk.dataset.block}/block`, { method: 'POST' });
    } else if (unb) await api(`friends/${unb.dataset.unblock}/block`, { method: 'DELETE' });
    else if (acc) await api(`friends/${acc.dataset.accept}/accept`, { method: 'POST' });
    else if (rem) {
      if (rem.dataset.name && !confirm(`Stop being friends with ${rem.dataset.name}?`)) return;
      await api(`friends/${rem.dataset.remove}`, { method: 'DELETE' });
    } else return;
    await draw();
  } catch (err) { alert(err.message); }
});

/** Opened someone's add-me link: show who it is and ask. */
async function offer() {
  let w;
  try { w = await api('friends/code/' + encodeURIComponent(addCode)); } catch (err) {
    if (err.status === 404) forgetInvite();
    return `<section class="card pp-block"><p class="msg err">${esc(err.message)}</p></section>`;
  }
  if (w.self || w.friends) forgetInvite();
  if (w.self) return '<section class="card pp-block"><p>This is your own friend link. Send it to your friends.</p></section>';
  if (w.friends) return `<section class="card pp-block"><p>You and ${esc(w.user.name)} are already friends. <a href="/passport/?u=${w.user.id}">See their passport</a>.</p></section>`;
  return `<section class="card pp-block fr-offer">${avatarHtml(w.user, 'lg')}<div><h2>Be friends with ${esc(w.user.name)}?</h2>
    <p class="muted">You'll see each other's pub passports, the pubs you've been to lately and the gigs you're going to. ${esc(w.user.name)} has to say yes too. Only do this if you know them.</p>
    ${me_.verified ? `<button class="btn green" id="fr-yes">Yes, add ${esc(w.user.name)}</button>` : `<p><b>Confirm your email first.</b> Tap the link we emailed you, then come back to <a href="/account/">your account</a> to finish adding ${esc(w.user.name)}.</p>`} <a class="btn ghost" id="fr-no" href="/friends/">Not now</a><p id="fr-offer-msg" class="msg hidden"></p></div></section>`;
}

(async () => {
  const u = await me();
  me_ = u;
  if (addCode && !u?.verified) rememberInvite(addCode); // they may have to sign up and confirm their email first
  if (!u) {
    const next = '/friends/' + (addCode ? '?add=' + encodeURIComponent(addCode) : '');
    gate.innerHTML = `<div class="card"><h1>Friends</h1><p>${addCode ? 'Someone wants to be your friend on Craic Track. Sign in or make an account to say yes.' : 'See where your friends have been, the gigs they\'re going to and their pub passports.'}</p>
      <p><a class="btn green" href="/account/?next=${encodeURIComponent(next)}">Sign in or create an account</a></p></div>`;
    return;
  }
  try {
    if (addCode) {
      gate.innerHTML = await offer();
      $('fr-no')?.addEventListener('click', forgetInvite);
      $('fr-yes')?.addEventListener('click', async () => {
        try {
          const r = await api('friends', { method: 'POST', body: { code: addCode } });
          forgetInvite();
          history.replaceState(null, '', '/friends/');
          gate.innerHTML = '';
          await draw();
          dash.insertAdjacentHTML('afterbegin', `<p class="msg ok">${r.result === 'accepted' ? `You and ${esc(r.name)} are now friends.` : `Request sent. Once ${esc(r.name)} says yes, you're friends.`}</p>`);
        } catch (err) { showMsg($('fr-offer-msg'), err.message); }
      });
      return;
    }
    await draw();
  } catch (err) {
    gate.innerHTML = `<div class="card"><p class="msg err">${esc(err.message)}</p></div>`;
  }
})();
