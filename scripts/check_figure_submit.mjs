// The button of the panel on the pages of a figure from a photo, in every state (resources/js/calc/figure_submit.ts):
// node scripts/check_figure_submit.mjs (exits 1 when a state offers what it should not).
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const { build } = createRequire(join(root, 'package.json'))('esbuild');
const out = await build({ entryPoints: [join(root, 'resources/js/calc/figure_submit.ts')], bundle: true, format: 'esm', write: false });
const mod = await import('data:text/javascript;base64,' + Buffer.from(out.outputFiles[0].text).toString('base64'));
const cs = JSON.parse(readFileSync(join(root, 'lang/cs.json'), 'utf8'));

// [made, base changed, the rest changed] → [label, makes a new model, the line starts with]
const cases = [
    [[false, false, false], [null, true, null]],
    [[false, true, true], [null, true, null]],
    [[true, false, false], ['Přegenerovat', true, null]],
    // Roman, 1 Dec 2026: the side of the name and a second line changed after the model was made
    [[true, true, false], ['Použít změny', false, 'Změnili jste podstavec nebo jméno']],
    [[true, false, true], [null, true, 'Změnili jste nastavení']],
    [[true, true, true], [null, true, 'Změnili jste nastavení']],
];
let bad = 0;
for (const [args, [label, generates, note]] of cases) {
    const look = mod.submitLook(mod.submitState(...args));
    const got = [look.label && cs[look.label], look.generates, look.note && cs[look.note]];
    if (got[0] !== label || got[1] !== generates || (note === null ? got[2] !== null : !String(got[2]).startsWith(note))) {
        bad++;
        console.error('WRONG', JSON.stringify(args), JSON.stringify(got), 'expected', JSON.stringify([label, generates, note]));
    }
}
if (bad) process.exit(1);
console.log(`figure submit ok: ${cases.length} states`);
