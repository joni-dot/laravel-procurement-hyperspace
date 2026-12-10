import { expect } from '@playwright/test';
import { pageRecordingTest as base } from '../support/test';
import { password, suspendedCompany } from '../support/test-data';

/**
 * The suspended page and a missing page answer 403 and 404, which the browser reports as a failed load; that
 * message is allowed, and any other script error fails the test, like every other browser test.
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

// The suspended company's member has no saved sign-in, and the company is this test's alone.
test.use({ storageState: { cookies: [], origins: [] } });

test('a guest on an address that does not exist gets the app’s page with the source code link', async ({
    page,
}) => {
    await page.goto('/no/such/page/here');

    await expect(
        page.getByRole('heading', { name: 'Page not found' }),
    ).toBeVisible();
    await expect(page.getByRole('link', { name: 'Source code' })).toBeVisible();
    await expect(page.locator('iframe')).toHaveCount(0);
});

test('a member of a suspended company sees it named, the menu works and they can sign out', async ({
    page,
}) => {
    await page.goto('/login');
    await page.getByLabel('Email address').fill(suspendedCompany.member);
    await page.getByLabel('Password', { exact: true }).fill(password);
    await page.getByTestId('login-button').click();

    // With no company to open, they land on their invitations, which tell the truth.
    await expect(page).toHaveURL(/\/invitations$/);
    await expect(
        page.getByText(
            `${suspendedCompany.name} is suspended, so it can't be opened now.`,
            { exact: false },
        ),
    ).toBeVisible();
    await expect(page.getByText("You're not in any company yet")).toHaveCount(
        0,
    );

    await page.goto(suspendedCompany.url);
    await expect(
        page.getByRole('heading', {
            name: `${suspendedCompany.name} is suspended`,
        }),
    ).toBeVisible();
    // There is no other company to go to.
    await expect(
        page.getByRole('link', { name: 'Go to your other companies' }),
    ).toHaveCount(0);

    // The switcher lists the company, marked suspended.
    await page.getByTestId('company-switcher').click();
    await expect(page.getByRole('menu')).toContainText(suspendedCompany.name);
    await expect(page.getByRole('menu')).toContainText('Suspended');
    await page.keyboard.press('Escape');

    // The account menu is there, and signing out works.
    await page.getByTestId('sidebar-menu-button').click();
    await page.getByTestId('logout-button').click();
    await expect(page).toHaveURL(/\/login$/);
});
