/**
 * The video studio (/admin/youtube/orders/{order}, docs/AL.md §13.10): the media list is dragged (or moved with the
 * arrows) into the order the videos show it, every switch and number is saved at once, and while the server builds the
 * videos again the page says so and reloads the players when the new files are there.
 */

function csrf(): string {
    return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
}

async function send(url: string, body: Record<string, unknown>): Promise<Response> {
    return fetch(url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
        body: JSON.stringify(body),
    });
}

/** The ids of the list items as they stand now. */
export function orderOf(list: HTMLElement): number[] {
    return Array.from(list.querySelectorAll<HTMLElement>('[data-media-id]')).map((li) => Number(li.dataset.mediaId));
}

/** Moves an item one place up (-1) or down (+1); false when it is at the end already. */
export function moveItem(item: HTMLElement, step: number): boolean {
    const sibling = step < 0 ? item.previousElementSibling : item.nextElementSibling;
    if (!sibling) return false;
    if (step < 0) sibling.before(item);
    else sibling.after(item);
    return true;
}

let poll: number | undefined;

function watchState(): void {
    const badge = document.querySelector<HTMLElement>('[data-studio-state]');
    if (!badge?.dataset.stateUrl) return;
    const texts = JSON.parse(badge.dataset.texts ?? '{}') as Record<string, string>;
    const seen: Record<string, number | null> = {};
    const tick = async () => {
        try {
            const r = await fetch(badge.dataset.stateUrl ?? '', { headers: { Accept: 'application/json' } });
            const s = (await r.json()) as { state: string; at: string | null; errors: Record<string, string>; files: Record<string, number | null> };
            const errors = Object.values(s.errors ?? {});
            badge.textContent = (texts[s.state] ?? '') + (errors.length ? ' · ' + errors.join(' ') : '');
            badge.dataset.state = s.state;
            for (const [kind, time] of Object.entries(s.files ?? {})) {
                const player = document.querySelector<HTMLVideoElement>(`[data-studio-player="${kind}"]`);
                if (player && time && seen[kind] !== undefined && seen[kind] !== time) {
                    player.src = player.src.replace(/\?v=\d*/, '') + '?v=' + time;
                    player.load();
                }
                seen[kind] = time;
            }
            if (s.state === 'waiting' || s.state === 'building') {
                poll = window.setTimeout(tick, 4000);
            } else {
                poll = undefined;
            }
        } catch {
            poll = window.setTimeout(tick, 10000);
        }
    };
    if (poll) window.clearTimeout(poll);
    void tick();
}

function changed(): void {
    const badge = document.querySelector<HTMLElement>('[data-studio-state]');
    if (badge) {
        badge.textContent = JSON.parse(badge.dataset.texts ?? '{}').waiting ?? '';
        badge.dataset.state = 'waiting';
    }
    window.setTimeout(watchState, 1500);
}

const mb = (bytes: number): string => `${(bytes / 1048576).toFixed(bytes < 10485760 ? 1 : 0)} MB`;

/** One file sent with its progress; resolves with the HTTP status (0 when the connection broke). */
function upload(url: string, name: string, file: File, asIs: boolean, progress: (share: number) => void): Promise<{ status: number; message: string }> {
    return new Promise((resolve) => {
        const form = new FormData();
        form.append(name, file);
        if (asIs) form.append('as_is', '1');
        const xhr = new XMLHttpRequest();
        xhr.open('POST', url);
        xhr.setRequestHeader('X-CSRF-TOKEN', csrf());
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.upload.onprogress = (e) => { if (e.lengthComputable) progress(e.loaded / e.total); };
        xhr.onload = () => {
            let message = '';
            try { message = String((JSON.parse(xhr.responseText) as { message?: string }).message ?? ''); } catch { /* not JSON */ }
            resolve({ status: xhr.status, message });
        };
        xhr.onerror = () => resolve({ status: 0, message: '' });
        xhr.send(form);
    });
}

/**
 * "Přidat videa a fotky" and "Fotka hotového tisku" (Roman, 29 Nov 2026: "the window does not open and one cannot see what is
 * uploading"): big buttons that open the picker or the camera, and the chosen files go at once, one by one, each with its name,
 * size and share sent. A media file reloads the page (the list and the build); the photo is processed on the server (the
 * background off, the backdrop), so the page waits for it in the studio's state and reloads when it is there.
 */
function bootUploads(): void {
    document.querySelectorAll<HTMLElement>('[data-studio-upload]').forEach((box) => {
        const out = box.querySelector<HTMLElement>('[data-upload-progress]');
        const say = (text: string, bad = false): void => {
            if (!out) return;
            out.hidden = false;
            out.textContent = text;
            out.classList.toggle('text-red-700', bad);
        };
        const busy = (on: boolean): void => box.querySelectorAll('label').forEach((l) => { l.classList.toggle('pointer-events-none', on); l.classList.toggle('opacity-60', on); });
        box.querySelectorAll<HTMLInputElement>('[data-upload-input]').forEach((input) => input.addEventListener('change', async () => {
            const files = Array.from(input.files ?? []);
            if (!files.length) return;
            busy(true);
            const asIs = box.querySelector<HTMLInputElement>('[data-photo-as-is]')?.checked ?? false;
            for (const [i, file] of files.entries()) {
                const count = files.length > 1 ? ` (${i + 1} z ${files.length})` : '';
                say(`Nahrávám ${file.name}, ${mb(file.size)}${count}: 0 %`);
                const r = await upload(box.dataset.url ?? '', input.name, file, asIs, (share) => say(`Nahrávám ${file.name}, ${mb(file.size)}${count}: ${Math.round(share * 100)} %`));
                if (r.status < 200 || r.status >= 300) {
                    say(`${file.name} se nenahrál${r.status === 413 ? ': soubor je moc velký' : r.status === 0 ? ': spojení se přerušilo' : r.message ? `: ${r.message}` : ` (chyba ${r.status})`}. Zkuste to znovu.`, true);
                    busy(false);
                    input.value = '';
                    return;
                }
            }
            input.value = '';
            if (box.dataset.studioUpload === 'photo') {
                say('Nahráno. Fotka se zpracovává, pak se videa přestaví…');
                waitForPhoto(box.dataset.photoAt ?? '', say, () => busy(false));
            } else {
                say(files.length > 1 ? `Nahráno (${files.length}), videa se přestaví…` : 'Nahráno, videa se přestaví…');
                window.location.reload();
            }
        }));
        // the stored photo again (as it is / the background off), or away
        box.querySelector<HTMLButtonElement>('[data-photo-again]')?.addEventListener('click', async (e) => {
            const button = e.currentTarget as HTMLButtonElement;
            const free = (on: boolean): void => { busy(!on); button.disabled = !on; };
            free(false);
            say('Fotka se zpracovává, pak se videa přestaví…');
            const r = await send(box.dataset.againUrl ?? '', { as_is: button.dataset.photoAgain === '1' }).catch(() => null);
            if (r?.ok) {
                waitForPhoto(box.dataset.photoAt ?? '', say, () => free(true));
                return;
            }
            const body = (await r?.json().catch(() => null)) as { message?: string } | null;
            say(body?.message ?? 'Nepovedlo se, zkuste to znovu.', true);
            free(true);
        });
        box.querySelector<HTMLButtonElement>('[data-photo-delete]')?.addEventListener('click', async () => {
            if (!window.confirm('Smazat fotku hotového tisku? Videa se přestaví bez ní.')) return;
            const r = await send(box.dataset.deleteUrl ?? '', {}).catch(() => null);
            if (r?.ok) window.location.reload();
            else say('Fotku se nepodařilo smazat, zkuste to znovu.', true);
        });
    });
}

/** Asks the studio's state until the finished print's photo is newer than `before`, then reloads (at most about 4 minutes). */
function waitForPhoto(before: string, say: (text: string, bad?: boolean) => void, done: () => void): void {
    const url = document.querySelector<HTMLElement>('[data-studio-state]')?.dataset.stateUrl;
    if (!url) { window.location.reload(); return; }
    let tries = 0;
    const tick = async (): Promise<void> => {
        tries++;
        try {
            const s = (await (await fetch(url, { headers: { Accept: 'application/json' } })).json()) as { photo: string | null; photo_error: string | null };
            if (s.photo && s.photo !== before) {
                if (s.photo_error) { say(`Fotka se nepoužila: ${s.photo_error}`, true); done(); return; }
                say('Fotka je hotová, videa se přestavují…');
                window.location.reload();
                return;
            }
        } catch { /* try again */ }
        if (tries < 60) window.setTimeout(tick, 4000);
        else { say('Zpracování trvá déle než obvykle; obnovte stránku za chvíli.'); done(); }
    };
    window.setTimeout(tick, 4000);
}

export function bootVideoStudio(): void {
    const list = document.querySelector<HTMLElement>('[data-studio-media]');
    if (!list) return;
    bootUploads();
    watchState();
    if (list.hasAttribute('data-locked')) return;
    const saveOrder = async () => {
        await send(list.dataset.orderUrl ?? '', { ids: orderOf(list) });
        changed();
    };

    let dragged: HTMLElement | null = null;
    list.addEventListener('dragstart', (e) => {
        dragged = (e.target as HTMLElement).closest<HTMLElement>('[data-media-id]');
        if (dragged && e.dataTransfer) {
            e.dataTransfer.effectAllowed = 'move';
            e.dataTransfer.setData('text/plain', dragged.dataset.mediaId ?? '');
        }
        dragged?.classList.add('opacity-50');
    });
    list.addEventListener('dragover', (e) => {
        const over = (e.target as HTMLElement).closest<HTMLElement>('[data-media-id]');
        if (!dragged || !over || over === dragged) return;
        e.preventDefault();
        const box = over.getBoundingClientRect();
        if (e.clientY < box.top + box.height / 2) over.before(dragged);
        else over.after(dragged);
    });
    list.addEventListener('dragend', () => {
        dragged?.classList.remove('opacity-50');
        dragged = null;
        void saveOrder();
    });

    list.querySelectorAll<HTMLElement>('[data-media-id]').forEach((item) => {
        item.querySelectorAll<HTMLButtonElement>('[data-move]').forEach((button) => button.addEventListener('click', () => {
            if (moveItem(item, Number(button.dataset.move))) {
                button.focus();
                void saveOrder();
            }
        }));
        item.querySelectorAll<HTMLInputElement>('[data-media-field]').forEach((input) => input.addEventListener('change', async () => {
            const field = input.dataset.mediaField ?? '';
            const value = input.type === 'checkbox' ? input.checked : (input.value === '' ? null : Number(input.value));
            const r = await send(item.dataset.updateUrl ?? '', { [field]: value });
            if (!r.ok) {
                input.setCustomValidity('Neuloženo');
                input.reportValidity();
                return;
            }
            input.setCustomValidity('');
            if (field === 'included') {
                item.classList.toggle('opacity-70', !input.checked);
                item.classList.toggle('border-dashed', !input.checked);
            }
            changed();
        }));
        item.querySelector<HTMLButtonElement>('[data-media-delete]')?.addEventListener('click', async () => {
            if (!window.confirm('Smazat tuto položku z videí?')) return;
            const r = await send(item.dataset.deleteUrl ?? '', {});
            if (r.ok) {
                item.remove();
                changed();
            }
        });
    });
}
