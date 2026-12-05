/*
 * 医療費アプリのサービスワーカー。
 * - CacheStorage に入れてよいのは下の固定許可リストの公開資産だけ。
 * - HTML・API・画像・Excel・バックアップなどの動的応答は一切キャッシュしない。
 * - ナビゲーションは常にネットワーク優先。通信できないときだけ公開の案内ページを返す。
 * - 同一オリジンのみ扱い、外部 URL は参照しない。
 */
const CACHE_PREFIX = 'medical-expense-public-';
const CACHE_NAME = `${CACHE_PREFIX}v2`;
const OFFLINE_PATH = '/offline';
const PUBLIC_ASSETS = [
    '/manifest.webmanifest',
    '/icons/medical-icon-192.png',
    '/icons/medical-icon-512.png',
    OFFLINE_PATH,
];
const ALLOWED = new Set(PUBLIC_ASSETS);

self.addEventListener('install', (event) => {
    event.waitUntil((async () => {
        const cache = await caches.open(CACHE_NAME);
        await Promise.all(PUBLIC_ASSETS.map(async (path) => {
            const response = await fetch(new Request(path, { cache: 'reload', credentials: 'omit' }));
            // 200 の同一オリジン応答だけを保存する（リダイレクト先の非公開ページを混入させない）
            if (response.status !== 200 || response.redirected || response.type !== 'basic') {
                throw new Error(`public asset unavailable: ${path}`);
            }
            await cache.put(path, response);
        }));
        await self.skipWaiting();
    })());
});

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        // 削除対象はこのプロジェクト専用の接頭辞を持つ古いキャッシュだけ
        const names = await caches.keys();
        await Promise.all(names
            .filter((name) => name.startsWith(CACHE_PREFIX) && name !== CACHE_NAME)
            .map((name) => caches.delete(name)));
        await self.clients.claim();
    })());
});

self.addEventListener('fetch', (event) => {
    const request = event.request;
    const url = new URL(request.url);
    if (url.origin !== self.location.origin) {
        return;
    }

    if (request.method === 'GET' && request.mode === 'navigate' && !url.pathname.startsWith('/auth/')) {
        event.respondWith(
            fetch(request, { cache: 'no-store' }).catch(async () => {
                const cached = await caches.match(OFFLINE_PATH, { cacheName: CACHE_NAME });
                return cached ?? new Response('オフラインです。', {
                    status: 503,
                    headers: { 'Content-Type': 'text/plain; charset=utf-8', 'Cache-Control': 'no-store' },
                });
            }),
        );
        return;
    }

    if (request.method === 'GET' && !url.search && ALLOWED.has(url.pathname)) {
        event.respondWith((async () => {
            const cached = await caches.match(url.pathname, { cacheName: CACHE_NAME });
            return cached ?? fetch(request);
        })());
    }
    // それ以外はブラウザの通常のネットワーク処理に任せる（キャッシュしない）
});
