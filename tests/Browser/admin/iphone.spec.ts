import { devices } from '@playwright/test';
import { createSupplier, expect, test } from '../support/test';

// Safari on an iPhone sends no click for a tap on something that doesn't listen for one, and an open dialog
// or menu waits for that click to close. So these run in Safari's engine, unlike the other browser tests.
const { viewport, userAgent, deviceScaleFactor, isMobile, hasTouch } =
    devices['iPhone 15'];
test.use({
    browserName: 'webkit',
    viewport,
    userAgent,
    deviceScaleFactor,
    isMobile,
    hasTouch,
});

test('a tap beside a dialog closes it', async ({ page }) => {
    await createSupplier(page, 'Tapped Dialog Supplier');
    await page.getByRole('button', { name: 'Add contact' }).tap();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    // A message would keep the dialog open.
    await expect(page.locator('[data-sonner-toast]')).toHaveCount(0);

    await page.touchscreen.tap(5, 5);
    await expect(dialog).toHaveCount(0);
});

test('a tap beside the side menu closes it', async ({ page }) => {
    await createSupplier(page, 'Tapped Menu Supplier');
    await page.getByRole('button', { name: 'Toggle sidebar' }).first().tap();
    const menu = page.getByRole('dialog');
    await expect(menu).toBeVisible();

    await page.touchscreen.tap(viewport.width - 5, viewport.height / 2);
    await expect(menu).toHaveCount(0);
});

test('a tap beside a dropdown menu closes it', async ({ page }) => {
    await createSupplier(page, 'Tapped Dropdown Supplier');
    await page.getByRole('link', { name: 'Suppliers' }).first().tap();
    const heading = page.getByRole('heading', { level: 1, name: 'Suppliers' });
    await expect(heading).toBeVisible();
    await page.locator('[aria-haspopup="menu"]').first().tap();
    const menu = page.getByRole('menu');
    await expect(menu).toBeVisible();

    await heading.tap();
    await expect(menu).toHaveCount(0);
});
