// What the button of the panel does on the pages of a figure from a photo (figure.ts): make the first model, put only the
// changed base or name under the model on the stage (free, no generation), or make a new model. The same three answers
// as the card under the viewer gives (ToolPage.secondary); the two must never disagree (Roman, 1 Dec 2026: the card said
// "Použít změny", the panel still "Vytvořit sošku"). Checked by scripts/check_figure_submit.mjs.

/** first = no model yet; same = the model is what the panel says; base = only the base, the name or its side differs; make = the rest */
export type SubmitState = 'first' | 'same' | 'base' | 'make';

export const submitState = (made: boolean, base: boolean, other: boolean): SubmitState => (!made ? 'first' : other ? 'make' : base ? 'base' : 'same');

/** label: null = the page's own words ("Vytvořit sošku"); note: what the line under the button says, null = what it said when the model came */
export interface SubmitLook { label: string | null; note: string | null; generates: boolean; quiet: boolean }

export const submitLook = (state: SubmitState): SubmitLook => ({
    first: { label: null, note: null, generates: true, quiet: false },
    // nothing to apply: another try from the same photo stays possible, but it is not the page's main button any more
    same: { label: 'figure.again', note: null, generates: true, quiet: true },
    base: { label: 'figure.again.rebase', note: 'figure.again.rebase.why', generates: false, quiet: false },
    make: { label: null, note: 'figure.again.why', generates: true, quiet: false },
}[state]);
