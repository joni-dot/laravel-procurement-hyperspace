import { company } from '../support/test-data';
import type { Page } from '@playwright/test';
import { createSupplier, daysFromToday, expect, test } from '../support/test';

test('a contract ending soon appears under "Contracts needing action"', async ({
    page,
}) => {
    const name = await createSupplier(page, 'Contract Supplier');
    const title = `${name} agreement`;

    await page.getByRole('link', { name: 'Add contract' }).click();
    await page.getByLabel('Title').fill(title);
    await page.getByLabel('Type').selectOption({ index: 1 });
    await page.getByLabel('End date').fill(daysFromToday(10));
    await page.getByRole('button', { name: 'Create contract' }).click();
    await expect(page.getByRole('heading', { name: title })).toBeVisible();

    await page.goto(`${company}/suppliers`);
    await page.getByLabel('Search suppliers').fill(name);
    await expect(page.getByRole('link', { name })).toBeVisible();

    await page.getByLabel('Contracts needing action').click();
    await expect(page).toHaveURL(/contracts_action_soon=1/);
    await expect(page.getByRole('link', { name })).toBeVisible();
});

/** The answer to the quiet save of the column choice. */
function waitForColumnSave(page: Page): Promise<unknown> {
    return page.waitForResponse(
        (response) =>
            response.url().includes('/settings/tables/') &&
            response.request().method() === 'PUT',
    );
}

async function addContract(
    page: Page,
    supplierUrl: string,
    title: string,
    endsInDays: number,
): Promise<void> {
    await page.goto(supplierUrl);
    await page.getByRole('link', { name: 'Add contract' }).click();
    await page.getByLabel('Title').fill(title);
    await page.getByLabel('Type').selectOption({ index: 1 });
    await page.getByLabel('End date').fill(daysFromToday(endsInDays));
    await page.getByRole('button', { name: 'Create contract' }).click();
    await expect(page.getByRole('heading', { name: title })).toBeVisible();
}

test('the contract table can be sorted by a column and its columns chosen, and the choice is remembered', async ({
    page,
}) => {
    const name = await createSupplier(page, 'Sorted Contracts Supplier');
    const supplierUrl = page.url();
    // The title order is the opposite of the date order, so sorting visibly changes the rows.
    await addContract(page, supplierUrl, `${name} Alpha`, 300);
    await addContract(page, supplierUrl, `${name} Zinc`, 30);

    await page.goto(supplierUrl);
    const table = page.getByRole('table', { name: 'Contracts' });
    const titles = table.locator('tbody td:first-child a');
    await expect(titles).toHaveText([`${name} Zinc`, `${name} Alpha`]);

    await table.getByRole('button', { name: 'Contract' }).click();
    await expect(
        table.getByRole('columnheader', { name: 'Contract' }),
    ).toHaveAttribute('aria-sort', 'ascending');
    await expect(titles).toHaveText([`${name} Alpha`, `${name} Zinc`]);

    await table.getByRole('button', { name: 'Contract' }).click();
    await expect(
        table.getByRole('columnheader', { name: 'Contract' }),
    ).toHaveAttribute('aria-sort', 'descending');
    await expect(titles).toHaveText([`${name} Zinc`, `${name} Alpha`]);

    // Two tables on the page, each with its own menu.
    const contracts = page.locator('section').filter({
        has: page.getByRole('heading', { name: 'Contracts', exact: true }),
    });
    await expect(
        table.getByRole('columnheader', { name: 'Value' }),
    ).toBeVisible();
    await contracts.getByRole('button', { name: 'Columns' }).click();
    // The column with the link can't be hidden.
    await expect(
        page.getByRole('menuitemcheckbox', { name: 'Contract' }),
    ).toHaveCount(0);
    let saved = waitForColumnSave(page);
    await page.getByRole('menuitemcheckbox', { name: 'Value' }).click();
    await saved;
    // The open menu hides the page from assistive technology, so close it before looking at the table.
    await page.keyboard.press('Escape');
    await expect(
        table.getByRole('columnheader', { name: 'Value' }),
    ).toHaveCount(0);
    await expect(
        table.getByRole('columnheader', { name: 'Contract' }),
    ).toBeVisible();

    // Saved on the server, so the choice survives a full reload.
    await expect
        .poll(async () => {
            await page.reload();
            return table.getByRole('columnheader', { name: 'Value' }).count();
        })
        .toBe(0);

    await contracts.getByRole('button', { name: 'Columns' }).click();
    saved = waitForColumnSave(page);
    await page.getByRole('menuitemcheckbox', { name: 'Value' }).click();
    await saved;
    await page.keyboard.press('Escape');
    await expect(
        table.getByRole('columnheader', { name: 'Value' }),
    ).toBeVisible();
    await expect
        .poll(async () => {
            await page.reload();
            return table.getByRole('columnheader', { name: 'Value' }).count();
        })
        .toBe(1);
});
