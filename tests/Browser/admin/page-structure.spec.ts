import type { Locator } from '@playwright/test';
import { company, projects, seeded, seededPackage } from '../support/test-data';
import { expect, pageRecordingTest, test } from '../support/test';
import { expectSoundPageStructure } from '../support/accessibility';

// Every page has one main heading, its visible title, and a screen reader user can jump between its
// landmarks: the menu, the page itself and nothing outside them. An admin opens every kind of page.

// These tests only read pages, so they may share out over the workers; together they take longest by far.
test.describe.configure({ mode: 'parallel' });

const packageUrl = `${company}/projects/${projects.packages.id}/packages/${seededPackage.id}`;

// Address, and the page's main heading (null where it depends on what happened before, such as a password check).
const pages: [string, string | null][] = [
    [company, 'Home'],
    [`${company}/projects/dashboard`, 'Project dashboard'],
    [`${company}/dashboard`, 'Supplier dashboard'],
    [`${company}/notifications`, 'Notifications'],
    ['/invitations', 'Invitations'],
    [`${company}/admin/users`, 'Users'],
    [`${company}/admin/audit-log`, 'Audit log'],
    [`${company}/admin/api-clients`, null],
    [`${company}/admin/categories`, 'Categories'],
    [`${company}/admin/certificate-types`, 'Certificate types'],
    [`${company}/admin/contract-types`, 'Contract types'],
    [`${company}/admin/rating-criteria`, 'Rating criteria'],
    [`${company}/admin/settings`, 'Supplier settings'],
    [`${company}/admin/risk-warnings`, 'Project risk warnings'],
    [`${company}/suppliers`, 'Suppliers'],
    [`${company}/suppliers/create`, 'New supplier'],
    [`${company}/suppliers/import`, 'Import suppliers'],
    [seeded.supplierUrl, seeded.supplierName],
    [`${seeded.supplierUrl}/edit`, `Edit ${seeded.supplierName}`],
    [`${seeded.supplierUrl}/history`, 'History'],
    [`${seeded.supplierUrl}/contracts/create`, 'New contract'],
    [seeded.contractUrl, seeded.contractTitle],
    [`${seeded.contractUrl}/edit`, `Edit ${seeded.contractTitle}`],
    [`${seeded.contractUrl}/history`, 'History'],
    [`${company}/projects`, 'Projects'],
    ...[
        '',
        '/edit',
        '/history',
        '/members',
        '/milestones',
        '/numbering',
        '/packages',
    ].map((path): [string, string] => [
        `${company}/projects/${projects.packages.id}${path}`,
        projects.packages.name,
    ]),
    // On a package's pages the package is the subject; the project's name above it is no heading.
    [packageUrl, seededPackage.title],
    [`${packageUrl}/edit`, `Edit ${seededPackage.number}`],
    [`${packageUrl}/schedule/edit`, `Dates of ${seededPackage.number}`],
    [`${packageUrl}/history`, seededPackage.title],
    ['/settings/profile', 'Settings'],
    ['/settings/security', null],
    ['/settings/appearance', 'Settings'],
    ['/settings/notifications', 'Settings'],
    ['/user/confirm-password', 'Confirm password'],
];

for (const [url, heading] of pages) {
    test(`${url} has one main heading and its landmarks`, async ({ page }) => {
        await page.goto(url);
        if (heading !== null) {
            await expect(
                page.getByRole('heading', {
                    level: 1,
                    name: heading,
                    exact: true,
                }),
            ).toBeVisible();
        }

        await expectSoundPageStructure(page);
    });
}

function fontSize(locator: Locator): Promise<number> {
    return locator.evaluate((element) =>
        parseFloat(getComputedStyle(element).fontSize),
    );
}

test("a package's title looks like the page title, and the project's name above it is small context", async ({
    page,
}) => {
    await page.goto(`${company}/projects/${projects.packages.id}`);
    const pageTitleSize = await fontSize(
        page.getByRole('heading', { level: 1, name: projects.packages.name }),
    );

    for (const url of [
        packageUrl,
        `${packageUrl}/edit`,
        `${packageUrl}/schedule/edit`,
        `${packageUrl}/history`,
    ]) {
        await page.goto(url);
        const title = page.getByRole('heading', { level: 1 });
        await expect(title).toBeVisible();
        expect(await fontSize(title)).toBe(pageTitleSize);

        const projectName = page.getByTestId('project-context');
        await expect(projectName).toContainText(projects.packages.name);
        expect(await fontSize(projectName)).toBeLessThan(pageTitleSize);
    }
});

// An error page answers 404, which the browser reports as a failed load; any other script error still fails.
const errorPageTest = pageRecordingTest.extend({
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

errorPageTest(
    'the error page inside the app has one main heading and its landmarks',
    async ({ page }) => {
        await page.goto(`${company}/suppliers/999999`);
        await expect(
            page.getByRole('heading', { level: 1, name: 'Page not found' }),
        ).toBeVisible();

        await expectSoundPageStructure(page);
    },
);

errorPageTest.describe('signed out', () => {
    errorPageTest.use({ storageState: { cookies: [], origins: [] } });

    for (const url of [
        '/login',
        '/forgot-password',
        '/reset-password/not-a-real-token?email=nobody%40browser-test.example',
        '/invitation/not-a-real-invitation',
        '/no/such/page/here',
    ]) {
        errorPageTest(
            `${url} has one main heading and its landmarks`,
            async ({ page }) => {
                await page.goto(url);

                await expectSoundPageStructure(page);
            },
        );
    }
});
