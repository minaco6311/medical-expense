const jobs = document.querySelectorAll('[data-ocr-url]');

async function readReceipts() {
    const token = document.querySelector('meta[name="csrf-token"]')?.content;
    if (!token) {
        return;
    }

    for (const job of jobs) {
        const labels = document.querySelectorAll(`[data-draft-state="${CSS.escape(job.dataset.draftState)}"]`);
        const update = (message) => labels.forEach((label) => { label.textContent = message; });
        update('読み取り中');

        try {
            const response = await fetch(job.dataset.ocrUrl, {
                method: 'POST',
                cache: 'no-store',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token },
            });
            if (!response.ok) {
                throw new Error('OCR request failed.');
            }
            const { label, reason } = await response.json();
            update(reason ? `${label}。${reason}` : label);
        } catch {
            update('通信に失敗しました。内容の確認画面から読み取りを再試行できます。');
        }
    }
}

if (jobs.length > 0) {
    void readReceipts();
}
