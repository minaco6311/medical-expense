import assert from 'node:assert/strict';
import { chromium } from 'playwright';

// 領収書の背面カメラ撮影（getUserMedia）。Chromium の疑似カメラで、起動・撮影・撮り直し・使用・キャンセル・
// 許可拒否・非対応環境のフォールバックと、終了時にカメラが停止することを確認する。実機のカメラ起動は利用者が確認する。
if (process.env.MEDICAL_EXPENSE_COMPOSE_PROJECT === 'medical-expense-local') {
    throw new Error('書き込みを伴うPlaywrightは、利用用とは別のComposeプロジェクトで実行してください。');
}

const baseURL = 'http://127.0.0.1:8080';
const viewports = [
    { width: 375, height: 812, isMobile: true, hasTouch: true },
    { width: 1440, height: 1000 },
];

const browser = await chromium.launch({
    args: ['--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream'],
});

async function login(page) {
    await page.goto('/login');
    await page.getByRole('button', { name: '合成ユーザーAでログイン' }).click();
    await page.waitForURL(baseURL + '/');
}

const state = (page) => page.locator('[data-receipt-camera]').getAttribute('data-camera-state');
const liveTracks = (page) => page.evaluate(() => {
    const video = document.querySelector('[data-camera-video]');
    return video.srcObject ? video.srcObject.getTracks().filter((track) => track.readyState === 'live').length : 0;
});
// テストのためにページ内で発行されたトラックを記録し、終了時に停止したかを確認する。
const trackRecorder = () => {
    window.__cameraTracks = [];
    const original = navigator.mediaDevices.getUserMedia.bind(navigator.mediaDevices);
    navigator.mediaDevices.getUserMedia = async (constraints) => {
        const stream = await original(constraints);
        window.__cameraConstraints = constraints;
        window.__cameraTracks.push(...stream.getTracks());
        return stream;
    };
};
const allStopped = (page) => page.evaluate(() => window.__cameraTracks.length > 0
    && window.__cameraTracks.every((track) => track.readyState === 'ended'));

for (const viewport of viewports) {
    const context = await browser.newContext({ baseURL, viewport, isMobile: viewport.isMobile, hasTouch: viewport.hasTouch });
    await context.grantPermissions(['camera'], { origin: baseURL });
    await context.addInitScript(trackRecorder);
    const page = await context.newPage();
    await login(page);
    await page.goto('/drafts');

    // 対応環境ではカメラ起動ボタンを表示し、端末のカメラアプリ用 input は送信用に残す。
    assert.equal(await state(page), 'ready');
    const open = page.getByRole('button', { name: '背面カメラを起動' });
    await open.waitFor();
    assert.ok((await open.boundingBox()).height >= 44);
    assert.equal(await page.locator('#camera').getAttribute('capture'), 'environment');
    assert.equal(await page.locator('#camera').getAttribute('accept'), 'image/*');
    assert.equal(await page.locator('#camera').isVisible(), false);
    assert.equal(await page.locator('#library').isVisible(), true, '写真ライブラリの選択は従来どおり');

    // 起動 → 撮影 → 撮り直し → 撮影 → 使用
    await open.click();
    const dialog = page.getByRole('dialog', { name: '領収書を撮影' });
    await dialog.waitFor();
    await page.waitForFunction(() => document.querySelector('[data-receipt-camera]').dataset.cameraState === 'live');
    assert.equal(await liveTracks(page), 1);
    const constraints = await page.evaluate(() => window.__cameraConstraints);
    assert.deepEqual(constraints.video.facingMode, { ideal: 'environment' }, '背面カメラを要求する');
    assert.equal(constraints.audio, false);

    // シャッターは押した瞬間に画像を固定する（JPEG 変換を待たない）。
    const shutterMs = await page.evaluate(() => {
        const started = performance.now();
        document.querySelector('[data-camera-shoot]').click();
        return document.querySelector('[data-receipt-camera]').dataset.cameraState === 'captured' ? performance.now() - started : -1;
    });
    assert.ok(shutterMs >= 0 && shutterMs < 300, `シャッターから表示まで ${shutterMs}ms`);
    assert.equal(await dialog.getByRole('img', { name: '撮影した領収書（確認用）' }).isVisible(), true);
    assert.equal(await liveTracks(page), 0, '確認中はカメラを止める');
    assert.ok(await allStopped(page));

    await dialog.getByRole('button', { name: '撮り直す' }).click();
    await page.waitForFunction(() => document.querySelector('[data-receipt-camera]').dataset.cameraState === 'live');
    assert.equal(await liveTracks(page), 1);
    await dialog.getByRole('button', { name: '撮影する' }).click();
    await page.waitForFunction(() => document.querySelector('[data-receipt-camera]').dataset.cameraState === 'captured');
    await dialog.getByRole('button', { name: 'この写真を使う' }).click();
    await dialog.waitFor({ state: 'hidden' });
    assert.equal(await state(page), 'stopped');
    assert.ok(await allStopped(page), '使用後はすべてのトラックを停止する');
    assert.equal(await page.locator('#camera').evaluate((input) => input.files.length), 1);
    assert.match(await page.locator('#camera').evaluate((input) => input.files[0].type), /^image\/(jpeg|png|webp)$/);
    await page.getByText('撮影済み 1枚').waitFor();

    // 続けて撮影 → キャンセルでは枚数が増えず、カメラは止まる
    await page.getByRole('button', { name: '続けて撮影する' }).click();
    await page.waitForFunction(() => document.querySelector('[data-receipt-camera]').dataset.cameraState === 'live');
    await dialog.getByRole('button', { name: 'キャンセル' }).click();
    await dialog.waitFor({ state: 'hidden' });
    assert.ok(await allStopped(page), 'キャンセル後はすべてのトラックを停止する');
    assert.equal(await page.locator('#camera').evaluate((input) => input.files.length), 1);

    // Esc で閉じてもカメラは止まる
    await page.getByRole('button', { name: '続けて撮影する' }).click();
    await page.waitForFunction(() => document.querySelector('[data-receipt-camera]').dataset.cameraState === 'live');
    await page.keyboard.press('Escape');
    await dialog.waitFor({ state: 'hidden' });
    assert.ok(await allStopped(page));

    // 横溢れなし
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1));

    // 撮影した写真を既存の取り込み・OCRへ送る
    await page.getByRole('button', { name: '取り込んで読み取る' }).click();
    const results = page.getByRole('region', { name: '取り込み結果' });
    await results.getByRole('listitem').first().waitFor();
    assert.equal(await results.getByRole('listitem').count(), 1);
    await results.getByRole('status').filter({ hasText: /読み取り完了|読み取れ|候補/ }).first().waitFor({ timeout: 120_000 });
    await context.close();
}

// 許可が拒否された場合は案内を表示し、端末のカメラアプリでの撮影に切り替えられる。
{
    const context = await browser.newContext({ baseURL, viewport: viewports[0], isMobile: true, hasTouch: true });
    await context.addInitScript(() => {
        navigator.mediaDevices.getUserMedia = async () => {
            throw new DOMException('denied', 'NotAllowedError');
        };
    });
    const page = await context.newPage();
    await login(page);
    await page.goto('/drafts');
    await page.getByRole('button', { name: '背面カメラを起動' }).click();
    await page.waitForFunction(() => document.querySelector('[data-receipt-camera]').dataset.cameraState === 'error');
    const dialog = page.getByRole('dialog', { name: '領収書を撮影' });
    await dialog.getByText('カメラの使用が許可されていません').waitFor();
    assert.equal(await dialog.getByRole('button', { name: '撮影する' }).isDisabled(), true);
    const chooser = page.waitForEvent('filechooser');
    await dialog.getByRole('button', { name: '端末のカメラアプリで撮影' }).click();
    const fileChooser = await chooser;
    assert.equal(await fileChooser.element().getAttribute('id'), 'camera');
    await fileChooser.setFiles({ name: 'camera.jpg', mimeType: 'image/jpeg', buffer: Buffer.from([0xff, 0xd8, 0xff, 0xd9]) });
    await page.getByText('撮影済み 1枚').waitFor();
    await context.close();
}

// getUserMedia を使えない環境では、端末のカメラアプリを開く input をそのまま表示する。
{
    const context = await browser.newContext({ baseURL, viewport: viewports[0], isMobile: true, hasTouch: true });
    await context.addInitScript(() => {
        Object.defineProperty(navigator, 'mediaDevices', { value: undefined, configurable: true });
    });
    const page = await context.newPage();
    await login(page);
    await page.goto('/drafts');
    assert.equal(await state(page), 'native');
    assert.equal(await page.locator('#camera').isVisible(), true);
    assert.equal(await page.getByRole('button', { name: '背面カメラを起動' }).count(), 0);
    await context.close();
}

await browser.close();
console.log('camera: ok');
