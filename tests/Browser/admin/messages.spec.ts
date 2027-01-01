import type { Locator, Page } from '@playwright/test';
import { company, projects } from '../support/test-data';
import { createSupplier, expect, test } from '../support/test';

// The short messages after a save ("Supplier created.") lie over the page for a few seconds. In the bottom
// corner they covered the button people click next, such as "Post comment", and the click was lost.

/**
 * The buttons, links and fields whose middle is under a message, where a click would land on it. The
 * breadcrumbs are left out: on a phone the message lies over them, between the menu button and the bell. So
 * are the messages' own buttons.
 */
function controlsUnderMessages(page: Page): Promise<string[]> {
    return page.evaluate(() =>
        [
            ...document.querySelectorAll<HTMLElement>(
                'a, button, input, select, textarea',
            ),
        ]
            .filter(
                (control) =>
                    !control.closest(
                        '[data-slot="breadcrumb"], [data-sonner-toast]',
                    ),
            )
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
        Promise.allSettled(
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

/** A dialog that is closing stays on the page for a moment, with what was typed in it. */
async function expectToStayOpen(dialog: Locator): Promise<void> {
    await dialog.evaluate(
        () =>
            new Promise((resolve) =>
                requestAnimationFrame(() => requestAnimationFrame(resolve)),
            ),
    );
    await expect(dialog).toHaveAttribute('data-state', 'open');
}

/** Shows a message the way one from the server arrives. */
function showMessage(
    page: Page,
    type: 'success' | 'error',
    message: string,
): Promise<void> {
    return page.evaluate(
        (toast) => {
            document.dispatchEvent(
                new CustomEvent('inertia:flash', {
                    detail: { flash: { toast } },
                }),
            );
        },
        { type, message },
    );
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
    await expectToStayOpen(page.getByRole('dialog'));

    // The next tap beside the message closes the dialog, so the one before was seen and refused.
    await expect(name).toHaveValue('Typed before the tap');
    await page.mouse.click(5, 5);
    await expect(page.getByRole('dialog')).toHaveCount(0);
});

test('a press on a message over a dialog does not reach the button under it', async ({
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

    const name = dialog.getByLabel('Name', { exact: true });
    await name.fill('Typed before the press');
    await page.mouse.click(
        button.x + button.width / 2,
        button.y + button.height / 2,
    );
    await expectToStayOpen(dialog);
    await page.keyboard.type(', and after it');
    await expect(name).toHaveValue('Typed before the press, and after it');

    // The mouse still rests there, but this message can't be closed, so it goes away all the same. Then the
    // button works again.
    await expect(page.locator('[data-sonner-toast]')).toHaveCount(0, {
        timeout: 6000,
    });
    await close.click();
    await expect(dialog).toHaveCount(0);
});

test('a press on any of several messages over a dialog does not reach its buttons', async ({
    page,
}) => {
    await page.setViewportSize({ width: 320, height: 568 });
    await createSupplier(page, 'Covered Dialog Supplier');
    await page.getByRole('button', { name: 'Add contact' }).click();
    const dialog = page.getByRole('dialog');
    await waitUntilInPlace(dialog);

    for (const text of ['First', 'Second', 'Third']) {
        await showMessage(
            page,
            'error',
            `${text}: this couldn't be done. It was changed or removed meanwhile.`,
        );
    }

    await messageInPlace(page, 'Third');
    await messageInPlace(page, 'First');
    const reachable = await page.evaluate(
        () =>
            [
                ...document.querySelectorAll(
                    '[data-sonner-toast][data-visible="true"]',
                ),
            ].filter((message) => {
                const box = message.getBoundingClientRect();

                return !document
                    .elementFromPoint(
                        box.x + box.width / 2,
                        box.y + box.height / 2,
                    )
                    ?.closest('[data-sonner-toast]');
            }).length,
    );
    expect(reachable).toBe(0);
});

test('a press between two messages over a dialog keeps it open', async ({
    page,
}) => {
    await createSupplier(page, 'Pressed Between Supplier');
    await page.getByRole('button', { name: 'Add contact' }).click();
    const dialog = page.getByRole('dialog');
    await waitUntilInPlace(dialog);
    await showMessage(page, 'error', 'Lower');
    await showMessage(page, 'error', 'Upper');
    const upper = (await (await messageInPlace(page, 'Upper')).boundingBox())!;
    const lower = (await (await messageInPlace(page, 'Lower')).boundingBox())!;

    await page.mouse.click(
        lower.x + lower.width / 2,
        (upper.y + upper.height + lower.y) / 2,
    );
    await expectToStayOpen(dialog);
});

test('a message pressed while it goes away does not keep later ones', async ({
    page,
}) => {
    await createSupplier(page, 'Pressed While Leaving Supplier');
    await showMessage(page, 'success', 'Leaves while pressed');
    const message = await messageInPlace(page, 'Leaves while pressed');
    await message.evaluate(async (leaving) => {
        while (leaving.getAttribute('data-removed') !== 'true') {
            await new Promise(requestAnimationFrame);
        }

        leaving.parentElement!.dispatchEvent(
            new PointerEvent('pointerdown', { bubbles: true }),
        );
    });
    await expect(message).toHaveCount(0);
    // The finger or button is let go where the message was.
    await page
        .getByRole('heading', { level: 1 })
        .dispatchEvent('pointerup', { bubbles: true });

    await showMessage(page, 'success', 'Comes later');
    await expect(await messageInPlace(page, 'Comes later')).toHaveCount(0, {
        timeout: 6000,
    });
});

test('a message sends no made-up end of a press, which would close an open list', async ({
    page,
}) => {
    await createSupplier(page, 'Quiet Message Supplier');
    await showMessage(page, 'success', 'Shown quietly');
    await messageInPlace(page, 'Shown quietly');

    const heard = await page.evaluate(
        () =>
            new Promise<number>((resolve) => {
                let count = 0;
                document.addEventListener('pointerup', () => count++, true);
                setTimeout(() => resolve(count), 1000);
            }),
    );
    expect(heard).toBe(0);
});

test('a message goes away after a press that ended beside it', async ({
    page,
}) => {
    await createSupplier(page, 'Dragged Off Supplier');
    await showMessage(page, 'success', 'Dragged off');
    const message = await messageInPlace(page, 'Dragged off');
    const box = (await message.boundingBox())!;
    const y = box.y + box.height / 2;
    await message.hover();
    await page.mouse.move(box.x + 60, y);
    await page.mouse.down();
    await page.mouse.move(box.x - 60, y + 100, { steps: 5 });
    await page.mouse.up();

    await expect(message).toHaveCount(0, { timeout: 6000 });
});

test('a message goes away after a press that the browser cancelled', async ({
    page,
}) => {
    await createSupplier(page, 'Cancelled Press Supplier');
    await showMessage(page, 'success', 'Press cancelled');
    const message = await messageInPlace(page, 'Press cancelled');
    const messages = page.locator('[data-sonner-toaster]');
    await messages.dispatchEvent('pointerdown', { bubbles: true });
    await messages.dispatchEvent('pointercancel', { bubbles: true });

    await expect(message).toHaveCount(0, { timeout: 6000 });
});

test('a resting mouse does not keep a message over a dialog opened with the keyboard', async ({
    page,
}) => {
    await createSupplier(page, 'Keyboard Dialog Supplier');
    await showMessage(page, 'success', 'Under a resting mouse');
    const message = await messageInPlace(page, 'Under a resting mouse');
    await message.hover();
    await page.getByRole('button', { name: 'Add contact' }).press('Enter');
    await expect(page.getByRole('dialog')).toBeVisible();

    await expect(message).toHaveCount(0, { timeout: 6000 });
});

test('a press on a message over a dialog keeps the place where someone is typing', async ({
    page,
}) => {
    // So low that the dialog fills the window, and the message lies over it.
    await page.setViewportSize({ width: 1280, height: 320 });
    await createSupplier(page, 'Typing Supplier');
    await page.getByRole('button', { name: 'Add contact' }).click();
    const dialog = page.getByRole('dialog');
    await waitUntilInPlace(dialog);
    const name = dialog.getByLabel('Name', { exact: true });
    await name.fill('Typed before the press');

    await showMessage(page, 'error', 'Lies over the dialog');
    const message = await messageInPlace(page, 'Lies over the dialog');
    const [over, under] = [
        (await message.boundingBox())!,
        (await dialog.boundingBox())!,
    ];
    const y = over.y + over.height - 4;
    expect(y).toBeGreaterThan(under.y);
    await page.mouse.click(over.x + 20, y);

    await page.keyboard.type(', and after it');
    await expect(name).toHaveValue('Typed before the press, and after it');
});

test('the side menu of a phone lies over a message, so its buttons stay in sight', async ({
    page,
}) => {
    await page.setViewportSize({ width: 375, height: 700 });
    await createSupplier(page, 'Side Menu Supplier');
    const layer = (selector: string) =>
        page
            .locator(selector)
            .evaluate((element) => Number(getComputedStyle(element).zIndex));

    await showMessage(page, 'error', 'Under the side menu');
    await messageInPlace(page, 'Under the side menu');
    await page.getByRole('button', { name: 'Toggle sidebar' }).first().click();
    await expect(page.getByRole('dialog')).toBeVisible();
    expect(await layer('[data-sonner-toaster]')).toBeLessThan(
        await layer('[data-slot="sheet-overlay"]'),
    );

    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toHaveCount(0);
    expect(await layer('[data-sonner-toaster]')).toBeGreaterThan(50);
});

test('a press beside the side menu closes it, also where a message lies under it', async ({
    page,
}) => {
    await page.setViewportSize({ width: 700, height: 700 });
    await createSupplier(page, 'Beside Side Menu Supplier');
    await showMessage(page, 'error', 'Under the side menu');
    const message = await messageInPlace(page, 'Under the side menu');
    const box = (await message.boundingBox())!;
    await page.getByRole('button', { name: 'Toggle sidebar' }).first().click();
    const menu = page.getByRole('dialog');
    await waitUntilInPlace(menu);

    await page.mouse.click(box.x + box.width - 20, box.y + box.height / 2);
    await expect(menu).toHaveCount(0);
});

test('a press beside the side menu closes it, also where a message under it just went away', async ({
    page,
}) => {
    await page.setViewportSize({ width: 700, height: 700 });
    await createSupplier(page, 'Just Gone Supplier');
    await showMessage(page, 'success', 'Gone under the menu');
    const message = await messageInPlace(page, 'Gone under the menu');
    const box = (await message.boundingBox())!;
    // Long enough for its place to be remembered.
    await page.waitForTimeout(1_200);
    await page.getByRole('button', { name: 'Toggle sidebar' }).first().click();
    const menu = page.getByRole('dialog');
    await waitUntilInPlace(menu);
    await expect(message).toHaveCount(0, { timeout: 6000 });

    await page.mouse.click(box.x + box.width - 20, box.y + box.height / 2);
    await expect(menu).toHaveCount(0);
});

test('a message that arrives while the side menu of a phone is open is seen', async ({
    page,
}) => {
    await page.setViewportSize({ width: 375, height: 700 });
    await createSupplier(page, 'Open Side Menu Supplier');
    await page.getByRole('button', { name: 'Toggle sidebar' }).first().click();
    await expect(page.getByRole('dialog')).toBeVisible();

    await showMessage(page, 'error', 'Refused meanwhile');
    await messageInPlace(page, 'Refused meanwhile');
    expect(
        await page
            .locator('[data-sonner-toaster]')
            .evaluate((element) => Number(getComputedStyle(element).zIndex)),
    ).toBeGreaterThan(50);
});

test('closing a message over the side menu of a phone leaves the menu open', async ({
    page,
}) => {
    await page.setViewportSize({ width: 375, height: 700 });
    await createSupplier(page, 'Closed Over Menu Supplier');
    await page.getByRole('button', { name: 'Toggle sidebar' }).first().click();
    const menu = page.getByRole('dialog');
    await waitUntilInPlace(menu);

    await showMessage(page, 'error', 'Closed over the menu');
    const message = await messageInPlace(page, 'Closed over the menu');
    await message.getByRole('button', { name: 'Close message' }).click();
    await expect(message).toHaveCount(0);
    await expectToStayOpen(menu);
});

test.describe('with a touch screen', () => {
    test.use({ hasTouch: true });

    test('a message goes away by itself after a tap on it', async ({
        page,
    }) => {
        await createSupplier(page, 'Tapped Without Dialog Supplier');
        await showMessage(page, 'success', 'Tapped once');
        const message = await messageInPlace(page, 'Tapped once');

        await message.tap();
        // What Safari on an iPhone also sends after a tap, as if a mouse rested there. Its emulation doesn't.
        await page.locator('[data-sonner-toaster]').dispatchEvent('mouseenter');
        await message.dispatchEvent('mousemove', { bubbles: true });
        await expect(message).toHaveCount(0, { timeout: 6000 });
    });

    test('a message over a dialog still goes away by itself after a tap on it', async ({
        page,
    }) => {
        await createSupplier(page, 'Tapped Once Supplier');
        await page.getByRole('button', { name: 'Add contact' }).click();
        const dialog = page.getByRole('dialog');
        await waitUntilInPlace(dialog);
        await showMessage(page, 'success', 'Tapped once');
        const message = await messageInPlace(page, 'Tapped once');
        const box = (await message.boundingBox())!;

        const [x, y] = [box.x + box.width / 2, box.y + box.height / 2];
        await page.touchscreen.tap(x, y);
        // Safari on an iPhone also sends this after a tap, as if a mouse rested there. Its emulation doesn't.
        await page
            .locator('[data-slot="dialog-overlay"]')
            .dispatchEvent('mousemove', {
                clientX: x,
                clientY: y,
                bubbles: true,
            });
        await expect(message).toHaveCount(0, { timeout: 6000 });
        await expect(dialog).toBeVisible();
    });
});

test('a message uses the typeface of the app', async ({ page }) => {
    await createSupplier(page, 'Typeface Supplier');
    const message = await messageInPlace(page, 'Supplier created.');
    const typeface = (element: Element) => getComputedStyle(element).fontFamily;

    expect(await message.evaluate(typeface)).toContain('Instrument Sans');
    // A success needs only a glance, so it goes away by itself and has no button.
    await expect(
        message.getByRole('button', { name: 'Close message' }),
    ).toHaveCount(0);
});

test.describe('a message that is not a success', () => {
    const text = 'This supplier is archived. Restore it to make changes.';

    test.beforeEach(async ({ page }) => {
        await createSupplier(page, 'Archived Message Supplier');
        const address = page.url();
        await page.getByRole('button', { name: 'Archive' }).click();
        await page
            .getByRole('dialog')
            .getByRole('button', { name: 'Archive' })
            .click();
        await expect(
            page.getByRole('button', { name: 'Restore' }),
        ).toBeVisible();
        await page.goto(`${address}/edit`);
    });

    test('stays long enough to read, then goes away', async ({ page }) => {
        const message = await messageInPlace(page, text);

        // The time itself is what is tested: a success is gone after 4 seconds.
        await page.waitForTimeout(6000);
        await expect(message).toBeVisible();
        await expect(message).toHaveCount(0, { timeout: 8000 });
    });

    test('can be closed over an open dialog, which keeps what was typed', async ({
        page,
    }) => {
        const message = await messageInPlace(page, text);
        await page.getByRole('link', { name: 'Categories' }).first().click();
        await page.getByRole('button', { name: 'Add category' }).click();
        const name = page.getByRole('dialog').getByLabel('Name');
        await name.fill('Typed before');

        await message.getByRole('button', { name: 'Close message' }).click();
        await expect(message).toHaveCount(0);
        await page.keyboard.type(' and after');
        await expect(name).toHaveValue('Typed before and after');
    });

    test('is reached and closed with the keyboard, which then goes back to where it was', async ({
        page,
    }) => {
        const message = await messageInPlace(page, text);
        const restore = page.getByRole('button', { name: 'Restore' });
        await restore.focus();

        await page.keyboard.press('Alt+KeyT');
        await expect(
            message.getByRole('button', { name: 'Close message' }),
        ).toBeFocused();
        await page.keyboard.press('Enter');

        await expect(message).toHaveCount(0);
        await expect(restore).toBeFocused();
    });

    test('stays readable under a newer message, and can be closed over an open dialog', async ({
        page,
    }) => {
        const message = await messageInPlace(page, text);
        await page.getByRole('link', { name: 'Categories' }).first().click();
        await page.getByRole('button', { name: 'Add category' }).click();
        const dialog = page.getByRole('dialog');
        await dialog.getByLabel('Name').fill(`Newer ${Date.now()}`);
        await dialog.getByRole('button', { name: /^(Save|Add)/ }).click();
        const newer = await messageInPlace(page, 'Category added.');
        await page.mouse.move(5, 5);
        await waitUntilInPlace(message);

        const [above, below] = [
            (await newer.boundingBox())!,
            (await message.boundingBox())!,
        ];
        expect(below.y).toBeGreaterThanOrEqual(above.y + above.height);

        await page.getByRole('button', { name: 'Add category' }).click();
        await expect(dialog).toBeVisible();
        await message.getByRole('button', { name: 'Close message' }).click();
        await expect(message).toHaveCount(0);
        await expect(dialog).toBeVisible();
    });

    test('is gone for the mouse once three newer ones hide it', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1280, height: 1100 });
        const message = await messageInPlace(page, text);
        await page.getByRole('link', { name: 'Categories' }).first().click();
        await page.getByRole('button', { name: 'Add category' }).click();
        const dialog = page.getByRole('dialog');
        await waitUntilInPlace(dialog);

        for (const text of ['One', 'Two', 'Three']) {
            await showMessage(page, 'success', text);
        }

        await messageInPlace(page, 'Three');

        expect(
            await message
                .getByRole('button', { name: 'Close message' })
                .evaluate((button) => getComputedStyle(button).pointerEvents),
        ).toBe('none');

        // A press where it was laid out, which nobody can see, is a press beside the dialog and closes it.
        await waitUntilInPlace(message);
        const box = (await message.boundingBox())!;
        await page.mouse.click(box.x + box.width / 2, box.y + box.height / 2);
        await expect(dialog).toHaveCount(0);
    });
});

test('messages below the newest one catch no click meant for the page', async ({
    page,
}) => {
    await page.setViewportSize({ width: 375, height: 800 });
    await createSupplier(page, 'Several Messages Supplier');

    for (const text of ['First', 'Second', 'Third']) {
        await showMessage(
            page,
            'error',
            `${text}: this couldn't be done. It was changed or removed meanwhile, or you no longer have access.`,
        );
    }

    await messageInPlace(page, 'Third');
    const first = await messageInPlace(page, 'First');
    const edit = (await page
        .getByRole('link', { name: 'Edit', exact: true })
        .boundingBox())!;
    const lowest = (await first.boundingBox())!;
    expect(lowest.y + lowest.height).toBeGreaterThan(edit.y + edit.height);
    expect(await controlsUnderMessages(page)).toEqual([]);

    // Their own close button still works.
    await first.getByRole('button', { name: 'Close message' }).click();
    await expect(first).toHaveCount(0);
});

for (const reducedMotion of ['no-preference', 'reduce'] as const) {
    test(`a message catches no click meant for the page while it moves up (motion: ${reducedMotion})`, async ({
        page,
    }) => {
        await page.emulateMedia({ reducedMotion });
        await page.setViewportSize({ width: 375, height: 800 });
        await createSupplier(page, 'Rising Message Supplier');

        for (const text of ['Lower', 'Upper']) {
            await showMessage(
                page,
                'error',
                `${text}: ${'it was changed or removed meanwhile. '.repeat(4)}`,
            );
        }

        const upper = await messageInPlace(page, 'Upper');
        const lower = await messageInPlace(page, 'Lower');
        const edit = (await page
            .getByRole('link', { name: 'Edit', exact: true })
            .boundingBox())!;
        await expect
            .poll(async () => {
                const { y, height } = (await lower.boundingBox())!;

                return y < edit.y && y + height > edit.y + edit.height;
            })
            .toBe(true);

        await upper.getByRole('button', { name: 'Close message' }).click();
        const caught = new Set<string>();

        while ((await lower.boundingBox())!.y > 5) {
            for (const control of await controlsUnderMessages(page)) {
                caught.add(control);
            }
        }

        expect([...caught]).toEqual([]);
    });
}

test('a message below another one stays while the mouse rests on it', async ({
    page,
}) => {
    await createSupplier(page, 'Resting Mouse Supplier');
    await showMessage(page, 'error', 'Still being read');
    await showMessage(page, 'error', 'Newer error');
    const message = await messageInPlace(page, 'Still being read');
    const box = (await message.boundingBox())!;
    // One move from the newest message onto the one below it, where the mouse stops.
    await (await messageInPlace(page, 'Newer error')).hover();
    await page.mouse.move(box.x + 60, box.y + box.height / 2);

    // Longer than the 10 seconds it would stay by itself.
    await page.waitForTimeout(11_000);
    await expect(message).toBeVisible();

    await page.mouse.move(5, 400);
    await expect(message).toHaveCount(0, { timeout: 12_000 });
});

test('a message stays while the mouse rests on it, also when a newer one arrives there', async ({
    page,
}) => {
    await createSupplier(page, 'Interrupted Reading Supplier');
    await showMessage(page, 'error', 'Still being read');
    const message = await messageInPlace(page, 'Still being read');
    await message.hover();
    await showMessage(page, 'error', 'Newer error');

    await page.waitForTimeout(11_000);
    await expect(message).toBeVisible();
});

test('a message that left with its page keeps no dialog open', async ({
    page,
}) => {
    await createSupplier(page, 'Left Page Supplier');
    await showMessage(page, 'error', 'Left with its page');
    const message = await messageInPlace(page, 'Left with its page');
    const box = (await message.boundingBox())!;
    // Long enough for its place to be remembered.
    await page.waitForTimeout(1_200);
    await page.evaluate(() =>
        document.querySelector('[data-sonner-toaster]')!.remove(),
    );

    await page.getByRole('button', { name: 'Add contact' }).click();
    const dialog = page.getByRole('dialog');
    await waitUntilInPlace(dialog);
    await page.mouse.click(box.x + box.width / 2, box.y + box.height / 2);
    await expect(dialog).toHaveCount(0);
});

test('a second press on the close button of a message keeps the dialog open', async ({
    page,
}) => {
    await createSupplier(page, 'Twice Pressed Supplier');
    await page.getByRole('button', { name: 'Add contact' }).click();
    const dialog = page.getByRole('dialog');
    await waitUntilInPlace(dialog);
    await showMessage(page, 'error', 'Closed at once');
    const message = page
        .locator('[data-sonner-toast]')
        .filter({ hasText: 'Closed at once' });
    const close = message.getByRole('button', { name: 'Close message' });
    await expect
        .poll(async () => (await message.boundingBox())!.y)
        .toBeGreaterThan(0);
    const box = (await close.boundingBox())!;
    const [x, y] = [box.x + box.width / 2, box.y + box.height / 2];
    await page.mouse.click(x, y);
    await expect(message).toHaveCount(0);
    await page.mouse.click(x, y);

    await expectToStayOpen(dialog);
});

for (const reducedMotion of ['no-preference', 'reduce'] as const) {
    test(`a press on a message that has just moved up keeps the dialog open (motion: ${reducedMotion})`, async ({
        page,
    }) => {
        await page.emulateMedia({ reducedMotion });
        await createSupplier(page, 'Moving Message Supplier');
        await page.getByRole('button', { name: 'Add contact' }).click();
        const dialog = page.getByRole('dialog');
        await dialog
            .getByLabel('Name', { exact: true })
            .fill('Typed before the press');
        await expect(
            page.getByText('Supplier created.', { exact: true }),
        ).toHaveCount(0);

        await showMessage(page, 'error', 'Still being read');
        await showMessage(page, 'success', 'Goes away first');
        await messageInPlace(page, 'Goes away first');
        const message = await messageInPlace(page, 'Still being read');
        const box = (await message.boundingBox())!;

        // The press comes just after the message left its place, sliding up to that of the one that went away.
        await message.evaluate(
            async (moving, place) => {
                while (moving.getBoundingClientRect().bottom >= place.clientY) {
                    await new Promise(requestAnimationFrame);
                }

                document
                    .querySelector('[data-slot="dialog-overlay"]')!
                    .dispatchEvent(
                        new PointerEvent('pointerdown', {
                            ...place,
                            pointerType: 'mouse',
                            bubbles: true,
                        }),
                    );
            },
            {
                clientX: box.x + box.width / 2,
                clientY: box.y + box.height / 2,
            },
        );

        await expectToStayOpen(dialog);
        // A press beside the messages closes the dialog, so the one before was seen and refused.
        await expect(dialog.getByLabel('Name', { exact: true })).toHaveValue(
            'Typed before the press',
        );
        await page.mouse.click(5, 5);
        await expect(dialog).toHaveCount(0);
    });
}

test('a message reached with the keyboard still goes away by itself', async ({
    page,
}) => {
    await createSupplier(page, 'Keyboard Message Supplier');
    const comment = page.getByLabel('New comment');
    await comment.focus();
    const message = await messageInPlace(page, 'Supplier created.');

    await page.keyboard.press('Alt+KeyT');
    await expect(message).toBeFocused();
    await expect(message).toHaveCount(0);
    await expect(comment).toBeFocused();
});

test('a message pressed with the mouse does not pull the page back when it goes away', async ({
    page,
}) => {
    await createSupplier(page, 'Pressed Message Supplier');
    const comment = page.getByLabel('New comment');
    await comment.focus();
    const message = await messageInPlace(page, 'Supplier created.');
    await message.click();
    await page.mouse.move(5, 5);

    await expect(message).toHaveCount(0);
    await expect(comment).not.toBeFocused();
});

test('a message the server sends twice is shown once', async ({ page }) => {
    await page.goto(`${company}/suppliers`);
    // A message sent before the app has drawn the page has nowhere to show.
    await expect(
        page.getByRole('heading', { level: 1, name: 'Suppliers' }),
    ).toBeVisible();
    const send = (id: string) =>
        page.evaluate(
            (toast) =>
                document.dispatchEvent(
                    new CustomEvent('inertia:flash', {
                        detail: { flash: { toast } },
                    }),
                ),
            { type: 'warning', message: 'You were signed out.', id },
        );

    await send('first');
    await send('first');
    await expect(page.locator('[data-sonner-toast]')).toHaveCount(1);
    await send('second');
    await expect(page.locator('[data-sonner-toast]')).toHaveCount(2);
});

test('a change refused as a whole shows its message once', async ({ page }) => {
    await page.goto(`${company}/projects/${projects.milestones.id}/milestones`);
    const name = `Removed elsewhere ${Date.now()}`;
    await page.getByLabel('Name of the new milestone').fill(name);
    await page.getByRole('button', { name: 'Add milestone' }).click();
    await expect(page.getByTestId('milestone-name').last()).toHaveText(name);

    const otherTab = await page.context().newPage();
    await otherTab.goto(page.url());
    await otherTab.getByRole('button', { name: `Remove ${name}` }).click();
    await otherTab
        .getByRole('dialog')
        .getByRole('button', { name: 'Remove' })
        .click();
    await expect(otherTab.getByText(name)).toHaveCount(0);
    await otherTab.close();

    await page.getByRole('button', { name: `Move ${name} up` }).click();
    await messageInPlace(page, "This couldn't be done.");
    await expect(page.locator('[data-sonner-toast]')).toHaveCount(1);
});
