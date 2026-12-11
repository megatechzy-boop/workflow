import { jsPDF } from 'jspdf';
import html2canvas from 'html2canvas';

/**
 * Invoice / receipt page => A4 PDF, built in the browser. The page is drawn as an image
 * (standard PDF fonts have no ₹ sign); a long document is split over several pages.
 */
export default async function docPdf(element, filename) {
    (await buildPdf(element)).save(filename);
}

/** "Send on WhatsApp": the same PDF, posted to the app, which sends it to the client's phone */
export async function sendDocPdf(element, filename, url) {
    const body = new FormData();
    body.append('file', new File([(await buildPdf(element)).output('blob')], filename, { type: 'application/pdf' }));
    try {
        const response = await fetch(url, { method: 'POST', body, headers: {
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, Accept: 'application/json' } });
        const data = await response.json().catch(() => ({}));
        say(data.message || (response.ok ? 'Sent.' : 'Not sent (error ' + response.status + '). Try again.'), response.ok);
    } catch (e) {
        say('Not sent: no internet connection. Try again.', false);
    }
}

/** The document page has no app styles: the answer goes in its top bar */
function say(text, ok) {
    const note = document.getElementById('doc-note');
    note.textContent = text;
    note.style.color = ok ? '#166534' : '#b91c1c';
}

async function buildPdf(element) {
    const canvas = await html2canvas(element, { scale: 2, backgroundColor: '#ffffff' });
    const doc = new jsPDF({ unit: 'pt', format: 'a4' });
    const pageWidth = doc.internal.pageSize.getWidth();
    const pageHeight = doc.internal.pageSize.getHeight();
    const sliceHeight = Math.floor(canvas.width * (pageHeight / pageWidth)); // canvas px per PDF page

    for (let y = 0; y < canvas.height; y += sliceHeight) {
        const slice = document.createElement('canvas');
        slice.width = canvas.width;
        slice.height = Math.min(sliceHeight, canvas.height - y);
        slice.getContext('2d').drawImage(canvas, 0, y, canvas.width, slice.height, 0, 0, canvas.width, slice.height);
        if (y > 0) {
            doc.addPage();
        }
        doc.addImage(slice.toDataURL('image/jpeg', 0.92), 'JPEG', 0, 0, pageWidth, slice.height * (pageWidth / canvas.width));
    }
    return doc;
}
