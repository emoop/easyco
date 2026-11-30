// PB-GAL-MOB: the phone gallery mode «На цялата ширина», in a real Chromium at 360, 390 and 430 px. LOCAL ONLY (not CI), READ-ONLY (nothing is written to the site).
//
// The page is the real product page of PW_PRODUCT (default `pantaloni-rips`), CSS and JS as the site serves them. Because a dev product rarely has three photos, the response is rewritten in the browser
// before it is shown: the first slide is repeated to three slides and the dashes are printed for them (exactly what the Blade view prints for three slides). With the real product page that already has
// three or more photos, set PW_REAL_SLIDES=1 and the page is used as it is.
//
//   SITE_URL=https://easyco-main.test npx playwright test tests/Browser/gallery-full-width.spec.mjs
import { test, expect } from '@playwright/test';

const PRODUCT = process.env.PW_PRODUCT || 'pantaloni-rips';
const REAL = process.env.PW_REAL_SLIDES === '1';

for (const width of [360, 390, 430]) {
    test.describe(`gallery full width at ${width}px`, () => {
        test.use({ viewport: { width, height: 800 }, isMobile: true, hasTouch: true });

        test.beforeEach(async ({ page, baseURL }) => {
            await page.route(`**/product/${PRODUCT}`, async (route) => {
                const response = await route.fetch();
                let html = await response.text();

                // an http dev server whose pages print https asset links (APP_URL): point them back at the server
                html = html.split(new URL(baseURL).origin.replace('http:', 'https:')).join(new URL(baseURL).origin);

                // the dev shop has a saved phone mode of its own (the owner's choice is not touched): show the page as a shop on the new mode prints it
                html = html.replace(/data-gal-mobile="[^"]*"/, 'data-gal-mobile="full-width"');

                if (! REAL) {
                    html = html.replace(/(<figure class="sf-gal-item is-active"[\s\S]*?<\/figure>)/, (figure) => figure + figure.replace(' is-active', '') + figure.replace(' is-active', ''));
                    html = html.replace(/<div class="sf-gal-dashes"[\s\S]*?<\/div>/, '');
                    html = html.replace('<div class="sf-gal-thumbs">', '<div class="sf-gal-dashes" aria-hidden="true"><span class="sf-gal-dash is-active"></span><span class="sf-gal-dash"></span><span class="sf-gal-dash"></span></div><div class="sf-gal-thumbs">');
                }

                await route.fulfill({ response, body: html });
            });

            await page.goto(`/product/${PRODUCT}`);
            await page.waitForSelector('.sf-gallery[data-gal-mobile="full-width"]');
        });

        test('the page does not overflow sideways and the first slide is as wide as the screen, from x = 0', async ({ page }) => {
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);

            const first = await page.locator('.sf-gal-item').first().boundingBox();
            expect(first.x).toBe(0);
            expect(Math.round(first.width)).toBe(width);
        });

        test('the third dash is active after scrolling to the third slide', async ({ page }) => {
            await page.locator('.sf-gal-main').evaluate((strip) => { strip.scrollTo({ left: strip.clientWidth * 2, behavior: 'instant' }); });
            await expect(page.locator('.sf-gal-dash').nth(2)).toHaveClass(/is-active/);
            await expect(page.locator('.sf-gal-dash.is-active')).toHaveCount(1);
        });

        test('the text below the gallery keeps the side padding', async ({ page }) => {
            const [left, pad] = await page.evaluate(() => [document.querySelector('.sf-summary').getBoundingClientRect().left, parseFloat(getComputedStyle(document.querySelector('main')).paddingLeft)]);
            expect(pad).toBeGreaterThan(0);
            expect(left).toBeCloseTo(pad, 1); // the very padding the page containers use
        });
    });
}
