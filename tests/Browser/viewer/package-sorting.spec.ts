import type { Locator, Page } from '@playwright/test';
import { company, projects } from '../support/test-data';
import { expect, test } from '../support/test';

const { id, code, treeOrder } = projects.sorting;

/** The answer to the quiet save of the column choice. */
function waitForColumnSave(page: Page): Promise<unknown> {
    return page.waitForResponse(
        (response) =>
            response.url().includes('/settings/tables/') &&
            response.request().method() === 'PUT',
    );
}

/** The package titles as the list shows them, top to bottom. A viewer's rows have no other links. */
function titlesShown(table: Locator): Promise<string[]> {
    return table.getByRole('link').allInnerTexts();
}

test('the sub-packages of each package can be ordered by a column, and the order survives a reload', async ({
    page,
}) => {
    await page.goto(`${company}/projects/${id}/packages`);
    const table = page.getByRole('table', { name: 'Packages' });
    await expect(page.getByRole('link', { name: 'Doors' })).toBeVisible();
    await expect.poll(() => titlesShown(table)).toEqual([...treeOrder]);
    await expect(
        table.getByRole('columnheader', { name: 'Number' }),
    ).toHaveAttribute('aria-sort', 'ascending');

    // Ascending by title: the top-level packages are ordered, and so are the sub-packages under each one.
    await table.getByRole('button', { name: 'Title' }).click();
    await expect
        .poll(() => titlesShown(table))
        .toEqual([
            'Base',
            'Bolts',
            'Doors',
            'Walls',
            'Anchor plate',
            'Mid beam',
            'Zinc coating',
        ]);
    await expect(
        table.getByRole('columnheader', { name: 'Title' }),
    ).toHaveAttribute('aria-sort', 'ascending');
    await expect(
        table.getByRole('columnheader', { name: 'Number' }),
    ).toHaveAttribute('aria-sort', 'none');
    await expect(page).toHaveURL(/sort=title/);
    await expect(page).toHaveURL(/direction=asc/);

    await table.getByRole('button', { name: 'Title' }).click();
    await expect
        .poll(() => titlesShown(table))
        .toEqual([
            'Walls',
            'Zinc coating',
            'Mid beam',
            'Anchor plate',
            'Doors',
            'Base',
            'Bolts',
        ]);
    await expect(page).toHaveURL(/direction=desc/);

    // The order lives in the address, so a reload keeps it.
    await page.reload();
    await expect(page.getByRole('link', { name: 'Doors' })).toBeVisible();
    await expect(
        table.getByRole('columnheader', { name: 'Title' }),
    ).toHaveAttribute('aria-sort', 'descending');
    await expect
        .poll(() => titlesShown(table))
        .toEqual([
            'Walls',
            'Zinc coating',
            'Mid beam',
            'Anchor plate',
            'Doors',
            'Base',
            'Bolts',
        ]);

    // Folding still works on the ordered tree.
    await page
        .getByRole('button', { name: `Hide sub-packages of ${code}-0001` })
        .click();
    await expect
        .poll(() => titlesShown(table))
        .toEqual(['Walls', 'Doors', 'Base', 'Bolts']);

    // Back to the tree order, which the address doesn't need to name.
    await table.getByRole('button', { name: 'Number' }).click();
    await expect
        .poll(() => titlesShown(table))
        .toEqual(['Walls', 'Base', 'Bolts', 'Doors']);
    await expect(page).toHaveURL(/\/packages$/);
});

test('packages without a value stay last whichever way the list is ordered', async ({
    page,
}) => {
    await page.goto(`${company}/projects/${id}/packages`);
    const table = page.getByRole('table', { name: 'Packages' });
    await expect(page.getByRole('link', { name: 'Doors' })).toBeVisible();

    // Only "Anchor plate" has an owner, so it leads its siblings in both directions and the
    // ownerless packages keep the tree order after it.
    const ownerFirst = [
        'Walls',
        'Anchor plate',
        'Zinc coating',
        'Mid beam',
        'Base',
        'Bolts',
        'Doors',
    ];

    await table.getByRole('button', { name: 'Owner' }).click();
    await expect(page).toHaveURL(/direction=asc/);
    await expect.poll(() => titlesShown(table)).toEqual(ownerFirst);

    await table.getByRole('button', { name: 'Owner' }).click();
    await expect(page).toHaveURL(/direction=desc/);
    await expect.poll(() => titlesShown(table)).toEqual(ownerFirst);
});

test('a member can choose the columns of the package list and the choice is remembered', async ({
    page,
}) => {
    await page.goto(`${company}/projects/${id}/packages`);
    const table = page.getByRole('table', { name: 'Packages' });
    await expect(page.getByRole('link', { name: 'Doors' })).toBeVisible();
    await expect(
        table.getByRole('columnheader', { name: 'Owner' }),
    ).toBeVisible();
    const firstRow = table.getByRole('row').filter({ hasText: 'Walls' });

    await page.getByRole('button', { name: 'Columns' }).click();
    // The number keeps the fold button and the title the link, so neither can be hidden.
    await expect(
        page.getByRole('menuitemcheckbox', { name: 'Number' }),
    ).toHaveCount(0);
    await expect(
        page.getByRole('menuitemcheckbox', { name: 'Title' }),
    ).toHaveCount(0);
    let saved = waitForColumnSave(page);
    await page.getByRole('menuitemcheckbox', { name: 'Owner' }).click();
    await saved;
    // The open menu hides the page from assistive technology, so close it before looking at the table.
    await page.keyboard.press('Escape');
    await expect(
        table.getByRole('columnheader', { name: 'Owner' }),
    ).toHaveCount(0);
    await expect(
        table.getByRole('columnheader', { name: 'Title' }),
    ).toBeVisible();
    // The rows follow the headings.
    expect(await firstRow.getByRole('cell').count()).toBe(
        await table.getByRole('columnheader').count(),
    );

    // Saved on the server, so the choice survives a full reload, and the placeholder table shows it too.
    await expect
        .poll(async () => {
            await page.reload();
            return table.getByRole('columnheader', { name: 'Owner' }).count();
        })
        .toBe(0);
    await expect(page.getByRole('link', { name: 'Doors' })).toBeVisible();
    await expect(
        table.getByRole('columnheader', { name: 'Buyer' }),
    ).toBeVisible();

    await page.getByRole('button', { name: 'Columns' }).click();
    saved = waitForColumnSave(page);
    await page.getByRole('menuitemcheckbox', { name: 'Owner' }).click();
    await saved;
    await page.keyboard.press('Escape');
    await expect(
        table.getByRole('columnheader', { name: 'Owner' }),
    ).toBeVisible();
    await expect
        .poll(async () => {
            await page.reload();
            return table.getByRole('columnheader', { name: 'Owner' }).count();
        })
        .toBe(1);
});
