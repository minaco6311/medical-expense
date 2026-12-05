import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { join } from 'node:path';
import { chromium } from 'playwright';

if (process.env.MEDICAL_EXPENSE_COMPOSE_PROJECT === 'medical-expense-local') {
    throw new Error('Excelを出力するPlaywrightは、利用用とは別のComposeプロジェクトで実行してください。');
}

const baseURL = 'http://127.0.0.1:8080';
const artifactDirectory = process.env.EXCEL_ARTIFACT_DIR;
const browser = await chromium.launch({ args: ['--disable-background-networking'] });

async function login(page) {
    await page.goto('/login');
    await page.getByRole('button', { name: '合成ユーザーAでログイン' }).click();
    await page.waitForURL(baseURL + '/');
}

// The three visits are created only in the test Compose project.
async function createGroupedFixture() {
    const context = await browser.newContext({ baseURL });
    try {
        const page = await context.newPage();
        await login(page);
        await page.goto('/expenses?year=2025&q=Excel画面受入の合成明細');
        if (await page.getByText('該当 3件', { exact: false }).count() === 1) {
            return;
        }
        await page.getByText('該当 0件', { exact: false }).waitFor();
        for (const [day, amount] of [['03', '2500'], ['10', '3000'], ['18', '3500']]) {
            await page.goto('/expenses/create');
            await page.locator('select[name="family_member_id"]').selectOption({ label: '本人' });
            await page.locator('select[name="medical_provider_id"]').selectOption({ label: '歯科' });
            await page.getByLabel('通院日', { exact: true }).fill(`2025-03-${day}`);
            await page.getByLabel('支払額（円）', { exact: true }).fill(amount);
            await page.getByLabel('診療・治療', { exact: true }).check();
            await page.getByLabel('備考').fill('Excel画面受入の合成明細');
            await page.getByRole('button', { name: '確定して保存' }).click();
            await page.waitForURL('**/expenses');
        }
    } finally {
        await context.close();
    }
}

const confirmation = page => page.getByRole('checkbox', { name: /表示内容と、確定済みの記録/ });
const downloadButton = page => page.getByRole('button', { name: 'Excelをダウンロードする' });
const yearSelect = page => page.getByLabel('対象年', { exact: true });

async function checkPreview(page, year, rows, records, amount) {
    await page.locator('html[data-app-ready]').waitFor({ state: 'attached' });
    assert.equal(await yearSelect(page).inputValue(), String(year));
    const metrics = page.locator('.excel-metrics');
    await metrics.getByText(`${rows}行`, { exact: true }).waitFor();
    await metrics.getByText(`元の記録 ${records}件`, { exact: true }).waitFor();
    assert.equal(await metrics.getByText(amount, { exact: true }).count(), amount === '0円' ? 3 : 2);
    assert.equal(await metrics.getByText('0円', { exact: true }).count(), amount === '0円' ? 3 : 1);
    assert.equal(await page.getByRole('navigation', { name: 'メインメニュー' })
        .locator('[aria-current="page"]').innerText(), 'Excel出力');
    assert.equal(await confirmation(page).isChecked(), false);
    assert.equal(await downloadButton(page).isDisabled(), true);
}

async function exportFile(page, width, year, mode, rows) {
    const currentRequests = [];
    const observe = request => {
        if (request.method() === 'POST' && new URL(request.url()).pathname === '/summary/export') {
            currentRequests.push(request);
        }
    };
    page.on('request', observe);
    try {
        await confirmation(page).check();
        assert.equal(await downloadButton(page).isEnabled(), true);
        const pending = page.waitForEvent('download');
        if (year === 2026 && mode === 'summary') {
            await page.locator('form[data-excel-download]').evaluate(form => {
                form.requestSubmit();
                form.requestSubmit();
            });
        } else {
            await downloadButton(page).click();
        }
        const download = await pending;
        const expectedFilename = `medical-expense-${year}-${mode}.xlsx`;
        assert.equal(download.suggestedFilename(), expectedFilename);
        assert.equal((await readFile(await download.path())).subarray(0, 4).toString('hex'), '504b0304');
        if (artifactDirectory) {
            await download.saveAs(join(artifactDirectory, `${width}-${expectedFilename}`));
        }
        const history = page.getByRole('table', { name: '出力履歴' }).locator('tbody tr').first();
        await history.getByRole('cell', { name: `${year}年`, exact: true }).waitFor();
        await history.getByRole('cell', { name: mode === 'summary' ? 'まとめ' : '明細', exact: true }).waitFor();
        await history.getByRole('cell', { name: `${rows}行`, exact: true }).waitFor();
        await page.waitForFunction(() => document.querySelector('[data-excel-download]')?.getAttribute('aria-busy') !== 'true');
        assert.equal(await confirmation(page).isChecked(), false);
        assert.equal(await downloadButton(page).isDisabled(), true);
        assert.equal(currentRequests.length, 1);
    } finally {
        page.off('request', observe);
    }
}

try {
    await createGroupedFixture();
    for (const width of [1440, 375]) {
        const context = await browser.newContext({
            baseURL, viewport: { width, height: width === 375 ? 812 : 960 },
            isMobile: width === 375, hasTouch: width === 375, acceptDownloads: true,
        });
        try {
            const page = await context.newPage();
            await login(page);
            await page.goto('/?year=2026');
            await page.getByRole('region', { name: '確定申告の準備' }).getByRole('link', { name: '2026年のExcel出力' }).click();
            await checkPreview(page, 2026, 10, 10, '23,000円');
            await page.getByRole('link', { name: 'ホームに戻る' }).click();
            await page.waitForURL('**/?year=2026');
            const nav = page.getByRole('navigation', { name: 'メインメニュー' });
            await nav.getByRole('link', { name: 'Excel出力' }).click();
            await checkPreview(page, 2026, 10, 10, '23,000円');
            const buttons = await nav.getByRole('link').all();
            assert.equal(buttons.length, 6);
            for (const button of buttons) {
                const rect = await button.boundingBox();
                assert.ok(rect.x >= 0 && rect.x + rect.width <= width && rect.height >= 44);
                assert.ok(await button.evaluate(link => {
                    const label = [...link.childNodes].find(node => node.nodeType === Node.TEXT_NODE && node.textContent.trim());
                    const range = new Range();
                    range.selectNodeContents(label);
                    const text = range.getBoundingClientRect();
                    const item = link.getBoundingClientRect();
                    return text.left >= item.left && text.right <= item.right;
                }));
            }
            await page.getByRole('link', { name: '集計に戻る' }).click();
            await page.waitForURL('**/summary?year=2026');

            const filtered = '/summary?year=2026&month=2';
            await page.goto(filtered);
            await page.getByText('絞り込みはこの画面の集計に適用します。', { exact: false }).waitFor();
            const entryLinks = page.getByRole('main').getByRole('link', { name: 'Excelに出力する', exact: true });
            assert.equal(await entryLinks.count(), 2);
            await entryLinks.first().click();
            await checkPreview(page, 2026, 10, 10, '23,000円');
            await page.goBack();
            await page.waitForURL(`**${filtered}`);
            await entryLinks.last().click();
            await checkPreview(page, 2026, 10, 10, '23,000円');

            await page.emulateMedia({ colorScheme: 'dark' });
            assert.equal(await page.evaluate(() => getComputedStyle(document.body).backgroundColor), 'rgb(240, 244, 250)');
            const downloadColors = await downloadButton(page).evaluate(el => {
                const buttonStyle = getComputedStyle(el);
                return [
                    buttonStyle.backgroundColor,
                    buttonStyle.color,
                    getComputedStyle(el.querySelector('.excel-icon')).color,
                ];
            });
            assert.deepEqual(downloadColors, ['rgb(34, 197, 94)', 'rgb(255, 255, 255)', 'rgb(255, 255, 255)']);
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1), true);
            await exportFile(page, width, 2026, 'summary', 10);
            await confirmation(page).check();
            await page.getByRole('radio', { name: '明細で出力する' }).check();
            await page.waitForURL(url => url.searchParams.get('mode') === 'details');
            await checkPreview(page, 2026, 10, 10, '23,000円');

            await page.route('**/summary/export', route => route.request().method() === 'POST'
                ? route.fulfill({ status: 503, body: '' }) : route.continue(), { times: 1 });
            await confirmation(page).check();
            await downloadButton(page).click();
            await page.locator('[data-excel-download-error]')
                .filter({ hasText: 'Excelを出力できませんでした。時間をおいてお試しください。' }).waitFor();
            await exportFile(page, width, 2026, 'details', 10);

            await confirmation(page).check();
            await yearSelect(page).selectOption('2025');
            await page.waitForURL(url => url.searchParams.get('year') === '2025');
            await checkPreview(page, 2025, 3, 3, '9,000円');
            await exportFile(page, width, 2025, 'details', 3);
            await page.getByRole('radio', { name: 'まとめて出力する' }).check();
            await page.waitForURL(url => url.searchParams.get('mode') === 'summary');
            await checkPreview(page, 2025, 1, 3, '9,000円');
            await exportFile(page, width, 2025, 'summary', 1);
            const older = page.getByRole('link', { name: '古い履歴' });
            if (await older.count() === 1) {
                await older.click();
                await page.waitForURL(url => url.searchParams.get('history_page') === '2');
                await checkPreview(page, 2025, 1, 3, '9,000円');
                await page.getByRole('link', { name: '新しい履歴' }).click();
                await page.waitForURL(url => url.searchParams.get('history_page') === '1');
            }
            await page.getByRole('link', { name: 'ホームに戻る' }).click();
            await page.getByRole('link', { name: '2025年のExcel出力' }).waitFor();
            console.log(`PASS ${width}px Excelの全導線、年度・方式、確認、二重送信、履歴と戻る操作`);
        } finally {
            await context.close();
        }
    }
} finally {
    await browser.close();
}
