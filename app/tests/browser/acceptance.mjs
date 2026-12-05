import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

if (process.env.MEDICAL_EXPENSE_COMPOSE_PROJECT === 'medical-expense-local') {
    throw new Error('書き込みを伴うPlaywrightは、利用用とは別のComposeプロジェクトで実行してください。');
}

const baseURL = 'http://127.0.0.1:8080';
const receiptFixture = fileURLToPath(new URL('./fixtures/synthetic-receipt.png', import.meta.url));
const viewports = [
    { width: 1440, height: 1000 },
    { width: 375, height: 812 },
];

async function login(page, account) {
    await page.goto('/login');
    await page.getByRole('button', { name: `合成ユーザー${account}でログイン` }).click();
    await page.waitForURL(baseURL + '/');
}

async function masterRecords(page, suffix) {
    const family = `合成ＡＢ ${suffix}`;
    await page.goto('/family-members/create');
    await page.getByLabel('名前（必須）').fill(family);
    await page.getByLabel('Excel用名称（任意）').fill('合成家族');
    await page.getByRole('button', { name: '登録する' }).click();
    await page.waitForURL('**/family-members');

    const query = encodeURIComponent(`合成ab${suffix}`);
    const response = await page.request.get(`/family-members/candidates?q=${query}`);
    assert.equal(response.status(), 200);
    const results = (await response.json()).data;
    assert.equal(results.length, 1);
    assert.equal(results[0].name, family);
    const familyId = results[0].id;

    const provider = `検証病院 ${suffix}`;
    await page.goto('/medical-providers/create');
    await page.getByLabel('名前（必須）').fill(provider);
    await page.getByLabel('Excel用名称（任意）').fill('検証病院');
    await page.getByLabel('種別（必須）').selectOption('hospital');
    await page.getByRole('button', { name: '登録する' }).click();
    await page.waitForURL('**/medical-providers');
    const providerRow = page.getByRole('row').filter({ hasText: provider });
    await providerRow.getByRole('link', { name: '編集' }).click();
    await page.getByLabel('Excel用名称（任意）').fill('検証中央病院');
    await page.getByRole('button', { name: '更新する' }).click();
    await page.getByRole('status').filter({ hasText: '更新しました' }).waitFor();

    return { family, familyId, query, provider };
}

async function checkOtherAccount(page, masters, receiptUrl, allocationUrl) {
    await page.getByRole('link', { name: '設定', exact: true }).click();
    await page.getByRole('button', { name: 'ログアウト' }).click();
    await login(page, 'B');
    const response = await page.request.get(`/family-members/candidates?q=${masters.query}`);
    assert.equal(response.status(), 200);
    assert.deepEqual((await response.json()).data, []);
    assert.equal((await page.request.get(receiptUrl)).status(), 404);
    assert.equal((await page.request.get(allocationUrl)).status(), 404);
}

async function expenseRecords(page, masters, suffix, year) {
    await page.goto('/expenses/create');
    await page.getByRole('button', { name: '確定して保存' }).click();
    await page.getByRole('alert').filter({ hasText: '支払額' }).waitFor();
    await page.locator('select[name="family_member_id"]').selectOption(String(masters.familyId));
    await page.locator('select[name="medical_provider_id"]').selectOption({ label: masters.provider });
    await page.getByLabel('通院日', { exact: true }).fill(`${year}-02-29`);
    await page.getByLabel('支払額（円）').fill('1200');
    await page.getByLabel('診療・治療', { exact: true }).check();
    const notes = `Playwright 合成記録 ${suffix}`;
    await page.getByLabel('備考').fill(notes);
    await page.getByRole('button', { name: '確定して保存' }).click();
    await page.waitForURL('**/expenses');

    await page.locator('input[name="q"]').fill(notes);
    await page.getByRole('button', { name: '検索', exact: true }).click();
    await page.waitForURL(url => url.searchParams.get('q') === notes);
    const row = page.getByRole('row').filter({ hasText: masters.family });
    await row.getByRole('link', { name: '詳細' }).click();
    await page.getByText(notes, { exact: true }).waitFor();
    const detailUrl = page.url();

    await page.getByLabel('画像をアップロードする').setInputFiles(receiptFixture);
    await page.getByRole('button', { name: 'アップロードする', exact: true }).click();
    await page.getByRole('status').filter({ hasText: '領収書の画像を保存しました' }).waitFor();
    const receiptUrl = await page.getByRole('link', { name: '原寸で開く' }).getAttribute('href');
    assert.ok(receiptUrl);
    const imageResponse = await page.request.get(receiptUrl);
    assert.ok(imageResponse.ok());
    assert.match(imageResponse.headers()['cache-control'] ?? '', /\bno-store\b/);
    assert.equal(imageResponse.headers()['content-type'], 'image/png');

    await page.getByRole('link', { name: '編集', exact: true }).click();
    await page.getByLabel('支払額（円）').fill('1350');
    await page.getByLabel('対象額（円）').fill('1350');
    await page.getByRole('button', { name: '更新する' }).click();
    await page.getByRole('status').filter({ hasText: '更新しました' }).waitFor();
    await page.goto(detailUrl);
    await page.getByRole('main').getByText('1,350円', { exact: true }).first().waitFor();

    await page.getByRole('button', { name: 'ゴミ箱へ', exact: true }).click();
    await page.waitForURL('**/expenses');
    assert.equal(await page.goto(detailUrl).then(response => response.status()), 404);
    await page.goto('/expenses/trash');
    await page.getByRole('row').filter({ hasText: masters.family }).getByRole('button', { name: '復元', exact: true }).click();
    await page.getByRole('status').filter({ hasText: '復元しました' }).waitFor();
    assert.equal(await page.goto(detailUrl).then(response => response.status()), 200);
    assert.equal((await page.request.get(receiptUrl)).status(), 200);
    return { receiptUrl, expenseId: new URL(detailUrl).pathname.split('/').at(-1) };
}

async function compensationWorkflow(page, expenseId, suffix, year) {
    await page.goto(`/compensations/create?year=${year}`);
    await page.getByLabel('金額（円）', { exact: true }).fill('5000');
    await page.getByLabel('備考').fill(`合成給付 ${suffix}`);
    await page.getByRole('button', { name: '登録する', exact: true }).click();
    await page.waitForURL('**/compensations/*/allocations');
    const allocationUrl = page.url();
    await page.locator(`input[data-expense-id="${expenseId}"]`).fill('5000');
    await page.getByRole('button', { name: '配賦を保存', exact: true }).click();
    await page.getByRole('status').filter({ hasText: '配賦を更新しました' }).waitFor();

    const report = page.getByRole('region', { name: '記録ごとの配賦と適用額' });
    const row = report.getByRole('row').filter({ has: page.getByRole('link', { name: `#${expenseId}`, exact: true }) });
    const cells = row.getByRole('cell');
    assert.equal(await cells.nth(5).textContent(), '5,000円');
    assert.equal(await cells.nth(6).textContent(), '1,350円');
    assert.equal(await cells.nth(7).textContent(), '3,650円');
    assert.equal(await cells.nth(8).textContent(), '0円');

    return allocationUrl;
}

async function receiptOcrWorkflow(page, masters, suffix, year) {
    await page.goto('/drafts');
    assert.equal(await page.locator('#camera').getAttribute('capture'), 'environment');
    await page.locator('#library').setInputFiles(receiptFixture);
    await page.getByRole('button', { name: '取り込んで読み取る' }).click();
    const results = page.getByRole('region', { name: '取り込み結果' });
    await results.getByRole('status').filter({ hasText: '読み取り完了' }).waitFor();
    const review = results.getByRole('link', { name: '内容を確認する' });
    const actionBox = await review.boundingBox();
    const resultBox = await results.getByRole('listitem').boundingBox();
    assert.ok(actionBox.height >= 44, '確認へのタップ領域');
    assert.equal(await review.evaluate(link => getComputedStyle(link).backgroundColor), 'rgb(52, 76, 107)');
    assert.ok(actionBox.x + actionBox.width <= resultBox.x + resultBox.width, '確認ボタンが結果の枠内に収まる');
    if (page.viewportSize().width <= 600) {
        assert.ok(actionBox.width >= resultBox.width - 30, 'スマートフォンの確認ボタンは行の幅いっぱい');
    }
    await review.click();
    const draftUrl = page.url();
    const preview = page.getByRole('link', { name: '画像を拡大して開く' });
    await preview.locator('img').evaluate(image => image.decode());
    const previewBox = await preview.locator('img').boundingBox();
    const candidates = page.getByRole('region', { name: /読み取り結果/ });
    assert.ok(await candidates.getByText(/抽出できた項目/).isVisible());
    if (page.viewportSize().width < 800) {
        assert.ok(previewBox.height <= 85, 'スマートフォンのプレビューはコンパクト');
        assert.ok(previewBox.y < (await candidates.boundingBox()).y);
    } else {
        assert.ok(previewBox.x < (await candidates.boundingBox()).x, 'PCは左右に並ぶ');
    }
    assert.equal(await page.locator('input[name="reviewed"]').isChecked(), false);
    for (const candidate of ['標本中央病院', '2024-02-29', '3,600円']) {
        await candidates.getByText(candidate, { exact: false }).waitFor();
    }
    assert.match((await candidates.innerText()).replace(/\s+/gu, ''), /テストハナコ/u);
    await page.getByLabel('通院日（支払日）').fill(`${year}-02-29`);
    await page.locator('select[name="family_member_id"]').selectOption(String(masters.familyId));
    await page.locator('select[name="medical_provider_id"]').selectOption({ label: masters.provider });
    await page.getByLabel('支払額（円）', { exact: true }).fill('3700');
    await page.getByText('対象外・備考・交通費など', { exact: true }).click();
    await page.getByLabel('控除対象額（円）', { exact: true }).fill('3500');
    await page.locator('input[name="categories[]"][value="treatment"]').check();
    const notes = `OCR 合成記録 ${suffix}`;
    await page.getByLabel('備考').fill(notes);
    await page.getByRole('button', { name: '下書きとして保存' }).click();
    await page.getByRole('status').filter({ hasText: '下書きとして保存しました' }).waitFor();
    await page.goto('/drafts');
    const draftLink = page.getByRole('link', { name: `下書き #${new URL(draftUrl).pathname.split('/').at(-1)}`, exact: true });
    await draftLink.click();
    assert.equal(await page.getByLabel('支払額（円）', { exact: true }).inputValue(), '3700');

    await page.getByRole('button', { name: '確認して確定' }).click();
    await page.getByRole('alert').filter({ hasText: '確認したことにチェック' }).waitFor();
    await page.locator('input[name="reviewed"]').check();
    await page.getByRole('button', { name: '確認して確定' }).click();
    const duplicate = page.getByRole('region', { name: '内容の確認・修正' }).locator('input[name="confirm[duplicate]"]');
    await duplicate.waitFor();
    await duplicate.check();
    await page.locator('input[name="reviewed"]').check();
    await page.getByRole('button', { name: '確認して確定' }).click();
    await page.getByRole('status').filter({ hasText: '3,700 円を登録しました' }).waitFor();
    return draftUrl;
}

async function summaryWorkflow(page, masters, year) {
    await page.goto(`/?year=${year}`);
    await page.getByRole('heading', { name: `${year}年の医療費` }).waitFor();
    await page.getByRole('link', { name: '詳しい集計を見る' }).click();
    const filters = page.getByRole('search');
    await filters.getByLabel('月', { exact: true }).selectOption('2');
    await filters.getByLabel('家族', { exact: true }).selectOption(String(masters.familyId));
    await filters.getByRole('button', { name: '集計する' }).click();
    await page.waitForURL(url => url.searchParams.get('family_member_id') === String(masters.familyId));

    const chart = page.getByRole('table', { name: '月別の金額（グラフと同じ内容）' });
    const february = chart.getByRole('row').filter({ has: page.getByRole('rowheader', { name: '2月', exact: true }) });
    const [count, paid, eligible, applied, net] = await february.getByRole('cell').allTextContents();
    assert.deepEqual([count, paid, eligible, applied, net], ['2', '5,050円', '4,850円', '1,350円', '3,500円']);
    assert.equal(await page.locator('.month-chart__row').count(), 12);
    const bar = await page.locator('.month-chart__row').nth(1).locator('.month-chart__bar--net').boundingBox();
    assert.ok(bar?.width > 0 && bar?.height > 0);
}

async function excelWorkflow(page, year) {
    await page.getByRole('main').getByRole('link', { name: 'Excelに出力する' }).first().click();
    await page.getByRole('heading', { name: 'Excel出力', exact: true }).waitFor();
    assert.equal(await page.getByLabel('対象年', { exact: true }).inputValue(), String(year));
    await page.getByText('995行。超える場合は、まとめ方式または対象記録をご確認ください。').waitFor();
    await page.getByRole('radio', { name: '明細で出力する' }).check();
    await page.waitForURL(url => url.searchParams.get('mode') === 'details');
    await page.getByRole('checkbox', { name: /確定済みの記録だけを出力/ }).check();
    const downloadEvent = page.waitForEvent('download');
    await page.getByRole('button', { name: 'Excelをダウンロードする' }).click();
    const download = await downloadEvent;
    assert.equal(download.suggestedFilename(), `medical-expense-${year}-details.xlsx`);
    assert.equal((await readFile(await download.path())).subarray(0, 4).toString('hex'), '504b0304');
    const history = page.getByRole('table', { name: '出力履歴' }).locator('tbody tr').first();
    await history.getByRole('cell', { name: `${year}年`, exact: true }).waitFor();
    assert.deepEqual((await history.getByRole('cell').allTextContents()).slice(1), [`${year}年`, '明細', '2行']);
}

async function backupWorkflow(page, masters, suffix) {
    const notes = `復元検証用の合成記録 ${suffix}`;
    await page.goto('/expenses/create');
    await page.locator('select[name="family_member_id"]').selectOption(String(masters.familyId));
    await page.locator('select[name="medical_provider_id"]').selectOption({ label: masters.provider });
    await page.getByLabel('通院日', { exact: true }).fill('2021-07-02');
    await page.getByLabel('支払額（円）').fill('862');
    await page.getByLabel('診療・治療', { exact: true }).check();
    await page.getByLabel('備考').fill(notes);
    await page.getByRole('button', { name: '確定して保存' }).click();
    await page.waitForURL('**/expenses');

    const listUrl = `/expenses?q=${encodeURIComponent(notes)}`;
    await page.goto(listUrl);
    await page.getByRole('link', { name: '詳細', exact: true }).click();
    await page.getByLabel('画像をアップロードする').setInputFiles(receiptFixture);
    await page.getByRole('button', { name: 'アップロードする', exact: true }).click();
    await page.getByRole('status').filter({ hasText: '領収書の画像を保存しました' }).waitFor();
    const originalExpenseUrl = page.url();

    const password = 'playwright-synthetic-passphrase-2026';
    await page.goto('/backup');
    const make = page.getByRole('region', { name: 'バックアップを作成する' });
    await make.getByLabel(/パスワード（\d+文字以上）/).fill(password);
    await make.getByLabel('パスワード（確認）').fill(password);
    const downloadEvent = page.waitForEvent('download');
    await make.getByRole('button', { name: '暗号化バックアップをダウンロード' }).click();
    const archive = await downloadEvent;
    assert.match(archive.suggestedFilename(), /^medical-expense-backup-\d{8}-\d{6}\.zip$/);

    await page.goto(originalExpenseUrl);
    await page.getByRole('button', { name: 'ゴミ箱へ', exact: true }).click();
    await page.waitForURL('**/expenses');
    await page.goto('/expenses/trash');
    const row = page.getByRole('row').filter({ hasText: '862円' }).filter({ hasText: masters.family });
    await row.getByRole('checkbox', { name: /完全に削除することを確認/ }).check();
    await row.getByRole('button', { name: '完全に削除', exact: true }).click();
    await row.waitFor({ state: 'detached' });

    await page.goto('/backup');
    const restore = page.getByRole('region', { name: 'バックアップから復元する' });
    await restore.getByLabel('バックアップファイル（.zip）').setInputFiles({
        name: archive.suggestedFilename(),
        mimeType: 'application/zip',
        buffer: await readFile(await archive.path()),
    });
    await restore.getByLabel('パスワード', { exact: true }).fill(password);
    await restore.getByRole('button', { name: '内容を検証して確認する' }).click();
    const preview = page.getByRole('table', { name: '復元される内容' });
    await preview.getByRole('row', { name: /医療費・交通費の記録/ }).getByRole('cell').nth(0).filter({ hasText: '1件' }).waitFor();
    await page.getByLabel('パスワード（もう一度入力）').fill(password);
    await page.getByRole('checkbox', { name: /上の内容を確認しました/ }).check();
    await page.getByRole('button', { name: 'この内容で復元する' }).click();
    await page.getByRole('status').filter({ hasText: /復元しました（追加 [1-9][0-9]* 件）/ }).waitFor();
    await page.goto(listUrl);
    await page.getByRole('link', { name: '詳細', exact: true }).click();
    await page.getByText(notes, { exact: true }).waitFor();
    const image = await page.getByRole('link', { name: '原寸で開く' }).getAttribute('href');
    assert.ok(image);
    const imageResponse = await page.request.get(image);
    assert.equal(imageResponse.status(), 200);
    assert.equal(imageResponse.headers()['content-type'], 'image/png');
}

async function responsiveWorkflow(page, viewport, year) {
    const nav = page.getByRole('navigation', { name: 'メインメニュー' });
    await page.goto('/');
    await page.locator('html[data-app-ready]').waitFor({ state: 'attached' });
    await page.keyboard.press('Tab');
    assert.equal(await page.getByRole('link', { name: '本文へ移動' }).evaluate(link => link === document.activeElement), true);
    await page.keyboard.press('Enter');
    assert.equal(await page.getByRole('main').evaluate(main => main === document.activeElement), true);
    await page.evaluate(() => window.scrollTo(0, 0));
    assert.deepEqual(await nav.getByRole('link').evaluateAll(links => links.map(link =>
        link.getAttribute('aria-label') ?? [...link.childNodes].filter(node => node.nodeType === Node.TEXT_NODE).map(node => node.textContent).join('').trim()
    )), ['ホーム', '一覧', '＋登録', '集計', 'Excel出力', '設定']);
    const navBox = await nav.boundingBox();
    assert.ok(navBox.y >= 0 && navBox.y < 100);
    assert.ok(navBox.y + navBox.height < (await page.getByRole('heading', { name: 'ホーム', exact: true }).boundingBox()).y);
    for (const link of await nav.getByRole('link').all()) {
        assert.ok((await link.boundingBox()).height >= 44);
    }
    await nav.getByRole('link', { name: '＋登録' }).click();
    await page.getByRole('link', { name: /撮影する/ }).click();
    assert.equal(new URL(page.url()).hash, '#camera');

    await nav.getByRole('link', { name: '設定' }).click();
    await page.emulateMedia({ colorScheme: 'dark' });
    await page.evaluate(() => localStorage.setItem('theme-preference', 'dark'));
    await page.reload();
    assert.equal(await page.getByRole('heading', { name: 'テーマ', exact: true }).count(), 0);
    assert.equal(await page.evaluate(() => getComputedStyle(document.body).backgroundColor), 'rgb(240, 244, 250)');

    const expectedTabs = [
        ['/', 'ホーム'], ['/new', '＋登録'], ['/expenses', '一覧'],
        ['/expenses/create', '＋登録'], ['/drafts', '＋登録'],
        [`/summary?year=${year}`, '集計'], [`/summary/export?year=${year}`, 'Excel出力'],
        ['/backup', '設定'], ['/settings', '設定'],
    ];
    for (const [url, expectedTab] of expectedTabs) {
        await page.goto(url);
        await page.locator('html[data-app-ready]').waitFor({ state: 'attached' });
        const selected = nav.locator('[aria-current="page"]');
        assert.equal(await selected.count(), 1, `選択中のタブは1件 ${url}`);
        assert.equal(await selected.evaluate(link => link.getAttribute('aria-label') ?? link.textContent.trim()), expectedTab);
        assert.ok(await selected.evaluate(link => getComputedStyle(link).backgroundColor !== 'rgba(0, 0, 0, 0)'));
        const inactiveColors = await nav.locator('a:not([aria-current="page"])').evaluateAll(links =>
            links.map(link => getComputedStyle(link).backgroundColor));
        assert.ok(inactiveColors.every(color => color === 'rgba(0, 0, 0, 0)'), `選択中以外は背景なし ${url}`);
        const { overflow, width, scrollWidth } = await page.evaluate(() => {
            const { clientWidth: width, scrollWidth } = document.documentElement;
            const overflow = scrollWidth > width + 1
                ? [...document.querySelectorAll('main *')].find(el =>
                    !el.closest('.table-scroll') && el.getBoundingClientRect().right > width + 1)
                : null;
            return { overflow: overflow?.tagName + ':' + (overflow?.id || overflow?.className), width, scrollWidth };
        });
        assert.ok(scrollWidth <= width + 1, `ページの横溢れ ${url} ${scrollWidth}/${width} ${overflow}`);
    }
    if (viewport.width === 375) {
        await page.goto('/expenses');
        await page.locator('.mobile-record-table tbody tr').first().waitFor();
        assert.equal(await page.locator('.mobile-record-table tbody tr').first().evaluate(el => getComputedStyle(el).display), 'grid');
        await page.goto(`/summary?year=${year}`);
        const scroller = page.locator('.table-scroll').first();
        await scroller.focus();
        assert.equal(await scroller.evaluate(el => el === document.activeElement && el.scrollWidth > el.clientWidth), true);
    }
}

async function checkPublicCache(page) {
    await page.waitForFunction(() => navigator.serviceWorker.controller?.state === 'activated');
    const cached = await page.evaluate(async () => {
        const entries = [];
        for (const name of await caches.keys()) {
            const cache = await caches.open(name);
            for (const { url } of await cache.keys()) {
                entries.push(url);
            }
        }
        return entries.sort();
    });
    assert.deepEqual(cached, [
        '/icons/medical-icon-192.png', '/icons/medical-icon-512.png', '/manifest.webmanifest', '/offline',
    ].map(path => baseURL + path));
}

const browser = await chromium.launch({ args: ['--disable-background-networking'] });
try {
    for (const viewport of viewports) {
        const context = await browser.newContext({
            baseURL, viewport, acceptDownloads: true,
            isMobile: viewport.width === 375, hasTouch: viewport.width === 375,
        });
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        page.on('response', response => {
            if (response.status() >= 500) {
                errors.push(`HTTP ${response.status()} ${new URL(response.url()).pathname}`);
            }
        });
        try {
            await login(page, 'A');
            const suffix = `${Date.now()}${viewport.width}`;
            const home = await page.goto('/');
            assert.ok(home.ok());
            const existingYears = new Set(await page.locator('select[name="year"] option').evaluateAll(options => options.map(option => Number(option.value))));
            // Nearby runs may stop after creating an unallocated payment. Use an unused leap year for totals and export.
            let year = 2024;
            while (existingYears.has(year) || (year % 100 === 0 && year % 400 !== 0)) {
                year += 4;
            }
            const masters = await masterRecords(page, suffix);
            const { receiptUrl, expenseId } = await expenseRecords(page, masters, suffix, year);
            const allocationUrl = await compensationWorkflow(page, expenseId, suffix, year);
            await receiptOcrWorkflow(page, masters, suffix, year);
            await summaryWorkflow(page, masters, year);
            await excelWorkflow(page, year);
            await backupWorkflow(page, masters, suffix);
            await responsiveWorkflow(page, viewport, year);
            await checkPublicCache(page);
            await checkOtherAccount(page, masters, receiptUrl, allocationUrl);
            assert.deepEqual(errors, []);
            console.log(`PASS ${viewport.width}px 医療費・実OCR・集計・Excel・復元・ライト表示・横溢れ`);
        } finally {
            await context.close();
        }
    }
} finally {
    await browser.close();
}
