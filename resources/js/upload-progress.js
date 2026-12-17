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

window.addEventListener('online', sendReports);
window.addEventListener('load', sendReports);

// A connection that dies on slow mobile internet often gives no error at all: the browser just waits.
// No byte sent for STALL ms = stuck (3 minutes: on a bad network the bytes still crawl through, 45 s cut such uploads);
// after the last byte the app answers within ANSWER ms (a video longer: it is saved first).
export const timeouts = { stall: 180000, answer: 120000, answerVideo: 300000 };

/** POST a FormData with progress. Resolves with the XHR (status, responseText). */
export function sendWithProgress(url, data, { method = 'POST', headers = {}, onProgress, report = true, stall = timeouts.stall } = {}) {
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
            if (e.loaded < e.total) wait(stall, 'stalled');
        };
        xhr.upload.onload = () => { percent = 100; wait(hasVideo ? timeouts.answerVideo : timeouts.answer, 'noanswer'); };
        xhr.onload = () => {
            clearTimeout(timer);
            // 403 / 419 / 422 / 500 are recorded by the app itself
            if (report && (xhr.status === 413 || xhr.status > 500)) reportUpload(url, data, percent, 'server', xhr.status);
            resolve(xhr);
        };
        xhr.onerror = async () => {
            clearTimeout(timer);
            const reason = await networkReason(data);
            if (report) reportUpload(url, data, percent, reason);
            reject(Object.assign(new Error('network'), { reason, percent }));
        };
        xhr.onabort = () => {
            clearTimeout(timer);
            if (!timedOut) return reject(new Error('aborted'));
            if (report) reportUpload(url, data, percent, timedOut);
            reject(Object.assign(new Error('network'), { reason: timedOut, percent }));
        };
        xhr.send(data);
        wait(stall, 'stalled');
    });
    promise.abort = () => xhr.abort();
    return promise;
}

// Files go to the server in 5 MB pieces first (logged-in pages): on a weak network (Jio) a broken connection then
// only sends that piece again, by itself, instead of the whole video from 0%. The form follows with the pieces' ids
// (App\Http\Middleware\AssembleChunkedUploads joins them, so the controllers see a normal upload).
export const CHUNK = 5 * 1048576;
const CHUNK_URL = '/upload-chunk';
const GIVE_UP = 600000; // 10 minutes without one piece getting through: stop and offer "Try again" (it goes on from that piece)
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const uuid = () => (crypto.randomUUID ? crypto.randomUUID()
    : '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, (c) => (c ^ (crypto.getRandomValues(new Uint8Array(1))[0] & (15 >> (c / 4)))).toString(16)));

function waitOnline(ms) {
    if (navigator.onLine) return sleep(ms);
    return new Promise((resolve) => {
        const done = () => { window.removeEventListener('online', done); clearTimeout(t); resolve(); };
        const t = setTimeout(done, 60000);
        window.addEventListener('online', done);
    });
}

/**
 * Send every File of `data` in pieces; returns a new FormData with _chunked[...] in place of the files.
 * `state` (per File) remembers the pieces already sent, so "Try again" goes on from there.
 * Throws {reason, status} when it gives up, Error('aborted') on Cancel.
 */
async function sendInPieces(data, state, { onProgress, onWaiting, isCancelled, setRequest }) {
    const files = [...data.entries()].filter(([, v]) => v instanceof File && v.size > 0);
    const total = files.reduce((n, [, f]) => n + f.size, 0);
    const doneBytes = () => files.reduce((n, [, f]) => n + Math.min(f.size, (state.get(f)?.next ?? 0) * CHUNK), 0);
    let lastOk = Date.now(), tries = 0;

    for (const [, file] of files) {
        if (!state.has(file)) state.set(file, { id: uuid(), next: 0 });
        const s = state.get(file);
        const count = Math.ceil(file.size / CHUNK);
        while (s.next < count) {
            if (isCancelled()) throw new Error('aborted');
            const piece = new FormData();
            piece.append('id', s.id);
            piece.append('index', s.next);
            piece.append('total', count);
            piece.append('chunk', file.slice(s.next * CHUNK, (s.next + 1) * CHUNK), 'blob');
            const before = doneBytes();
            let status = 0, reason = null;
            try {
                const req = sendWithProgress(CHUNK_URL, piece, {
                    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': meta('csrf-token') }, report: false, stall: 60000,
                    onProgress: (l) => onProgress(before + l * 0.98, total), // the multipart wrapping is a little bigger than the piece
                });
                setRequest(req);
                status = (await req).status;
            } catch (err) {
                if (isCancelled() || err.message === 'aborted') throw new Error('aborted');
                if (err.reason === 'file') throw err;
                reason = err.reason || 'network';
            }
            if (status === 200) {
                s.next++;
                tries = 0;
                lastOk = Date.now();
                onProgress(doneBytes(), total);
                continue;
            }
            if ([403, 413, 419, 422].includes(status)) throw Object.assign(new Error('refused'), { status });
            // network broke, stuck, or the server had a moment (5xx / 429): wait and send this piece again
            if (Date.now() - lastOk > GIVE_UP) throw Object.assign(new Error('network'), { reason: reason || 'server', status, percent: Math.floor((doneBytes() / total) * 100) });
            tries++;
            onWaiting(tries);
            await waitOnline(Math.min(30000, 2000 * 2 ** Math.min(tries - 1, 4)));
        }
    }
    onProgress(total, total);

    const out = new FormData();
    let n = 0;
    for (const [key, value] of data.entries()) {
        if (value instanceof File && value.size > 0) {
            const p = `_chunked[${n++}]`;
            out.append(p + '[field]', key);
            out.append(p + '[id]', state.get(value).id);
            out.append(p + '[total]', Math.ceil(value.size / CHUNK));
            out.append(p + '[name]', value.name);
            out.append(p + '[type]', value.type);
        } else if (!(value instanceof File)) {
            out.append(key, value);
        }
    }
    return out;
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
        waiting(tries) {
            q('[data-size]').textContent = 'Internet problem. Trying again by itself (' + tries + ')… keep this page open.';
        },
        step(n, total, name) {
            q('[data-title]').textContent = 'Uploading ' + n + ' of ' + total + '…';
            q('[data-file]').textContent = name;
            q('[data-bar]').style.width = '0%';
        },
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

// Said before the upload starts too: once a file is picked, a line under it (the progress card says it again)
const HINT = 'Keep this page open until the upload reaches 100%: do not switch tab or app, and do not lock the phone.';
document.addEventListener('change', (e) => {
    const input = e.target;
    const form = input.form;
    if (!(input instanceof HTMLInputElement) || input.type !== 'file' || !form || form.enctype !== 'multipart/form-data'
        || 'noProgress' in form.dataset || input.classList.contains('sr-only')) return; // a button that uploads at once: the card says it
    let hint = form.querySelector('[data-upload-hint]');
    const picked = [...form.querySelectorAll('input[type=file]')].some((i) => i.files.length);
    if (!picked) { hint?.remove(); return; }
    if (hint) return;
    hint = document.createElement('p');
    hint.dataset.uploadHint = '';
    hint.className = 'mt-2 text-xs font-medium text-amber-700';
    hint.textContent = HINT;
    input.insertAdjacentElement('afterend', hint);
});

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

    const files = split ? [...inputs[0].files] : [null];
    let request = null, cancelled = false, finished = false, closed = null;
    const pieces = meta('user-id') ? new Map() : null; // logged in: files go in 5 MB pieces first (sendInPieces)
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
            let body = data;
            if (pieces) {
                try {
                    body = await sendInPieces(data, pieces, {
                        onProgress: (l, t) => ui.progress(l, t), onWaiting: (n) => ui.waiting(n),
                        isCancelled: () => cancelled, setRequest: (r) => { request = r; },
                    });
                } catch (err) {
                    if (err.status) { stop((split ? 'Video ' + (index + 1) + ': ' : '') + failMessage(err.status)); return; }
                    if (err.reason && err.reason !== 'file') reportUpload(form.action, data, err.percent ?? 0, err.reason, null);
                    throw Object.assign(err, { percent: 0 }); // nothing saved yet: "Try again" goes on from the last piece
                }
            }
            request = sendWithProgress(form.action, body, { headers, onProgress: pieces ? null : (l, t) => ui.progress(l, t) });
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
