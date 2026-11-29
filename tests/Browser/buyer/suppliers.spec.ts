import { company } from '../support/test-data';
import type { Page } from '@playwright/test';
import { createSupplier, expect, test } from '../support/test';

/** The answer to the quiet save of the column choice. */
function waitForColumnSave(page: Page): Promise<unknown> {
    return page.waitForResponse(
        (response) =>
            response.url().includes('/settings/tables/') &&
            response.request().method() === 'PUT',
    );
}

test('moving between pages does not reload the whole page', async ({
    page,
}) => {
    await page.goto(`${company}/dashboard`);
    await page.evaluate(() => {
        document.documentElement.dataset.notReloaded = 'true';
    });

    await page.getByRole('link', { name: 'Suppliers' }).first().click();
    await expect(
        page.getByRole('heading', { name: 'Suppliers', exact: true }),
    ).toBeVisible();

    await expect(page.locator('html')).toHaveAttribute(
        'data-not-reloaded',
        'true',
    );
});

test('a required field left empty keeps the user on the form', async ({
    page,
}) => {
    await page.goto(`${company}/suppliers/create`);
    await page.getByRole('button', { name: 'Create supplier' }).click();

    await expect(page).toHaveURL(/\/suppliers\/create$/);
});

test('a buyer can create, find, edit, archive and restore a supplier', async ({
    page,
}) => {
    const name = await createSupplier(page, 'Lifecycle Supplier');

    await page.getByRole('link', { name: 'Edit' }).click();
    await page.getByLabel('City').fill('Tampere');
    await page.getByRole('button', { name: 'Save changes' }).click();
    await expect(page.getByText('Tampere')).toBeVisible();

    await page.goto(`${company}/suppliers`);
    await page.getByLabel('Search suppliers').fill(name);
    // Wait for the search to finish: it runs 300 ms after typing stops.
    await expect(page).toHaveURL(/search=/);
    await page.getByRole('link', { name }).click();

    await page.getByRole('button', { name: 'Archive' }).click();
    await page
        .getByRole('dialog')
        .getByRole('button', { name: 'Archive' })
        .click();
    await expect(page.getByText('This supplier was archived')).toBeVisible();

    await page.goto(`${company}/suppliers`);
    await page.getByLabel('Search suppliers').fill(name);
    await expect(page.getByText('No suppliers')).toBeVisible();

    await page.getByLabel('Show archived').click();
    await page.getByRole('link', { name }).click();
    await page.getByRole('button', { name: 'Restore' }).click();
    await expect(page.getByText('This supplier was archived')).toHaveCount(0);
});

test('the supplier list can be sorted by a column, with a placeholder while the new order loads', async ({
    page,
}) => {
    await page.goto(`${company}/suppliers`);
    const table = page.getByRole('table', { name: 'Suppliers' });
    await expect(
        table.getByRole('columnheader', { name: 'Name' }),
    ).toHaveAttribute('aria-sort', 'ascending');

    // Hold the sorted answer back, so the loading state can be seen.
    await page.route(
        (url) => url.searchParams.get('sort') === 'name',
        async (route) => {
            await new Promise((resolve) => setTimeout(resolve, 600));
            await route.continue();
        },
    );

    await table.getByRole('button', { name: 'Name' }).click();
    await expect(page.getByTestId('table-skeleton')).toBeVisible();
    await expect(
        table.getByRole('columnheader', { name: 'Name' }).getByRole('status'),
    ).toBeVisible();

    await expect(page.getByTestId('table-skeleton')).toHaveCount(0);
    await expect(page).toHaveURL(/sort=name/);
    await expect(page).toHaveURL(/direction=desc/);
    await expect(
        table.getByRole('columnheader', { name: 'Name' }),
    ).toHaveAttribute('aria-sort', 'descending');

    const names = await table
        .getByRole('row')
        .filter({ has: page.getByRole('link') })
        .locator('td:first-child a')
        .allInnerTexts();
    expect(names.length).toBeGreaterThan(1);
    expect(names).toEqual(
        [...names].sort((a, b) =>
            b.localeCompare(a, undefined, { sensitivity: 'base' }),
        ),
    );

    // The order stays while searching and is kept in the address.
    await page.getByLabel('Search suppliers').fill('Supplier');
    await expect(page).toHaveURL(/search=Supplier/);
    await expect(page).toHaveURL(/sort=name/);
});

test('a buyer can choose the columns of the supplier list and the choice is remembered', async ({
    page,
}) => {
    await page.goto(`${company}/suppliers`);
    const table = page.getByRole('table', { name: 'Suppliers' });
    await expect(
        table.getByRole('columnheader', { name: 'Location' }),
    ).toBeVisible();

    await page.getByRole('button', { name: 'Columns' }).click();
    // The first column can't be hidden, so the row always keeps its link.
    await expect(
        page.getByRole('menuitemcheckbox', { name: 'Name' }),
    ).toHaveCount(0);
    let saved = waitForColumnSave(page);
    await page.getByRole('menuitemcheckbox', { name: 'Location' }).click();
    await saved;
    // The open menu hides the page from assistive technology, so close it before looking at the table.
    await page.keyboard.press('Escape');
    await expect(
        table.getByRole('columnheader', { name: 'Location' }),
    ).toHaveCount(0);
    await expect(
        table.getByRole('columnheader', { name: 'Name' }),
    ).toBeVisible();

    // Saved on the server, so the choice survives a full reload.
    await expect
        .poll(async () => {
            await page.reload();
            return table
                .getByRole('columnheader', { name: 'Location' })
                .count();
        })
        .toBe(0);
    await expect(
        table.getByRole('columnheader', { name: 'Name' }),
    ).toBeVisible();

    await page.getByRole('button', { name: 'Columns' }).click();
    saved = waitForColumnSave(page);
    await page.getByRole('menuitemcheckbox', { name: 'Location' }).click();
    await saved;
    await page.keyboard.press('Escape');
    await expect(
        table.getByRole('columnheader', { name: 'Location' }),
    ).toBeVisible();
    await expect
        .poll(async () => {
            await page.reload();
            return table
                .getByRole('columnheader', { name: 'Location' })
                .count();
        })
        .toBe(1);
});
