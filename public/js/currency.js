// Prices are in each pub's own currency: pounds in the UK, euros in the Republic of Ireland, and each other
// country's own. The table below is the first Europe release's; every other currency's details come with the area
// in public/track/countries.json (made with the pub list, from the app's scripts/countries.mjs). max catches typos.
export const CURRENCIES = {
  GBP: { sym: '£', name: 'pounds', before: true, dp: 2, min: 1, max: 20, example: '5.80' },
  EUR: { sym: '€', name: 'euros', before: true, dp: 2, min: 1, max: 20, example: '6.20' },
  CHF: { sym: 'CHF ', name: 'Swiss francs', before: true, dp: 2, min: 1, max: 25, example: '8.50' },
  DKK: { sym: ' kr', name: 'Danish kroner', before: false, dp: 0, min: 10, max: 150, example: '65' },
  SEK: { sym: ' kr', name: 'Swedish kronor', before: false, dp: 0, min: 10, max: 200, example: '85' },
  NOK: { sym: ' kr', name: 'Norwegian kroner', before: false, dp: 0, min: 10, max: 250, example: '110' },
  ISK: { sym: ' kr', name: 'Icelandic krónur', before: false, dp: 0, min: 100, max: 4000, example: '1500' },
  CZK: { sym: ' Kč', name: 'Czech koruna', before: false, dp: 0, min: 10, max: 300, example: '75' },
  PLN: { sym: ' zł', name: 'złoty', before: false, dp: 2, min: 1, max: 80, example: '18' },
  HUF: { sym: ' Ft', name: 'forint', before: false, dp: 0, min: 100, max: 6000, example: '1500' },
  RON: { sym: ' lei', name: 'lei', before: false, dp: 2, min: 1, max: 80, example: '20' },
  RSD: { sym: ' din', name: 'dinars', before: false, dp: 0, min: 50, max: 1500, example: '450' },
  MKD: { sym: ' den', name: 'denars', before: false, dp: 0, min: 20, max: 800, example: '250' },
  ALL: { sym: ' L', name: 'lek', before: false, dp: 0, min: 50, max: 1500, example: '400' },
  BAM: { sym: ' KM', name: 'marks', before: false, dp: 2, min: 1, max: 30, example: '6' },
  MDL: { sym: ' L', name: 'lei', before: false, dp: 0, min: 5, max: 300, example: '70' },
  UAH: { sym: ' ₴', name: 'hryvnia', before: false, dp: 0, min: 10, max: 500, example: '120' },
};
const EURO_AREAS = new Set(['dublin', 'leinster', 'munster', 'connacht', 'ulster']);
let byRegion = new Map();
let areaOf = new Map();
let countryList = [];
/** Loads the country list once (area names, currencies, map positions). */
export async function loadCountries() {
  if (countryList.length) return countryList;
  countryList = await fetch('/track/countries.json').then((r) => r.json()).catch(() => []);
  byRegion = new Map(countryList.map((c) => [c.key, c.currency]));
  areaOf = new Map(countryList.map((c) => [c.key, c]));
  return countryList;
}
export const currencyCode = (p) => (!p ? 'GBP' : EURO_AREAS.has(p.region) ? 'EUR' : byRegion.get(p.region) || 'GBP');
export const currency = (p) => CURRENCIES[currencyCode(p)] || (p && areaOf.get(p.region)?.money) || CURRENCIES.GBP;
/** The sign on its own, e.g. "£", "€", "kr". */
export const symbolFor = (p) => currency(p).sym.trim();
export function money(n, p) {
  const c = currency(p);
  const num = Number(n).toFixed(c.dp);
  return c.before ? c.sym + num : num + c.sym;
}
