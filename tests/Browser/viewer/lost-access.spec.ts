import type { Page } from '@playwright/test';
import { expect } from '@playwright/test';
import { pageRecordingTest as base } from '../support/test';
import { losingCompany, password } from '../support/test-data';

/**
 * The company's pages answer 404 once the member is deactivated, which the browser reports as a failed load;
 * that message is allowed, and any other script error fails the test, like every other browser test.
 */
const test = base.extend({
    page: async ({ page }, use) => {
        const browserErrors: string[] = [];

        page.on('pageerror', (error) => browserErrors.push(error.message));
        page.on('console', (message) => {
            if (
                message.type() === 'error' &&
                !/the server responded with a status of 404/.test(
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

// Both people of the company sign in themselves, and the company is this test's alone.
test.use({ storageState: { cookies: [], origins: [] } });

async function signIn(page: Page, email: string): Promise<void> {
    await page.goto('/login');
    await page.getByLabel('Email address').fill(email);
    await page.getByLabel('Password', { exact: true }).fill(password);
    await page.getByTestId('login-button').click();
    await expect(page).toHaveURL(new RegExp(`${losingCompany.url}$`));
}

test('after losing access to a company, a refused save and Back show nothing of it', async ({
    page,
    browser,
    baseURL,
}) => {
    await signIn(page, losingCompany.member);
    await page.goto(`${losingCompany.url}/suppliers`);
    await page.getByRole('link', { name: losingCompany.supplierName }).click();
    await page.getByRole('link', { name: 'Edit' }).click();
    await expect(page).toHaveURL(/\/edit$/);
    const breadcrumb = page.getByRole('navigation', { name: /breadcrumb/i });
    await expect(breadcrumb).toContainText(losingCompany.supplierName);

    const adminWindow = await browser.newContext({
        baseURL,
        storageState: { cookies: [], origins: [] },
    });
    const admin = await adminWindow.newPage();
    await signIn(admin, losingCompany.admin);
    await admin.goto(`${losingCompany.url}/admin/users`);
    await admin
        .getByRole('button', {
            name: `Actions for ${losingCompany.memberName}`,
        })
        .click();
    await admin.getByRole('menuitem', { name: 'Deactivate' }).click();
    await admin
        .getByRole('dialog')
        .getByRole('button', { name: 'Deactivate' })
        .click();
    await expect(admin.getByRole('dialog')).toHaveCount(0);
    await adminWindow.close();

    // The form's breadcrumbs named the supplier; the refused save's page must not.
    await page.getByRole('button', { name: 'Save changes' }).click();
    await expectNothingOfTheCompany(page);

    // The pages the browser kept are not shown again: the server is asked, and says "not found".
    for (const address of [/\/suppliers\/\d+$/, /\/suppliers$/]) {
        await page.goBack();
        await expect(page).toHaveURL(address);
        await expectNothingOfTheCompany(page);
    }
});

async function expectNothingOfTheCompany(page: Page): Promise<void> {
    await expect(
        page.getByRole('heading', { name: 'Page not found' }),
    ).toBeVisible();
    await expect(page.getByText(losingCompany.supplierName)).toHaveCount(0);
    await expect(page.getByText(losingCompany.name)).toHaveCount(0);
}
