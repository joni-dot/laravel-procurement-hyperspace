import { company } from '../support/test-data';
import type { Page } from '@playwright/test';
import { expect, test } from '../support/test';

/** The answer to the quiet save of the column choice. */
function waitForColumnSave(page: Page): Promise<unknown> {
    return page.waitForResponse(
        (response) =>
            response.url().includes('/settings/tables/') &&
            response.request().method() === 'PUT',
    );
}

test('an admin invites someone, changes their role and withdraws the invitation', async ({
    page,
}) => {
    await page.goto(`${company}/admin/users`);

    await page.getByRole('button', { name: 'Invite user' }).click();
    const invite = page.getByRole('dialog');
    await invite.getByLabel('Name').fill('Browser Invitee');
    await invite
        .getByLabel('Email address')
        .fill('invitee@browser-test.example');
    await invite.getByRole('button', { name: 'Send invitation' }).click();
    await expect(invite).toHaveCount(0);

    const row = page.getByRole('row', { name: /Browser Invitee/ });
    await expect(row.getByText('Invited', { exact: true })).toBeVisible();

    // Inviting the address again points to the row's Resend invitation and changes nothing.
    await page.getByRole('button', { name: 'Invite user' }).click();
    const again = page.getByRole('dialog');
    await again.getByLabel('Name').fill('Browser Renamed');
    await again
        .getByLabel('Email address')
        .fill('invitee@browser-test.example');
    await again.getByRole('button', { name: 'Send invitation' }).click();
    await expect(
        again.getByText(
            'This address already has an invitation. Use Resend invitation in its row.',
        ),
    ).toBeVisible();
    await expect(again.getByLabel('Email address')).toHaveAttribute(
        'aria-invalid',
        'true',
    );
    await again.getByRole('button', { name: 'Cancel' }).click();
    await expect(again).toHaveCount(0);
    await expect(
        page.getByRole('row', { name: /Browser Renamed/ }),
    ).toHaveCount(0);
    await expect(row).toBeVisible();

    await row
        .getByRole('button', { name: 'Actions for Browser Invitee' })
        .click();
    await page.getByRole('menuitem', { name: 'Change role' }).click();
    const changeRole = page.getByRole('dialog');
    await changeRole.getByRole('combobox', { name: 'Role' }).click();
    await page.getByRole('option', { name: 'Buyer' }).click();
    await changeRole.getByRole('button', { name: 'Save' }).click();
    await expect(changeRole).toHaveCount(0);
    await expect(row.getByText('Buyer', { exact: true })).toBeVisible();

    await row
        .getByRole('button', { name: 'Actions for Browser Invitee' })
        .click();
    await page.getByRole('menuitem', { name: 'Withdraw invitation' }).click();
    await page
        .getByRole('dialog')
        .getByRole('button', { name: 'Withdraw invitation' })
        .click();
    // The person never joined, so the withdrawn invitation leaves the list rather than showing a former member.
    await expect(
        page.getByText('The invitation to Browser Invitee was withdrawn.'),
    ).toBeVisible();
    await expect(row).toHaveCount(0);
});

test('the users list can be sorted by a column, with a placeholder while the new order loads', async ({
    page,
}) => {
    await page.goto(`${company}/admin/users`);
    const table = page.getByRole('table', { name: 'Users' });
    await expect(
        table.getByRole('columnheader', { name: 'Name' }),
    ).toHaveAttribute('aria-sort', 'ascending');

    // Hold the sorted answer back, so the loading state can be seen.
    await page.route(
        (url) => url.searchParams.get('sort') === 'email',
        async (route) => {
            await new Promise((resolve) => setTimeout(resolve, 600));
            await route.continue();
        },
    );

    await table.getByRole('button', { name: 'Email' }).click();
    await expect(page.getByTestId('table-skeleton')).toBeVisible();
    await expect(
        table.getByRole('columnheader', { name: 'Email' }).getByRole('status'),
    ).toBeVisible();

    await expect(page.getByTestId('table-skeleton')).toHaveCount(0);
    await expect(page).toHaveURL(/sort=email/);
    await expect(page).toHaveURL(/direction=asc/);
    await expect(
        table.getByRole('columnheader', { name: 'Email' }),
    ).toHaveAttribute('aria-sort', 'ascending');
    await expect(
        table.getByRole('columnheader', { name: 'Name' }),
    ).toHaveAttribute('aria-sort', 'none');

    const emails = await table
        .getByRole('row')
        .locator('td:nth-child(2)')
        .allInnerTexts();
    expect(emails.length).toBeGreaterThan(1);
    expect(emails).toEqual(
        [...emails].sort((a, b) =>
            a.localeCompare(b, undefined, { sensitivity: 'base' }),
        ),
    );

    // The order stays while searching and is kept in the address.
    await page.getByLabel('Search users').fill('browser-test');
    await expect(page).toHaveURL(/search=browser-test/);
    await expect(page).toHaveURL(/sort=email/);
});

test('an admin can choose the columns of the users list and the choice is remembered', async ({
    page,
}) => {
    await page.goto(`${company}/admin/users`);
    const table = page.getByRole('table', { name: 'Users' });
    await expect(
        table.getByRole('columnheader', { name: 'Role' }),
    ).toBeVisible();

    await page.getByRole('button', { name: 'Columns' }).click();
    // The name and the actions can't be hidden, so every row keeps its menu.
    await expect(
        page.getByRole('menuitemcheckbox', { name: 'Name' }),
    ).toHaveCount(0);
    await expect(
        page.getByRole('menuitemcheckbox', { name: 'Actions' }),
    ).toHaveCount(0);
    let saved = waitForColumnSave(page);
    await page.getByRole('menuitemcheckbox', { name: 'Role' }).click();
    await saved;
    // The open menu hides the page from assistive technology, so close it before looking at the table.
    await page.keyboard.press('Escape');
    await expect(table.getByRole('columnheader', { name: 'Role' })).toHaveCount(
        0,
    );
    await expect(
        table.getByRole('columnheader', { name: 'Name' }),
    ).toBeVisible();

    // Saved on the server, so the choice survives a full reload.
    await expect
        .poll(async () => {
            await page.reload();
            return table.getByRole('columnheader', { name: 'Role' }).count();
        })
        .toBe(0);

    // Show it again, so the other tests see every column.
    await page.getByRole('button', { name: 'Columns' }).click();
    saved = waitForColumnSave(page);
    await page.getByRole('menuitemcheckbox', { name: 'Role' }).click();
    await saved;
    await page.keyboard.press('Escape');
    await expect(
        table.getByRole('columnheader', { name: 'Role' }),
    ).toBeVisible();
    await expect
        .poll(async () => {
            await page.reload();
            return table.getByRole('columnheader', { name: 'Role' }).count();
        })
        .toBe(1);
});

// A menu still fading out when it was opened again handed focus back to its button as it went, so the new
// menu opened without focus. Safari's engine can take long over that, so it showed on a normal second open.
test('a row menu opened again at once still takes focus', async ({ page }) => {
    await page.goto(`${company}/admin/users`);
    const menuButton = page.getByRole('button', {
        name: 'Actions for Browser Viewer',
    });

    await menuButton.focus();
    await page.keyboard.press('Enter');
    await expect(
        page.getByRole('menuitem', { name: 'Change role' }),
    ).toBeFocused();
    await page.keyboard.press('Escape');
    await menuButton.focus();
    await page.keyboard.press('Enter');

    await expect(
        page.getByRole('menuitem', { name: 'Change role' }),
    ).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(page.getByRole('menu')).toHaveCount(0);
    await expect(menuButton).toBeFocused();
});
