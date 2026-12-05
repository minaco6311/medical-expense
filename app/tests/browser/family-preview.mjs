import assert from 'node:assert/strict';
import { chromium } from 'playwright';

const baseURL = 'http://127.0.0.1:8080';
const palette = ['#FF72C6', '#A4F51B', '#00E5F5', '#CB9CFF'];
const families = ['本人', '家族A', '家族B', '家族C'];
const browser = await chromium.launch({ args: ['--disable-background-networking'] });

try {
    for (const width of [1440, 375]) {
        const context = await browser.newContext({
            baseURL, viewport: { width, height: width === 375 ? 812 : 950 }, isMobile: width === 375, hasTouch: width === 375,
        });
        try {
            const page = await context.newPage();
            await page.goto('/login');
            await page.getByRole('button', { name: '合成ユーザーAでログイン' }).click();
            await page.waitForURL(baseURL + '/');
            await page.goto('/family-members');
            await page.locator('html[data-app-ready]').waitFor({ state: 'attached' });
            const add = page.getByRole('link', { name: '＋ 家族を追加' });
            const header = await page.getByRole('heading', { name: '家族の一覧' }).boundingBox();
            const button = await add.boundingBox();
            assert.ok(button.x > header.x && Math.abs(button.y - header.y) < 24 && button.height >= 44);
            const rows = page.getByRole('table').getByRole('row');
            for (const [i, name] of families.entries()) {
                const dot = rows.filter({ has: page.getByRole('cell', { name, exact: true }) })
                    .locator('.family-color-dot');
                assert.equal(await dot.evaluate(element => element.style.getPropertyValue('--family-color').trim()), palette[i]);
            }
            for (const color of palette) {
                assert.equal(await page.getByText(color, { exact: true }).count(), 0);
            }
            const row = rows.filter({ has: page.getByRole('cell', { name: '本人', exact: true }) });
            const edit = await row.getByRole('link', { name: '編集' }).boundingBox();
            const archive = await row.getByRole('button', { name: '保管', exact: true }).boundingBox();
            assert.ok(Math.abs(edit.y - archive.y) < 1 && archive.x > edit.x);
            assert.ok(await page.evaluate(() => document.documentElement.scrollWidth === document.documentElement.clientWidth));
            await page.getByRole('searchbox', { name: '名前で検索' }).fill('家族a');
            await page.getByRole('button', { name: '検索', exact: true }).click();
            await page.getByRole('cell', { name: '家族A', exact: true }).first().waitFor();
            assert.equal(await page.getByRole('table').getByRole('row').count(), 2);

            await add.click();
            const options = page.locator('input[name="color"]');
            assert.deepEqual(await options.evaluateAll(inputs => inputs.map(input => input.value)), palette);
            await page.getByText('蛍光水色', { exact: true }).click();
            assert.equal(await options.nth(2).isChecked(), true);
            assert.equal(await page.locator('input:checked + .family-color-option__dot').evaluate(
                mark => getComputedStyle(mark).color
            ), 'rgb(24, 41, 67)');

            await page.goto('/expenses/create');
            const family = page.locator('select[name="family_member_id"]');
            await family.selectOption({ label: '家族A' });
            await page.locator('#family_member_id-select-color').waitFor();
            assert.equal(await page.locator('#family_member_id-select-color').evaluate(dot => getComputedStyle(dot).backgroundColor), 'rgb(164, 245, 27)');
            const candidates = page.getByRole('searchbox', { name: '家族を名前で絞り込む' });
            await candidates.fill('家族c');
            await page.waitForFunction(() => [...document.querySelector('select[name="family_member_id"]').options]
                .map(option => option.textContent.trim()).join('|') === '選択してください|家族A|家族C');
            await family.selectOption({ label: '家族C' });
            assert.equal(await page.locator('#family_member_id-select-color').evaluate(dot => getComputedStyle(dot).backgroundColor), 'rgb(203, 156, 255)');

            for (const colorScheme of ['light', 'dark']) {
                await page.emulateMedia({ colorScheme });
                await page.goto('/expenses?year=2026');
                assert.equal(await page.evaluate(() => getComputedStyle(document.body).backgroundColor), 'rgb(240, 244, 250)');
                await page.getByText('該当 10件', { exact: false }).waitFor();
                for (const [i, name] of families.entries()) {
                    const label = page.locator('.family-label').filter({ hasText: new RegExp(`^${name}$`) }).first();
                    const styles = await label.evaluate(el => [
                        el.style.getPropertyValue('--family-color').trim(), getComputedStyle(el).color,
                        getComputedStyle(window.innerWidth <= 720 ? el.closest('tr') : el.closest('tr').firstElementChild).borderInlineStartColor,
                    ]);
                    assert.equal(styles[0], palette[i]);
                    assert.equal(styles[1], 'rgb(24, 41, 67)');
                    assert.equal(styles[2], await label.evaluate(el => getComputedStyle(el).backgroundColor));
                }
            }

            await page.locator('input[name="q"]').fill('皮膚科');
            await page.getByRole('button', { name: '検索', exact: true }).click();
            await page.getByText('該当 2件 ／ 支払額合計 3,700円', { exact: false }).waitFor();
            await page.goto('/summary?year=2026');
            for (const [table, name, total] of [
                ['家族別', '本人', '9,100円'], ['医療機関別', '歯科', '7,700円'],
                ['月別の金額（グラフと同じ内容）', '2月', '3,000円'],
                ['家族×医療機関', '家族A', '1,200円'],
            ]) {
                await page.getByRole('table', { name: table, exact: true }).getByRole('row')
                    .filter({ hasText: name }).getByRole('cell', { name: total, exact: true }).first().waitFor();
            }
            const february = page.locator('.month-chart__row').nth(1);
            assert.equal(await february.locator('.month-chart__bar--net > span').evaluate(el => getComputedStyle(el).backgroundColor), 'rgb(164, 245, 27)');
            await february.getByText('家族A', { exact: true }).waitFor();
            await page.getByLabel('月', { exact: true }).selectOption('2');
            await page.getByLabel('家族', { exact: true }).selectOption({ label: '家族A' });
            await page.getByLabel('医療機関・交通機関', { exact: true }).selectOption({ label: 'A薬局' });
            await page.getByRole('button', { name: '集計する' }).click();
            const combination = page.getByRole('table', { name: '家族×医療機関', exact: true }).getByRole('row').filter({ hasText: '家族A' });
            assert.equal(await combination.getByRole('cell').first().textContent(), '1');
            await combination.getByRole('cell', { name: '1,200円', exact: true }).first().waitFor();
            console.log(`PASS ${width}px 家族一覧・配色・ライト表示・登録選択・検索と集計`);
        } finally {
            await context.close();
        }
    }
} finally {
    await browser.close();
}
