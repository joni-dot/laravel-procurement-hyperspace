/// <reference types="node" />

import { company, seeded } from '../support/test-data';
import type { Page } from '@playwright/test';
import { createSupplier, daysFromToday, expect, test } from '../support/test';

const pdf = {
    name: 'certificate.pdf',
    mimeType: 'application/pdf',
    buffer: Buffer.from(
        '%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n',
    ),
};

test('uploading a required certificate clears the warning and can be downloaded', async ({
    page,
}) => {
    await createSupplier(page, 'Certificate Supplier');
    const warning = page.getByRole('alert').filter({
        hasText: `Missing a valid required certificate: ${seeded.requiredCertificate}`,
    });
    await expect(warning).toBeVisible();

    await page.getByRole('button', { name: 'Add certificate' }).click();
    const dialog = page.getByRole('dialog');
    await dialog
        .getByLabel('Type')
        .selectOption({ label: seeded.requiredCertificate });
    await dialog.getByLabel('Expiry date').fill(daysFromToday(365));
    await dialog.getByLabel('File').setInputFiles(pdf);
    await dialog.getByRole('button', { name: 'Save' }).click();

    await expect(dialog).toHaveCount(0);
    await expect(warning).toHaveCount(0);

    const download = page.waitForEvent('download');
    await page.getByRole('link', { name: pdf.name }).click();
    expect((await download).suggestedFilename()).toBe(pdf.name);
});

test('a file that is not really a PDF is rejected', async ({ page }) => {
    await createSupplier(page, 'Rejected File Supplier');

    await page.getByRole('button', { name: 'Add certificate' }).click();
    const dialog = page.getByRole('dialog');
    await dialog
        .getByLabel('Type')
        .selectOption({ label: seeded.requiredCertificate });
    await dialog.getByLabel('File').setInputFiles({
        name: 'pretending.pdf',
        mimeType: 'application/pdf',
        buffer: Buffer.from('this is plain text'),
    });
    await dialog.getByRole('button', { name: 'Save' }).click();

    await expect(
        dialog.getByText('This file is damaged or could not be opened.', {
            exact: false,
        }),
    ).toBeVisible();
});

test('the same certificate added again is refused at its number, and what was typed stays', async ({
    page,
}) => {
    await createSupplier(page, 'Same Certificate Supplier');
    const dialog = page.getByRole('dialog');
    const fillIn = async () => {
        await page.getByRole('button', { name: 'Add certificate' }).click();
        await dialog
            .getByLabel('Type')
            .selectOption({ label: seeded.requiredCertificate });
        await dialog.getByLabel('Certificate number').fill('C-100');
        await dialog.getByLabel('Expiry date').fill(daysFromToday(365));
        await dialog.getByRole('button', { name: 'Save' }).click();
    };

    await fillIn();
    await expect(dialog).toHaveCount(0);
    await fillIn();

    await expect(
        dialog.getByText(
            'This supplier already has a certificate of this type with this number and expiry date.',
        ),
    ).toBeVisible();
    await expect(dialog.getByLabel('Certificate number')).toHaveValue('C-100');
});

test("the Add certificate dialog says where this supplier's reminders go", async ({
    page,
}) => {
    // A supplier with a responsible buyer: reminders reach that person's bell and summary email.
    await page.goto(`${company}/suppliers/create`);
    await page
        .getByLabel('Name', { exact: true })
        .fill('Buyer Reminders Supplier');
    await page.getByLabel('Status').selectOption({ label: 'Active' });
    await page.getByLabel('Responsible buyer').selectOption({ index: 1 });
    await page.getByRole('button', { name: 'Create supplier' }).click();
    await expect(
        page.getByRole('heading', { name: 'Buyer Reminders Supplier' }),
    ).toBeVisible();

    await page.getByRole('button', { name: 'Add certificate' }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toHaveAccessibleDescription(
        "Reminders go to the responsible buyer's bell and daily summary email.",
    );
    await expect(
        dialog.getByRole('group', { name: 'Reminders' }),
    ).toBeVisible();

    // The seeded supplier has none: they are emailed to the address an admin sets, which a buyer isn't shown.
    await page.goto(seeded.supplierUrl);
    await page.getByRole('button', { name: 'Add certificate' }).click();
    await expect(page.getByRole('dialog')).toHaveAccessibleDescription(
        'This supplier has no active responsible buyer, so reminders are emailed to the reminder email an admin sets in Supplier settings. Until one is set, nobody gets them.',
    );
});

/** The answer to the quiet save of the column choice. */
function waitForColumnSave(page: Page): Promise<unknown> {
    return page.waitForResponse(
        (response) =>
            response.url().includes('/settings/tables/') &&
            response.request().method() === 'PUT',
    );
}

async function addCertificate(
    page: Page,
    reference: string,
    expiresInDays: number,
): Promise<void> {
    await page.getByRole('button', { name: 'Add certificate' }).click();
    const dialog = page.getByRole('dialog');
    await dialog
        .getByLabel('Type')
        .selectOption({ label: seeded.requiredCertificate });
    await dialog.getByLabel('Certificate number').fill(reference);
    await dialog.getByLabel('Expiry date').fill(daysFromToday(expiresInDays));
    await dialog.getByRole('button', { name: 'Save' }).click();
    await expect(dialog).toHaveCount(0);
}

test('the certificate table can be sorted by a column and its columns chosen, and the choice is remembered', async ({
    page,
}) => {
    await createSupplier(page, 'Sorted Certificates Supplier');
    await addCertificate(page, 'Sooner', 100);
    await addCertificate(page, 'Later', 400);

    const table = page.getByRole('table', { name: 'Certificates' });
    const firstCells = table.locator('tbody td:first-child');
    // The server lists the latest expiry first.
    await expect(firstCells).toHaveText([/No\. Later/, /No\. Sooner/]);

    await table.getByRole('button', { name: 'Valid until' }).click();
    await expect(
        table.getByRole('columnheader', { name: 'Valid until' }),
    ).toHaveAttribute('aria-sort', 'ascending');
    await expect(firstCells).toHaveText([/No\. Sooner/, /No\. Later/]);

    await table.getByRole('button', { name: 'Valid until' }).click();
    await expect(
        table.getByRole('columnheader', { name: 'Valid until' }),
    ).toHaveAttribute('aria-sort', 'descending');
    await expect(firstCells).toHaveText([/No\. Later/, /No\. Sooner/]);

    // Two tables on the page, each with its own menu.
    const certificates = page.locator('section').filter({
        has: page.getByRole('heading', { name: 'Certificates', exact: true }),
    });
    await expect(
        table.getByRole('columnheader', { name: 'File' }),
    ).toBeVisible();
    await certificates.getByRole('button', { name: 'Columns' }).click();
    // The type column and the actions can't be hidden.
    await expect(
        page.getByRole('menuitemcheckbox', { name: 'Type' }),
    ).toHaveCount(0);
    await expect(
        page.getByRole('menuitemcheckbox', { name: 'Actions' }),
    ).toHaveCount(0);
    let saved = waitForColumnSave(page);
    await page.getByRole('menuitemcheckbox', { name: 'File' }).click();
    await saved;
    // The open menu hides the page from assistive technology, so close it before looking at the table.
    await page.keyboard.press('Escape');
    await expect(table.getByRole('columnheader', { name: 'File' })).toHaveCount(
        0,
    );
    await expect(
        table.getByRole('columnheader', { name: 'Type' }),
    ).toBeVisible();
    await expect(
        table.getByRole('button', { name: 'Edit ISO 9001' }).first(),
    ).toBeVisible();

    // Saved on the server, so the choice survives a full reload.
    await expect
        .poll(async () => {
            await page.reload();
            return table.getByRole('columnheader', { name: 'File' }).count();
        })
        .toBe(0);

    await certificates.getByRole('button', { name: 'Columns' }).click();
    saved = waitForColumnSave(page);
    await page.getByRole('menuitemcheckbox', { name: 'File' }).click();
    await saved;
    await page.keyboard.press('Escape');
    await expect(
        table.getByRole('columnheader', { name: 'File' }),
    ).toBeVisible();
    await expect
        .poll(async () => {
            await page.reload();
            return table.getByRole('columnheader', { name: 'File' }).count();
        })
        .toBe(1);
});
