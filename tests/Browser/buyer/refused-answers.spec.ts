import type { Page } from '@playwright/test';
import { expect } from '@playwright/test';
import { createSupplier, pageRecordingTest as base } from '../support/test';
import { expectNoAccessibilityProblems } from '../support/accessibility';
import { company } from '../support/test-data';

/**
 * Refused requests answer with a status the browser reports as a failed load, so these tests allow exactly
 * that message and fail on any other script error, like every other browser test.
 */
const test = base.extend({
    page: async ({ page }, use) => {
        const browserErrors: string[] = [];

        page.on('pageerror', (error) => browserErrors.push(error.message));
        page.on('console', (message) => {
            if (
                message.type() === 'error' &&
                !/the server responded with a status of 40[34]/.test(
                    message.text(),
                )
            ) {
                browserErrors.push(message.text());
            }
        });

        await use(page);

        expect(browserErrors).toEqual([]);
    },
});

async function expectNoBareErrorBox(page: Page): Promise<void> {
    // Inertia shows an answer that isn't a page of the app in a dialog with an iframe.
    await expect(page.locator('dialog iframe, iframe')).toHaveCount(0);
}

test('a comment sent from a tab opened before the supplier was archived gets a message, not an error box', async ({
    page,
}) => {
    const name = await createSupplier(page, 'Stale Tab Supplier');
    const supplierUrl = page.url();

    const otherTab = await page.context().newPage();
    await otherTab.goto(supplierUrl);
    await otherTab.getByRole('button', { name: 'Archive' }).click();
    await otherTab
        .getByRole('dialog')
        .getByRole('button', { name: 'Archive' })
        .click();
    await expect(
        otherTab.getByText('This supplier was archived'),
    ).toBeVisible();
    await otherTab.close();

    await page.getByLabel('New comment').fill('Typed before the archive');
    await page.getByRole('button', { name: 'Post comment' }).click();

    await expect(
        page.getByText(
            "This couldn't be done. It was changed or removed meanwhile, or you no longer have access.",
            { exact: false },
        ),
    ).toBeVisible();
    await expectNoBareErrorBox(page);
    // The page now shows the supplier as it is.
    await expect(page.getByRole('heading', { name })).toBeVisible();
    await expect(page.getByText('This supplier was archived')).toBeVisible();
    await expect(page.getByLabel('New comment')).toHaveCount(0);
});

test('a confirm dialog closes when its record was already removed in another tab', async ({
    page,
}) => {
    await createSupplier(page, 'Twice Deleted Comment Supplier');
    await page.getByLabel('New comment').fill('Deleted in two tabs');
    await page.getByRole('button', { name: 'Post comment' }).click();
    const comment = page
        .getByRole('listitem')
        .filter({ hasText: 'Deleted in two tabs' });
    await comment.getByRole('button', { name: 'Delete comment' }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();

    const otherTab = await page.context().newPage();
    await otherTab.goto(page.url());
    await otherTab
        .getByRole('listitem')
        .filter({ hasText: 'Deleted in two tabs' })
        .getByRole('button', { name: 'Delete comment' })
        .click();
    await otherTab
        .getByRole('dialog')
        .getByRole('button', { name: 'Delete' })
        .click();
    await expect(otherTab.getByText('No comments yet.')).toBeVisible();
    await otherTab.close();

    await dialog.getByRole('button', { name: 'Delete' }).click();

    await expect(
        page.getByText("This couldn't be done.", { exact: false }),
    ).toBeVisible();
    // Nothing is left to confirm, so the dialog doesn't ask again.
    await expect(dialog).toHaveCount(0);
    await expect(page.getByText('No comments yet.')).toBeVisible();
});

test('a page that does not exist is a page of the app with the menu and the source code link', async ({
    page,
}) => {
    await page.goto(`${company}/suppliers/99999999`);

    await expect(
        page.getByRole('heading', { name: 'Page not found' }),
    ).toBeVisible();
    await expect(page.getByTestId('sidebar-menu-button')).toBeVisible();
    await expect(page.getByRole('link', { name: 'Source code' })).toBeVisible();
    await expectNoBareErrorBox(page);

    await page.getByTestId('error-way-on').click();
    await expect(page).toHaveURL(new RegExp(`${company}$`));
});

test('an address the app does not know names the product on its simple page when signed out', async ({
    browser,
}) => {
    // Signed out, the page has no shared data and uses the simple layout.
    const signedOut = await browser.newContext({
        storageState: { cookies: [], origins: [] },
    });
    const page = await signedOut.newPage();
    await page.goto('/register');

    await expect(
        page.getByRole('heading', { name: 'Page not found' }),
    ).toBeVisible();
    await expect(
        page.getByRole('link', { name: 'Procurement Hyperspace' }),
    ).toBeVisible();
    await expectNoAccessibilityProblems(page);
    await signedOut.close();
});
