import type { Locator, Page } from '@playwright/test';
import { company, sourcing } from '../support/test-data';
import { createSupplier, expect, test } from '../support/test';

// Long names without spaces (a pasted link, say) stay inside their column, card or header, and never
// hide the other columns or a button. README "List tables": long names wrap rather than push columns out
// of view, and a long link never runs out of its card. The tests make their own records through the app.

const WORD = 'verylongwordwithoutanyspaces';
// Letters only: one unbroken word like a pasted link, but without punctuation, which the database and the
// browser sort differently, and other tests sort the supplier list this one adds to.
const longSupplier = `Supplier${WORD.repeat(6)}`;
const longTitle = `Pump${WORD.repeat(6)}`;
const projectName = 'Long Names Project for the north site boiler house';
const subPackageTitle = 'Seal kit';
const phone = { width: 393, height: 852 };

async function boxOf(locator: Locator) {
    const box = await locator.boundingBox();
    expect(box).not.toBeNull();

    return box!;
}

/** Where the text itself ends: an element's box can stay in its card while the text runs out of it. */
async function textBoxOf(locator: Locator) {
    return locator.evaluate((element) => {
        const range = document.createRange();
        range.selectNodeContents(element);
        const { left, right, top, bottom } = range.getBoundingClientRect();

        return { left, right, top, bottom };
    });
}

async function expectTextInside(text: Locator, box: Locator): Promise<void> {
    const textBox = await textBoxOf(text);
    const outer = await boxOf(box);

    expect(textBox.right).toBeLessThanOrEqual(outer.x + outer.width + 1);
}

async function expectInside(inner: Locator, box: Locator): Promise<void> {
    const innerBox = await boxOf(inner);
    const outer = await boxOf(box);

    expect(innerBox.x + innerBox.width).toBeLessThanOrEqual(
        outer.x + outer.width + 1,
    );
}

/** The element and its text end inside the window (1280 wide on a laptop). */
async function expectInWindow(locator: Locator): Promise<void> {
    const width = locator.page().viewportSize()!.width;
    const box = await boxOf(locator);

    expect(box.x + box.width).toBeLessThanOrEqual(width);
    expect((await textBoxOf(locator)).right).toBeLessThanOrEqual(width);
}

/** The box around a table, which scrolls sideways when the table is too wide for it. */
function tableBox(table: Locator): Locator {
    return table.locator('xpath=../..');
}

/**
 * The records the tests share are made by the first test that needs them and found by name after that,
 * so each test still runs (and fails on its own) when one before it has failed.
 */
async function longNamedSupplier(
    page: Page,
): Promise<{ name: string; url: string }> {
    await page.goto(`${company}/suppliers?search=${WORD}`);
    const link = page
        .getByRole('table', { name: 'Suppliers' })
        .getByRole('link', { name: longSupplier });
    await expect(
        link.or(page.getByText('No suppliers found.')).first(),
    ).toBeVisible();

    if ((await link.count()) === 0) {
        const name = await createSupplier(page, longSupplier);

        return { name, url: new URL(page.url()).pathname };
    }

    return {
        name: (await link.first().textContent())!.trim(),
        url: new URL((await link.first().getAttribute('href'))!, page.url())
            .pathname,
    };
}

async function longNamedPackage(
    page: Page,
): Promise<{ projectUrl: string; packageUrl: string }> {
    await page.goto(`${company}/projects`);
    const project = page.getByRole('link', { name: projectName, exact: true });
    await expect(
        page.getByRole('table', { name: 'Projects' }).getByRole('row').first(),
    ).toBeVisible();

    const projectUrl =
        (await project.count()) === 0
            ? await createProjectWithLongPackage(page)
            : new URL((await project.first().getAttribute('href'))!, page.url())
                  .pathname;
    await page.goto(`${projectUrl}/packages`);
    await page
        .getByRole('table', { name: 'Packages' })
        .getByRole('link', { name: longTitle, exact: true })
        .click();
    await expect(page.getByRole('heading', { name: longTitle })).toBeVisible();

    return { projectUrl, packageUrl: new URL(page.url()).pathname };
}

/** Returns the project's address. */
async function createProjectWithLongPackage(page: Page): Promise<string> {
    await page.getByRole('button', { name: 'New project' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Name').fill(projectName);
    await dialog.getByLabel('Project code').fill('LNP');
    await dialog
        .getByLabel('Project manager')
        .selectOption({ label: 'Browser Admin (admin@browser-test.example)' });
    await dialog.getByRole('button', { name: 'Create project' }).click();
    await expect(
        page.getByRole('heading', { name: projectName, exact: true }),
    ).toBeVisible();
    const projectUrl = new URL(page.url()).pathname;

    await page.goto(`${projectUrl}/numbering`);
    await page.getByRole('button', { name: 'Add category' }).click();
    const category = page.getByRole('dialog');
    await category.getByLabel('Code').fill('MEC');
    await category.getByLabel('Name').fill('Mechanical');
    await category.getByRole('button', { name: 'Save' }).click();
    await expect(page.getByText('Category added.')).toBeVisible();

    await page.goto(`${projectUrl}/packages`);
    await page.getByLabel('Title of the new package').fill(longTitle);
    await page
        .getByRole('combobox', { name: 'Category' })
        .first()
        .selectOption({ label: 'MEC – Mechanical' });
    await page.getByRole('button', { name: 'Add package' }).click();
    await expect(page.getByText('Package LNP-MEC-0001 added.')).toBeVisible();

    // A sub-package, whose page names the long-titled package above it.
    await page
        .getByRole('button', {
            name: 'Add a sub-package under LNP-MEC-0001',
            exact: true,
        })
        .click();
    const subTitle = page.getByLabel(
        'Title of a new sub-package under LNP-MEC-0001',
        { exact: true },
    );
    await subTitle.fill(subPackageTitle);
    await subTitle.press('Enter');
    await expect(
        page.getByText('Package LNP-MEC-0001.01 added.'),
    ).toBeVisible();

    return projectUrl;
}

async function openSourcingPackage(page: Page, title: string): Promise<void> {
    await page.goto(`${company}/projects`);
    await page
        .getByRole('link', { name: sourcing.project, exact: true })
        .click();
    await page.getByRole('link', { name: 'Packages', exact: true }).click();
    await page.getByRole('link', { name: title }).click();
    await expect(page.getByRole('heading', { name: title })).toBeVisible();
}

test('a long supplier name wraps in the supplier list, so the other columns stay in view', async ({
    page,
}) => {
    const supplier = await longNamedSupplier(page);

    await page.goto(
        `${company}/suppliers?search=${encodeURIComponent(supplier.name)}`,
    );
    const table = page.getByRole('table', { name: 'Suppliers' });
    const name = table.getByRole('link', { name: supplier.name });
    await expect(name).toBeVisible();

    await expectInside(
        table.getByRole('columnheader', { name: 'Status' }),
        tableBox(table),
    );
    await expectTextInside(name, name.locator('xpath=ancestor::td[1]'));
    // Nothing to scroll, so nothing hints at it.
    await expect(page.getByRole('region', { name: 'Suppliers' })).toHaveCount(
        0,
    );
});

test('a long supplier name wraps in the import preview, so the other columns stay in view', async ({
    page,
}) => {
    await page.goto(`${company}/suppliers/import`);
    await page.getByLabel('File').setInputFiles({
        name: 'suppliers.csv',
        mimeType: 'text/csv',
        buffer: Buffer.from(
            [
                'Name;Supplier number;Country;City',
                `${longSupplier}-import;LONG-IMP-1;Finland;Tampere`,
            ].join('\r\n'),
        ),
    });
    // Only checked, never imported, so the other tests' supplier lists stay as they are.
    await page.getByRole('button', { name: 'Check file' }).click();
    await expect(page.getByTestId('count-add')).toHaveText('1');

    const table = page.getByRole('table', {
        name: 'First suppliers to be added',
    });
    await expectInside(
        table.getByRole('columnheader', { name: 'Primary contact' }),
        tableBox(table),
    );
    await expect(
        page.getByRole('region', { name: 'First suppliers to be added' }),
    ).toHaveCount(0);
});

test('a long supplier name stays inside the supplier page, its breadcrumb and its history', async ({
    page,
}) => {
    const supplier = await longNamedSupplier(page);
    await page.goto(supplier.url);

    await expectInWindow(page.getByRole('heading', { name: supplier.name }));

    // The breadcrumb stays one line inside the header, cut short, with the whole name as its tooltip.
    const breadcrumb = page.getByRole('navigation', { name: 'Breadcrumb' });
    const header = page.locator('header').filter({ has: breadcrumb });
    await expectInside(breadcrumb, header);
    const current = breadcrumb.locator('[aria-current="page"]');
    await expect(current).toHaveAttribute('title', supplier.name);
    await expect(current).toHaveText(supplier.name);
    expect((await boxOf(header)).height).toBeLessThanOrEqual(65);

    await page.goto(`${supplier.url}/history`);
    const entry = page
        .getByTestId('audit-entry')
        .filter({ hasText: 'Created' })
        .first();
    await expectTextInside(
        entry.getByRole('link', { name: supplier.name }),
        page.getByTestId('audit-history'),
    );
});

test('a long package title stays in its own cell of the package list', async ({
    page,
}) => {
    const { projectUrl } = await longNamedPackage(page);
    await page.goto(`${projectUrl}/packages`);

    const table = page.getByRole('table', { name: 'Packages' });
    const title = table.getByRole('link', { name: longTitle, exact: true });
    await expect(title).toBeVisible();
    await expect(title).toHaveAttribute('title', longTitle);

    // Cut at two lines inside its cell, so it neither covers the status beside it nor makes the row tall.
    const row = table.getByRole('row').filter({
        has: page.getByRole('link', { name: longTitle, exact: true }),
    });
    const titleBox = await boxOf(title);
    const statusBox = await boxOf(
        row.getByRole('cell').filter({ hasText: 'Draft' }),
    );
    expect(titleBox.x + titleBox.width).toBeLessThanOrEqual(statusBox.x);
    expect((await textBoxOf(title)).right).toBeLessThanOrEqual(statusBox.x);
    expect((await boxOf(row)).height).toBeLessThan(80);
});

test('a long name stays inside the package page and its Add supplier search', async ({
    page,
}) => {
    const supplier = await longNamedSupplier(page);
    const { projectUrl, packageUrl } = await longNamedPackage(page);
    await page.goto(packageUrl);

    await expectInWindow(page.getByRole('heading', { name: longTitle }));

    const section = page.getByRole('region', { name: 'Suppliers' });
    await section.getByLabel('Add supplier').fill(WORD);
    const results = section.getByRole('list', { name: 'Matching suppliers' });
    const add = results.getByRole('button', { name: `Add ${supplier.name}` });
    // The results open below the box, at the foot of the page: in view once scrolled to, not off to the side.
    await add.scrollIntoViewIfNeeded();
    await expect(add).toBeInViewport({ ratio: 1 });
    await expectInside(add, results);
    await expectTextInside(results.getByText(supplier.name), results);

    await add.click();
    const table = section.getByRole('table');
    await expect(
        table.getByRole('link', { name: supplier.name, exact: true }),
    ).toBeVisible();
    // The quote status column stays in view next to the long name.
    await expectInside(
        section.getByLabel(`Quote status of ${supplier.name}`),
        tableBox(table),
    );

    // The supplier's own page lists the package, and its status columns stay in view too.
    await page.goto(supplier.url);
    const packagesTable = page
        .getByRole('region', { name: 'Project packages' })
        .getByRole('table');
    await expect(
        packagesTable.getByRole('link', { name: new RegExp(longTitle) }),
    ).toBeVisible();
    await expectInside(
        packagesTable.getByRole('columnheader', { name: 'Quote' }),
        tableBox(packagesTable),
    );

    await page.goto(`${projectUrl}/history`);
    const entry = page
        .getByTestId('audit-entry')
        .filter({ hasText: longTitle })
        .first();
    await expectTextInside(
        entry.getByRole('link', { name: new RegExp(longTitle) }).first(),
        page.getByTestId('audit-history'),
    );
});

test.describe('on a phone', () => {
    test.use({ viewport: phone });

    test('an audit log entry with a long name stays inside its card', async ({
        page,
    }) => {
        const supplier = await longNamedSupplier(page);
        await page.goto(`${company}/admin/audit-log`);

        const entry = page
            .getByTestId('audit-entry')
            .filter({ hasText: supplier.name })
            .first();
        await expectTextInside(
            entry.getByRole('link', { name: supplier.name }).first(),
            page.getByTestId('audit-history'),
        );
    });

    test('a long package title wraps on its History page and in the line above its sub-package', async ({
        page,
    }) => {
        const { projectUrl, packageUrl } = await longNamedPackage(page);

        await page.goto(`${packageUrl}/history`);
        await expectInWindow(page.getByRole('heading', { level: 1 }));

        await page.goto(`${projectUrl}/packages`);
        await page
            .getByRole('table', { name: 'Packages' })
            .getByRole('link', { name: subPackageTitle, exact: true })
            .click();
        const above = page.getByRole('navigation', {
            name: 'Packages above this one',
        });
        const link = above.getByRole('link', { name: new RegExp(longTitle) });
        await expectInWindow(link);
        // The arrow after it ends its last line, not a line of its own.
        const arrow = await boxOf(above.getByTestId('ancestor-separator'));
        expect(arrow.y).toBeLessThan((await textBoxOf(link)).bottom);
    });

    test('a long breadcrumb stays one line inside the header', async ({
        page,
    }) => {
        const { packageUrl } = await longNamedPackage(page);
        await page.goto(`${packageUrl}/history`);

        const header = page.locator('header').filter({
            has: page.getByRole('navigation', { name: 'Breadcrumb' }),
        });
        const breadcrumb = page.getByRole('navigation', { name: 'Breadcrumb' });
        const headerBox = await boxOf(header);
        const breadcrumbBox = await boxOf(breadcrumb);

        expect(breadcrumbBox.y).toBeGreaterThanOrEqual(headerBox.y);
        expect(breadcrumbBox.y + breadcrumbBox.height).toBeLessThanOrEqual(
            headerBox.y + headerBox.height,
        );
        await expectInside(breadcrumb, header);
        // Every part can still be reached, and keeps its whole name.
        const projects = breadcrumb.getByRole('link', { name: 'Projects' });
        await expect(projects).toBeInViewport({ ratio: 1 });
        await expect(
            breadcrumb.getByRole('link', { name: projectName }),
        ).toHaveAttribute('title', projectName);
    });

    test('ordinary words in a note on a package supplier stay whole', async ({
        page,
    }) => {
        await openSourcingPackage(page, sourcing.blockedPackage);

        const note = page
            .getByRole('region', { name: 'Suppliers' })
            .getByText(sourcing.blockedNote);
        // A word broken over two lines has two boxes.
        const brokenWords = await note.evaluate((element) => {
            const text = element.firstChild!;
            const words: string[] = [];
            let start = 0;

            for (const word of (text.textContent ?? '').split(' ')) {
                const range = document.createRange();
                range.setStart(text, start);
                range.setEnd(text, start + word.length);
                start += word.length + 1;

                if (word.trim() !== '' && range.getClientRects().length > 1) {
                    words.push(word);
                }
            }

            return words;
        });

        expect(brokenWords).toEqual([]);
    });
});
