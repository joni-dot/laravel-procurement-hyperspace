import { declineCompany, inviteCompany } from '../support/test-data';
import { expect, test } from '../support/test';

test('the viewer accepts an invitation and lands in the new company', async ({
    page,
}) => {
    await page.goto('/invitations');
    await expect(
        page.getByRole('heading', { name: 'Invitations', exact: true }),
    ).toBeVisible();
    await expect(page.getByText(inviteCompany.name)).toBeVisible();
    await expect(
        page.getByText('Invited by Browser Inviter').first(),
    ).toBeVisible();

    await page
        .getByRole('button', {
            name: `Accept the invitation from ${inviteCompany.name}`,
        })
        .click();

    await expect(page).toHaveURL(new RegExp(`${inviteCompany.url}$`));
    await expect(
        page.getByRole('heading', { name: 'Suppliers needing attention' }),
    ).toBeVisible();
});

test('declining from the email link asks first too', async ({ page }) => {
    await page.goto(declineCompany.link);
    await page.getByRole('button', { name: 'Decline', exact: true }).click();
    const dialog = page.getByRole('dialog', {
        name: 'Decline this invitation?',
    });
    await expect(dialog).toContainText(
        `You won't join ${declineCompany.name}.`,
    );

    // Cancelling keeps the invitation (the next test declines it from the Invitations page).
    await dialog.getByRole('button', { name: 'Cancel' }).click();
    await expect(dialog).toHaveCount(0);
    await expect(
        page.getByRole('button', { name: 'Decline', exact: true }),
    ).toBeFocused();
    await page.goto('/invitations');
    await expect(page.getByText(declineCompany.name)).toBeVisible();
});

test('declining asks first, and focus stays on the page afterwards', async ({
    page,
}) => {
    await page.goto('/invitations');
    const decline = page.getByRole('button', {
        name: `Decline the invitation from ${declineCompany.name}`,
    });

    // Cancelling changes nothing and gives focus back to the button.
    await decline.click();
    const dialog = page.getByRole('dialog', {
        name: 'Decline this invitation?',
    });
    await expect(dialog).toContainText(
        `You won't join ${declineCompany.name}.`,
    );
    await dialog.getByRole('button', { name: 'Cancel' }).click();
    await expect(dialog).toHaveCount(0);
    await expect(decline).toBeFocused();

    await decline.press('Enter');
    await dialog.getByRole('button', { name: 'Decline', exact: true }).click();

    await expect(page.getByText('Invitation declined.')).toBeVisible();
    await expect(page.getByText(declineCompany.name)).toHaveCount(0);
    // Focus moves to what took the row's place: another invitation, or the message that there are none.
    await expect(
        page
            .locator(
                '[data-invitation], [data-invitation] button, #no-invitations',
            )
            .and(page.locator(':focus')),
    ).toHaveCount(1);
});
