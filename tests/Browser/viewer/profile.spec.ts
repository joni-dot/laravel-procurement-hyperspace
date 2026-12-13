import { users } from '../support/test-data';
import { expect, test } from '../support/test';

test('changing the email address asks for the current password', async ({
    page,
}) => {
    await page.goto('/settings/profile');

    const email = page.getByLabel('Email address');
    const currentPassword = page.getByLabel('Current password');

    await expect(currentPassword).toHaveCount(0);

    await email.fill('someone-else@browser-test.example');
    await expect(currentPassword).toBeVisible();

    await currentPassword.fill('not-the-password');
    await page.getByTestId('update-profile-button').click();

    await expect(page.getByText('The password is incorrect.')).toBeVisible();

    await page.reload();
    await expect(page.getByLabel('Email address')).toHaveValue(users.viewer);
});

test('a passkey without a name is explained at its field, before the device is asked', async ({
    page,
}) => {
    await page.goto('/settings/security');
    if (
        await page
            .getByRole('heading', { name: 'Confirm password' })
            .isVisible()
    ) {
        await page.getByRole('textbox', { name: 'Password' }).fill('password');
        await page.getByRole('button', { name: 'Confirm password' }).click();
    }

    await page.getByRole('button', { name: 'Add passkey' }).click();
    const name = page.getByLabel('Passkey name');
    // The server's limit, so a longer name is never refused after the device has made the passkey.
    await expect(name).toHaveAttribute('maxlength', '255');
    await expect(name).toHaveAccessibleDescription(
        'A name helps you identify this passkey later.',
    );

    await name.fill('');
    await page.getByRole('button', { name: 'Register passkey' }).click();
    await expect(name).toHaveAttribute('aria-invalid', 'true');
    await expect(name).toBeFocused();
    await expect(name).toHaveAccessibleDescription(
        /^Enter a name for the passkey\./,
    );

    await name.fill('Work laptop');
    await expect(name).not.toHaveAttribute('aria-invalid');
});
