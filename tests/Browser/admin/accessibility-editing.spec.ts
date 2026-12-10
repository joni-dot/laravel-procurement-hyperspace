import type { Locator, Page } from '@playwright/test';
import { asManager } from '../support/manager';
import { company, sourcing } from '../support/test-data';
import { expectNoAccessibilityProblems } from '../support/accessibility';
import { createSupplier, expect, test } from '../support/test';

// Keyboard and screen-reader users keep their place while they edit in place: focus moves into the
// field that opens, Escape closes it, and focus goes back to the button that opened it.

async function postComment(page: Page, text: string): Promise<Locator> {
    await createSupplier(page, 'Comment Focus Supplier');
    await page.getByLabel('New comment').fill(text);
    await page.getByRole('button', { name: 'Post comment' }).click();
    const comment = page.getByRole('listitem').filter({ hasText: text });
    await expect(comment).toBeVisible();

    return comment;
}

test.describe('editing a comment', () => {
    for (const close of ['Escape', 'Cancel'] as const) {
        test(`starts in its text and, closed with ${close}, gives focus back to the edit button`, async ({
            page,
        }) => {
            const comment = await postComment(page, `Closed with ${close}`);
            await comment.getByRole('button', { name: 'Edit comment' }).focus();
            await page.keyboard.press('Enter');

            const text = page.getByRole('textbox', {
                name: 'Comment',
                exact: true,
            });
            await expect(text).toBeFocused();
            await expectNoAccessibilityProblems(page);

            if (close === 'Escape') {
                await page.keyboard.press('Escape');
            } else {
                await page
                    .getByRole('button', { name: 'Cancel', exact: true })
                    .click();
            }
            await expect(text).toBeHidden();
            await expect(
                comment.getByRole('button', { name: 'Edit comment' }),
            ).toBeFocused();
        });
    }

    test('a refused save keeps focus in the text, marked invalid', async ({
        page,
    }) => {
        const comment = await postComment(page, 'Refused when blank');
        await comment.getByRole('button', { name: 'Edit comment' }).focus();
        await page.keyboard.press('Enter');

        const text = page.getByRole('textbox', {
            name: 'Comment',
            exact: true,
        });
        await text.fill('   ');
        await page.getByRole('button', { name: 'Save', exact: true }).focus();
        await page.keyboard.press('Enter');

        await expect(text).toHaveAttribute('aria-invalid', 'true');
        await expect(text).toBeFocused();
    });
});

async function openSourcingPackage(page: Page, title: string): Promise<void> {
    await page.goto(`${company}/projects`);
    await page
        .getByRole('link', { name: sourcing.project, exact: true })
        .click();
    await page.getByRole('link', { name: 'Packages', exact: true }).click();
    await page.getByRole('link', { name: title }).click();
    await expect(page.getByRole('heading', { name: title })).toBeVisible();
}

test.describe("editing a quote request's note", () => {
    for (const close of ['Escape', 'Cancel'] as const) {
        test(`starts in the note and, closed with ${close}, gives focus back to the edit button`, async ({
            page,
        }) => {
            await openSourcingPackage(page, sourcing.blockedPackage);
            const section = page.getByRole('region', { name: 'Suppliers' });
            const editButton = section.getByRole('button', {
                name: `Edit the note about ${sourcing.askedSupplier}`,
            });
            await editButton.focus();
            await page.keyboard.press('Enter');

            const note = section.getByRole('textbox', {
                name: `Note about ${sourcing.askedSupplier}`,
            });
            await expect(note).toBeFocused();
            await expectNoAccessibilityProblems(page);

            if (close === 'Escape') {
                await page.keyboard.press('Escape');
            } else {
                await section
                    .getByRole('button', { name: 'Cancel', exact: true })
                    .click();
            }
            await expect(note).toBeHidden();
            await expect(editButton).toBeFocused();
        });
    }
});

/**
 * The link's text as it shows on screen, without the words only a screen reader hears.
 */
function shownText(link: Locator): Promise<string> {
    return link.evaluate((element) => {
        const copy = element.cloneNode(true) as HTMLElement;
        copy.querySelectorAll('.sr-only').forEach((hidden) => hidden.remove());

        return (copy.textContent ?? '').replace(/\s+/g, ' ').trim();
    });
}

function escapeForRegExp(text: string): string {
    return text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

test("an unread notification's link and button are named after what they show", async ({
    page,
}) => {
    // Only reads the admin's notifications: other tests need them unread.
    await page.goto(`${company}/notifications`);
    const rows = page.getByTestId('unread-notification');
    await expect(rows.first()).toBeVisible();
    expect(await rows.count()).toBeGreaterThan(1);

    const buttonNames = new Set<string>();
    for (const row of await rows.all()) {
        const link = row.getByRole('link');
        const shown = await shownText(link);

        // Voice control users say what they see, so the spoken name starts with it.
        await expect(link).toHaveAccessibleName(
            new RegExp(`^${escapeForRegExp(shown)}.*unread`),
        );
        await expect(row.getByRole('button')).toHaveAccessibleName(
            `Mark as read: ${shown}`,
        );
        buttonNames.add(shown);
    }
    expect(buttonNames.size).toBe(await rows.count());
    await expectNoAccessibilityProblems(page);
});

test('marking notifications read keeps focus on the list', async ({
    browser,
    baseURL,
}) => {
    // As the manager, whose notifications no other test reads.
    await asManager(browser, baseURL, async (page) => {
        await page.goto(`${company}/notifications`);
        const unread = page.getByTestId('unread-notification');
        await expect(unread.nth(1)).toBeVisible();

        const first = unread.first();
        const firstLink = first.getByRole('link');
        const firstShown = await shownText(firstLink);
        await first.getByRole('button').focus();
        await page.keyboard.press('Enter');
        const markedLink = page
            .getByTestId('read-notification')
            .getByRole('link', { name: firstShown, exact: true });
        await expect(markedLink).toBeFocused();

        await page.getByRole('button', { name: 'Mark all as read' }).focus();
        await page.keyboard.press('Enter');
        await expect(unread).toHaveCount(0);
        await expect(
            page.getByRole('list', { name: 'Notifications' }),
        ).toBeFocused();
    });
});
