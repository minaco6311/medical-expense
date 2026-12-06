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
            input.dispatchEvent(new Event('change', { bubbles: true }));
            input.focus();
        }
    });
});

const reviewForm = document.querySelector('[data-receipt-review-form]');
if (reviewForm) {
    const note = document.querySelector('[data-review-note]');
    const summaries = new Map([...document.querySelectorAll('[data-review-summary]')].map(row => [row.dataset.reviewSummary, row]));
    const category = reviewForm.querySelector('[data-review-field=category]');
    const excluded = reviewForm.querySelector('input[type=checkbox][name=excluded]');

    const updateReview = (field, needsReview) => {
        const row = summaries.get(field.dataset.reviewField);
        field.toggleAttribute('data-needs-review', needsReview);
        row.toggleAttribute('data-needs-review', needsReview);
        row.querySelector('.receipt-review-jump').hidden = !needsReview;
        note.hidden = !reviewForm.querySelector('[data-review-field][data-needs-review]');
    };

    // 医療機関: 一覧から選ぶか、一覧にない名前を入力する（確定時に新規登録）。どちらかがあれば要確認を外す。
    const providerField = reviewForm.querySelector('[data-review-field=provider]');
    const providerSelect = providerField?.querySelector('select[name=medical_provider_id]');
    const newProvider = providerField?.querySelector('#new_provider_name');
    const newProviderNote = providerField?.querySelector('[data-new-provider-note]');
    const providerSearch = providerField?.querySelector('[data-master-search]');
    const newProviderType = providerField?.querySelector('[data-new-provider-type]');
    const updateProvider = () => {
        const hasNew = newProvider.value.trim() !== '' && providerSelect.value === '';
        newProviderNote.hidden = !hasNew;
        if (newProviderType) {
            newProviderType.hidden = !hasNew; // 種別は新しく登録するときだけ表示する
        }
        updateReview(providerField, providerSelect.value === '' && newProvider.value.trim() === '');
    };
    if (providerField && providerSelect && newProvider && newProviderNote) {
        providerSelect.addEventListener('change', () => {
            if (providerSelect.value !== '') {
                newProvider.value = '';
            }
            updateProvider();
        });
        newProvider.addEventListener('input', () => {
            if (newProvider.value.trim() !== '' && providerSelect.value !== '') {
                providerSelect.value = '';
                providerSelect.dispatchEvent(new Event('change'));
            }
            updateProvider();
        });
        // 絞り込み欄に入れた名前を、そのまま新しい医療機関として使えるようにする。
        if (providerSearch) {
            const useSearch = document.createElement('button');
            useSearch.type = 'button';
            useSearch.className = 'button-secondary receipt-use-search';
            useSearch.hidden = true;
            providerSearch.closest('[data-master-select]').append(useSearch);
            providerSearch.addEventListener('input', () => {
                const term = providerSearch.value.trim();
                useSearch.hidden = term === '';
                useSearch.textContent = `「${term}」を新しく登録する`;
            });
            useSearch.addEventListener('click', () => {
                newProvider.value = providerSearch.value.trim();
                providerSelect.value = '';
                newProvider.dispatchEvent(new Event('input'));
                useSearch.hidden = true;
                newProvider.focus();
            });
        }
    }

    const onEdit = ({ target }) => {
        const field = target.closest('[data-review-field]');
        if (field === category || target === excluded) {
            updateReview(category, !excluded.checked && !category.querySelector('input:checked'));
        } else if (field === providerField) {
            if (providerSelect && newProvider) {
                updateProvider();
            }
        } else if (field && !target.matches('[data-master-search]')) {
            updateReview(field, target.value.trim() === '');
        }
    };
    reviewForm.addEventListener('change', onEdit, true);
    // 入力の途中でも、値が入れば要確認の表示を外す（スマートフォンでは change が確定まで遅れるため）。
    reviewForm.addEventListener('input', (event) => {
        if (event.target.matches('input[type=text], input[inputmode=numeric], input[type=date]')) {
            onEdit(event);
        }
    }, true);
}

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
