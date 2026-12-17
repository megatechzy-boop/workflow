import './bootstrap';

import Alpine from 'alpinejs';
import { sendWithProgress } from './upload-progress';
import './file-drop';
import './video-tile';
import './share-document';
import { appAlert, appConfirm } from './confirm-dialog';

window.Alpine = Alpine;
window.appAlert = appAlert;
window.appConfirm = appConfirm;
window.sendWithProgress = sendWithProgress; // chat file / voice note

// Carousel => PDF (LinkedIn). jsPDF loads only on click.
window.downloadCarouselPdf = (...args) => import('./carousel-pdf').then((m) => m.default(...args));
// Invoice UPI QR: the library loads only on pages that show one
window.renderQr = (img, text, width = 260) => import('qrcode').then((m) => m.toDataURL(text, { margin: 1, width })).then((url) => { img.src = url; });
// Invoice / receipt => A4 PDF
window.downloadDocPdf = (...args) => import('./doc-pdf').then((m) => m.default(...args));
window.sendDocPdf = (...args) => import('./doc-pdf').then((m) => m.sendDocPdf(...args));

// "← Back" (x-back): to the page this one was opened from, when that is a page of the app (and not this same page
// again after a save, nor login / check-in); else the link's own page. history.back() keeps that page's tab / filter.
document.addEventListener('click', (e) => {
    const link = e.target.closest?.('a[data-back]');
    if (!link || e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return;
    let from = null;
    try { from = new URL(document.referrer); } catch (err) { return; }
    if (from.origin !== location.origin || from.pathname === location.pathname || history.length < 2
        || ['/login', '/check-in'].includes(from.pathname)) return;
    e.preventDefault();
    history.back();
});

// No double submit: a second tap on Approve / Revision / Save used to send the form twice
// (the second one then failed). Buttons are disabled after the browser has read the clicked one.
document.addEventListener('submit', (e) => {
    if (e.defaultPrevented || (e.target.method || '').toLowerCase() !== 'post') return;
    setTimeout(() => e.target.querySelectorAll('button:not([disabled]), [type=submit]:not([disabled])').forEach((b) => {
        b.disabled = true;
        b.dataset.sentOnce = '1';
    }));
});
// Back button restores the page from cache: enable the buttons this code disabled
window.addEventListener('pageshow', (e) => e.persisted && document.querySelectorAll('[data-sent-once]').forEach((b) => {
    b.disabled = false;
    delete b.dataset.sentOnce;
}));

Alpine.start();
