import { company, password, platformAdmin, users } from './support/test-data';
import { expect, test } from './support/test';
import { expectNoAccessibilityProblems } from './support/accessibility';

test('signed-out visitors are sent to the login page', async ({ page }) => {
    await page.goto(`${company}/suppliers`);

    await expect(page).toHaveURL(/\/login$/);
});

test('a wrong password shows an error and does not sign in', async ({
    page,
}) => {
    await page.goto('/login');
    await page.getByLabel('Email address').fill(users.viewer);
    await page.getByLabel('Password', { exact: true }).fill('not-the-password');
    await page.getByTestId('login-button').click();

    await expect(
        page.getByText('These credentials do not match'),
    ).toBeVisible();
    await expect(page).toHaveURL(/\/login$/);
});

test('a user can sign in and log out', async ({ page }) => {
    await page.goto('/login');
    await page.getByLabel('Email address').fill(users.viewer);
    await page.getByLabel('Password', { exact: true }).fill(password);
    await page.getByTestId('login-button').click();
    await expect(page).toHaveURL(new RegExp(`${company}$`));

    await page.getByRole('button', { name: 'Browser Viewer' }).click();
    await page.getByTestId('logout-button').click();

    await expect(page).toHaveURL(/\/login$/);
});

test('after signing out, Back does not show the previous pages', async ({
    page,
}) => {
    await page.goto('/login');
    await page.getByLabel('Email address').fill(users.viewer);
    await page.getByLabel('Password', { exact: true }).fill(password);
    await page.getByTestId('login-button').click();
    await expect(page).toHaveURL(new RegExp(`${company}$`));
    await expect(
        page.getByRole('heading', { name: 'Home', exact: true }),
    ).toBeVisible();

    await page.getByRole('button', { name: 'Browser Viewer' }).click();
    await page.getByTestId('logout-button').click();
    await expect(page).toHaveURL(/\/login$/);

    await page.goBack();

    // Inertia can't read the kept page any more, so it asks the server again and shows the
    // sign-in form. (It may keep the company's address in the address bar; the page is what matters.)
    await expect(
        page.getByRole('heading', { name: 'Log in to your account' }),
    ).toBeVisible();
    await expect(
        page.getByRole('heading', { name: 'Needs attention' }),
    ).toHaveCount(0);
});

test('the answer to a password reset request keeps WCAG AA contrast', async ({
    page,
}) => {
    await page.goto('/forgot-password');
    await page.getByLabel('Email address').fill('nobody@browser-test.example');
    await page
        .getByRole('button', { name: 'Email password reset link' })
        .click();
    // Announced too: the message appears in a status region.
    await expect(
        page
            .getByRole('status')
            .filter({ hasText: 'If an account uses this email address' }),
    ).toBeVisible();

    await expectNoAccessibilityProblems(page);
});

test('the two-factor code box is named, has focus, and keeps its spoken name in the recovery view', async ({
    page,
}) => {
    await page.goto('/login');
    await page.getByLabel('Email address').fill(platformAdmin.email);
    await page.getByLabel('Password', { exact: true }).fill(password);
    await page.getByTestId('login-button').click();
    await expect(page).toHaveURL(/\/two-factor-challenge$/);

    const code = page.getByRole('textbox', { name: 'Authentication code' });
    await expect(code).toBeFocused();
    await expectNoAccessibilityProblems(page);
    // The sign-in pages name the product, not only the framework's logo.
    await expect(
        page.getByRole('link', { name: 'Procurement Hyperspace' }),
    ).toBeVisible();
    // A real space before the link, and "log in" as the verb.
    await expect(
        page.getByText('or you can log in using a recovery code'),
    ).toBeVisible();

    await page.getByRole('button', { name: /recovery code/ }).click();
    await expect(
        page.getByRole('textbox', { name: 'Recovery code' }),
    ).toBeFocused();
    await expectNoAccessibilityProblems(page);
    await expect(
        page.getByText('or you can log in using an authentication code'),
    ).toBeVisible();

    await page.getByRole('button', { name: /authentication code/ }).click();
    await expect(code).toBeFocused();
});

test('after a refused sign-in from the keyboard, focus is on the field to fix', async ({
    page,
}) => {
    await page.goto('/login');
    await page.getByLabel('Email address').fill(users.viewer);
    await page.getByLabel('Password', { exact: true }).fill('not-the-password');
    await page.getByTestId('login-button').focus();
    await page.keyboard.press('Enter');

    await expect(page.getByLabel('Email address')).toHaveAttribute(
        'aria-invalid',
        'true',
    );
    await expect(page.getByLabel('Email address')).toBeFocused();
});

test('after a wrong two-factor code, focus is back in the code box', async ({
    page,
}) => {
    await page.goto('/login');
    await page.getByLabel('Email address').fill(platformAdmin.email);
    await page.getByLabel('Password', { exact: true }).fill(password);
    await page.getByTestId('login-button').click();
    await expect(page).toHaveURL(/\/two-factor-challenge$/);

    const code = page.getByRole('textbox', { name: 'Authentication code' });
    await expect(code).toBeFocused();
    await page.keyboard.type('000000');
    await page.keyboard.press('Enter');

    await expect(code).toHaveAttribute('aria-invalid', 'true');
    await expect(code).toBeFocused();
});
