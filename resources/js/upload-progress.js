/**
 * Upload progress for every form that sends files (content, replace, assets, customer files).
 * The form is sent with XMLHttpRequest (fetch cannot report upload progress); the server
 * answers a redirect as {"redirect": url} (UploadRedirectAsJson) and the browser opens it.
 */

const mb = (bytes) => (bytes / 1048576).toFixed(bytes < 10485760 ? 1 : 0) + ' MB';

// Uploads that did not reach the app go to Settings > Problem log. Kept in the browser until the report
// itself gets through (the internet may be off now); only for the same login and for 2 days.
const REPORTS = 'upload-reports';
const meta = (name) => document.querySelector(`meta[name="${name}"]`)?.content || '';
const readReports = () => { try { return JSON.parse(localStorage.getItem(REPORTS)) || []; } catch (err) { return []; } };
const saveReports = (list) => { try { localStorage.setItem(REPORTS, JSON.stringify(list.slice(-20))); } catch (err) { /* storage off */ } };
let sendingReports = false;

async function sendReports() {
    if (sendingReports || !meta('user-id')) return;
    sendingReports = true;
    try {
        for (const item of readReports()) {
            if (item.user === meta('user-id') && item.at > Date.now() - 172800000) {
                const res = await fetch('/problems/upload', { method: 'POST', keepalive: true, credentials: 'same-origin', body: JSON.stringify(item),
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': meta('csrf-token') } });
                if (res.status >= 500 || [401, 419, 429].includes(res.status)) break; // next page load
            }
            saveReports(readReports().filter((r) => r.id !== item.id));
        }
    } catch (err) { /* still no internet: next time */ } finally { sendingReports = false; }
}

function reportUpload(url, data, percent, reason, status) {
    const file = [...data.values()].find((v) => v instanceof File && v.name);
    saveReports([...readReports(), { id: Date.now() + '-' + Math.random(), user: meta('user-id'), path: new URL(url, location.href).pathname,
        file: file?.name.slice(0, 200) ?? null, percent, reason, status: status ?? null, at: Date.now() }]);
    sendReports();
}

/** Why the connection ended: a file changed / moved after it was picked looks like a network error to the browser */
async function networkReason(data) {
    for (const value of data.values()) {
        if (!(value instanceof File) || !value.size) continue;
        try { await value.slice(0, 1).arrayBuffer(); } catch (err) { return 'file'; }
    }
    return navigator.onLine ? 'network' : 'offline';
}

// Post pictures (inputs marked data-shrink) go as JPG, at most 1440 px wide (Instagram shows no more): a big picture breaks
// on slow mobile internet. Left as they are: small JPG / WebP, pictures with see-through parts, and when JPG is not smaller.
const SHRINK_WIDTH = 1440;
const SHRINK_HEIGHT = 2560; // a 9:16 reel cover at that width
const SHRINK_OVER = 512000; // 500 KB

export async function shrinkImage(file) {
    if (!/^image\/(png|jpeg|webp)$/.test(file.type) || (file.type !== 'image/png' && file.size <= SHRINK_OVER)) return file;
    try {
        const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
        const scale = Math.min(1, SHRINK_WIDTH / bitmap.width, SHRINK_HEIGHT / bitmap.height);
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(bitmap.width * scale);
        canvas.height = Math.round(bitmap.height * scale);
        const ctx = canvas.getContext('2d', { willReadFrequently: true });
        ctx.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
        bitmap.close?.();
        if (file.type !== 'image/jpeg') {
            const pixels = ctx.getImageData(0, 0, canvas.width, canvas.height).data;
            for (let i = 3; i < pixels.length; i += 4) if (pixels[i] < 255) return file; // see-through: JPG would turn it black
        }
        const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.95));
        if (!blob || blob.size >= file.size) return file;
        return new File([blob], file.name.replace(/\.[^.]*$/, '') + '.jpg', { type: 'image/jpeg', lastModified: file.lastModified });
    } catch (err) {
        return file; // browser cannot read it: send as it is
    }
}

window.addEventListener('online', sendReports);
window.addEventListener('load', sendReports);

// A connection that dies on slow mobile internet often gives no error at all: the browser just waits.
// No byte sent for STALL ms = stuck (3 minutes: on a bad network the bytes still crawl through, 45 s cut such uploads);
// after the last byte the app answers within ANSWER ms (a video longer: it is saved first).
export const timeouts = { stall: 180000, answer: 120000, answerVideo: 300000 };

/** POST a FormData with progress. Resolves with the XHR (status, responseText). */
export function sendWithProgress(url, data, { method = 'POST', headers = {}, onProgress } = {}) {
    const xhr = new XMLHttpRequest();
    const hasVideo = [...data.values()].some((v) => v instanceof File && v.type.startsWith('video/'));
    let timer = null, timedOut = null;
    const wait = (ms, reason) => {
        clearTimeout(timer);
        timer = setTimeout(() => { timedOut = reason; xhr.abort(); }, ms);
    };
    const promise = new Promise((resolve, reject) => {
        xhr.open(method, url);
        Object.entries(headers).forEach(([k, v]) => xhr.setRequestHeader(k, v));
        let percent = 0;
        xhr.upload.onprogress = (e) => {
            if (!e.lengthComputable) return;
            percent = e.total ? Math.floor((e.loaded / e.total) * 100) : 0;
            onProgress?.(e.loaded, e.total);
            if (e.loaded < e.total) wait(timeouts.stall, 'stalled');
        };
        xhr.upload.onload = () => { percent = 100; wait(hasVideo ? timeouts.answerVideo : timeouts.answer, 'noanswer'); };
        xhr.onload = () => {
            clearTimeout(timer);
            // 403 / 419 / 422 / 500 are recorded by the app itself
            if (xhr.status === 413 || xhr.status > 500) reportUpload(url, data, percent, 'server', xhr.status);
            resolve(xhr);
        };
        xhr.onerror = async () => {
            clearTimeout(timer);
            const reason = await networkReason(data);
            reportUpload(url, data, percent, reason);
            reject(Object.assign(new Error('network'), { reason, percent }));
        };
        xhr.onabort = () => {
            clearTimeout(timer);
            if (!timedOut) return reject(new Error('aborted'));
            reportUpload(url, data, percent, timedOut);
            reject(Object.assign(new Error('network'), { reason: timedOut, percent }));
        };
        xhr.send(data);
        wait(timeouts.stall, 'stalled');
    });
    promise.abort = () => xhr.abort();
    return promise;
}

const pctDone = (q) => q('[data-pct]').textContent === '100%'; // the "server is saving" line is not true any more

function overlay(fileLabel) {
    // Full screen on purpose: a phone stops the upload when the person switches tab / app or locks the screen
    const box = document.createElement('div');
    box.className = 'fixed inset-0 z-[60] flex items-center justify-center p-4 bg-gray-900/70 backdrop-blur-sm';
    box.setAttribute('role', 'alertdialog');
    box.setAttribute('aria-modal', 'true');
    box.setAttribute('aria-live', 'polite');
    box.innerHTML = `
        <div class="card w-full max-w-lg p-6 shadow-2xl space-y-5">
            <div class="min-w-0 text-center space-y-1">
                <div class="text-xl font-bold text-gray-900" data-title>Uploading…</div>
                <div class="text-sm text-gray-500 truncate" data-file></div>
            </div>
            <div class="text-center text-5xl font-bold text-brand-600 tabular-nums" data-pct>0%</div>
            <div class="h-4 rounded-full bg-gray-100 overflow-hidden"><div data-bar class="h-full w-0 bg-brand-600 transition-[width] duration-200"></div></div>
            <div class="text-center text-sm text-gray-600 tabular-nums" data-size></div>
            <div data-warn class="rounded-xl bg-amber-50 border border-amber-200 p-3 text-sm text-amber-800 text-center">
                <strong>Keep this page open.</strong> Do not switch tab or app, and do not lock the phone until it reaches 100%: the upload stops.
            </div>
            <div class="flex flex-wrap justify-center gap-2">
                <button type="button" data-retry class="hidden px-5 min-h-[44px] rounded-xl bg-brand-600 text-white text-sm font-semibold">Try again</button>
                <button type="button" data-cancel class="px-4 min-h-[44px] rounded-xl text-sm font-semibold text-gray-600 hover:bg-gray-100">Cancel upload</button>
            </div>
        </div>`;
    box.querySelector('[data-file]').textContent = fileLabel; // file names stay text
    document.body.append(box);
    const q = (s) => box.querySelector(s);
    return {
        progress(loaded, total) {
            const pct = Math.round((loaded / total) * 100);
            q('[data-bar]').style.width = pct + '%';
            q('[data-pct]').textContent = pct + '%';
            q('[data-size]').textContent = mb(loaded) + ' of ' + mb(total);
            if (pct >= 100) {
                q('[data-title]').textContent = q('[data-title]').textContent.replace('Uploading', 'Saving');
                q('[data-size]').textContent = 'The server is saving the file. A big video can take 1-2 minutes, please wait.';
            }
        },
        step(n, total, name) {
            q('[data-title]').textContent = 'Uploading ' + n + ' of ' + total + '…';
            q('[data-file]').textContent = name;
            q('[data-bar]').style.width = '0%';
        },
        note(text) { q('[data-size]').textContent = text; },
        label(text) { q('[data-file]').textContent = text; }, // file names stay text
        fail(message, retry = null, label = 'Try again') {
            const title = q('[data-title]').textContent;
            q('[data-title]').textContent = message;
            q('[data-title]').classList.add('text-red-600');
            q('[data-warn]').classList.add('hidden');
            if (pctDone(q)) q('[data-size]').textContent = '';
            q('[data-cancel]').textContent = 'Close';
            q('[data-retry]').classList.toggle('hidden', !retry);
            q('[data-retry]').textContent = label;
            q('[data-retry]').onclick = () => {
                q('[data-title]').textContent = title.replace('Saving', 'Uploading');
                q('[data-title]').classList.remove('text-red-600');
                q('[data-warn]').classList.remove('hidden');
                q('[data-cancel]').textContent = 'Cancel upload';
                q('[data-retry]').classList.add('hidden');
                retry();
            };
        },
        onCancel(fn) { q('[data-cancel]').addEventListener('click', fn); },
        remove: () => box.remove(),
    };
}

/** While an upload runs: the screen stays on (Wake Lock, where the browser has it) and leaving the page asks first */
function keepAwake() {
    let lock = null, done = false;
    const ask = async () => {
        try { lock = await navigator.wakeLock?.request('screen'); } catch (err) { /* not allowed here */ }
        if (done) lock?.release().catch(() => {}); // finished while the lock was being asked for
    };
    const back = () => { if (document.visibilityState === 'visible') ask(); }; // the lock ends when the page is hidden
    const leave = (e) => { e.preventDefault(); e.returnValue = ''; };
    ask();
    document.addEventListener('visibilitychange', back);
    window.addEventListener('beforeunload', leave);
    return {
        release() {
            done = true;
            document.removeEventListener('visibilitychange', back);
            window.removeEventListener('beforeunload', leave);
            lock?.release().catch(() => {});
            lock = null;
        },
    };
}

const failMessage = (status) => (status === 413 ? 'File is too big for the server (max 128 MB each).'
    : status === 419 ? 'Page expired. Reload the page and try again.'
    : status >= 400 ? 'Upload failed (' + status + '). Please try again.'
    : 'Uploaded. Reload the page to see it.');

document.addEventListener('submit', async (e) => {
    const form = e.target;
    if (e.defaultPrevented || form.enctype !== 'multipart/form-data' || 'noProgress' in form.dataset) return;
    const inputs = [...form.querySelectorAll('input[type=file]')].filter((i) => i.files.length);
    if (!inputs.length) return;
    e.preventDefault();

    // Forms marked data-split-upload (assets, customer row files): one request per file, so the server's
    // per-request size limit counts each video alone. Others (a carousel's slides) go in one request.
    const split = 'splitUpload' in form.dataset && inputs.length === 1 && inputs[0].files.length > 1;
    const base = new FormData(form, e.submitter);

    const allFiles = inputs.flatMap((i) => [...i.files]);
    const ui = overlay(allFiles.length === 1 ? allFiles[0].name : allFiles.length + ' files');
    const buttons = [...form.querySelectorAll('button, [type=submit]')];
    buttons.forEach((b) => (b.disabled = true));

    // Post pictures go smaller first (the same picture is not made twice when the form is sent again)
    const shrinkInputs = inputs.filter((i) => 'shrink' in i.dataset);
    if (shrinkInputs.length) {
        const picked = shrinkInputs.flatMap((i) => [...i.files]);
        ui.note('Making pictures smaller…');
        const swap = new Map();
        for (const file of picked) swap.set(file, await shrinkImage(file));
        const before = picked.reduce((sum, f) => sum + f.size, 0), after = picked.reduce((sum, f) => sum + swap.get(f).size, 0);
        if (after < before) {
            const names = new Set(shrinkInputs.map((i) => i.name));
            const entries = [...base.entries()];
            names.forEach((name) => base.delete(name));
            entries.forEach(([key, value]) => { if (names.has(key)) base.append(key, swap.get(value) ?? value); });
            ui.label((allFiles.length === 1 ? allFiles[0].name.replace(/\.[^.]*$/, '') + '.jpg' : allFiles.length + ' files') + ' · made smaller: ' + mb(before) + ' → ' + mb(after));
        }
        ui.note('');
    }
    const files = split ? [...inputs[0].files] : [null];
    let request = null, cancelled = false, finished = false, closed = null;
    let guard = keepAwake();
    const reset = () => { guard.release(); buttons.forEach((b) => (b.disabled = false)); ui.remove(); };
    ui.onCancel(() => { if (finished) { reset(); closed?.(); return; } cancelled = true; request?.abort(); });
    const stop = (message, retry, label) => { finished = true; guard.release(); buttons.forEach((b) => (b.disabled = false)); ui.fail(message, retry, label); };

    let redirect = null;
    for (let index = 0; index < files.length; index++) {
        const file = files[index];
        const data = new FormData();
        base.forEach((value, key) => { if (!(split && key === inputs[0].name)) data.append(key, value); });
        if (split) {
            data.append(inputs[0].name, file);
            ui.step(index + 1, files.length, file.name);
        }
        const headers = { 'X-Upload-Progress': '1', Accept: 'text/html, application/json' };
        if (split) headers['X-Upload-Part'] = (index + 1) + '/' + files.length;

        let xhr;
        try {
            request = sendWithProgress(form.action, data, { headers, onProgress: (l, t) => ui.progress(l, t) });
            xhr = await request;
        } catch (err) {
            if (cancelled) {
                if (redirect) { guard.release(); window.location.href = redirect; return; } // show the files already sent
                reset();
                return;
            }
            if (err.reason === 'file') {
                stop('The file changed after you picked it. Close this, choose the file again and upload.');
                return;
            }
            if (err.percent >= 100) { // all sent, only the answer got lost: sending again could save it twice
                stop(err.reason === 'noanswer' ? 'No answer from the server. Reload the page to see if it was saved.'
                    : 'The connection broke at the end. Reload the page to see if it was saved.', () => window.location.reload(), 'Reload');
                return;
            }
            const again = await new Promise((resolve) => {
                closed = () => resolve(false);
                stop(err.reason === 'stalled' ? 'Connection stopped. Check the internet and try again.'
                    : 'Network problem. Check the internet and try again.', () => resolve(true));
            });
            closed = null;
            if (!again) {
                if (redirect) window.location.href = redirect; // show the files already sent
                return;
            }
            finished = false;
            guard = keepAwake();
            buttons.forEach((b) => (b.disabled = true));
            index--; // this file once more
            continue;
        }

        let json = null;
        try { json = JSON.parse(xhr.responseText); } catch (err) { /* HTML page */ }
        if (!json?.redirect) {
            stop((split ? 'Video ' + (index + 1) + ': ' : '') + failMessage(xhr.status));
            return;
        }
        redirect = json.redirect;
        if (json.errors) break; // validation message waits on that page
    }
    guard.release();
    window.location.href = redirect;
});
