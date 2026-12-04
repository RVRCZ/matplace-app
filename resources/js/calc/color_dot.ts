/**
 * The dot of a filament colour (docs/AL.md §27). A spool may be more colours than one: a dual (one colour from one side,
 * the other from the other), a triple, a rainbow (the colour changes along the spool). The server sends `pattern` and
 * `hexes` with such a colour and nothing with a plain one; `hex` stays the one colour the 3D preview and every
 * comparison read. The same CSS as App\Domain\Farm\ColorPatterns::css, which draws the dot in the Blade pages.
 */
export interface DotLook { hex?: string | null; pattern?: string | null; hexes?: string[] | null }

const HEX = /^#[0-9a-f]{6}$/i;
const COUNTS: Record<string, [number, number]> = { dual: [2, 2], triple: [3, 3], rainbow: [3, 8] };

/** The colours of a patterned spool when the pattern and their count are right; null for a plain colour. */
function stopsOf(c: DotLook | null | undefined): string[] | null {
    const count = COUNTS[c?.pattern ?? ''];
    const list = c?.hexes ?? null;
    if (!count || !Array.isArray(list) || list.length < count[0] || list.length > count[1] || !list.every((h) => typeof h === 'string' && HEX.test(h))) return null;
    return list.map((h) => h.toLowerCase());
}

/** True for a dual, a triple or a rainbow that carries its colours. */
export function isPatterned(c: DotLook | null | undefined): boolean {
    return stopsOf(c) !== null;
}

/**
 * The CSS `background` of a colour's dot: the hex of a plain colour (as it was written, null when there is none); two
 * halves with a hard diagonal edge for a dual; three sectors for a triple; a turn through its own colours for a rainbow.
 */
export function dotCss(c: DotLook | null | undefined): string | null {
    const list = stopsOf(c);
    if (!list) return c?.hex ?? null;
    if (c?.pattern === 'dual') return `linear-gradient(135deg, ${list[0]} 0 50%, ${list[1]} 50% 100%)`;
    if (c?.pattern === 'triple') return `conic-gradient(${list[0]} 0 120deg, ${list[1]} 120deg 240deg, ${list[2]} 240deg 360deg)`;
    return `conic-gradient(${[...list, list[0]].join(', ')})`;
}

/** What only a patterned colour carries on from one object of a page to the next (`{...look(x)}`): nothing for a plain one. */
export function look(c: DotLook | null | undefined): { pattern?: string; hexes?: string[] } {
    const list = stopsOf(c);
    return list ? { pattern: c!.pattern as string, hexes: list } : {};
}

/**
 * The attributes of a dot beside its classes: the background, and for a patterned colour its name for a pointer and a
 * screen reader ("zlatá/červená · PLA Silk dvoubarevné"). A plain colour gets the style alone, as the pages always drew it.
 * `esc` is the page's HTML escape.
 */
export function dotAttrs(c: DotLook | null | undefined, label: string, esc: (s: string) => string, property = 'background'): string {
    const css = dotCss(c);
    if (css === null) return '';
    const said = isPatterned(c) && label.trim() !== '' ? ` role="img" title="${esc(label)}" aria-label="${esc(label)}" data-pattern="${esc(c!.pattern as string)}"` : '';
    return `style="${property}:${esc(css)}"${said}`;
}

/** "zlatá/červená · PLA Silk dvoubarevné": the name of a colour and its kind, what a patterned dot says. */
export function dotLabel(name: string | null | undefined, kind: string | null | undefined): string {
    return [name, kind].filter((x) => (x ?? '').trim() !== '').join(' · ');
}
