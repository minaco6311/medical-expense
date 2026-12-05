// PWA / キャッシュの実ブラウザ検証（合成データのみ）。
// 前提: アプリが http://127.0.0.1:8080 で動作し、デモログインが有効であること。
// 実行: node tests/browser/pwa.mjs
import assert from 'node:assert/strict';
import { chromium } from 'playwright';

const baseURL = 'http://127.0.0.1:8080';
const CACHE_PREFIX = 'medical-expense-public-';
const ALLOWED = ['/manifest.webmanifest', '/icons/medical-icon-192.png', '/icons/medical-icon-512.png', '/offline'];

const browser = await chromium.launch({
    args: ['--disable-background-networking'],
    ignoreDefaultArgs: ['--disable-back-forward-cache'],
});
const context = await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, colorScheme: 'dark' });
const page = await context.newPage();

async function login(account) {
    await page.goto('/login');
    await page.getByRole('button', { name: `合成ユーザー${account}でログイン` }).click();
    await page.waitForURL(url => url.origin === baseURL && url.pathname !== '/login');
    await page.locator('meta[name="auth-state"][content="1"]').waitFor({ state: 'attached' });
}

const cacheDump = () => page.evaluate(async () => {
    const out = {};
    for (const name of await caches.keys()) {
        const cache = await caches.open(name);
        out[name] = (await cache.keys()).map((request) => new URL(request.url).pathname + new URL(request.url).search);
    }
    return out;
});

try {
    // 1. 登録とインストール可能性
    await page.goto('/login');
    await page.waitForFunction(() => navigator.serviceWorker.controller?.state === 'activated');
    const registered = await page.evaluate(async () => {
        const registration = await navigator.serviceWorker.ready;
        return { scope: registration.scope, active: registration.active?.state };
    });
    assert.equal(registered.scope, baseURL + '/');
    assert.equal(registered.active, 'activated');

    const manifestHref = await page.locator('link[rel="manifest"]').getAttribute('href');
    const manifestResponse = await page.request.get(manifestHref);
    assert.equal(manifestResponse.status(), 200);
    assert.match(manifestResponse.headers()['content-type'], /manifest\+json/);
    const manifest = await manifestResponse.json();
    for (const icon of manifest.icons) {
        const response = await page.request.get(icon.src);
        assert.equal(response.status(), 200);
        assert.equal(response.headers()['content-type'], 'image/png');
    }
    assert.deepEqual(manifest.icons.map((icon) => icon.sizes).sort(), ['192x192', '512x512']);

    // 2. 非公開データ取得後も、キャッシュは許可リストだけ
    await login('A');
    for (const path of ['/expenses', '/summary', '/family-members', '/backup']) {
        await page.goto(path);
    }
    const family = await page.request.get('/family-members/candidates?q=a');
    assert.equal(family.status(), 200);
    assert.equal(family.headers()['cache-control'], 'no-store, private');
    const dump = await cacheDump();
    const names = Object.keys(dump);
    assert.ok(names.length >= 1);
    for (const name of names) {
        assert.ok(name.startsWith(CACHE_PREFIX), `想定外のキャッシュ名: ${name}`);
        assert.deepEqual([...dump[name]].sort(), [...ALLOWED].sort());
    }
    // 外部 URL のキャッシュが無いこと（パスのみ記録しているため origin を別途確認）
    const origins = await page.evaluate(async () => {
        const found = new Set();
        for (const name of await caches.keys()) {
            for (const request of await (await caches.open(name)).keys()) {
                found.add(new URL(request.url).origin);
            }
        }
        return [...found];
    });
    assert.deepEqual(origins, [baseURL]);

    // 3. ナビゲーションはネットワーク優先（オンラインでは常に最新のサーバー応答）
    const online = await page.goto('/expenses');
    assert.equal(online.headers()['cache-control'], 'no-store, private');

    // 4. オフライン: 公開の案内ページだけが出て、個人データは出ない
    await context.setOffline(true);
    await page.goto('/expenses').catch(() => {});
    await page.getByRole('heading', { name: 'オフラインです' }).waitFor();
    assert.equal(await page.evaluate(() => getComputedStyle(document.body).backgroundColor), 'rgb(240, 244, 250)');
    assert.equal(await page.getByText('合成ユーザーA').count(), 0);
    await context.setOffline(false);

    // 5. ログアウト → 戻る操作で認証済み画面が見えない
    const otherPage = await context.newPage();
    await otherPage.goto('/family-members');
    await otherPage.getByRole('heading', { name: '家族' }).waitFor();
    await page.goto('/settings');
    await page.getByRole('button', { name: 'ログアウト' }).click();
    await page.waitForURL('**/login');
    await otherPage.waitForURL('**/login');
    await otherPage.getByRole('button', { name: 'Googleでログイン' }).waitFor();
    await otherPage.close();
    assert.equal((await page.request.get('/expenses', { maxRedirects: 0 })).status(), 302);

    await page.goBack();
    // BFCache 復元でも再検証で login へ戻る。認証済みの内容は残らない。
    await page.waitForFunction(() => document.querySelector('meta[name="auth-state"]')?.content === '0'
        && document.documentElement.style.visibility !== 'hidden');
    assert.equal(await page.getByText('合成ユーザーA さん').count(), 0);
    assert.equal(await page.getByRole('button', { name: 'ログアウト' }).count(), 0);

    // アカウントを切り替えても、同じブラウザ履歴を使って前の所有者に戻れない。
    await login('B');
    await page.getByRole('link', { name: '設定', exact: true }).click();
    await page.getByText('合成ユーザーB さんでログイン中です。').waitFor();
    assert.equal(await page.getByText('合成ユーザーA さん', { exact: false }).count(), 0);

    // 6. ログアウト後も非公開データはキャッシュされていない
    const after = await cacheDump();
    for (const name of Object.keys(after)) {
        assert.deepEqual([...after[name]].sort(), [...ALLOWED].sort());
    }

    console.log('pwa browser scenario: OK');
} finally {
    await browser.close();
}
