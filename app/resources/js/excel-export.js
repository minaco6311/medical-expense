const options = document.querySelector('[data-excel-options]');
const form = document.querySelector('[data-excel-download]');
const confirm = form?.elements.confirm;
const button = form?.querySelector('button[type="submit"]');
let busy = false;
let updating = false;

function syncConfirmation() {
    if (button) {
        button.disabled = busy || updating || !confirm.checked;
    }
}

if (options) {
    options.querySelector('[data-excel-update]').hidden = true;
    options.addEventListener('change', event => {
        if (event.target.name === 'mode') {
            options.action = new URL('#excel-preview', options.action).href;
        }
        options.requestSubmit();
    });
    options.addEventListener('submit', event => {
        if (busy || updating) {
            event.preventDefault();
            return;
        }
        updating = true;
        if (confirm) {
            confirm.checked = false;
        }
        syncConfirmation();
    });
}

if (form) {
    const status = form.querySelector('[data-excel-download-status]');
    const error = form.querySelector('[data-excel-download-error]');
    const setMessage = (target, message) => {
        target.textContent = message;
        target.hidden = !message;
    };
    confirm.checked = false;
    syncConfirmation();
    confirm.addEventListener('change', syncConfirmation);

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy || updating || !confirm.checked) {
            return;
        }

        const data = new FormData(form);
        busy = true;
        form.setAttribute('aria-busy', 'true');
        syncConfirmation();
        setMessage(error, '');
        setMessage(status, 'Excelファイルを作成しています。');

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                headers: { Accept: 'application/json' },
                body: data,
                cache: 'no-store',
            });
            if (!response.ok) {
                const data = [409, 422].includes(response.status)
                    ? await response.json().catch(() => null)
                    : null;
                const message = response.status === 401 || response.status === 419
                    ? 'ログイン画面から入り直し、出力内容をもう一度確認してください。'
                    : response.status === 429 ? '続けて出力する場合は、少し待ってからお試しください。' : null;
                throw new Error(data?.message ?? message ?? 'Excelを出力できませんでした。時間をおいてお試しください。');
            }

            const filename = response.headers.get('Content-Disposition')?.match(/filename="(medical-expense-\d{4}-(?:summary|details)\.xlsx)"/)?.[1];
            if (!filename) {
                throw new Error('Excelを受け取れませんでした。ページを更新してお試しください。');
            }

            const url = URL.createObjectURL(await response.blob());
            const link = document.createElement('a');
            link.href = url;
            link.download = filename;
            document.body.append(link);
            link.click();
            link.remove();
            setTimeout(() => URL.revokeObjectURL(url), 60_000);

            setMessage(status, 'Excelのダウンロードを開始しました。');
            await refreshHistory().catch(() => {
                setMessage(status, 'Excelのダウンロードを開始しました。最新の出力履歴は、ページを再読み込みすると表示されます。');
            });
        } catch (failure) {
            setMessage(status, '');
            setMessage(error, failure instanceof TypeError
                ? '通信できませんでした。接続を確認してからお試しください。'
                : failure.message);
        } finally {
            confirm.checked = false;
            busy = false;
            form.removeAttribute('aria-busy');
            syncConfirmation();
        }
    });
}

async function refreshHistory() {
    const url = new URL(window.location.href);
    url.searchParams.delete('history_page');
    const response = await fetch(url, { cache: 'no-store' });
    if (!response.ok) {
        throw new Error();
    }
    const replacement = new DOMParser().parseFromString(await response.text(), 'text/html').querySelector('#excel-history');
    if (!replacement) {
        throw new Error();
    }

    document.querySelector('#excel-history').replaceWith(replacement);
    window.history.replaceState(window.history.state, '', url);
}
