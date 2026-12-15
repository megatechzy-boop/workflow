// Sales > Documents "WhatsApp" button. On a phone the file itself goes through the phone's share menu
// (pick WhatsApp + the client); elsewhere, or when the phone cannot share files, WhatsApp opens with the
// document's title + its 7-day link. Buttons: data-share-file (file URL), data-share-name, data-share-type, data-share-wa (wa.me link).
document.addEventListener('click', async (e) => {
    const btn = e.target.closest('[data-share-file]');
    if (!btn) return;
    e.preventDefault();
    const { shareFile, shareName, shareType, shareWa } = btn.dataset;
    const phone = window.matchMedia('(pointer: coarse)').matches;

    if (phone && navigator.canShare && navigator.canShare({ files: [new File([''], shareName, { type: shareType })] })) {
        const label = btn.innerHTML;
        btn.disabled = true;
        btn.textContent = 'Getting file…';
        try {
            const res = await fetch(shareFile, { credentials: 'same-origin' });
            if (!res.ok) throw new Error('HTTP ' + res.status);
            const file = new File([await res.blob()], shareName, { type: shareType });
            await navigator.share({ files: [file] });
            return;
        } catch (err) {
            if (err.name === 'AbortError') return; // closed the share menu
        } finally {
            btn.disabled = false;
            btn.innerHTML = label;
        }
    }
    // A link is sent instead (laptop, or the phone could not share the file)
    if (phone) {
        window.location.href = shareWa;
    } else {
        window.open(shareWa, '_blank', 'noopener');
    }
});
