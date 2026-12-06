import assert from 'node:assert/strict';
import { chromium } from 'playwright';

// 操作がボタンとして見分けられるか（主操作・追加・副操作・戻る・危険な操作）と、44px のタップ領域を確認する。合成データのみ。
if (process.env.MEDICAL_EXPENSE_COMPOSE_PROJECT === 'medical-expense-local') {
    throw new Error('書き込みを伴うPlaywrightは、利用用とは別のComposeプロジェクトで実行してください。');
}

const baseURL = 'http://127.0.0.1:8080';
const SMOKY_BLUE = 'rgb(80, 117, 158)';
const NAVY = 'rgb(52, 76, 107)';
const DANGER = 'rgb(154, 35, 54)';
const WHITE = 'rgb(255, 255, 255)';

const browser = await chromium.launch();
const context = await browser.newContext({ baseURL, viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });
const page = await context.newPage();
await page.goto('/login');
await page.getByRole('button', { name: '合成ユーザーAでログイン' }).click();
await page.waitForURL(baseURL + '/');

const style = (locator) => locator.evaluate((el) => {
    const s = getComputedStyle(el);
    const r = el.getBoundingClientRect();
    return { bg: s.backgroundColor, color: s.color, border: s.borderTopColor, borderWidth: s.borderTopWidth, width: r.width, height: r.height, icon: !!el.querySelector('svg') };
});

async function tapTargets(path) {
    await page.goto(path);
    const small = await page.locator('main a.button, main button, main summary.button').evaluateAll((elements) => elements
        .filter((el) => el.offsetParent !== null && !el.closest('dialog'))
        .map((el) => ({ text: el.textContent.trim().slice(0, 20), ...el.getBoundingClientRect().toJSON() }))
        .filter((r) => r.height < 44 || r.width < 44));
    assert.deepEqual(small, [], `${path} のボタンは44×44px以上`);
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), `${path} 横溢れなし`);
}

// 1. 医療機関一覧の「医療機関を追加」: スモーキーブルー・白文字・＋アイコン・横幅いっぱい
await page.goto('/medical-providers');
const add = page.getByRole('link', { name: '医療機関を追加' });
const addStyle = await style(add);
const mainWidth = await page.locator('main').evaluate((el) => el.clientWidth - parseFloat(getComputedStyle(el).paddingLeft) - parseFloat(getComputedStyle(el).paddingRight));
assert.equal(addStyle.bg, SMOKY_BLUE);
assert.equal(addStyle.color, WHITE);
assert.ok(addStyle.icon, '＋アイコン');
assert.ok(addStyle.height >= 44);
assert.ok(addStyle.width >= mainWidth - 2, `スマートフォンでは横幅いっぱい（${addStyle.width} / ${mainWidth}）`);
const edit = page.getByRole('link', { name: '編集' }).first();
const editStyle = await style(edit);
assert.equal(editStyle.bg, WHITE, '編集は副操作（白背景）');
assert.equal(editStyle.border, SMOKY_BLUE, '副操作は枠線つき');

// 2. 登録画面の「医療機関の一覧へ戻る」: 枠線つきのボタン＋戻る矢印
await add.click();
const back = page.getByRole('link', { name: '医療機関の一覧へ戻る' });
const backStyle = await style(back);
assert.ok(backStyle.icon, '戻る矢印');
assert.equal(backStyle.border, SMOKY_BLUE);
assert.ok(backStyle.height >= 44 && backStyle.width >= 44);
const submit = await style(page.getByRole('button', { name: '登録する' }));
assert.equal(submit.bg, NAVY, '登録は主操作（濃紺）');
const providerName = `見本ボタン確認医院${Date.now()}`;
await page.getByLabel(/^名前/).fill(providerName);
await page.getByRole('button', { name: '登録する' }).click();
await page.getByText(`「${providerName}」を登録しました`).waitFor();

// 2-2. 使われていない医療機関は一覧から削除できる（赤枠の「削除」→ 確認 → 赤の「削除する」）
await page.getByRole('searchbox').fill(providerName);
await page.getByRole('button', { name: '検索' }).click();
const row = page.getByRole('row').filter({ hasText: providerName });
const openDelete = row.locator('summary', { hasText: '削除' });
const openStyle = await style(openDelete);
assert.equal(openStyle.color, DANGER);
assert.equal(openStyle.border, DANGER);
assert.ok(openStyle.height >= 44 && openStyle.width >= 44);
await openDelete.click();
await row.getByLabel(`「${providerName}」を削除する`).check();
const confirmDelete = row.getByRole('button', { name: '削除する' });
assert.equal((await style(confirmDelete)).bg, DANGER);
await confirmDelete.click();
await page.getByText(`医療機関「${providerName}」を削除しました。`).waitFor();

// 3. 家族の追加
await page.goto('/family-members');
assert.equal((await style(page.getByRole('link', { name: '家族を追加' }))).bg, SMOKY_BLUE);

// 4. 医療費の一覧: 追加はボタン、行のゴミ箱は危険な操作の枠線
await page.goto('/expenses?year=2026');
assert.equal((await style(page.getByRole('link', { name: '医療費を追加' }))).bg, SMOKY_BLUE);
const trashRow = await style(page.getByRole('button', { name: 'ゴミ箱へ' }).first());
assert.equal(trashRow.color, DANGER);
assert.equal(trashRow.border, DANGER);
assert.equal((await style(page.getByRole('link', { name: '詳細' }).first())).border, SMOKY_BLUE);

// 5. 詳細・編集・取り込み画面
await page.getByRole('link', { name: '詳細' }).first().click();
assert.ok((await style(page.getByRole('link', { name: '一覧へ戻る' }))).icon);
await page.getByRole('link', { name: '編集' }).first().click();
assert.equal((await style(page.getByRole('button', { name: /更新する|確定して保存/ }))).bg, NAVY);
assert.equal((await style(page.getByRole('button', { name: 'ゴミ箱へ移す' }))).color, DANGER);

for (const path of ['/', '/new', '/drafts', '/expenses?year=2026', '/expenses/trash', '/expenses/create', '/medical-providers', '/medical-providers/create',
    '/family-members', '/family-members/create', '/compensations', '/summary?year=2026', '/summary/export?year=2026', '/settings', '/backup', '/years']) {
    await tapTargets(path);
}

await browser.close();
console.log('ui-buttons: ok');
