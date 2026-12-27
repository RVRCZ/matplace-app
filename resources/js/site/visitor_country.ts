/**
 * The country the visitor most likely sits in, told by the time zone of the browser: nothing is asked, stored or sent and no
 * service looks an address up. Only a first guess for the price of delivery; the visitor picks the country in the order.
 * A code of an EU country, ELSEWHERE for a zone of any other, null = not known (UTC, a browser that hides it).
 * The Czech pages take only Czechia and Slovakia as an answer: somebody who reads Czech abroad orders home as a rule.
 */
export const ELSEWHERE = 'XX';

const ZONES: Record<string, string> = {
    'Europe/Prague': 'CZ', 'Europe/Bratislava': 'SK', 'Europe/Vienna': 'AT', 'Europe/Brussels': 'BE', 'Europe/Sofia': 'BG', 'Europe/Zagreb': 'HR',
    'Asia/Nicosia': 'CY', 'Asia/Famagusta': 'CY', 'Europe/Nicosia': 'CY', 'Europe/Copenhagen': 'DK', 'Europe/Tallinn': 'EE', 'Europe/Helsinki': 'FI',
    'Europe/Mariehamn': 'FI', 'Europe/Paris': 'FR', 'Europe/Berlin': 'DE', 'Europe/Busingen': 'DE', 'Europe/Athens': 'GR', 'Europe/Budapest': 'HU',
    'Europe/Dublin': 'IE', 'Europe/Rome': 'IT', 'Europe/Riga': 'LV', 'Europe/Vilnius': 'LT', 'Europe/Luxembourg': 'LU', 'Europe/Malta': 'MT',
    'Europe/Amsterdam': 'NL', 'Europe/Warsaw': 'PL', 'Europe/Lisbon': 'PT', 'Atlantic/Madeira': 'PT', 'Atlantic/Azores': 'PT', 'Europe/Bucharest': 'RO',
    'Europe/Ljubljana': 'SI', 'Europe/Madrid': 'ES', 'Africa/Ceuta': 'ES', 'Atlantic/Canary': 'ES', 'Europe/Stockholm': 'SE',
};

export function visitorCountry(): string | null {
    let zone = '';
    try { zone = Intl.DateTimeFormat().resolvedOptions().timeZone ?? ''; } catch { return null; }
    const code = ZONES[zone] ?? (/^(Africa|America|Antarctica|Asia|Atlantic|Australia|Europe|Indian|Pacific)\//.test(zone) ? ELSEWHERE : null);

    return document.documentElement.lang.startsWith('cs') && code !== 'CZ' && code !== 'SK' ? null : code;
}
