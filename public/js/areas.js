// Area names for pages outside Craic Track (the price league, crawls). Home areas here; the rest of the
// world comes from public/track/countries.json.
import { loadCountries } from '/js/currency.js';

export const HOME_AREAS = {
  manchester: 'Greater Manchester', antrim: 'Co. Antrim', ni: 'Rest of Northern Ireland', dublin: 'Dublin',
  leinster: 'Leinster (outside Dublin)', munster: 'Munster', connacht: 'Connacht', ulster: 'Donegal, Cavan & Monaghan',
  london: 'London', northwest: 'North West England', yorkshire: 'Yorkshire', northeast: 'North East England',
  westmids: 'West Midlands', eastmids: 'East Midlands', east: 'East of England', southeast: 'South East England',
  southwest: 'South West England', wales: 'Wales', scotland: 'Scotland',
};
let names = null;
/** Loads area names once; returns key => name. */
export async function loadAreaNames() {
  if (names) return names;
  names = { ...HOME_AREAS };
  for (const c of await loadCountries()) names[c.key] = c.country ? `${c.label}, ${c.country === 'United States' ? 'USA' : c.country}` : c.label;
  return names;
}
