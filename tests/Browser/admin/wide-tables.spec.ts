import AxeBuilder from '@axe-core/playwright';
import type { Locator, Page } from '@playwright/test';
import { company, password, projects } from '../support/test-data';
import { createSupplier, expect, test } from '../support/test';

// Wide tables scroll sideways inside their box; the edge with more content fades out, and the box can be
// reached with the keyboard while it scrolls. Long text wraps inside its box.

const phone = { width: 393, height: 851 };

async function boxOf(locator: Locator) {
    const box = await locator.boundingBox();
    expect(box).not.toBeNull();

    return box!;
}

/** The fade at one edge of the scrolling box the region is in. */
function hint(region: Locator, edge: 'start' | 'end'): Locator {
    return region.locator(`xpath=../*[@data-scroll-hint="${edge}"]`);
}

async function scrollToEnd(scroller: Locator): Promise<void> {
    await scroller.evaluate((element) => {
        element.scrollLeft = element.scrollWidth;
    });
}

async function openApiClients(page: Page): Promise<void> {
    await page.goto(`${company}/admin/api-clients`);
    // The session may still remember the password from a test before.
    const confirmPassword = page.getByRole('heading', {
        name: 'Confirm password',
    });
    const apiClients = page.getByRole('heading', {
        name: 'API clients',
        exact: true,
    });
    await expect(confirmPassword.or(apiClients)).toBeVisible();
    if (await confirmPassword.isVisible()) {
        await page.getByRole('textbox', { name: 'Password' }).fill(password);
        await page.getByRole('button', { name: 'Confirm password' }).click();
        await expect(apiClients).toBeVisible();
    }
}

test.describe('on a phone', () => {
    test.use({ viewport: phone });

    test('a wide table shows that it scrolls until its end is reached', async ({
        page,
    }) => {
        await page.goto(`${company}/admin/users`);

        const region = page.getByRole('region', { name: 'Users' });
        await expect(region).toHaveAttribute('tabindex', '0');
        await expect(hint(region, 'start')).toHaveAttribute(
            'data-state',
            'hidden',
        );
        await expect(hint(region, 'end')).toHaveAttribute(
            'data-state',
            'shown',
        );

        // The keyboard scrolls it too.
        await region.focus();
        await expect(region).toBeFocused();
        await page.keyboard.press('ArrowRight');
        await expect
            .poll(() => region.evaluate((element) => element.scrollLeft))
            .toBeGreaterThan(0);
        await expect(hint(region, 'start')).toHaveAttribute(
            'data-state',
            'shown',
        );

        await scrollToEnd(region);
        await expect(hint(region, 'end')).toHaveAttribute(
            'data-state',
            'hidden',
        );
        // The row's actions menu is in view at the end.
        await expect(
            page.getByRole('button', { name: /^Actions for / }).first(),
        ).toBeInViewport();
    });

    test('the package page tables can be reached with the keyboard', async ({
        page,
    }) => {
        await page.goto(
            `${company}/projects/${projects.packages.id}/packages/1`,
        );
        await expect(
            page.getByRole('heading', { name: 'Milestones', exact: true }),
        ).toBeVisible();

        const results = await new AxeBuilder({ page })
            .withRules(['scrollable-region-focusable'])
            .analyze();
        expect(results.violations).toEqual([]);
        await expect(
            page.getByRole('region', { name: 'Milestone dates' }),
        ).toHaveAttribute('tabindex', '0');
    });

    test('the project tabs show that more tabs are to the side', async ({
        page,
    }) => {
        await page.goto(`${company}/projects/${projects.packages.id}/packages`);

        const tabs = page.getByRole('navigation', { name: 'Project' });
        const end = tabs.locator('[data-scroll-hint="end"]');
        await expect(end).toHaveAttribute('data-state', 'shown');

        await scrollToEnd(tabs.locator('[data-overflows]'));
        await expect(end).toHaveAttribute('data-state', 'hidden');
        await expect(
            tabs.getByRole('link', { name: 'History' }),
        ).toBeInViewport();
    });
});

test('on a laptop the supplier list keeps Risk and Status inside the table', async ({
    page,
}) => {
    const categories = [
        'Wide Tables Electrical installation and automation services',
        'Wide Tables Heavy mechanical engineering and steel structures',
    ];

    await page.goto(`${company}/admin/categories`);
    for (const name of categories) {
        await page.getByRole('button', { name: 'Add category' }).click();
        const dialog = page.getByRole('dialog');
        await dialog.getByLabel('Name').fill(name);
        await dialog.getByRole('button', { name: 'Save' }).click();
        await expect(dialog).toHaveCount(0);
    }

    const supplier = await createSupplier(
        page,
        'Wide Tables Supplier with a rather long name of its own',
    );
    await page.getByRole('link', { name: 'Edit' }).click();
    for (const name of categories) {
        await page.getByLabel(name).check();
    }
    await page.getByRole('button', { name: 'Save changes' }).click();
    await expect(page.getByRole('heading', { name: supplier })).toBeVisible();

    await page.goto(
        `${company}/suppliers?search=${encodeURIComponent(supplier)}`,
    );
    await expect(page.getByRole('link', { name: supplier })).toBeVisible();

    const table = page.getByRole('table', { name: 'Suppliers' });
    const tableBox = await boxOf(table.locator('xpath=../..'));
    const status = await boxOf(
        table.getByRole('columnheader', { name: 'Status' }),
    );
    const risk = await boxOf(table.getByRole('columnheader', { name: 'Risk' }));

    expect(risk.x + risk.width).toBeLessThanOrEqual(
        tableBox.x + tableBox.width,
    );
    expect(status.x + status.width).toBeLessThanOrEqual(
        tableBox.x + tableBox.width,
    );
    // Nothing to scroll, so nothing hints at it.
    await expect(page.getByRole('region', { name: 'Suppliers' })).toHaveCount(
        0,
    );
});

test('a long word in the notes wraps inside the details card', async ({
    page,
}) => {
    const notes = `https://example.com/${'very-long-path-'.repeat(20)}end ${'x'.repeat(400)}`;

    const supplier = await createSupplier(page, 'Long Notes Supplier');
    await page.getByRole('link', { name: 'Edit' }).click();
    await page.getByLabel('Notes').fill(notes);
    await page.getByRole('button', { name: 'Save changes' }).click();
    await expect(page.getByRole('heading', { name: supplier })).toBeVisible();

    // The paragraph's box stays in the card even when its text runs out, so measure the text itself.
    const text = page.getByText(notes);
    const card = page.locator('dl').filter({ has: text });
    const textRight = await text.evaluate((element) => {
        const range = document.createRange();
        range.selectNodeContents(element);

        return range.getBoundingClientRect().right;
    });
    const cardBox = await boxOf(card);

    expect(textRight).toBeLessThanOrEqual(cardBox.x + cardBox.width);
});

test('a long API client name keeps clear of its buttons', async ({ page }) => {
    const name = `LongClientName${'x'.repeat(86)}`;

    await openApiClients(page);
    await page.getByRole('button', { name: 'Add API client' }).click();
    const form = page.getByRole('dialog');
    await form.getByLabel('Name').fill(name);
    await form.getByLabel('Read suppliers').check();
    await form.getByLabel('Responsible person').selectOption({ index: 1 });
    await form.getByRole('button', { name: 'Save' }).click();

    // The dialog that shows the secret stays inside the window, its title wrapped.
    const credentials = page.getByRole('dialog', {
        name: `Credentials for ${name}`,
    });
    const credentialsBox = await boxOf(credentials);
    const secretBox = await boxOf(
        credentials.getByRole('textbox', { name: 'Client secret' }),
    );
    expect(secretBox.x + secretBox.width).toBeLessThanOrEqual(
        credentialsBox.x + credentialsBox.width,
    );
    const done = credentials.getByRole('button', { name: 'Done' });
    await expect(done).toBeInViewport();
    await done.click();

    const nameBox = await boxOf(page.getByText(name, { exact: true }));
    const editBox = await boxOf(
        page.getByRole('button', { name: `Edit ${name}` }),
    );

    expect(nameBox.x + nameBox.width).toBeLessThanOrEqual(editBox.x);
});

test('the package list has an actions column for someone who can add packages', async ({
    page,
}) => {
    await page.goto(`${company}/projects/${projects.packages.id}/packages`);

    await expect(
        page.getByRole('columnheader', { name: 'Actions' }),
    ).toHaveCount(1);
});
