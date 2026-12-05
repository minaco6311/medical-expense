import './receipt-ocr.js';
import './pwa.js';
import './excel-export.js';
import '../css/theme.css';
import '../css/summary.css';
import '../css/families.css';
import '../css/excel.css';

document.documentElement.dataset.appReady = 'true';

/** テーマ: system（OS連動）/ light / dark。選択は localStorage に保存する。 */
const themeKey = 'theme-preference';
const readTheme = () => {
    try {
        const value = localStorage.getItem(themeKey);
        return ['light', 'dark'].includes(value) ? value : 'system';
    } catch {
        return 'system';
    }
};
const media = window.matchMedia('(prefers-color-scheme: dark)');
let theme = readTheme();
const applyTheme = () => {
    document.documentElement.dataset.theme = theme === 'system' ? (media.matches ? 'dark' : 'light') : theme;
};
applyTheme();
media.addEventListener('change', applyTheme);
document.querySelectorAll('input[name="theme-choice"]').forEach((radio) => {
    radio.checked = radio.value === theme;
    radio.addEventListener('change', () => {
        theme = radio.value;
        try {
            if (radio.value === 'system') {
                localStorage.removeItem(themeKey);
            } else {
                localStorage.setItem(themeKey, radio.value);
            }
        } catch {
            // 保存できない環境では、このページの間だけ反映する
        }
        applyTheme();
    });
});

/** 表は横スクロール枠で包み、画面全体の横溢れを防ぐ（キーボードでもスクロール可能）。 */
document.querySelectorAll('table:not([data-fit-table])').forEach((table) => {
    if (table.parentElement?.classList.contains('table-scroll')) {
        return;
    }
    const wrap = document.createElement('div');
    wrap.className = 'table-scroll';
    wrap.tabIndex = 0;
    wrap.setAttribute('role', 'group');
    const caption = table.querySelector('caption')?.textContent.trim();
    wrap.setAttribute('aria-label', caption ? `${caption}（横にスクロールできます）` : '表（横にスクロールできます）');
    table.replaceWith(wrap);
    wrap.append(table);
});

document.querySelectorAll('[data-family-select]').forEach((select) => {
    const dot = document.getElementById(select.dataset.familySelect);
    const update = () => {
        const color = select.selectedOptions[0]?.dataset.familyColor;
        dot.hidden = !color;
        if (color) {
            dot.style.setProperty('--family-color', color);
        }
    };
    select.addEventListener('change', update);
    update();
});

/** 送信中は二重送信を防ぎ、状態を読み上げ領域に出す（検証エラーで戻った場合は pageshow で解除）。 */
document.querySelectorAll('form[method="POST" i]:not([data-download])').forEach((form) => {
    form.addEventListener('submit', (event) => {
        if (event.defaultPrevented || form.hasAttribute('aria-busy')) {
            event.preventDefault();
            return;
        }
        if (!navigator.onLine) {
            event.preventDefault();
            const live = document.getElementById('live-alert');
            if (live) {
                live.textContent = '通信できません。接続を確認してからもう一度お試しください。';
            }
            return;
        }
        const live = document.getElementById('live-status');
        if (live) {
            live.textContent = '処理中です。しばらくお待ちください。';
        }
        form.setAttribute('aria-busy', 'true');
    });
});
window.addEventListener('pageshow', () => {
    const live = document.getElementById('live-status');
    if (live) {
        live.textContent = '';
    }
    document.querySelectorAll('form[aria-busy]').forEach((form) => form.removeAttribute('aria-busy'));
});
window.addEventListener('offline', () => {
    const live = document.getElementById('live-alert');
    if (live) {
        live.textContent = '通信できません。接続を確認してからもう一度お試しください。';
    }
});
window.addEventListener('online', () => {
    const live = document.getElementById('live-alert');
    if (live) {
        live.textContent = '';
    }
});

document.querySelectorAll('[data-allocations-form]').forEach((form) => {
    form.addEventListener('submit', (event) => {
        if (event.defaultPrevented) {
            return;
        }
        const amounts = {};
        const inputs = form.querySelectorAll('[data-expense-id]');
        inputs.forEach((input) => {
            if (input.value !== '' && Number(input.value) !== 0) {
                amounts[input.dataset.expenseId] = input.value;
            }
            input.disabled = true;
        });
        const payload = document.createElement('input');
        payload.type = 'hidden';
        payload.name = 'allocations_json';
        payload.value = JSON.stringify(amounts);
        form.append(payload);
    });
});

const debounce = (fn, wait = 250) => {
    let timer;
    return (...args) => {
        clearTimeout(timer);
        timer = setTimeout(() => fn(...args), wait);
    };
};

/** 候補 JSON を取得する（同一オリジン・ログイン中ユーザーの分のみ返る）。 */
const fetchCandidates = async (baseUrl, params) => {
    const url = new URL(baseUrl, window.location.origin);
    Object.entries(params).forEach(([key, value]) => {
        if (value !== null && value !== undefined && value !== '') {
            url.searchParams.set(key, value);
        }
    });
    const response = await fetch(url, {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        cache: 'no-store',
    });
    if (!response.ok) {
        throw new Error('候補を読み込めませんでした。');
    }
    const json = await response.json();
    return Array.isArray(json.data) ? json.data : [];
};

/** <x-master-select>: 検索欄の入力でサーバー側の正規化検索を使って選択肢を絞り込む。 */
document.querySelectorAll('[data-master-select]').forEach((wrapper) => {
    const search = wrapper.querySelector('[data-master-search]');
    const select = wrapper.querySelector('select');
    if (!search || !select) {
        return;
    }

    search.addEventListener('input', debounce(async () => {
        const term = search.value;
        const error = wrapper.querySelector('[data-master-error]');
        let items;
        try {
            items = await fetchCandidates(wrapper.dataset.candidatesUrl, { q: term, selected: select.value });
        } catch {
            error.textContent = '候補の検索に失敗しました。現在の選択肢を利用できます。';
            error.hidden = false;
            return;
        }
        if (term !== search.value) {
            return;
        }
        error.hidden = true;
        const selected = select.value;
        const placeholder = select.querySelector('option[value=""]');
        const current = select.querySelector(`option[value="${CSS.escape(selected)}"]`);

        select.replaceChildren();
        if (placeholder) {
            select.append(placeholder);
        }
        if (current && selected !== '' && !items.some((item) => String(item.id) === selected)) {
            select.append(current); // 選択中の値は絞り込み結果に無くても残す
        }
        items.forEach((item) => {
            const option = document.createElement('option');
            option.value = String(item.id);
            option.textContent = item.name + (item.archived ? '（アーカイブ済み）' : '');
            if (typeof item.color === 'string' && /^#[\da-f]{6}$/i.test(item.color)) {
                option.dataset.familyColor = item.color;
            }
            option.selected = String(item.id) === selected;
            select.append(option);
        });
        if (select.hasAttribute('data-family-select')) {
            select.dispatchEvent(new Event('change'));
        }
    }));
});

/** 追加・編集フォーム: 入力中の名前に似た登録済みの名前を表示する（保存時の確認はサーバー側で行う）。 */
document.querySelectorAll('form[data-duplicate-check]').forEach((form) => {
    const input = form.querySelector('[data-duplicate-input]');
    const hint = form.querySelector('[data-duplicate-hint]');
    if (!input || !hint) {
        return;
    }
    const currentId = form.dataset.currentId ?? '';

    input.addEventListener('input', debounce(async () => {
        const term = input.value.trim();
        let items;
        try {
            items = term === ''
                ? []
                : (await fetchCandidates(form.dataset.duplicateCheck, { q: term, include_archived: 1 }))
                    .filter((item) => String(item.id) !== currentId);
        } catch {
            hint.textContent = '候補の取得に失敗しました。登録時に重複を確認します。';
            hint.hidden = false;
            return;
        }
        if (term !== input.value.trim()) {
            return;
        }

        hint.replaceChildren();
        hint.hidden = items.length === 0;
        if (items.length === 0) {
            return;
        }

        const heading = document.createElement('p');
        heading.textContent = '似た名前の登録があります:';
        const list = document.createElement('ul');
        items.slice(0, 5).forEach((item) => {
            const li = document.createElement('li');
            const link = document.createElement('a');
            link.href = item.edit_url;
            link.textContent = item.name;
            li.append(link);
            const notes = [];
            if (item.exact_match) {
                notes.push('同じ名前');
            }
            if (item.archived) {
                notes.push('アーカイブ済み');
            }
            if (notes.length > 0) {
                li.append(`（${notes.join('・')}）`);
            }
            list.append(li);
        });
        hint.append(heading, list);
    }));
});
