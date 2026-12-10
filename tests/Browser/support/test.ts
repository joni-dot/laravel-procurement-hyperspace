import { appendFileSync } from 'node:fs';
import { relative } from 'node:path';
import { expect, test as base } from '@playwright/test';
import type { BrowserContext, Page } from '@playwright/test';
import { company } from './test-data';

/**
 * With PAGE_MAP_FILE set, every test writes down the Inertia pages it opened,
 * in every browser window it used, so `bin/browser-test --changed` can pick the
 * tests that open a changed page. A spec that needs its own `page` fixture
 * extends this one, never Playwright's own `test`.
 */
export const pageRecordingTest = base.extend<{ recordPages: void }>({
    recordPages: [
        async ({ browser, context }, use, testInfo) => {
            const file = process.env.PAGE_MAP_FILE;

            if (!file) {
                await use();

                return;
            }

            const pages = new Set<string>();
            const watch = async (watched: BrowserContext) => {
                await watched.exposeBinding(
                    '__recordInertiaPage',
                    (_source, name: string) => pages.add(name),
                );
                // Inertia announces every page it shows, the first one too.
                await watched.addInitScript(() => {
                    document.addEventListener('inertia:navigate', (event) => {
                        const name = (
                            event as CustomEvent<{
                                page: { component: string };
                            }>
                        ).detail.page.component;
                        (
                            window as unknown as {
                                __recordInertiaPage: (name: string) => void;
                            }
                        ).__recordInertiaPage(name);
                    });
                });
            };

            await watch(context);
            const newContext = browser.newContext.bind(browser);
            browser.newContext = async (options) => {
                const opened = await newContext(options);
                await watch(opened);

                return opened;
            };

            try {
                await use();
            } finally {
                browser.newContext = newContext;
                appendFileSync(
                    file,
                    `${JSON.stringify({ spec: relative(process.cwd(), testInfo.file), pages: [...pages].sort() })}\n`,
                );
            }
        },
        { auto: true },
    ],
});

/**
 * Every test also fails on a JavaScript error or a Content Security Policy
 * violation, because the browser reports both as errors.
 */
export const test = pageRecordingTest.extend({
    page: async ({ page }, use) => {
        const browserErrors: string[] = [];

        page.on('pageerror', (error) => browserErrors.push(error.message));
        page.on('console', (message) => {
            if (message.type() === 'error') {
                browserErrors.push(message.text());
            }
        });

        await use(page);

        expect(browserErrors).toEqual([]);
    },
});

export { expect };

let supplierCount = 0;

/** Creates an active supplier through the form and stays on its page. */
export async function createSupplier(
    page: Page,
    namePrefix: string,
): Promise<string> {
    supplierCount += 1;
    const name = `${namePrefix} ${supplierCount}`;

    await page.goto(`${company}/suppliers/create`);
    await page.getByLabel('Name', { exact: true }).fill(name);
    await page.getByLabel('Status').selectOption({ label: 'Active' });
    await page.getByRole('button', { name: 'Create supplier' }).click();
    await expect(page.getByRole('heading', { name })).toBeVisible();

    return name;
}

/** A date this many days from today, as a date field expects it. */
export function daysFromToday(days: number): string {
    const date = new Date();
    date.setDate(date.getDate() + days);

    return date.toISOString().slice(0, 10);
}
