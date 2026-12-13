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

test('the contract owner field says who gets the reminders when it is empty', async ({
    page,
}) => {
    await createSupplier(page, 'Owner Hint Supplier');
    await page.getByRole('link', { name: 'Add contract' }).click();

    await expect(page.getByLabel('Contract owner')).toHaveAccessibleDescription(
        "Gets the reminders in their bell and daily summary email. If empty, the supplier's responsible buyer gets them; without one, they are emailed to the reminder email an admin sets in Supplier settings, if one is set.",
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

test('a contract saved in another tab stops the older form here, and Reload brings the latest', async ({
    page,
    context,
}) => {
    const name = await createSupplier(page, 'Two Tab Contract Supplier');
    const title = `${name} agreement`;
    await addContract(page, page.url(), title, 200);
    const editUrl = `${page.url()}/edit`;
    const otherTab = await context.newPage();
    await otherTab.goto(editUrl);
    await page.goto(editUrl);

    await otherTab.getByLabel('Notes').fill('Agreed in another tab');
    await otherTab.getByRole('button', { name: 'Save changes' }).click();
    await expect(otherTab.getByRole('heading', { name: title })).toBeVisible();
    await otherTab.close();

    // This form was opened before that save; saving it would empty the notes again.
    await page.getByLabel('Amount').fill('5000');
    await page.getByRole('button', { name: 'Save changes' }).click();
    await expect(page.getByTestId('outdated-form')).toContainText(
        'This contract has changed since this form was opened.',
    );
    await expect(
        page.getByRole('button', { name: 'Reload page' }),
    ).toBeFocused();

    // Saving again from the keyboard is refused too, with the same message, and focus goes back to Reload.
    await page.getByRole('button', { name: 'Save changes' }).focus();
    await page.keyboard.press('Enter');
    await expect(
        page.getByRole('button', { name: 'Reload page' }),
    ).toBeFocused();
    await expect(page.getByLabel('Notes')).toHaveValue('');

    await page.getByRole('button', { name: 'Reload page' }).click();
    await expect(page.getByTestId('outdated-form')).toHaveCount(0);
    await expect(page.getByLabel('Notes')).toHaveValue('Agreed in another tab');
    await page.getByLabel('Amount').fill('5000');
    await page.getByLabel('Currency').selectOption('EUR');
    await page.getByLabel('Period').selectOption({ index: 1 });
    await page.getByRole('button', { name: 'Save changes' }).click();
    await expect(page.getByRole('heading', { name: title })).toBeVisible();
    await expect(page.getByText('Agreed in another tab')).toBeVisible();
});

test('a further reminder starts empty with focus in it, and each reminder box shows its own error', async ({
    page,
}) => {
    await createSupplier(page, 'Reminder Boxes Supplier');
    await page.getByRole('link', { name: 'Add contract' }).click();
    await page.getByLabel('Title').fill('Reminder boxes agreement');
    await page.getByLabel('Type').selectOption({ index: 1 });
    await page.getByLabel('End date').fill(daysFromToday(200));

    const reminders = page.getByRole('group', { name: 'Reminders' });
    const box = (number: number) =>
        reminders.getByLabel(`Reminder ${number}, days before the end date`);
    await expect(box(1)).toHaveValue('60');
    await expect(box(2)).toHaveValue('14');

    await reminders.getByRole('button', { name: 'Add reminder' }).click();
    await expect(box(3)).toHaveValue('');
    await expect(box(3)).toBeFocused();
    await page.keyboard.type('60');
    await reminders.getByRole('button', { name: 'Add reminder' }).click();
    await expect(box(4)).toBeFocused();
    await page.keyboard.type('14');

    await page.getByRole('button', { name: 'Create contract' }).click();

    // Each repeated number is marked and explained under its own box; the others are left alone.
    const sameAsAnother = (number: number) =>
        `Reminder ${number} has the same number of days as another reminder.`;
    for (const number of [1, 2, 3, 4]) {
        await expect(box(number)).toHaveAttribute('aria-invalid', 'true');
        await expect(box(number)).toHaveAccessibleDescription(
            sameAsAnother(number),
        );
    }

    // Removing a box moves the ones after it up, so the old errors no longer belong to them.
    await reminders.getByRole('button', { name: 'Remove reminder 4' }).click();
    await reminders.getByRole('button', { name: 'Remove reminder 3' }).click();
    await expect(
        reminders.getByText(/has the same number of days/),
    ).toHaveCount(0);
    await expect(box(1)).not.toHaveAttribute('aria-invalid');

    // With every reminder removed, a new first one gets the usual lead time.
    await reminders.getByRole('button', { name: 'Remove reminder 2' }).click();
    await reminders.getByRole('button', { name: 'Remove reminder 1' }).click();
    await reminders.getByRole('button', { name: 'Add reminder' }).click();
    await expect(box(1)).toHaveValue('7');
    await expect(box(1)).toBeFocused();

    // An auto-renewing contract's reminders count back from the last day to cancel, and their boxes say so.
    await page
        .getByRole('checkbox', {
            name: 'Renews automatically unless cancelled',
        })
        .check();
    await expect(
        reminders.getByLabel('Reminder 1, days before the last day to cancel'),
    ).toHaveValue('7');
    await page
        .getByRole('checkbox', {
            name: 'Renews automatically unless cancelled',
        })
        .uncheck();

    await page.getByRole('button', { name: 'Create contract' }).click();
    await expect(
        page.getByRole('heading', { name: 'Reminder boxes agreement' }),
    ).toBeVisible();
});
