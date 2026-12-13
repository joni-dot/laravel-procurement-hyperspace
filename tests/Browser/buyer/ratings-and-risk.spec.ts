import { createSupplier, expect, test } from '../support/test';

test('a rating sets the overall score and spend can be added', async ({
    page,
}) => {
    await createSupplier(page, 'Rated Supplier');

    await page.getByRole('button', { name: 'Add rating' }).click();
    const ratingDialog = page.getByRole('dialog');
    for (const criterion of ['Quality', 'Delivery', 'Price', 'Service']) {
        await ratingDialog.getByLabel(criterion).selectOption('5');
    }
    await ratingDialog.getByRole('button', { name: 'Save' }).click();

    await expect(ratingDialog).toHaveCount(0);
    await expect(
        page.getByText(/Latest overall score: 5(\.0+)? out of 5/),
    ).toBeVisible();

    await page.getByRole('button', { name: 'Add spend' }).click();
    const spendDialog = page.getByRole('dialog');
    // Separators between thousands are refused: "4.321,50" and "4,321.50" can't both be read right.
    await spendDialog.getByLabel('Amount').fill('4.321,50');
    await spendDialog.getByRole('button', { name: 'Save' }).click();
    await expect(
        spendDialog.getByText(
            'Type the number without separators between thousands, e.g. 1234,56.',
        ),
    ).toBeVisible();

    // A decimal comma is read as the decimal point, as people in most of Europe write it.
    await spendDialog.getByLabel('Amount').fill('4321,5');
    await spendDialog.getByRole('button', { name: 'Save' }).click();

    await expect(spendDialog).toHaveCount(0);
    await expect(page.getByText(/4,321\.50/)).toBeVisible();
});

test('a risk level can be overridden with a reason and switched back', async ({
    page,
}) => {
    await createSupplier(page, 'Risk Supplier');
    const reason = 'Quality problems reported by the factory';

    await page.getByRole('button', { name: 'Change risk level' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Risk level').selectOption({ label: 'Low' });
    await dialog.getByLabel('Reason').fill(reason);
    await dialog.getByRole('button', { name: 'Save' }).click();

    await expect(dialog).toHaveCount(0);
    await expect(page.getByText(reason)).toBeVisible();

    await page.getByRole('button', { name: 'Use calculated level' }).click();
    await page
        .getByRole('dialog')
        .getByRole('button', { name: 'Use calculated level' })
        .click();

    await expect(page.getByText(reason)).toHaveCount(0);
});

test('a dialog with a long comment stays within the window and scrolls', async ({
    page,
}) => {
    await page.setViewportSize({ width: 1280, height: 720 });
    await createSupplier(page, 'Long Comment Supplier');

    await page.getByRole('button', { name: 'Add rating' }).click();
    const ratingDialog = page.getByRole('dialog');
    await ratingDialog
        .getByLabel('Comment')
        .fill(
            Array.from({ length: 60 }, (_, line) => `Line ${line}`).join('\n'),
        );

    const box = await ratingDialog.boundingBox();
    expect(box?.y).toBeGreaterThanOrEqual(0);
    expect((box?.y ?? 0) + (box?.height ?? 0)).toBeLessThanOrEqual(720);
    const save = ratingDialog.getByRole('button', { name: 'Save' });
    await save.scrollIntoViewIfNeeded();
    await expect(save).toBeInViewport();
});
