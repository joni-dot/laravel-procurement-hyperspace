import { company, projects } from '../support/test-data';
import type { Locator, Page } from '@playwright/test';
import { expect, test } from '../support/test';

/** The answer to the quiet save of the column choice. */
function waitForColumnSave(page: Page): Promise<unknown> {
    return page.waitForResponse(
        (response) =>
            response.url().includes('/settings/tables/') &&
            response.request().method() === 'PUT',
    );
}

/** The text of the first cell of every row that holds data. */
function firstCells(table: Locator): Promise<string[]> {
    return table
        .getByRole('row')
        .filter({ has: table.page().getByRole('cell') })
        .locator('td:first-child')
        .allInnerTexts();
}

/** Hides a column through the "Columns" menu, checks that the choice survives a reload, and shows it again. */
async function hideAndShowColumn(
    page: Page,
    table: Locator,
    column: string,
): Promise<void> {
    await expect(
        table.getByRole('columnheader', { name: column }),
    ).toBeVisible();

    await page.getByRole('button', { name: 'Columns' }).click();
    // The first column can't be hidden, so the row always keeps its name.
    await expect(
        page.getByRole('menuitemcheckbox', { name: 'Name' }),
    ).toHaveCount(0);
    let saved = waitForColumnSave(page);
    await page.getByRole('menuitemcheckbox', { name: column }).click();
    await saved;
    // The open menu hides the page from assistive technology, so close it before looking at the table.
    await page.keyboard.press('Escape');
    await expect(table.getByRole('columnheader', { name: column })).toHaveCount(
        0,
    );
    await expect(
        table.getByRole('columnheader', { name: 'Name' }),
    ).toBeVisible();

    // Saved on the server, so the choice survives a full reload.
    await expect
        .poll(async () => {
            await page.reload();
            return table.getByRole('columnheader', { name: column }).count();
        })
        .toBe(0);

    // Shown again, so later tests see every column.
    await page.getByRole('button', { name: 'Columns' }).click();
    saved = waitForColumnSave(page);
    await page.getByRole('menuitemcheckbox', { name: column }).click();
    await saved;
    await page.keyboard.press('Escape');
    await expect(
        table.getByRole('columnheader', { name: column }),
    ).toBeVisible();
    await expect
        .poll(async () => {
            await page.reload();
            return table.getByRole('columnheader', { name: column }).count();
        })
        .toBe(1);
}

test('a member sees only their own projects and cannot create one', async ({
    page,
}) => {
    await page.goto(`${company}/projects`);

    await expect(
        page.getByText('The projects you are a member of'),
    ).toBeVisible();
    await expect(
        page.getByRole('link', { name: projects.visible.name }),
    ).toBeVisible();
    await expect(page.getByText(projects.hidden.name)).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'New project' })).toHaveCount(
        0,
    );
});

test('a viewer can look at the project but not change it', async ({ page }) => {
    await page.goto(`${company}/projects`);
    await page.getByRole('link', { name: projects.visible.name }).click();

    await expect(
        page.getByRole('heading', { name: projects.visible.name, exact: true }),
    ).toBeVisible();
    await expect(page.getByRole('link', { name: 'Numbering' })).toHaveCount(0);
    await expect(
        page.getByRole('link', { name: 'Project settings' }),
    ).toHaveCount(0);

    await page.getByRole('link', { name: 'Members', exact: true }).click();
    await expect(
        page.getByRole('cell', { name: 'Browser Manager' }),
    ).toBeVisible();
    await expect(page.getByRole('button', { name: 'Add member' })).toHaveCount(
        0,
    );
});

for (const url of [
    `${company}/projects/${projects.visible.id}/edit`,
    `${company}/projects/${projects.visible.id}/numbering`,
]) {
    test(`${url} is forbidden for this member`, async ({ page }) => {
        const response = await page.request.get(url);

        expect(response.status()).toBe(403);
    });
}

// A project the viewer isn't in is "not found", as if it didn't exist: "forbidden" would tell them it does.
test(`a project the viewer isn't in is not found`, async ({ page }) => {
    const response = await page.request.get(
        `${company}/projects/${projects.hidden.id}`,
    );

    expect(response.status()).toBe(404);
});

test('the project list can be sorted by a column, with a placeholder while the new order loads', async ({
    page,
}) => {
    await page.goto(`${company}/projects`);
    const table = page.getByRole('table', { name: 'Projects' });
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
        .getByRole('link')
        .allInnerTexts();
    expect(names.length).toBeGreaterThan(1);
    expect(names).toEqual(
        [...names].sort((a, b) =>
            b.localeCompare(a, undefined, { sensitivity: 'base' }),
        ),
    );

    // The order stays while searching and is kept in the address.
    await page.getByLabel('Search projects').fill('Project');
    await expect(page).toHaveURL(/search=Project/);
    await expect(page).toHaveURL(/sort=name/);
});

test('a member can choose the columns of the project list and the choice is remembered', async ({
    page,
}) => {
    await page.goto(`${company}/projects`);

    await hideAndShowColumn(
        page,
        page.getByRole('table', { name: 'Projects' }),
        'Code',
    );
});

test('the members list can be sorted in the page and its columns chosen', async ({
    page,
}) => {
    await page.goto(`${company}/projects/${projects.visible.id}/members`);
    const table = page.getByRole('table', { name: 'Members' });
    // A viewer may not change members, so there is nothing to act on.
    await expect(
        table.getByRole('columnheader', { name: 'Actions' }),
    ).toHaveCount(0);

    const names = await firstCells(table);
    expect(names.length).toBeGreaterThan(1);
    const ascending = [...names].sort((a, b) =>
        a.localeCompare(b, undefined, { sensitivity: 'base' }),
    );

    await table.getByRole('button', { name: 'Name' }).click();
    await expect(
        table.getByRole('columnheader', { name: 'Name' }),
    ).toHaveAttribute('aria-sort', 'ascending');
    expect(await firstCells(table)).toEqual(ascending);

    await table.getByRole('button', { name: 'Name' }).click();
    await expect(
        table.getByRole('columnheader', { name: 'Name' }),
    ).toHaveAttribute('aria-sort', 'descending');
    expect(await firstCells(table)).toEqual([...ascending].reverse());

    await hideAndShowColumn(page, table, 'Email');
});
