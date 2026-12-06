import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

// 確認画面での医療機関の新規登録（実 OCR）。スマートフォン幅で、読み取った名前の自動入力・要確認表示・
// 「確認して確定」と同時の登録、次の領収書での自動選択、絞り込み欄からの新規登録を確認する。合成データのみ。
if (process.env.MEDICAL_EXPENSE_COMPOSE_PROJECT === 'medical-expense-local') {
    throw new Error('書き込みを伴うPlaywrightは、利用用とは別のComposeプロジェクトで実行してください。');
}

const baseURL = 'http://127.0.0.1:8080';
const receiptFixture = fileURLToPath(new URL('./fixtures/synthetic-receipt.png', import.meta.url));
const browser = await chromium.launch();
const context = await browser.newContext({ baseURL, viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });
const page = await context.newPage();

await page.goto('/login');
await page.getByRole('button', { name: '合成ユーザーAでログイン' }).click();
await page.waitForURL(baseURL + '/');

async function importReceipt() {
    await page.goto('/drafts');
    await page.locator('#library').setInputFiles(receiptFixture);
    await page.getByRole('button', { name: '取り込んで読み取る' }).click();
    const results = page.getByRole('region', { name: '取り込み結果' });
    await results.getByRole('status').filter({ hasText: '読み取り完了' }).waitFor({ timeout: 120_000 });
    await results.getByRole('link', { name: '内容を確認する' }).click();
    await page.getByRole('heading', { name: /下書きの確認/ }).waitFor();
}

const providerField = () => page.locator('[data-review-field=provider]');
const needsReview = async () => (await providerField().getAttribute('data-needs-review')) !== null;
const providerSelect = () => page.locator('#medical_provider_id-select');
const newName = () => page.getByLabel('一覧にない場合：医療機関・薬局の名前を入力');

async function fillRest() {
    const family = page.locator('#family_member_id-select');
    if ((await family.inputValue()) === '') {
        await family.selectOption({ index: 1 });
    }
    await page.getByLabel('通院日（支払日）').fill('2024-02-29');
    await page.getByLabel('支払額（円）').fill('3600');
    await page.locator('#receipt-category-treatment').check();
    await page.getByText(/領収書の画像と見比べて/).click();
}

async function submit(button) {
    await page.getByRole('button', { name: button }).click();
    await page.waitForLoadState();
    const duplicate = page.locator('input[name="confirm[duplicate]"]');
    if (await duplicate.count()) {
        await duplicate.check();
        await page.getByText(/領収書の画像と見比べて/).click();
        await page.getByRole('button', { name: button }).click();
        await page.waitForLoadState();
    }
}

// 1 枚目: 読み取った名前が未登録なら自動入力され、確定と同時に登録される。
await importReceipt();
const registered = (await providerSelect().inputValue()) !== '';
if (!registered) {
    assert.equal(await newName().inputValue(), '標本中央病院', '読み取った医療機関名を自動入力する');
    assert.equal(await needsReview(), false, '名前が入っていれば要確認を外す');
    await page.getByText('新規登録', { exact: true }).waitFor();
    // 消すと要確認（淡いピンク）に戻り、入れ直すと外れる。
    await newName().fill('');
    assert.equal(await needsReview(), true);
    await newName().fill('標本中央病院');
    assert.equal(await needsReview(), false);

    const confirm = page.getByRole('button', { name: '確認して確定' });
    assert.ok((await confirm.boundingBox()).height >= 44, '確定ボタンのタップ領域');
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), '横溢れなし');
    await fillRest();
    await submit('確認して確定');
    await page.waitForURL('**/drafts');
    await page.getByText('医療機関「標本中央病院」を新しく登録しました。').waitFor();
}

// 2 枚目: 登録済みの名前として自動で選ばれ、新規の欄は空。
await importReceipt();
const providerId = await providerSelect().inputValue();
assert.notEqual(providerId, '', '登録済みの医療機関を選ぶ');
assert.match(await providerSelect().locator('option:checked').textContent(), /標本中央病院/);
assert.equal(await newName().inputValue(), '');
assert.equal(await needsReview(), false);

// 新しい名前を入力すると一覧の選択が外れ、一覧から選ぶと新しい名前が消える。
assert.equal(await page.getByLabel('種別', { exact: true }).isVisible(), false, '既存を選んでいる間は種別を出さない');
await newName().fill('見本ブラウザ確認医院');
assert.equal(await providerSelect().inputValue(), '');
assert.equal(await page.locator('[data-new-provider-note]').isVisible(), true);
assert.equal(await page.getByLabel('種別', { exact: true }).isVisible(), true);
await providerSelect().selectOption(providerId);
assert.equal(await newName().inputValue(), '');
assert.equal(await page.locator('[data-new-provider-note]').isVisible(), false);
assert.equal(await page.getByLabel('種別', { exact: true }).isVisible(), false);

// 絞り込み欄に入れた名前をそのまま新しい医療機関にできる。
const search = providerField().getByRole('searchbox');
await search.fill('見本ブラウザ確認医院');
await page.getByRole('button', { name: '「見本ブラウザ確認医院」を新しく登録する' }).click();
assert.equal(await newName().inputValue(), '見本ブラウザ確認医院');
assert.equal(await providerSelect().inputValue(), '');

// 下書きとして保存しても入力した名前は消えず、その医療機関が選ばれた状態で再表示される。
await fillRest();
await submit('下書きとして保存');
await page.getByText(/医療機関「見本ブラウザ確認医院」を新しく登録しました。|下書きとして保存しました/).first().waitFor();
assert.match(await providerSelect().locator('option:checked').textContent(), /見本ブラウザ確認医院/);

await browser.close();
console.log('review-provider: ok');
