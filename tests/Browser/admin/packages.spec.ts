import type { Page } from '@playwright/test';
import { shownDate } from '../support/dates';
import { company, projects, seededPackage } from '../support/test-data';
import { expect, test } from '../support/test';

const { id } = projects.packages;

const pages = [
    `${company}/projects/${id}/packages`,
    `${company}/projects/${id}/packages/${seededPackage.id}`,
    `${company}/projects/${id}/packages/${seededPackage.id}/edit`,
];

for (const url of pages) {
    test(`${url} opens without browser errors`, async ({ page }) => {
        await page.goto(url);

        // A package's own pages name the project above the package, which is their main heading.
        await expect(
            page
                .getByTestId('page-content')
                .getByText(projects.packages.name, { exact: true }),
        ).toBeVisible();
    });
}

test('an admin adds packages and sub-packages at any depth', async ({
    page,
}) => {
    await page.goto(`${company}/projects/${id}/packages`);

    await page.getByLabel('Title of the new package').fill('Cable trays');
    await page
        .getByRole('combobox', { name: 'Category' })
        .first()
        .selectOption({ label: 'ELE – Electrical' });
    await page.getByRole('button', { name: 'Add package' }).click();
    await expect(page.getByText('Package PP3-ELE-0002 added.')).toBeVisible();

    // The form stays ready for the next package.
    await expect(page.getByLabel('Title of the new package')).toHaveValue('');
    await expect(page.getByLabel('Title of the new package')).toBeFocused();

    await page
        .getByRole('button', {
            name: 'Add a sub-package under PP3-ELE-0002',
            exact: true,
        })
        .click();
    const subTitle = page.getByLabel(
        'Title of a new sub-package under PP3-ELE-0002',
        { exact: true },
    );
    await expect(subTitle).toBeFocused();
    await subTitle.fill('Brackets');
    await subTitle.press('Enter');
    await expect(
        page.getByText('Package PP3-ELE-0002.01 added.'),
    ).toBeVisible();
    // The list reloads only its packages, so the table and its open form stay while the new row comes in.
    await expect(subTitle).toHaveValue('');
    await expect(subTitle).toBeFocused();
    await expect(page.getByRole('link', { name: 'Brackets' })).toBeVisible();

    await page
        .getByRole('button', {
            name: 'Add a sub-package under PP3-ELE-0002.01',
        })
        .click();
    const deeperTitle = page.getByLabel(
        'Title of a new sub-package under PP3-ELE-0002.01',
    );
    await deeperTitle.fill('Bolts');
    await deeperTitle.press('Enter');
    await expect(
        page.getByText('Package PP3-ELE-0002.01.01 added.'),
    ).toBeVisible();
    // Confirmed next to the box, not by toasts in the corner, which covered the rows just added and the
    // Done button.
    await expect(
        page
            .getByRole('region', { name: /Notifications/ })
            .getByRole('listitem'),
    ).toHaveCount(0);
    await page.getByRole('button', { name: 'Done' }).click();

    const bolts = page.getByRole('link', { name: 'Bolts' });
    await expect(bolts).toBeVisible();

    await page
        .getByRole('button', {
            name: 'Hide sub-packages of PP3-ELE-0002',
            exact: true,
        })
        .click();
    await expect(bolts).toHaveCount(0);
    await page
        .getByRole('button', {
            name: 'Show sub-packages of PP3-ELE-0002',
            exact: true,
        })
        .click();
    await expect(bolts).toBeVisible();

    await page.getByLabel('Search packages').fill('bolts');
    await expect(page.getByText('1 of 4 packages match')).toBeVisible();
    await expect(page.getByRole('link', { name: 'Cable trays' })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Seeded pump' })).toHaveCount(
        0,
    );
});

test('an admin edits a package and sees it on its page', async ({ page }) => {
    await page.goto(`${company}/projects/${id}/packages`);
    await page.getByRole('link', { name: seededPackage.title }).click();

    await expect(
        page.getByRole('heading', { name: seededPackage.title }),
    ).toBeVisible();
    await page.getByRole('link', { name: 'Edit package' }).click();
    await expect(
        page.getByRole('heading', { name: `Edit ${seededPackage.number}` }),
    ).toBeVisible();

    await page.getByLabel('Title', { exact: true }).fill('Seeded cooling pump');
    await page.getByLabel('Status').selectOption({ label: 'Ordered' });
    await page.getByLabel('Purchase type').selectOption({ label: 'Equipment' });
    await page.getByLabel('Quantity (optional)').fill('2');
    await page.getByLabel('Unit').fill('pcs');
    await page.getByLabel('Package owner').selectOption({
        label: 'Browser Manager (manager@browser-test.example)',
    });
    await page.getByRole('button', { name: 'Save package' }).click();

    await expect(page.getByText('Package saved.')).toBeVisible();
    await expect(
        page.getByRole('heading', { name: 'Seeded cooling pump' }),
    ).toBeVisible();
    await expect(page.getByText(seededPackage.number).first()).toBeVisible();
    await expect(page.getByText('Ordered')).toBeVisible();
    await expect(page.getByText('2 pcs')).toBeVisible();
    await expect(page.getByText('Browser Manager')).toBeVisible();

    // Put the title back, so the other tests find the package by its seeded name.
    await page.getByRole('link', { name: 'Edit package' }).click();
    await expect(
        page.getByRole('heading', { name: `Edit ${seededPackage.number}` }),
    ).toBeVisible();
    await page.getByLabel('Title', { exact: true }).fill(seededPackage.title);
    await page.getByRole('button', { name: 'Save package' }).click();
    await expect(page.getByText('Package saved.')).toBeVisible();
});

test('the numbering preview skips numbers already given', async ({ page }) => {
    await page.goto(`${company}/projects/${id}/numbering`);

    await page.getByLabel('First number').fill('1');

    // PP3-MEC-0001 exists, so the next package can't get number 1 again.
    await expect(page.getByTestId('preview-package-number')).not.toHaveText(
        /0001$/,
    );
    await page.getByRole('link', { name: 'Overview' }).click();
    const nextOnOverview = await page
        .getByTestId('example-package-number')
        .textContent();
    await page.goBack();
    await expect(page.getByTestId('preview-package-number')).toHaveText(
        nextOnOverview ?? '',
    );
});

test('the list shows when a package is needed and how late it is', async ({
    page,
}) => {
    await page.goto(`${company}/projects/${id}/packages`);

    // A package of its own, so the dates don't disturb the tests that use the seeded one.
    await page.getByLabel('Title of the new package').fill('Valve set');
    await page
        .getByRole('combobox', { name: 'Category' })
        .first()
        .selectOption({ label: 'ELE – Electrical' });
    await page.getByRole('button', { name: 'Add package' }).click();
    await expect(page.getByText(/Package PP3-ELE-\d+ added\./)).toBeVisible();

    const valves = page.getByRole('row', { name: /Valve set/ });
    await expect(valves.getByRole('cell').nth(4)).toHaveText(
        'Specification ready',
    );
    await expect(valves.getByRole('cell').nth(7)).toHaveText('–');
    // No need date, owner or buyer yet.
    await expect(valves.getByRole('cell').nth(3)).toContainText('Amber');

    await page.getByRole('link', { name: 'Valve set' }).click();
    await page.getByRole('link', { name: 'Edit dates' }).click();
    await page
        .getByLabel('Planned date of Required on site')
        .fill('2027-06-30');
    await page
        .getByLabel('Forecast date of Required on site')
        .fill('2027-07-05');
    await page.getByRole('button', { name: 'Save dates' }).click();
    await expect(page.getByText('Dates saved.')).toBeVisible();

    await page.goto(`${company}/projects/${id}/packages`);
    for (const column of ['Next milestone', 'Need date', 'Expected', 'Float']) {
        await expect(
            page.getByRole('columnheader', { name: column, exact: true }),
        ).toBeVisible();
    }
    const cells = valves.getByRole('cell');
    await expect(cells.nth(5)).toHaveText(await shownDate(page, '2027-06-30'));
    await expect(cells.nth(6)).toHaveText(await shownDate(page, '2027-07-05'));
    await expect(cells.nth(7).getByText('−5 d', { exact: true })).toBeVisible();
    await expect(cells.nth(7).getByText('5 days late')).toBeAttached();
    await expect(cells.nth(7)).toHaveClass(/text-destructive/);
    await expect(cells.nth(3)).toContainText('Red');
    await expect(cells.nth(3)).toContainText(
        'Late: expected 5 days after the need date',
    );
});

test('adding a package keeps the filters in the address', async ({ page }) => {
    await page.goto(`${company}/projects/${id}/packages?search=trolley`);
    await expect(page.getByLabel('Search packages')).toHaveValue('trolley');
    await expect(page.getByText(/^0 of \d+ packages match$/)).toBeVisible();

    await page.getByLabel('Title of the new package').fill('Cable trolley');
    await page
        .getByRole('combobox', { name: 'Category' })
        .first()
        .selectOption({ label: 'ELE – Electrical' });
    await page.getByRole('button', { name: 'Add package' }).click();
    await expect(page.getByText(/Package PP3-ELE-\d+ added\./)).toBeVisible();

    // The list reloads from the filtered address, so the filter stays and finds the new package.
    await expect(page).toHaveURL(/\/packages\?search=trolley$/);
    await expect(page.getByText(/^1 of \d+ packages match$/)).toBeVisible();
    await page.reload();
    await expect(page.getByLabel('Search packages')).toHaveValue('trolley');
    await expect(page.getByText(/^1 of \d+ packages match$/)).toBeVisible();
});

/**
 * Holds the packages added on the list until `release` is called, so what is typed next always overlaps the
 * save, and lists the titles in the order they were sent. `change` may alter a request before it goes on.
 */
async function holdAdds(
    page: Page,
    change: (title: string) => string | null = () => null,
) {
    let release = () => {};
    const held = new Promise<void>((resolve) => {
        release = resolve;
    });
    const sent: string[] = [];

    await page.route(`**/projects/${id}/packages`, async (route) => {
        if (route.request().method() !== 'POST') {
            return route.fallback();
        }

        const data = route.request().postDataJSON() as { title: string };
        sent.push(data.title);
        await held;
        const changedTitle = change(data.title);

        await route.fallback(
            changedTitle === null
                ? {}
                : {
                      postData: JSON.stringify({
                          ...data,
                          title: changedTitle,
                      }),
                  },
        );
    });

    return { release, sent };
}

async function chooseElectrical(page: Page): Promise<void> {
    await page
        .getByRole('combobox', { name: 'Category' })
        .first()
        .selectOption({ label: 'ELE – Electrical' });
}

test('titles typed while earlier ones are saving are each added, in the order typed', async ({
    page,
}) => {
    await page.goto(`${company}/projects/${id}/packages`);
    const adds = await holdAdds(page);
    await chooseElectrical(page);

    // Typed key by key, as a person types; the box empties at once on Enter, so nothing is glued together.
    const title = page.getByLabel('Title of the new package');
    await title.pressSequentially('Junction box');
    await title.press('Enter');
    await expect(title).toHaveValue('');
    await title.pressSequentially('Junction box lid');
    await title.press('Enter');
    await expect(title).toHaveValue('');
    await title.pressSequentially('Cable gland');
    adds.release();

    await expect(
        page.getByRole('link', { name: 'Junction box', exact: true }),
    ).toBeVisible();
    await expect(
        page.getByRole('link', { name: 'Junction box lid', exact: true }),
    ).toBeVisible();
    expect(adds.sent).toEqual(['Junction box', 'Junction box lid']);
    // The title not sent yet stays as typed.
    await expect(title).toHaveValue('Cable gland');
    await expect(title).toBeFocused();
});

test('a refused title comes back to the box, and the titles after it are still added', async ({
    page,
}) => {
    await page.goto(`${company}/projects/${id}/packages`);
    let refused = false;
    // The first save goes with a title the server refuses (too long), as any refused save would.
    const adds = await holdAdds(page, () => {
        if (refused) {
            return null;
        }

        refused = true;

        return 'x'.repeat(201);
    });
    await chooseElectrical(page);

    const title = page.getByLabel('Title of the new package');
    await title.fill('Pipe rack');
    await title.press('Enter');
    await title.fill('Pipe rack ladder');
    await title.press('Enter');
    adds.release();

    await expect(
        page.getByRole('link', { name: 'Pipe rack ladder', exact: true }),
    ).toBeVisible();
    await expect(page.getByText(/200 characters/)).toBeVisible();
    await expect(title).toHaveValue('Pipe rack');

    await title.press('Enter');
    await expect(
        page.getByRole('link', { name: 'Pipe rack', exact: true }),
    ).toBeVisible();
    await expect(title).toHaveValue('');
    expect(adds.sent).toEqual(['Pipe rack', 'Pipe rack ladder', 'Pipe rack']);
});

test('a title keeps the category chosen when Enter was pressed, even if it is changed while it waits', async ({
    page,
}) => {
    await page.goto(`${company}/projects/${id}/packages`);
    const categories: Record<string, unknown> = {};
    await page.route(`**/projects/${id}/packages`, async (route) => {
        if (route.request().method() === 'POST') {
            const data = route.request().postDataJSON() as {
                title: string;
                category_id: unknown;
            };
            categories[data.title] = data.category_id;
        }

        await route.fallback();
    });
    const adds = await holdAdds(page);
    const category = page.getByRole('combobox', { name: 'Category' }).first();
    const title = page.getByLabel('Title of the new package');

    await chooseElectrical(page);
    const electrical = await category.inputValue();
    await title.fill('Waiting lamp');
    await title.press('Enter');
    await title.fill('Waiting lamp shade');
    await title.press('Enter');
    await category.selectOption({ label: 'MEC – Mechanical' });
    const mechanical = await category.inputValue();
    await title.fill('Waiting pump');
    await title.press('Enter');
    adds.release();

    await expect(
        page.getByRole('link', { name: 'Waiting pump', exact: true }),
    ).toBeVisible();
    expect(categories).toEqual({
        'Waiting lamp': Number(electrical),
        'Waiting lamp shade': Number(electrical),
        'Waiting pump': Number(mechanical),
    });
});

test('a decimal comma is saved, and a form brought back with Back after its save is refused until reloaded', async ({
    page,
}) => {
    // A package of its own, so the other tests find theirs as seeded.
    await page.goto(`${company}/projects/${id}/packages`);
    await chooseElectrical(page);
    const title = page.getByLabel('Title of the new package');
    await title.fill('Back button pump');
    await title.press('Enter');
    await page
        .getByRole('link', { name: 'Back button pump', exact: true })
        .click();
    await page.getByRole('link', { name: 'Edit package' }).click();
    await expect(page.getByRole('heading', { name: /^Edit / })).toBeVisible();

    // Written as people in most of Europe write 12.5.
    await page.getByLabel('Quantity (optional)').fill('12,5');
    await page.getByRole('button', { name: 'Save package' }).click();
    await expect(page.getByText('Package saved.')).toBeVisible();
    await expect(page.getByText('12.5', { exact: true })).toBeVisible();

    // Back shows the form as it was before that save; saving it would put the old values back.
    await page.goBack();
    await expect(page.getByLabel('Quantity (optional)')).toHaveValue('');
    await page.getByLabel('Notes (optional)').fill('Typed after Back');
    await page.getByRole('button', { name: 'Save package' }).click();
    await expect(page.getByTestId('outdated-form')).toContainText(
        'This package has changed since this form was opened.',
    );
    // Focus goes to Reload, which brings the message into view even on a long form.
    const reload = page.getByRole('button', { name: 'Reload page' });
    await expect(reload).toBeFocused();
    await expect(reload).toBeInViewport();

    await page.getByRole('button', { name: 'Reload page' }).click();
    await expect(page.getByTestId('outdated-form')).toHaveCount(0);
    await expect(page.getByLabel('Quantity (optional)')).toHaveValue('12.5');
    await page.getByLabel('Notes (optional)').fill('Typed after Reload');
    await page.getByRole('button', { name: 'Save package' }).click();
    await expect(page).toHaveURL(/\/packages\/\d+$/);
    await expect(page.getByText('12.5', { exact: true })).toBeVisible();
});

test('a quantity that could be a thousand is saved with the meaning chosen by a button', async ({
    page,
}) => {
    // A package of its own, so the other tests find theirs as seeded.
    await page.goto(`${company}/projects/${id}/packages`);
    await chooseElectrical(page);
    const title = page.getByLabel('Title of the new package');
    await title.fill('Ambiguous quantity pump');
    await title.press('Enter');
    await page
        .getByRole('link', { name: 'Ambiguous quantity pump', exact: true })
        .click();
    const edit = page.getByRole('link', { name: 'Edit package' });
    const quantity = page.getByLabel('Quantity (optional)');

    await edit.click();
    await quantity.fill('2,125');
    await page.getByRole('button', { name: 'Save package' }).click();
    await expect(
        page.getByText('Is this a thousand or a number with three decimals?'),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Save as 2125' }).click();
    // The toast of an earlier save may still be showing.
    await expect(page.getByText('Package saved.').last()).toBeVisible();
    await expect(page.getByText('2125', { exact: true })).toBeVisible();

    await edit.click();
    await quantity.fill('1,500');
    await page.getByRole('button', { name: 'Save package' }).click();
    await page.getByRole('button', { name: 'Save as 1,500' }).click();
    await expect(page).toHaveURL(/\/packages\/\d+$/);
    await expect(page.getByText('1.5', { exact: true })).toBeVisible();

    // A meaning chosen on a save refused for another field holds for the next Save of the same quantity.
    await edit.click();
    const packageTitle = page.getByLabel('Title', { exact: true });
    await quantity.fill('3,250');
    // Spaces pass the browser's own required check; the server trims them and refuses the empty title.
    await packageTitle.fill('   ');
    await page.getByRole('button', { name: 'Save package' }).click();
    await page.getByRole('button', { name: 'Save as 3250' }).click();
    await expect(packageTitle).toHaveAttribute('aria-invalid', 'true');
    await packageTitle.fill('Ambiguous quantity pump');
    await page.getByRole('button', { name: 'Save package' }).click();
    // The toast of an earlier save may still be showing.
    await expect(page.getByText('Package saved.').last()).toBeVisible();
    await expect(page.getByText('3250', { exact: true })).toBeVisible();

    // On a phone the answers are brought into view with the question, not left under the bottom edge.
    await page.setViewportSize({ width: 393, height: 659 });
    await edit.click();
    await quantity.fill('4,500');
    await page.getByRole('button', { name: 'Save package' }).click();
    await expect(
        page.getByRole('button', { name: 'Save as 4500' }),
    ).toBeInViewport({ ratio: 1 });
});

test('a category removed in another tab is named as removed and leaves quick add', async ({
    page,
    context,
}) => {
    // Unique per run, so a retry doesn't meet the category of an earlier try.
    const code = `T${Date.now().toString(36).toUpperCase()}`.slice(0, 10);
    const name = `Temporary ${code}`;
    const numbering = await context.newPage();
    await numbering.goto(`${company}/projects/${id}/numbering`);
    await numbering.getByRole('button', { name: 'Add category' }).click();
    const dialog = numbering.getByRole('dialog');
    await dialog.getByLabel('Code').fill(code);
    await dialog.getByLabel('Name').fill(name);
    await dialog.getByRole('button', { name: 'Save' }).click();
    await expect(dialog).toHaveCount(0);

    await page.goto(`${company}/projects/${id}/packages`);
    const category = page.getByRole('combobox', { name: 'Category' }).first();
    await category.selectOption({ label: `${code} – ${name}` });

    await numbering.getByRole('button', { name: `Remove ${name}` }).click();
    await numbering
        .getByRole('dialog')
        .getByRole('button', { name: 'Remove', exact: true })
        .click();
    await expect(numbering.getByText('Category removed.')).toBeVisible();

    const title = page.getByLabel('Title of the new package');
    await title.fill('Temporary lamp');
    await title.press('Enter');

    await expect(
        page
            .getByText(/This category was removed\. Choose another one\./)
            .first(),
    ).toBeVisible();
    await expect(title).toHaveValue('Temporary lamp');
    await expect(
        category.getByRole('option', { name: `${code} – ${name}` }),
    ).toHaveCount(0);
    await expect(category).not.toHaveValue(/\d/);
});
