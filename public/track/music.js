// The music page on Craic Track: tour gigs, gigs in the pubs and weekly sessions in one list by date, and a page for each band.
import { api, esc } from '/js/common.js';

const WHEN = [['tonight', 'Tonight'], ['weekend', 'This weekend'], ['month', 'This month'], ['all', 'All dates']];
const LABEL = { tour: 'On tour', pub: 'In the pub', weekly: 'Every week' };
const ART = new Set(['trad', 'ballads', 'folkpop', 'rock', 'punk', 'country', 'show', 'alt', 'session', 'music', 'dj']);
const NEAR_KM = 60;
const PAGE = 60;
const norm = (s) => s.toLowerCase().replace(/[^a-z0-9]+/g, '');
export const bandSlug = (s) => s.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/&/g, ' and ').replace(/['’]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');

// x: what app.js shares (state, icon, km, today, inDays, timeLabel, monthLabel, shortDay, dayLabel, ticketLinks, goingHtml, loadGoing,
// pubNear, locateMe, gigForm, fixGig, toast, drawn).
export function musicPage(x) {
  const { state, icon, km } = x;
  const v = { when: null, where: null, style: 'all', q: '', limit: PAGE, asked: false };
  try { v.where = localStorage.getItem('craic-music-where'); } catch { /* private mode */ }

  async function load() {
    await x.loadGoing();
    if (!state.music) state.music = await api('music');
    if (v.asked) return;
    v.asked = true;
    // Already said yes to sharing their location, and hasn't picked a place: start with what's near.
    if (!v.where || v.where === 'near') {
      const p = await navigator.permissions?.query({ name: 'geolocation' }).catch(() => null);
      if (p?.state === 'granted' && !state.here) await x.locateMe(true).catch(() => {});
      v.where = p?.state === 'granted' && state.here ? 'near' : null;
    }
    const known = ['all', 'near', 'GB', 'IE', 'world', ...state.music.places.map((p) => p.key)];
    if (!known.includes(v.where)) v.where = 'all';
  }

  /* ---------- the list ---------- */
  const place = (k) => state.music.places.find((p) => p.key === k);
  const placeName = (k) => { const p = place(k); return p ? (p.kind === 'county' ? `Co. ${p.name}` : p.name) : { all: 'the UK and Ireland', near: 'your area', GB: 'the UK', IE: 'the Republic of Ireland', world: 'the rest of the world' }[k]; };

  function items() {
    const m = state.music;
    const at = (id) => { const p = state.byId.get(id); return p && !state.hidden.has(id) ? p : null; };
    const words = (keys) => (keys || []).map((k) => (k.startsWith('co-') ? `co county ${place(k)?.name}` : place(k)?.name)).join(' ');
    const out = m.events.map((e) => ({ type: 'tour', date: e.date, time: e.time, style: e.style, country: e.country, in: e.in, lat: e.lat, lon: e.lon, e, text: `${e.act} ${e.title} ${e.venue} ${e.city} ${words(e.in)}` }));
    for (const e of m.pubs) {
      const p = at(e.pubId);
      if (p) out.push({ type: 'pub', date: e.day, time: e.time, style: e.kind, country: e.country, in: e.in, lat: p.lat, lon: p.lon, e, p, text: `${e.title} ${p.name} ${p.town} ${words(e.in)}` });
    }
    // A weekly night goes on its next date, once.
    const dow = (new Date(x.today() + 'T12:00:00').getDay() + 6) % 7;
    for (const e of m.weekly) {
      const p = at(e.pubId);
      if (p) out.push({ type: 'weekly', date: x.inDays((e.dow - dow + 7) % 7), time: e.time, style: e.kind, country: e.country, in: e.in, lat: p.lat, lon: p.lon, e, p, text: `${e.title} ${p.name} ${p.town} ${words(e.in)} trad session` });
    }
    return out.sort((a, b) => a.date.localeCompare(b.date) || (a.time || '99').localeCompare(b.time || '99'));
  }
  // A pub with the same thing on several nights takes one card in the longer lists, on the next of them.
  function folded(list) {
    const first = new Map(), out = [];
    for (const i of list) {
      const k = i.type === 'weekly' ? `${i.p.id}|${i.e.kind}|${i.e.title}` : null;
      if (k && first.has(k)) { const f = first.get(k); f.nights = [...(f.nights || [f.e]), i.e]; continue; }
      const c = k ? { ...i } : i;
      if (k) first.set(k, c);
      out.push(c);
    }
    return out;
  }
  const nights = (es) => (es.length === 7 ? 'Every night' : `Every ${es.map((e) => e.dow).sort((a, b) => a - b).map((d) => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'][d]).join(', ').replace(/, (\w+)$/, ' and $1')}`);
  const inPlace = (i, k) => (k === 'all' ? i.country !== '' : k === 'world' ? i.country === '' : k === 'near' ? !!state.here && i.lat != null && km(state.here, i) < NEAR_KM : i.country === k || (i.in || []).includes(k));
  const inStyle = (i) => v.style === 'all' || (v.style === 'pubs' ? i.type !== 'tour' : i.style === v.style);
  function range(when) {
    const t = x.today(), d = (new Date(t + 'T12:00:00').getDay() + 6) % 7; // 0 is Monday
    if (when === 'tonight') return [t, t];
    if (when === 'weekend') return [d >= 4 ? t : x.inDays(4 - d), x.inDays(6 - d)];
    if (when === 'month') return [t, t.slice(0, 8) + '31'];
    return [t, '9999'];
  }
  const inWhen = (i, when) => { const [a, b] = range(when); return i.date >= a && i.date <= b; };

  /* ---------- cards ---------- */
  const art = (style, cls = '') => `<img class="art ${cls}" src="/img/music/${ART.has(style) ? style : 'music'}.webp" alt="" width="200" height="200" loading="lazy">`;
  function card(i, { band = false, far = null } = {}) {
    const e = i.e;
    const sameTime = !i.nights || i.nights.every((n) => n.time === i.time);
    const when = `${i.nights ? nights(i.nights) : i.type === 'weekly' ? `Every ${esc(e.day)}` : esc(x.shortDay(i.date))}${i.time && sameTime ? ` · ${esc(x.timeLabel(i.time))}` : ''}`;
    const away = far == null ? '' : ` <span class="muted">· ${Math.round(far)} km away</span>`;
    const tag = `<span class="g-label ${i.type}">${LABEL[i.type]}</span>`;
    if (i.type === 'tour') {
      const near = x.pubNear(e), links = x.ticketLinks(e);
      const status = { postponed: 'Postponed', rescheduled: 'Rescheduled', offsale: 'Off sale' }[e.status];
      return `<article class="gig mcard">${band ? '' : art(i.style)}<div class="gig-main">
        ${band ? '' : tag}
        <div class="gig-title">${band ? when : `<a href="/track/?tab=music&amp;band=${esc(bandSlug(e.act))}" data-band="${esc(bandSlug(e.act))}">${esc(e.act)}</a>`}${status ? ` <span class="pill">${status}</span>` : ''}</div>
        ${band ? '' : `<div class="g-when">${when}</div>`}
        <div class="small">${esc(e.venue)}${e.city ? ', ' + esc(e.city) : ''}${away}</div>
        ${e.title && norm(e.title) !== norm(e.act) ? `<div class="small muted">${esc(e.title)}</div>` : ''}
        <div class="gig-acts">
          ${links.map((t, n) => `<a class="btn ${n ? '' : 'green '}small" href="${esc(t.url)}" target="_blank" rel="noopener sponsored">${links.length > 1 || t.source === "Band's site" ? esc(t.source) : 'Tickets'} ↗</a>`).join('')}
          ${x.goingHtml('tour:' + e.id)}
        </div>
        ${near ? `<button class="linkish small g-pint" data-open="${esc(near[0].id)}">Pint nearby: ${esc(near[0].name)} (${near[1] < 1 ? Math.round(near[1] * 20) * 50 + ' m' : near[1].toFixed(1) + ' km'})</button>` : ''}
        ${state.user?.admin ? `<button class="linkish small g-pint" data-fix-gig="${esc(e.id)}" data-act="${esc(e.act)}">Wrong link?</button>` : ''}
      </div></article>`;
    }
    const pub = `<button class="linkish gig-pub" data-open="${esc(i.p.id)}">${icon('pin')} ${esc(i.p.name)}${i.p.town ? ', ' + esc(i.p.town) : ''}</button>${away}`;
    const pic = i.type === 'pub' && e.photo ? `<button class="gig-thumb" data-poster="${esc(e.photo.full)}" aria-label="Open the poster"><img src="${esc(e.photo.thumb)}" alt="" loading="lazy"></button>` : art(i.style === 'trad' ? 'session' : i.style);
    return `<article class="gig mcard"${i.type === 'weekly' ? ` data-reg="${e.id}"` : ''}>${pic}<div class="gig-main">
      ${tag}
      <div class="gig-title">${i.type === 'weekly' ? `<button class="linkish" data-open="${esc(i.p.id)}">${esc(i.p.name)}</button>` : esc(e.title)}${e.fromPub ? ' <span class="pill green">From the pub</span>' : ''}</div>
      <div class="g-when">${when}</div>
      ${i.type === 'weekly' ? `<div class="small">${esc(e.title)}${i.p.town ? `, ${esc(i.p.town)}` : ''}${away}</div>` : `<div>${pub}</div>`}
      ${i.nights && !sameTime ? '<div class="small muted">Open the pub for each night\'s times. Worth ringing ahead.</div>' : e.details ? `<div class="small muted">${esc(e.details)}</div>` : ''}
      ${i.type === 'pub' ? `<div class="gig-acts">${x.goingHtml('pub:' + e.id)}</div><div class="gig-acts small">${e.canDelete ? `<button class="linkish" data-gig-del="${e.id}">Delete</button>` : ''}<button class="linkish muted" data-gig-report="${e.id}">Report</button></div>`
        : state.user?.verified && !i.nights ? `<div class="gig-acts small"><button class="linkish" data-reg-act="still">Still on</button><button class="linkish" data-reg-act="gone">Not on any more</button>${e.canDelete ? '<button class="linkish" data-reg-act="delete">Delete</button>' : ''}</div>` : ''}
    </div></article>`;
  }
  const cards = (list, opt) => `<div class="gigs">${list.map((i) => card(i, typeof opt === 'function' ? opt(i) : opt)).join('')}</div>`;
  function grouped(list, byDay, opt) {
    const groups = [];
    for (const i of list) { const k = byDay ? i.date : i.date.slice(0, 7); if (groups.at(-1)?.[0] !== k) groups.push([k, []]); groups.at(-1)[1].push(i); }
    return groups.map(([k, es]) => `<h4 class="day">${esc(byDay ? x.dayLabel(k) : x.monthLabel(k + '-01'))}</h4>${cards(es, opt)}`).join('');
  }

  // Nothing at that time: what's next there, then the closest gigs to it.
  function instead(all) {
    const whenSays = { tonight: ' tonight', weekend: ' this weekend', month: ' this month', all: ' just now' }[v.when];
    const ok = folded(all.filter(inStyle));
    const next = ok.filter((i) => inPlace(i, v.where)).slice(0, 5);
    const from = v.where === 'near' ? state.here : place(v.where);
    let html = `<div class="empty short"><p><b>${v.where === 'near' && !state.here ? 'We don\'t know where you are.' : `Nothing listed in ${esc(placeName(v.where))}${whenSays}.`}</b></p>${v.where === 'near' && !state.here ? '<p class="small muted">Let this site see your location, or pick a city or county.</p>' : ''}</div>`;
    if (next.length) html += `<h4 class="day">Next up in ${esc(placeName(v.where))}</h4>${cards(next)}`;
    if (next.length < 3 && from?.lat != null) {
      const dist = new Map(ok.filter((i) => i.lat != null && !next.includes(i)).map((i) => [i, km(from, i)]));
      const close = [...dist.keys()].sort((a, b) => dist.get(a) - dist.get(b)).slice(0, 6);
      if (close.length) html += `<h4 class="day">Closest to ${esc(placeName(v.where))}</h4>${cards(close, (i) => ({ far: dist.get(i) }))}`;
    }
    return html;
  }

  function list(el) {
    const m = state.music;
    const all = items();
    const words = v.q.toLowerCase().replace(/[.,]/g, ' ').split(/\s+/).filter(Boolean);
    const here = all.filter((i) => inStyle(i) && inPlace(i, v.where));
    // Opens on this month, or on everything when there's little left of the month.
    v.when ??= here.filter((i) => inWhen(i, 'month')).length >= 4 ? 'month' : 'all';
    // Typing looks through every date and place, so a band is found wherever they're on.
    const hits = words.length ? all.filter((i) => inStyle(i) && words.every((w) => i.text.toLowerCase().includes(w))) : here.filter((i) => inWhen(i, v.when));
    const byDay = !words.length && (v.when === 'tonight' || v.when === 'weekend');
    const found = byDay ? hits : folded(hits);
    const shown = found.slice(0, v.limit);
    const count = {};
    for (const i of folded(all)) if (inStyle(i)) for (const k of [i.country || 'world', ...(i.in || [])]) count[k] = (count[k] || 0) + 1;
    const opt = (k, l) => `<option value="${k}"${k === v.where ? ' selected' : ''}>${esc(l)}${count[k] ? ` (${count[k]})` : ''}</option>`;
    const group = (kind, label) => `<optgroup label="${label}">${m.places.filter((p) => p.kind === kind).map((p) => opt(p.key, placeName(p.key))).join('')}</optgroup>`;
    const bands = Object.entries(m.events.reduce((t, e) => ({ ...t, [e.act]: (t[e.act] || 0) + 1 }), {})).sort((a, b) => a[0].replace(/^The /, '').localeCompare(b[0].replace(/^The /, '')));
    const u = state.user;
    el.innerHTML = `<div class="gigs-page music">
      <div class="gigs-head"><h3>Live music</h3>${u?.verified ? '<button class="btn small" data-add-gig>Add a gig</button>' : ''}</div>
      <div class="chips when" role="group" aria-label="When">${WHEN.map(([k, l]) => `<button class="chip" data-when="${k}" aria-pressed="${!words.length && v.when === k}">${l}</button>`).join('')}</div>
      <div class="filter-row">
        <select id="mw" aria-label="Where"${v.where === 'all' ? '' : ' class="on"'}>${[['all', 'UK and Ireland'], ['near', 'Near me'], ['IE', 'Republic of Ireland'], ['GB', 'UK']].map(([k, l]) => opt(k, l)).join('')}${count.world ? opt('world', 'Rest of the world') : ''}${group('city', 'UK cities')}${group('county', 'Irish counties')}</select>
        <select id="ms-style" aria-label="Kind of music"${v.style === 'all' ? '' : ' class="on"'}>${[['all', 'All music'], ['pubs', 'In the pubs'], ...Object.entries(m.styles || {})].map(([k, l]) => `<option value="${k}"${k === v.style ? ' selected' : ''}>${esc(l)}</option>`).join('')}</select>
      </div>
      ${v.where === 'all' && !words.length ? `<button class="btn small near-me" data-near>${icon('locate')} Show what's near me</button>` : ''}
      <input id="mq" type="search" placeholder="Search bands, pubs, towns or venues" value="${esc(v.q)}" aria-label="Search music">
      ${words.length && found.length ? `<p class="small muted" style="margin:10px 0 0">${found.length} found, on any date and anywhere.</p>` : ''}
      ${found.length ? grouped(shown, byDay)
        : !all.length ? '<div class="empty"><p><b>Gig dates are on their way.</b></p></div>'
        : words.length ? '<div class="empty"><p><b>Nothing found.</b></p><p class="small muted">Try just the band or the town.</p></div>' : instead(all)}
      ${found.length > shown.length ? `<p style="text-align:center"><button class="btn" data-more>Show more (${found.length - shown.length})</button></p>` : ''}
      ${bands.length ? `<details class="m-bands"><summary>Bands with dates (${bands.length})</summary><div>${bands.map(([b, n]) => `<a href="/track/?tab=music&amp;band=${esc(bandSlug(b))}" data-band="${esc(bandSlug(b))}">${esc(b)} <span class="muted">${n}</span></a>`).join('')}</div></details>` : ''}
      <div class="m-more">
        <p class="small"><b>Know a pub with a regular session?</b> Open the pub and tap "Add a weekly night".${u ? '' : ' You\'ll need to <a href="/account/?next=/track/">sign in</a> first.'}</p>
        <p class="small">Also on: <button class="linkish" data-mode="weekly">Quizzes and weekly nights</button> · <button class="linkish" data-mode="pubs">Everything in the pubs</button> · <button class="linkish" data-mode="match">Where's the match on?</button></p>
        <p class="small muted">Tour dates come from Ticketmaster, Skiddle and the bands' own websites${m.updated ? `, updated ${new Date(m.updated * 1000).toLocaleDateString('en-GB', { day: 'numeric', month: 'short' })}` : ''}. Check with the venue before you travel.</p>
      </div>
    </div>`;
    const again = () => { v.limit = PAGE; list(el); };
    for (const b of el.querySelectorAll('[data-when]')) b.onclick = () => { v.when = b.dataset.when; v.q = ''; again(); };
    const go = async (k) => {
      if (k === 'near' && !state.here) await x.locateMe().catch(() => { k = v.where; });
      v.where = k; v.q = '';
      try { localStorage.setItem('craic-music-where', k); } catch { /* private mode */ }
      again();
    };
    el.querySelector('#mw').onchange = (e) => go(e.target.value);
    el.querySelector('[data-near]')?.addEventListener('click', () => go('near'));
    el.querySelector('#ms-style').onchange = (e) => { v.style = e.target.value; again(); };
    const q = el.querySelector('#mq');
    q.oninput = () => { v.q = q.value; clearTimeout(q._t); q._t = setTimeout(() => { if (!q.isConnected) return; again(); const n = el.querySelector('#mq'); n.focus(); n.setSelectionRange(n.value.length, n.value.length); }, 250); };
    el.querySelector('[data-more]')?.addEventListener('click', () => { v.limit += 100; list(el); });
    el.querySelector('[data-add-gig]')?.addEventListener('click', () => x.gigForm());
    wireFix(el);
  }
  function wireFix(el) {
    for (const b of el.querySelectorAll('[data-fix-gig]')) b.onclick = () => x.fixGig(state.music.events.find((e) => e.id === b.dataset.fixGig && e.act === b.dataset.act), () => { state.music = null; return render(el); });
  }

  /* ---------- a band ---------- */
  // Where to hear about by default: the place picked on the list, or the nearest one when it's "near me".
  function homePlace() {
    if (v.where === 'near' && state.here) return state.music.places.filter((p) => p.lat != null).sort((a, b) => km(state.here, a) - km(state.here, b))[0]?.key || 'all';
    return ['near', 'world'].includes(v.where) ? 'all' : v.where;
  }
  function band(el, slug) {
    const m = state.music;
    const gigs = items().filter((i) => i.type === 'tour' && bandSlug(i.e.act) === slug);
    const name = gigs[0]?.e.act || Object.keys(m.follows).find((a) => bandSlug(a) === slug);
    const style = gigs[0]?.style;
    document.title = `${name || 'Band'} gigs · Craic Track`;
    const following = name ? m.follows[name] : null;
    const u = state.user;
    const next = encodeURIComponent(`/track/?tab=music&band=${slug}`);
    const opts = (sel) => {
      const o = (k, l) => `<option value="${k}"${k === sel ? ' selected' : ''}>${esc(l)}</option>`;
      const g = (kind, label) => `<optgroup label="${label}">${m.places.filter((p) => p.kind === kind).map((p) => o(p.key, placeName(p.key))).join('')}</optgroup>`;
      return o('all', 'Anywhere in the UK and Ireland') + o('IE', 'Republic of Ireland') + o('GB', 'UK') + g('city', 'UK cities') + g('county', 'Irish counties');
    };
    const box = !name ? '' : !u ? `<p class="small" style="margin:0"><b>Get an email when they add a gig near you.</b> <a href="/account/?next=${next}">Sign in</a> or <a href="/account/?mode=signup&amp;next=${next}">create an account</a> to follow them.</p>`
      : !u.verified ? '<p class="small" style="margin:0">Confirm your email address to follow bands.</p>'
      : `<label for="fw-place">${following ? `${icon('check')} You're following them. We'll email you about new gigs in:` : 'Email me when they add a gig in:'}</label>
        <div class="fw-row"><select id="fw-place">${opts(following || homePlace())}</select>${following ? '<button class="btn small" data-unfollow>Stop</button>' : '<button class="btn green small" data-follow>Follow</button>'}</div>`;
    el.innerHTML = `<div class="gigs-page music">
      <button class="linkish back" data-to-list>← All live music</button>
      <div class="band-head">${art(style)}<div><h3>${esc(name || 'We can\'t find that band')}</h3>${name ? `<p class="small muted">${esc(m.styles?.[style] || 'Irish music')} · ${gigs.length === 1 ? '1 date' : `${gigs.length} dates`} in the UK and Ireland</p>` : ''}</div></div>
      ${box ? `<div class="follow">${box}</div>` : ''}
      ${gigs.length ? grouped(gigs, false, { band: true }) : `<div class="empty"><p><b>${name ? 'No dates just now.' : 'They may have no dates just now.'}</b></p><p class="small muted">We look for new ones every night.</p></div>`}
    </div>`;
    el.querySelector('[data-to-list]').onclick = () => x.toList();
    const save = async (body, say) => {
      try {
        await api('follows', { method: 'POST', body: { act: name, ...body } });
        if (body.stop) delete m.follows[name]; else m.follows[name] = body.place;
        x.toast(say);
        band(el, slug);
      } catch (err) { alert(err.message); }
    };
    const where = el.querySelector('#fw-place');
    el.querySelector('[data-follow]')?.addEventListener('click', () => save({ place: where.value }, `You're following ${name}.`));
    el.querySelector('[data-unfollow]')?.addEventListener('click', () => save({ stop: true }, `You've stopped following ${name}.`));
    if (following && where) where.onchange = () => save({ place: where.value }, 'Changed.');
    wireFix(el);
  }

  function draw(el) { if (state.band) band(el, state.band); else list(el); }
  // Straight away when the gigs are already here, so going back lands where you were on the page.
  function render(el) {
    if (state.music && v.asked && (!state.user || state.going)) { draw(el); return; }
    if (!state.music) el.innerHTML = '<div class="gigs-page"><p class="muted">Loading…</p></div>';
    return load().then(() => { if (state.gigMode === 'music') draw(el); }, (err) => { el.innerHTML = `<div class="gigs-page"><div class="msg err">${esc(err.message)}</div></div>`; });
  }
  return { render };
}
