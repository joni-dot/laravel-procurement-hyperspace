import { devices } from '@playwright/test';
import type { Page } from '@playwright/test';
import { company } from '../support/test-data';
import { expect, test } from '../support/test';

// On a phone the menu is a sheet over the page.
test.use({ ...devices['Pixel 7'] });

async function openMenu(page: Page) {
    await page.getByRole('button', { name: 'Toggle sidebar' }).click();
    const menu = page.getByRole('dialog', { name: 'Sidebar' });
    await expect(menu).toBeVisible();

    return menu;
}

test('on a phone the menu closes when a page is chosen, and focus moves to the page', async ({
    page,
}) => {
    await page.goto(company);

    let menu = await openMenu(page);
    await menu.getByRole('link', { name: 'Suppliers', exact: true }).click();
    await expect(page).toHaveURL(new RegExp(`${company}/suppliers$`));
    await expect(
        page.getByRole('heading', { name: 'Suppliers', exact: true }),
    ).toBeVisible();
    await expect(menu).toBeHidden();
    await expect(page.getByRole('main')).toBeFocused();

    // Choosing the page that is already open closes it too.
    menu = await openMenu(page);
    await menu.getByRole('link', { name: 'Suppliers', exact: true }).click();
    await expect(menu).toBeHidden();

    // Opening the company switcher inside the menu keeps the menu open; one of its links closes both.
    menu = await openMenu(page);
    await menu.getByRole('button', { name: /switch company/ }).click();
    await expect(
        page.getByRole('menuitem', { name: 'Account settings' }),
    ).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(
        page.getByRole('menuitem', { name: 'Account settings' }),
    ).toBeHidden();
    await expect(menu).toBeVisible();
    await menu.getByRole('button', { name: /switch company/ }).click();
    await page.getByRole('menuitem', { name: 'Account settings' }).click();
    await expect(page).toHaveURL(/\/settings\/profile$/);
    await expect(menu).toBeHidden();
    await expect(page.getByRole('main')).toBeFocused();

    // The same for the user menu at the bottom.
    menu = await openMenu(page);
    await menu.getByTestId('sidebar-menu-button').click();
    await page.getByRole('menuitem', { name: 'Settings' }).click();
    await expect(menu).toBeHidden();

    // Closing the menu without choosing a page returns focus to the button that opened it.
    menu = await openMenu(page);
    await page.keyboard.press('Escape');
    await expect(menu).toBeHidden();
    await expect(
        page.getByRole('button', { name: 'Toggle sidebar' }),
    ).toBeFocused();
});
