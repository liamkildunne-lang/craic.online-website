// The pub list, used by every page that needs it: the file, plus what admins have changed or added since.
const get = (u) => fetch(u).then((r) => { if (!r.ok) throw new Error(u); return r.json(); });

/** { pubs, gone }: pubs on the list now, and pubs an admin added and later deleted (so old visits keep their name). */
export async function loadPubList() {
  const [list, ch] = await Promise.all([get('/track/pubs.json'), get('/api/pub-changes').catch(() => ({ edits: {}, added: [], gone: [] }))]);
  const pubs = list.map((p) => (ch.edits[p.id] ? { ...p, ...ch.edits[p.id] } : p)).concat(ch.added);
  return { pubs, gone: ch.gone };
}

export const HONORARY = 'May as well be Irish';
