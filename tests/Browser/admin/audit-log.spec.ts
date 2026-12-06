import { auditLog, company, seeded } from '../support/test-data';
import { expect, test } from '../support/test';

test('an admin opens the audit log from the menu and filters it by kind of record', async ({
    page,
}) => {
    await page.goto(`${company}/admin/users`);
    await page.getByRole('link', { name: 'Audit log' }).click();

    await expect(
        page.getByRole('heading', { name: 'Audit log', exact: true }),
    ).toBeVisible();
    // The seeder made its records with nobody signed in: they read as the system's.
    await expect(page.getByTestId('audit-entry').first()).toBeVisible();
    await expect(
        page.getByTestId('audit-entry').filter({ hasText: 'System' }).first(),
    ).toBeVisible();

    await page
        .getByRole('combobox', { name: 'Filter by record type' })
        .selectOption({ label: 'Company' });

    await expect(page).toHaveURL(/type=core\.company/);
    const renamed = page
        .getByTestId('audit-entry')
        .filter({ hasText: auditLog.oldCompanyName + ' → ' });
    await expect(renamed).toContainText(auditLog.newCompanyName);
    await expect(renamed).toContainText(auditLog.admin);
    await expect(
        page
            .getByTestId('audit-entry')
            .filter({ hasText: seeded.supplierName }),
    ).toHaveCount(0);

    // The filter is kept in the address.
    await page.reload();
    await expect(
        page.getByRole('combobox', { name: 'Filter by record type' }),
    ).toHaveValue('core.company');
    await expect(renamed).toBeVisible();
});
