import assert from 'node:assert/strict';
import { chromium } from 'playwright';

const baseURL = 'http://127.0.0.1:8080';
const browser = await chromium.launch({ args: ['--disable-background-networking'] });

try {
    for (const width of [320, 375, 390, 430, 768, 1440]) {
        const context = await browser.newContext({
            baseURL, viewport: { width, height: 812 },
            isMobile: width <= 430, hasTouch: width <= 768, colorScheme: 'dark',
        });
        try {
            const page = await context.newPage();
            await page.goto('/login');
            await page.evaluate(() => localStorage.setItem('theme-preference', 'dark'));
            await page.getByRole('button', { name: '合成ユーザーAでログイン' }).click();
            await page.waitForURL(baseURL + '/');
            const member = (await (await page.request.get('/family-members/candidates?q=本人')).json()).data
                .find(row => row.name === '本人');
            const provider = (await (await page.request.get('/medical-providers/candidates?q=眼科')).json()).data
                .find(row => row.name === '眼科');

            await page.goto('/?year=2026');
            const shortcuts = page.getByRole('list', { name: 'すばやく記録する' });
            const links = await shortcuts.getByRole('link').all();
            assert.equal(links.length, 3);
            const boxes = await Promise.all(links.map(link => link.boundingBox()));
            for (const [i, box] of boxes.entries()) {
                assert.equal(box.y, boxes[0].y);
                assert.ok(Math.abs(box.width - boxes[0].width) < 1);
                assert.ok(box.width >= 44 && box.height >= 44);
                if (i > 0) {
                    assert.ok(box.x > boxes[i - 1].x + boxes[i - 1].width);
                }
            }
            for (const link of [...links, ...await page.getByRole('navigation', { name: 'メインメニュー' }).getByRole('link').all()]) {
                assert.ok(await link.evaluate(a => {
                    const label = [...a.childNodes].find(n => n.nodeType === Node.TEXT_NODE && n.textContent.trim());
                    const range = new Range();
                    range.selectNodeContents(label);
                    const text = range.getBoundingClientRect();
                    const button = a.getBoundingClientRect();
                    return text.left >= button.left - .5 && text.right <= button.right + .5
                        && button.height >= 44 && button.width >= 44;
                }));
            }
            assert.equal(await links[0].evaluate(el => getComputedStyle(el).backgroundColor), 'rgb(80, 117, 158)');
            const year = await page.getByLabel('対象年').boundingBox();
            const show = await page.getByRole('button', { name: '表示' }).boundingBox();
            assert.ok(Math.abs(year.y - show.y) < 4 && year.x + year.width < show.x);
            const cards = await page.locator('.metric-cards > div').evaluateAll(elements => elements.map(e => e.getBoundingClientRect().toJSON()));
            assert.equal(await page.locator('.metric-card-emphasis').evaluate(el => getComputedStyle(el).backgroundColor), 'rgb(222, 231, 243)');
            assert.equal(cards[0].y, cards[1].y);
            if (width <= 430) {
                assert.ok(cards[2].y > cards[0].y && cards[2].width > cards[0].width * 1.9);
                await page.getByRole('list', { name: '家族別の差引対象医療費' }).getByText('9,100円').waitFor();
            } else {
                assert.equal(cards[0].y, cards[2].y);
            }
            await page.getByRole('link', { name: '領収書撮影' }).click();
            assert.equal(await page.locator('#camera').getAttribute('capture'), 'environment');
            assert.equal(await page.locator('#library').getAttribute('multiple'), '');

            await page.goto('/expenses?year=2026');
            const editExpense = await page.getByRole('link', { name: '編集', exact: true }).first().getAttribute('href');
            const expense = await page.getByRole('link', { name: '詳細', exact: true }).first().getAttribute('href');
            const urls = [
                '/', '/new', '/drafts', '/expenses/create', '/expenses/create?kind=transit', expense, editExpense,
                '/expenses?year=2026&q=歯科', '/summary?year=2026', '/summary/export?year=2026',
                '/settings', '/family-members', '/family-members/create', `/family-members/${member.id}/edit`,
                '/medical-providers', '/medical-providers/create', `/medical-providers/${provider.id}/edit`,
                '/years', '/compensations?year=2026', '/compensations/create?year=2026', '/expenses/trash', '/backup',
            ];
            for (const url of urls) {
                assert.equal((await page.goto(url)).status(), 200, url);
                await page.locator('html[data-app-ready]').waitFor({ state: 'attached' });
                const layout = await page.evaluate(() => ({
                    viewport: document.documentElement.clientWidth,
                    scroll: document.documentElement.scrollWidth,
                    background: getComputedStyle(document.body).backgroundColor,
                    scheme: getComputedStyle(document.documentElement).colorScheme,
                }));
                assert.ok(layout.scroll <= layout.viewport + 1, `${width}px ${url}: ${JSON.stringify(layout)}`);
                assert.equal(layout.background, 'rgb(240, 244, 250)', url);
                assert.ok(layout.scheme.includes('light') && !layout.scheme.includes('dark'), url);
            }
            await page.goto('/settings');
            assert.equal(await page.getByRole('heading', { name: 'テーマ', exact: true }).count(), 0);
            assert.equal(await page.getByRole('main').getByRole('link').count(), 6);
            assert.equal(await page.evaluate(() => localStorage.getItem('theme-preference')), 'dark');
            console.log(`PASS ${width}px ${urls.length}画面、ナビと登録ボタン、ライト表示`);
        } finally {
            await context.close();
        }
    }
} finally {
    await browser.close();
}
