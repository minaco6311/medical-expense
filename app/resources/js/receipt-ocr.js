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
            const { label, reason, found } = await response.json();
            update(reason ? `${label}。${reason}` : Number.isInteger(found) ? `${label}（抽出 ${found}/5項目、要確認）` : label);
        } catch {
            update('通信に失敗しました。内容の確認画面から読み取りを再試行できます。');
        }
    }
}

if (jobs.length > 0) {
    void readReceipts();
}

const progress = document.querySelector('[data-ocr-progress]');
document.querySelectorAll('[data-ocr-action]').forEach((form) => {
    form.addEventListener('submit', () => {
        if (progress && navigator.onLine) {
            progress.hidden = false;
        }
    });
});
window.addEventListener('pageshow', () => {
    if (progress) {
        progress.hidden = true;
    }
});

document.querySelectorAll('[data-ocr-fill]').forEach((button) => {
    button.addEventListener('click', () => {
        const input = document.getElementById(button.dataset.ocrFill);
        if (input) {
            input.value = button.dataset.value;
            input.focus();
        }
    });
});
