/// <reference types="node" />

import { seeded } from '../support/test-data';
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
