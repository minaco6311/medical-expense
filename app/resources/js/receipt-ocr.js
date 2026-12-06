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

const draftTrashSelection = document.getElementById('draft-trash-selection');
if (draftTrashSelection) {
    const options = [...draftTrashSelection.elements].filter(input => input.name === 'draft_ids[]');
    const pageLabel = draftTrashSelection.querySelector('[data-draft-select-page]');
    const selectPage = pageLabel.querySelector('input');
    const count = draftTrashSelection.querySelector('[data-draft-selected-count]');
    const submit = draftTrashSelection.querySelector('button[type=submit]');

    const updateSelection = () => {
        const selected = options.filter(input => input.checked).length;
        count.textContent = `${selected}件選択中`;
        submit.disabled = selected === 0;
        selectPage.checked = selected === options.length;
        selectPage.indeterminate = selected > 0 && selected < options.length;
    };

    pageLabel.hidden = false;
    selectPage.addEventListener('change', () => {
        options.forEach(input => { input.checked = selectPage.checked; });
        updateSelection();
    });
    options.forEach(input => input.addEventListener('change', updateSelection));
    window.addEventListener('pageshow', updateSelection);
    updateSelection();
}
