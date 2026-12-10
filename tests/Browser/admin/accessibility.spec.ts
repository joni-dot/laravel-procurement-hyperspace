import { company, projects, seededPackage, users } from '../support/test-data';
import { expect, test } from '../support/test';
import { expectNoAccessibilityProblems } from '../support/accessibility';

// Keyboard and screen-reader users keep their place: focus comes back to where a dialog was opened,
// starts in a dialog's first field, and a field with an error says so.

test.describe("a dialog opened from a member's action menu", () => {
    for (const { action, close } of [
        { action: 'Change role', close: 'Escape' },
        { action: 'Change role', close: 'Cancel' },
        { action: 'Deactivate', close: 'Escape' },
        { action: 'Deactivate', close: 'Cancel' },
    ] as const) {
        test(`${action}, closed with ${close}, gives focus back to the menu button`, async ({
            page,
        }) => {
            await page.goto(`${company}/admin/users`);
            const menuButton = page.getByRole('button', {
                name: 'Actions for Browser Viewer',
            });
            await menuButton.focus();
            await page.keyboard.press('Enter');
            await page.getByRole('menuitem', { name: action }).focus();
            await page.keyboard.press('Enter');

            const dialog = page.getByRole('dialog');
            await expect(dialog).toBeVisible();
            if (action === 'Deactivate') {
                // Its red confirm button keeps WCAG AA contrast.
                await expectNoAccessibilityProblems(page);
            }

            if (close === 'Escape') {
                await page.keyboard.press('Escape');
            } else {
                await dialog.getByRole('button', { name: 'Cancel' }).click();
            }
            await expect(dialog).toBeHidden();
            await expect(menuButton).toBeFocused();
        });
    }
});

test('Add member starts in its first field, Person', async ({ page }) => {
    await page.goto(`${company}/projects/${projects.visible.id}/members`);
    await page.getByRole('button', { name: 'Add member' }).click();

    await expect(page.getByRole('dialog')).toBeVisible();
    await expect(page.getByLabel('Person')).toBeFocused();
});

test('a field with an error is marked invalid and described by its message', async ({
    page,
}) => {
    await page.goto(`${company}/suppliers/create`);
    await page.getByLabel('Name').fill('Accessibility check supplier');
    await page.getByLabel('Website').fill('nonsense website');
    await page.getByRole('button', { name: 'Create supplier' }).click();

    const website = page.getByLabel('Website');
    await expect(website).toHaveAttribute('aria-invalid', 'true');
    await expect(website).toHaveAccessibleDescription(/website/i);
    await expect(page.getByLabel('Name')).not.toHaveAttribute(
        'aria-invalid',
        'true',
    );
});

test('a field shown again while its error stands is still marked invalid', async ({
    page,
}) => {
    await page.goto('/settings/profile');
    const email = page.getByLabel('Email address');
    await email.fill('changed-admin@browser-test.example');
    await page.getByLabel('Current password').fill('not-the-password');
    await page.getByRole('button', { name: 'Save' }).click();
    await expect(page.getByLabel('Current password')).toHaveAttribute(
        'aria-invalid',
        'true',
    );

    // Going back to the old address hides the password field; changing it again shows it with the error.
    await email.fill(users.admin);
    await expect(page.getByLabel('Current password')).toBeHidden();
    await email.fill('changed-admin@browser-test.example');
    const password = page.getByLabel('Current password');
    await expect(password).toHaveAttribute('aria-invalid', 'true');
    await expect(password).toHaveAccessibleDescription(/password/i);
});

test('a hint under a field is read with the field', async ({ page }) => {
    await page.goto(`${company}/suppliers/create`);

    await expect(
        page.getByLabel('Supplier number'),
    ).toHaveAccessibleDescription('Your own ID, e.g. from your ERP');
});

test('a refused save puts focus on the first field to fix', async ({
    page,
}) => {
    await page.goto(`${company}/suppliers/create`);
    await page.getByLabel('Name').fill('Accessibility focus supplier');
    await page.getByLabel('Website').fill('nonsense website');
    // From the keyboard: the button is disabled while saving, which used to drop focus to the page.
    await page.getByRole('button', { name: 'Create supplier' }).focus();
    await page.keyboard.press('Enter');

    await expect(page.getByLabel('Website')).toBeFocused();
});

test('on Edit dates, a refused lead time is described by its message', async ({
    page,
}) => {
    await page.goto(
        `${company}/projects/${projects.packages.id}/packages/${seededPackage.id}/schedule/edit`,
    );
    const leadTime = page.getByLabel(/^Lead time in days of /).first();
    await leadTime.fill('-5');
    await page.getByRole('button', { name: 'Save dates' }).click();

    await expect(leadTime).toHaveAttribute('aria-invalid', 'true');
    await expect(leadTime).toHaveAccessibleDescription(/lead time/i);
});
