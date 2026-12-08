import { archivedSuppliers, company } from '../support/test-data';
import { test as testAllowingBrowserErrors } from '@playwright/test';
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

/** Holds back the list's answers that match, so the loading state can be seen. */
async function holdBackListAnswers(
    page: Page,
    matches: (url: URL) => boolean,
): Promise<void> {
    await page.route(matches, async (route) => {
        await new Promise((resolve) => setTimeout(resolve, 800));
        await route.continue();
    });
}

test('a slow search shows placeholder rows until the matching suppliers arrive', async ({
    page,
}) => {
    await page.goto(`${company}/suppliers`);
    const table = page.getByRole('table', { name: 'Suppliers' });
    const name = await table
        .locator('tbody td:first-child a')
        .first()
        .innerText();
    await holdBackListAnswers(page, (url) => url.searchParams.has('search'));

    await page.getByLabel('Search suppliers').fill(name);

    await expect(page.getByTestId('table-skeleton')).toBeVisible();
    await expect(table).toHaveAttribute('aria-busy', 'true');
    // A search keeps the order, so the sorted heading keeps its arrow.
    await expect(
        table.getByRole('columnheader', { name: 'Name' }).getByRole('status'),
    ).toHaveCount(0);

    await expect(page.getByTestId('table-skeleton')).toHaveCount(0);
    await expect(table).not.toHaveAttribute('aria-busy');
    await expect(table.getByRole('link', { name, exact: true })).toBeVisible();
    await expect(page).toHaveURL(/search=/);
});

test('a filter shows placeholder rows only once it has taken a quarter of a second, so quick answers never flicker', async ({
    page,
}) => {
    await page.goto(`${company}/suppliers`);
    await holdBackListAnswers(
        page,
        (url) => url.searchParams.get('status') === 'active',
    );
    // Measured in the browser: when the filter changed, and when the placeholder rows first appeared.
    await page.evaluate(() => {
        const times = window as Window & {
            filterChangedAt?: number;
            placeholderShownAt?: number;
        };
        document.addEventListener(
            'change',
            () => (times.filterChangedAt ??= performance.now()),
            true,
        );
        new MutationObserver(() => {
            if (document.querySelector('[data-test="table-skeleton"]')) {
                times.placeholderShownAt ??= performance.now();
            }
        }).observe(document.body, { childList: true, subtree: true });
    });

    await page.getByLabel('Filter by status').selectOption('active');
    await expect(page.getByTestId('table-skeleton')).toBeVisible();

    const wait = await page.evaluate(() => {
        const times = window as Window & {
            filterChangedAt?: number;
            placeholderShownAt?: number;
        };

        return (times.placeholderShownAt ?? 0) - (times.filterChangedAt ?? 0);
    });
    expect(wait).toBeGreaterThanOrEqual(240);

    await expect(page.getByTestId('table-skeleton')).toHaveCount(0);
    await expect(page).toHaveURL(/status=active/);
});

test('a slow page change shows placeholder rows until the next page arrives', async ({
    page,
}) => {
    await page.goto(`${company}/suppliers?archived=1`);
    const table = page.getByRole('table', { name: 'Suppliers' });
    await expect(page.getByText(/^Showing 1–25 of \d+$/)).toBeVisible();
    await holdBackListAnswers(
        page,
        (url) => url.searchParams.get('page') === '2',
    );

    // By keyboard: the link stays in place while the page loads, so focus stays on it.
    const next = page.getByRole('link', { name: 'Next' });
    await next.focus();
    await page.keyboard.press('Enter');

    await expect(page.getByTestId('table-skeleton')).toBeVisible();
    await expect(table).toHaveAttribute('aria-busy', 'true');
    await expect(next).toHaveAttribute('aria-disabled', 'true');
    await expect(next).toBeFocused();

    await expect(page.getByTestId('table-skeleton')).toHaveCount(0);
    await expect(page).toHaveURL(/page=2/);
    await expect(page.getByText(/^Showing 26–\d+ of \d+$/)).toBeVisible();
    await expect(
        table.getByRole('link', {
            name: `${archivedSuppliers.namePrefix} ${archivedSuppliers.count}`,
        }),
    ).toBeVisible();
});

test('the page links wait while a slow search loads, so a page of the old results never shows', async ({
    page,
}) => {
    await page.goto(`${company}/suppliers?archived=1`);
    await expect(page.getByText(/^Showing 1–25 of \d+$/)).toBeVisible();
    await holdBackListAnswers(page, (url) => url.searchParams.has('search'));

    await page
        .getByLabel('Search suppliers')
        .fill(archivedSuppliers.namePrefix);

    const next = page.getByRole('link', { name: 'Next' });
    await expect(page.getByTestId('table-skeleton')).toBeVisible();
    await expect(next).toHaveAttribute('aria-disabled', 'true');

    await expect(page.getByTestId('table-skeleton')).toHaveCount(0);
    await expect(page).toHaveURL(/search=/);
    await expect(next).not.toHaveAttribute('aria-disabled');
});

test('a page link clicked while a search is still being typed gives way to the search', async ({
    page,
}) => {
    await page.goto(`${company}/suppliers?archived=1`);
    await expect(page.getByText(/^Showing 1–25 of \d+$/)).toBeVisible();

    // The search waits 300 ms after typing stops, so the click comes first and the search follows it.
    await page
        .getByLabel('Search suppliers')
        .fill(`${archivedSuppliers.namePrefix} 0`);
    await page.getByRole('link', { name: 'Next' }).click();

    await expect(page).toHaveURL(/search=/);
    await expect(page).not.toHaveURL(/page=2/);
    await expect(page.getByText(/^Showing 1–9 of 9$/)).toBeVisible();
});

test('a page link clicked before a filter has its answer does nothing', async ({
    page,
}) => {
    await page.goto(`${company}/suppliers?archived=1`);
    await expect(page.getByRole('link', { name: 'Next' })).toBeVisible();
    await holdBackListAnswers(page, (url) => url.searchParams.has('status'));
    const pageRequests: string[] = [];
    page.on('request', (request) => {
        if (new URL(request.url()).searchParams.has('page')) {
            pageRequests.push(request.url());
        }
    });

    // Both in one go inside the browser, so the click surely comes before the placeholder rows do.
    await page.evaluate(async () => {
        const status = document.querySelector<HTMLSelectElement>(
            'select[aria-label="Filter by status"]',
        );
        status!.value = 'active';
        status!.dispatchEvent(new Event('change'));
        await new Promise((resolve) => setTimeout(resolve));
        document.querySelector<HTMLAnchorElement>('a[href*="page=2"]')!.click();
    });

    await expect(page).toHaveURL(/status=active/);
    await expect(page.getByTestId('table-skeleton')).toHaveCount(0);
    await expect(page).not.toHaveURL(/page=2/);
    expect(pageRequests).toEqual([]);
});

// The browser logs the server's 500 as an error, which the shared test setup would fail on.
testAllowingBrowserErrors(
    'a sort the server fails to answer puts the heading back to the order of the rows',
    async ({ page }) => {
        await page.goto(`${company}/suppliers`);
        const table = page.getByRole('table', { name: 'Suppliers' });
        const nameHeading = table.getByRole('columnheader', { name: 'Name' });
        await expect(nameHeading).toHaveAttribute('aria-sort', 'ascending');
        await page.route(
            (url) => url.searchParams.get('sort') === 'name',
            (route) => route.fulfill({ status: 500, body: 'Server error' }),
        );

        const answered = page.waitForResponse((response) =>
            new URL(response.url()).searchParams.has('sort'),
        );
        await table.getByRole('button', { name: 'Name' }).click();
        await answered;

        await expect(nameHeading).toHaveAttribute('aria-sort', 'ascending');
        await expect(page.getByTestId('table-skeleton')).toHaveCount(0);
    },
);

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

test('a supplier saved in another tab stops the older form here, and Reload brings the latest', async ({
    page,
    context,
}) => {
    const name = await createSupplier(page, 'Two Tab Supplier');
    const editUrl = `${page.url()}/edit`;
    const otherTab = await context.newPage();
    await otherTab.goto(editUrl);
    await page.goto(editUrl);

    await otherTab.getByLabel('Phone').fill('+358 40 111 2222');
    await otherTab.getByRole('button', { name: 'Save changes' }).click();
    await expect(otherTab.getByRole('heading', { name })).toBeVisible();
    await otherTab.close();

    // This form was opened before that save; saving it would put the old phone number back.
    await page.getByLabel('Payment terms').fill('30 days net');
    await page.getByRole('button', { name: 'Save changes' }).click();
    await expect(page.getByTestId('outdated-form')).toContainText(
        'This supplier has changed since this form was opened.',
    );

    await expect(
        page.getByRole('button', { name: 'Reload page' }),
    ).toBeFocused();
    await expect(
        page.getByRole('button', { name: 'Reload page' }),
    ).toBeInViewport();

    // Saving again without reloading is refused too: the form still holds the old phone number.
    await page.getByRole('button', { name: 'Save changes' }).click();
    await expect(page.getByTestId('outdated-form')).toBeVisible();
    await expect(page.getByLabel('Phone')).not.toHaveValue('+358 40 111 2222');
    await page.waitForLoadState('networkidle');
    await expect(page.getByTestId('outdated-form')).toBeVisible();

    await page.getByRole('button', { name: 'Reload page' }).click();
    await expect(page.getByTestId('outdated-form')).toHaveCount(0);
    await expect(page.getByLabel('Phone')).toHaveValue('+358 40 111 2222');
    await expect(page.getByLabel('Payment terms')).toHaveValue('');
    await page.getByLabel('Payment terms').fill('30 days net');
    await page.getByRole('button', { name: 'Save changes' }).click();
    await expect(page.getByRole('heading', { name })).toBeVisible();
    await expect(page.getByText('30 days net')).toBeVisible();
    await expect(page.getByText('+358 40 111 2222')).toBeVisible();
});
