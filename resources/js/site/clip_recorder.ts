export const CLIP_LIMITS: Record<string, number> = { removal: 10, turn: 10, detail: 3, with_source: 3, in_hand: 3, clip: 10 };

type Capture = {
    getUserMedia: (constraints: MediaStreamConstraints) => Promise<MediaStream>;
    enumerateDevices: () => Promise<MediaDeviceInfo[]>;
};

type Recording = { blob: Blob; mime: string };

export async function availableDevices(capture: Capture, kind: 'videoinput' | 'audioinput'): Promise<MediaDeviceInfo[]> {
    return (await capture.enumerateDevices()).filter((device) => device.kind === kind);
}

export function rewindPreview(video: Pick<HTMLVideoElement, 'currentTime' | 'play'>): void {
    video.currentTime = 0;
    video.play().catch(() => undefined);
}

/** The camera (and the microphone) as the clip wants them: the rear camera, upright 1080 x 1920 when it can. */
export async function openCamera(camera = '', microphone = '', capture?: Capture): Promise<MediaStream> {
    const media = capture ?? navigator.mediaDevices;
    if (!media?.getUserMedia) throw new Error('getUserMedia is not available');
    return media.getUserMedia({
        video: {
            width: { ideal: 1080 }, height: { ideal: 1920 }, facingMode: { ideal: 'environment' },
            ...(camera ? { deviceId: { exact: camera } } : {}),
        },
        audio: microphone ? { deviceId: { exact: microphone } } : true,
    });
}

/**
 * A clip of CLIP_LIMITS[kind] seconds. From `live` (the stream the page shows while framing the shot, it keeps running), else
 * from a camera opened for it and closed after.
 */
export async function recordClip(kind: string, camera = '', microphone = '', capture?: Capture, live: MediaStream | null = null): Promise<Recording> {
    if (typeof MediaRecorder === 'undefined') {
        throw new Error('MediaRecorder is not available');
    }
    const stream = live ?? await openCamera(camera, microphone, capture);
    const preferred = ['video/webm;codecs=vp9,opus', 'video/webm;codecs=vp8,opus', 'video/webm', 'video/mp4']
        .find((type) => MediaRecorder.isTypeSupported(type));
    const recorder = new MediaRecorder(stream, preferred ? { mimeType: preferred } : undefined);
    const chunks: Blob[] = [];
    recorder.ondataavailable = (event) => { if (event.data.size) chunks.push(event.data); };

    return new Promise<Recording>((resolve, reject) => {
        const finish = () => { if (!live) stream.getTracks().forEach((track) => track.stop()); };
        recorder.onerror = () => { finish(); reject(new Error('Recording failed')); };
        recorder.onstop = () => {
            finish();
            const mime = recorder.mimeType || preferred || 'video/webm';
            resolve({ blob: new Blob(chunks, { type: mime }), mime });
        };
        recorder.start(250);
        setTimeout(() => { if (recorder.state !== 'inactive') recorder.stop(); }, (CLIP_LIMITS[kind] ?? 3) * 1000);
    });
}

function button(text: string, className = 'btn-quiet'): HTMLButtonElement {
    const element = document.createElement('button');
    element.type = 'button';
    element.className = `${className} text-sm`;
    element.textContent = text;
    return element;
}

async function openRecorder(root: HTMLElement): Promise<void> {
    const kind = root.dataset.kind ?? '';
    const limit = CLIP_LIMITS[kind] ?? 3;
    const panel = root.querySelector<HTMLElement>('[data-recorder-panel]');
    if (!panel) return;
    panel.hidden = false;
    panel.replaceChildren();
    const camera = document.createElement('select');
    const microphone = document.createElement('select');
    camera.setAttribute('aria-label', root.dataset.cameraLabel ?? 'Kamera');
    microphone.setAttribute('aria-label', root.dataset.microphoneLabel ?? 'Mikrofon');
    panel.append(camera, microphone);
    const status = document.createElement('p');
    status.className = 'text-xs text-slate-600';
    panel.append(status);

    let stream: MediaStream | null = null;
    try {
        // Ask once before listing: browsers otherwise hide device labels and the rear camera.
        stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' } }, audio: true });
        stream.getTracks().forEach((track) => track.stop());
        for (const [select, type, fallback] of [[camera, 'videoinput', root.dataset.defaultCamera ?? 'Výchozí / zadní kamera'], [microphone, 'audioinput', root.dataset.defaultMicrophone ?? 'Výchozí mikrofon']] as const) {
            select.append(new Option(fallback, ''));
            (await availableDevices(navigator.mediaDevices, type)).forEach((device, index) => select.append(new Option(device.label || `${type === 'videoinput' ? 'Kamera' : 'Mikrofon'} ${index + 1}`, device.deviceId)));
        }
    } catch {
        // recordClip reports a useful failure if even the default devices cannot be opened.
    }

    const start = button(root.dataset.startLabel ?? 'Spustit natáčení', 'btn-primary');
    const again = button(root.dataset.againLabel ?? 'Natočit znovu');
    const upload = button(root.dataset.uploadLabel ?? 'Uložit klip', 'btn-primary');
    const preview = document.createElement('video');
    preview.controls = true;
    preview.playsInline = true;
    preview.className = 'mt-2 w-full rounded-xl';
    preview.hidden = true;
    // what the camera sees, live, while the shot is framed and while it records (Roman, 29 Nov 2026: on a phone one saw only
    // "Natáčím" and then the clip). Muted and inline: an iPhone plays a camera stream only so, and the sound would whistle
    const frame = document.createElement('div');
    frame.className = 'relative mt-2 overflow-hidden rounded-xl bg-black';
    const live = document.createElement('video');
    live.muted = true;
    live.playsInline = true;
    live.autoplay = true;
    live.setAttribute('playsinline', '');
    live.setAttribute('muted', '');
    live.className = 'max-h-[60vh] w-full object-contain';
    const badge = document.createElement('span');
    badge.className = 'absolute left-2 top-2 hidden rounded-full bg-red-600 px-2 py-0.5 text-sm font-bold text-white';
    frame.append(live, badge);
    const rewind = button(root.dataset.rewindLabel ?? 'Přehrát od začátku');
    panel.append(frame, start, again, upload, rewind, preview);
    again.hidden = upload.hidden = rewind.hidden = true;
    let url = '';
    let recording: Recording | null = null;
    let camStream: MediaStream | null = null;

    const stopLive = (): void => { camStream?.getTracks().forEach((t) => t.stop()); camStream = null; live.srcObject = null; };
    const showLive = async (): Promise<boolean> => {
        stopLive();
        try {
            camStream = await openCamera(camera.value, microphone.value);
            live.srcObject = camStream;
            frame.hidden = false;
            await live.play().catch(() => undefined);
            return true;
        } catch {
            frame.hidden = true;
            status.textContent = root.dataset.errorLabel ?? 'Kameru nebo mikrofon se nepodařilo spustit. Zkuste Nahrát soubor.';
            return false;
        }
    };
    camera.onchange = () => { void showLive(); };
    microphone.onchange = () => { void showLive(); };
    await showLive();

    start.onclick = async () => {
        start.disabled = true;
        preview.pause();
        preview.hidden = true;
        again.hidden = upload.hidden = rewind.hidden = true;
        if (!camStream && !(await showLive())) { start.disabled = false; return; }
        frame.hidden = false;
        let left = limit;
        const tell = (): void => { badge.textContent = `● ${left} s`; status.textContent = `${root.dataset.guide ?? ''} · ${root.dataset.remainingLabel ?? 'Zbývá'} ${left} s`; };
        badge.classList.remove('hidden');
        tell();
        const countdown = setInterval(() => { left = Math.max(0, left - 1); tell(); }, 1000);
        try {
            recording = await recordClip(kind, camera.value, microphone.value, undefined, camStream);
            if (url) URL.revokeObjectURL(url);
            url = URL.createObjectURL(recording.blob);
            // the clip to check takes the place of the live picture; the camera goes off until "again"
            stopLive();
            frame.hidden = true;
            preview.src = url;
            preview.hidden = false;
            again.hidden = upload.hidden = rewind.hidden = false;
            status.textContent = root.dataset.readyLabel ?? 'Klip je připravený ke kontrole.';
            preview.play().catch(() => undefined);
        } catch {
            status.textContent = root.dataset.errorLabel ?? 'Kameru nebo mikrofon se nepodařilo spustit. Zkuste Nahrát soubor.';
        } finally {
            clearInterval(countdown);
            badge.classList.add('hidden');
            start.disabled = false;
        }
    };
    again.onclick = async () => { preview.pause(); preview.hidden = true; again.hidden = upload.hidden = rewind.hidden = true; await showLive(); };
    rewind.onclick = () => rewindPreview(preview);
    upload.onclick = async () => {
        if (!recording) return;
        upload.disabled = true;
        status.textContent = `${root.dataset.savingLabel ?? 'Ukládám klip'} (${(recording.blob.size / 1048576).toFixed(1)} MB)…`;
        const data = new FormData();
        const extension = recording.mime.includes('mp4') ? 'mp4' : 'webm';
        data.append('clip', recording.blob, `${kind}.${extension}`);
        data.append('_token', document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '');
        try {
            const response = await fetch(root.dataset.uploadUrl ?? '', { method: 'POST', body: data, headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error('Upload failed');
            stopLive();
            window.location.reload();
        } catch {
            status.textContent = root.dataset.uploadErrorLabel ?? 'Uložení se nepovedlo, zkuste to znovu.';
            upload.disabled = false;
        }
    };
}

export function bootClipRecorders(): void {
    document.querySelectorAll<HTMLElement>('[data-clip-recorder]').forEach((root) => {
        root.querySelector<HTMLButtonElement>('[data-record]')?.addEventListener('click', () => openRecorder(root));
    });
}
