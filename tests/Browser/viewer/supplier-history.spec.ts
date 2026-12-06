import { seeded } from '../support/test-data';
import { expect, test } from '../support/test';

/**
 * Everyone who may open a supplier opens its history, with the supplier page's own limits: a viewer sees no
 * contract or spend changes (README "Audit log"). The seeded records were made by the seeder, so they show as
 * made by the system.
 */
test('a viewer opens a supplier history without its contracts and spend', async ({
    page,
}) => {
    await page.goto(seeded.supplierUrl);
    await page.getByRole('link', { name: 'History', exact: true }).click();

    await expect(page).toHaveURL(new RegExp(`${seeded.supplierUrl}/history$`));
    await expect(page.getByRole('heading', { name: 'History' })).toBeVisible();

    const entries = page.getByTestId('audit-entry');
    await expect(
        entries
            .filter({ hasText: `Supplier ${seeded.supplierName}` })
            .filter({ hasText: 'Created' })
            .filter({ hasText: 'System' }),
    ).toHaveCount(1);
    // The supplier comment shows as written, never what it says.
    await expect(entries.filter({ hasText: 'Comment changed' })).toHaveCount(1);
    await expect(page.getByText(seeded.supplierComment)).toHaveCount(0);

    await expect(entries.filter({ hasText: seeded.contractTitle })).toHaveCount(
        0,
    );
    await expect(entries.filter({ hasText: 'Spend' })).toHaveCount(0);
});
