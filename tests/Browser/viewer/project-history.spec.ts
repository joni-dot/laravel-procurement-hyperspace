import { asManager } from '../support/manager';
import { company, projects, seededPackage } from '../support/test-data';
import { expect, test } from '../support/test';

/**
 * Everyone in a project opens a package's history; only project managers and admins open the whole project's
 * (README "Audit log"). The seeded records were made by the seeder, so they show as made by the system.
 */

const { id } = projects.packages;

test('a project member opens a package history but not the project history', async ({
    page,
}) => {
    await page.goto(`${company}/projects/${id}/packages/${seededPackage.id}`);
    await page.getByRole('link', { name: 'History', exact: true }).click();

    await expect(
        page.getByRole('heading', { name: seededPackage.title }),
    ).toBeVisible();
    const entries = page.getByTestId('audit-entry');
    await expect(
        entries
            .filter({
                hasText: `${seededPackage.number} ${seededPackage.title}`,
            })
            .filter({ hasText: 'Created' })
            .filter({ hasText: 'System' }),
    ).toHaveCount(1);
    await expect(
        entries
            .filter({ hasText: 'Milestone dates' })
            .filter({ hasText: 'Installed / commissioned' })
            .first(),
    ).toBeVisible();

    // The project's tabs offer no history to someone who isn't its manager, and its address is refused.
    await expect(
        page
            .getByRole('navigation', { name: 'Project' })
            .getByRole('link', { name: 'History' }),
    ).toHaveCount(0);
    const response = await page.request.get(
        `${company}/projects/${id}/history`,
    );
    expect(response.status()).toBe(403);
});

test('a project manager opens the whole project history', async ({
    browser,
    baseURL,
}) => {
    await asManager(browser, baseURL, async (page) => {
        await page.goto(`${company}/projects/${id}`);
        await page
            .getByRole('navigation', { name: 'Project' })
            .getByRole('link', { name: 'History' })
            .click();

        await expect(page).toHaveURL(
            new RegExp(`${company}/projects/${id}/history$`),
        );
        const entries = page.getByTestId('audit-entry');
        await expect(
            entries.filter({ hasText: projects.packages.name }).first(),
        ).toContainText('Project');
        await expect(
            entries
                .filter({
                    hasText: `${seededPackage.number} ${seededPackage.title}`,
                })
                .first(),
        ).toBeVisible();

        // An entry's record opens its own page.
        await entries
            .getByRole('link', {
                name: `${seededPackage.number} ${seededPackage.title}`,
            })
            .first()
            .click();
        await expect(
            page.getByRole('heading', { name: seededPackage.title }),
        ).toBeVisible();
    });
});
