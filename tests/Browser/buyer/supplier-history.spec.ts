import { seeded } from '../support/test-data';
import { expect, test } from '../support/test';

/**
 * A buyer's supplier history includes contract and spend changes, and each contract has a history of its own
 * (README "Audit log").
 */
test('a buyer opens a supplier history with its contracts and then the contract history', async ({
    page,
}) => {
    await page.goto(seeded.supplierUrl);
    await page.getByRole('link', { name: 'History', exact: true }).click();
    await expect(page).toHaveURL(new RegExp(`${seeded.supplierUrl}/history$`));

    const entries = page.getByTestId('audit-entry');
    await expect(entries.filter({ hasText: 'Spend' })).toHaveCount(1);
    await expect(entries.filter({ hasText: 'Comment changed' })).toHaveCount(2);

    // An entry's record opens its own page.
    await entries
        .getByRole('link', { name: seeded.contractTitle })
        .first()
        .click();
    await expect(
        page.getByRole('heading', { name: seeded.contractTitle }),
    ).toBeVisible();

    await page.getByRole('link', { name: 'History', exact: true }).click();
    await expect(page).toHaveURL(new RegExp(`${seeded.contractUrl}/history$`));
    await expect(
        entries
            .filter({ hasText: `Contract ${seeded.contractTitle}` })
            .filter({ hasText: 'Created' }),
    ).toHaveCount(1);
    // Only this contract's own entries: its comment, not the supplier's or the spend.
    await expect(entries).toHaveCount(2);
    await expect(page.getByText(seeded.contractComment)).toHaveCount(0);
});
