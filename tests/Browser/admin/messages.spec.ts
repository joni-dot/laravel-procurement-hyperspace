import type { Locator, Page } from '@playwright/test';
import { createSupplier, expect, test } from '../support/test';

// The short messages after a save ("Supplier created.") lie over the page for a few seconds. In the bottom
// corner they covered the button people click next, such as "Post comment", and the click was lost.

/**
 * The buttons, links and fields whose middle is under a message, where a click would land on it. The
 * breadcrumbs are left out: on a phone the message lies over them, between the menu button and the bell.
 */
function controlsUnderMessages(page: Page): Promise<string[]> {
    return page.evaluate(() =>
        [
            ...document.querySelectorAll<HTMLElement>(
                'a, button, input, select, textarea',
            ),
        ]
            .filter((control) => !control.closest('[data-slot="breadcrumb"]'))
            .filter((control) => {
                const box = control.getBoundingClientRect();

                return document
                    .elementFromPoint(
                        box.x + box.width / 2,
                        box.y + box.height / 2,
                    )
                    ?.closest('[data-sonner-toast]');
            })
            .map(
                (control) =>
                    control.getAttribute('aria-label') ||
                    control.textContent.trim() ||
                    control.id,
            ),
    );
}

/** Waits until a message or dialog has stopped moving: measured while it slides in, its place is wrong. */
async function waitUntilInPlace(element: Locator): Promise<void> {
    await element.evaluate((moving) =>
        Promise.all(
            moving.getAnimations().map((animation) => animation.finished),
        ),
    );
}

/** The message in its final place. */
async function messageInPlace(page: Page, text: string): Promise<Locator> {
    const message = page
        .locator('[data-sonner-toast][data-mounted="true"]')
        .filter({ hasText: text });
    await expect(message).toBeVisible();
    await waitUntilInPlace(message);

    return message;
}

/** The message in its final place, with the mouse over it, which keeps it from closing meanwhile. */
async function waitForMessage(page: Page, text: string): Promise<void> {
    const message = await messageInPlace(page, text);
    await message.hover();
}

/** How far the middle of the message is from the middle of the page beside the sidebar, in pixels. */
function distanceFromPageCentre(page: Page): Promise<number> {
    return page.evaluate(() => {
        const centre = (selector: string) => {
            const box = document
                .querySelector(selector)!
                .getBoundingClientRect();

            return box.x + box.width / 2;
        };

        return Math.abs(
            centre('[data-sonner-toast]') -
                centre('[data-test="page-content"]'),
        );
    });
}

// The page has a margin of 8px on one side only, so its middle is 4px from the middle of the free space.
const CENTRED_WITHIN = 5;

for (const [device, viewport] of Object.entries({
    desktop: { width: 1280, height: 720 },
    tablet: { width: 800, height: 1000 },
    // The widest window that still has the phone's layout, without a sidebar beside the page.
    'small tablet': { width: 768, height: 1024 },
    phone: { width: 390, height: 844 },
})) {
    test.describe(`on a ${device}`, () => {
        test.use({ viewport });

        test('a message after a save covers no button, nor the last one of a page scrolled to its end', async ({
            page,
        }) => {
            await createSupplier(page, 'Message Supplier');
            await waitForMessage(page, 'Supplier created.');
            expect(await controlsUnderMessages(page)).toEqual([]);
            expect(await distanceFromPageCentre(page)).toBeLessThanOrEqual(
                CENTRED_WITHIN,
            );

            await page.evaluate(() =>
                window.scrollTo(0, document.documentElement.scrollHeight),
            );
            await expect(
                page.getByRole('button', { name: 'Post comment' }),
            ).toBeInViewport();
            expect(await controlsUnderMessages(page)).not.toContain(
                'Post comment',
            );
        });
    });
}

test('a message stays over the middle of the page when the sidebar is collapsed', async ({
    page,
}) => {
    await createSupplier(page, 'Collapsed Message Supplier');
    await page.getByRole('button', { name: 'Toggle sidebar' }).first().click();
    await waitForMessage(page, 'Supplier created.');

    await expect
        .poll(() => distanceFromPageCentre(page))
        .toBeLessThanOrEqual(CENTRED_WITHIN);
    expect(await controlsUnderMessages(page)).toEqual([]);
});

test('a click on a message keeps an open dialog and what was typed in it', async ({
    page,
}) => {
    await createSupplier(page, 'Dialog Message Supplier');
    await page.getByRole('button', { name: 'Add contact' }).click();
    const dialog = page.getByRole('dialog');
    const name = dialog.getByLabel('Name', { exact: true });
    await name.fill('Typed before the click');

    const message = await messageInPlace(page, 'Supplier created.');
    const box = (await message.boundingBox())!;
    await page.mouse.click(box.x + box.width / 2, box.y + box.height / 2);

    // The message is still there, so the click was on it. Typing goes on where it was.
    await expect(message).toBeVisible();
    await page.keyboard.type(', and after it');
    await expect(name).toHaveValue('Typed before the click, and after it');

    // A click beside both still closes the dialog.
    await page.mouse.click(5, 5);
    await expect(dialog).toHaveCount(0);
});

test('a tap on a message that goes away before the finger lifts keeps the dialog open', async ({
    page,
}) => {
    await createSupplier(page, 'Tapped Message Supplier');
    await page.getByRole('button', { name: 'Add contact' }).click();
    const name = page.getByRole('dialog').getByLabel('Name', { exact: true });
    await name.fill('Typed before the tap');

    const message = await messageInPlace(page, 'Supplier created.');
    const box = (await message.boundingBox())!;
    const place = {
        clientX: box.x + box.width / 2,
        clientY: box.y + box.height / 2,
        pointerType: 'touch',
        bubbles: true,
    };
    const background = page.locator('[data-slot="dialog-overlay"]');
    await background.dispatchEvent('pointerdown', place);
    await expect(message).toHaveCount(0);
    await background.dispatchEvent('click', place);

    // The next tap beside the message closes the dialog, so the one before was seen and refused.
    await expect(name).toHaveValue('Typed before the tap');
    await page.mouse.click(5, 5);
    await expect(page.getByRole('dialog')).toHaveCount(0);
});

test('a message over an open dialog blocks none of its buttons', async ({
    page,
}) => {
    // So low that the dialog fills the window, with its Close button behind the message.
    await page.setViewportSize({ width: 1280, height: 320 });
    await createSupplier(page, 'Low Window Supplier');
    await page.getByRole('button', { name: 'Add contact' }).click();
    const dialog = page.getByRole('dialog');
    const close = dialog.getByRole('button', { name: 'Close' });
    await expect(close).toBeVisible();

    await waitUntilInPlace(dialog);
    const message = (await (
        await messageInPlace(page, 'Supplier created.')
    ).boundingBox())!;
    const button = (await close.boundingBox())!;
    expect(button.x).toBeGreaterThan(message.x);
    expect(button.x + button.width).toBeLessThan(message.x + message.width);
    expect(button.y + button.height).toBeLessThan(message.y + message.height);

    await close.click({ timeout: 1000 });
    await expect(dialog).toHaveCount(0);
});
