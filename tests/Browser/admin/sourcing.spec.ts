import type { Page } from '@playwright/test';
import { asManager } from '../support/manager';
import { company, sourcing } from '../support/test-data';
import { expect, test } from '../support/test';

async function openPackage(page: Page, title: string): Promise<void> {
    await page.goto(`${company}/projects`);
    await page
        .getByRole('link', { name: sourcing.project, exact: true })
        .click();
    await page.getByRole('link', { name: 'Packages', exact: true }).click();
    await page.getByRole('link', { name: title }).click();
    await expect(page.getByRole('heading', { name: title })).toBeVisible();
}

test('the manager adds suppliers to a package, chooses one and finds the package on its page', async ({
    browser,
    baseURL,
}) => {
    await asManager(browser, baseURL, async (page) => {
        await openPackage(page, sourcing.openPackage);
        const section = page.getByRole('region', { name: 'Suppliers' });
        await expect(section).toContainText(
            'No suppliers have been asked for a quote yet.',
        );

        // Archived and blocked suppliers can't be added, so the search leaves them out.
        const search = section.getByLabel('Add supplier');
        await search.fill('Sourcing Blocked');
        await expect(section).toContainText('No supplier matches.');

        // Hold the first add, so the next search is typed while it saves.
        let letAddThrough = () => {};
        const addHeld = new Promise<void>((resolve) => {
            letAddThrough = resolve;
        });
        await page.route('**/packages/*/suppliers', async (route) => {
            if (route.request().method() === 'POST') {
                await addHeld;
            }

            await route.fallback();
        });

        await search.fill(sourcing.offerSupplier);
        await section
            .getByRole('button', { name: `Add ${sourcing.offerSupplier}` })
            .click();
        // Typed while that add saves: kept, and searched once the add is done.
        await search.fill(sourcing.spareSupplier);
        letAddThrough();
        await expect(
            section.getByRole('link', {
                name: sourcing.offerSupplier,
                exact: true,
            }),
        ).toBeVisible();
        await expect(search).toHaveValue(sourcing.spareSupplier);

        await section
            .getByRole('button', { name: `Add ${sourcing.spareSupplier}` })
            .click();
        await expect(
            section.getByRole('link', {
                name: sourcing.spareSupplier,
                exact: true,
            }),
        ).toBeVisible();
        await expect(search).toHaveValue('');
        await expect(search).toBeFocused();

        await section
            .getByLabel(`Quote status of ${sourcing.offerSupplier}`)
            .selectOption({ label: 'Chosen' });
        await expect(section.getByTestId('chosen-badge')).toHaveCount(1);
        const offerRow = section.getByRole('row', {
            name: new RegExp(sourcing.offerSupplier),
        });
        await expect(offerRow.getByTestId('chosen-badge')).toBeVisible();

        await section
            .getByRole('button', {
                name: `Edit the note about ${sourcing.offerSupplier}`,
            })
            .click();
        await section
            .getByRole('textbox', {
                name: `Note about ${sourcing.offerSupplier}`,
            })
            .fill('Best price and delivery');
        await section.getByRole('button', { name: 'Save note' }).click();
        await expect(offerRow).toContainText('Best price and delivery');

        await section
            .getByRole('button', { name: `Remove ${sourcing.spareSupplier}` })
            .click();
        await page
            .getByRole('dialog')
            .getByRole('button', { name: 'Remove' })
            .click();
        await expect(
            section.getByRole('link', { name: sourcing.spareSupplier }),
        ).toHaveCount(0);

        await section
            .getByRole('link', { name: sourcing.offerSupplier, exact: true })
            .click();
        const packages = page.getByRole('region', {
            name: 'Project packages',
        });
        const packageRow = packages.getByRole('row', {
            name: new RegExp(sourcing.openPackage),
        });
        await expect(packageRow).toContainText(sourcing.project);
        await expect(packageRow).toContainText('Chosen');

        await packageRow
            .getByRole('link', { name: sourcing.openPackage })
            .click();
        await expect(
            page.getByRole('heading', { name: sourcing.openPackage }),
        ).toBeVisible();
    });
});

test('the number of matching suppliers is read out when a search answers', async ({
    page,
}) => {
    await openPackage(page, sourcing.blockedPackage);
    const section = page.getByRole('region', { name: 'Suppliers' });
    const search = section.getByLabel('Add supplier');
    const announcement = section.getByTestId('matches-announcement');
    await expect(announcement).toHaveRole('status');

    await expect(announcement).toHaveText('');
    await search.fill(sourcing.offerSupplier);
    await expect(announcement).toHaveText('1 matching supplier shown.');
    await search.fill('Sourcing Blocked');
    await expect(announcement).toHaveText('No supplier matches.');
});

test.describe('at 1024 pixels wide with the sidebar open', () => {
    test.use({ viewport: { width: 1024, height: 768 } });

    test('the suppliers table fits without scrolling sideways, and the quote status shows its whole text', async ({
        page,
    }) => {
        await openPackage(page, sourcing.blockedPackage);
        await expect(
            page.locator('[data-slot="sidebar"][data-state="expanded"]'),
        ).toBeVisible();
        const section = page.getByRole('region', { name: 'Suppliers' });
        const table = section.getByRole('table');
        await expect(table).toBeVisible();

        const scroller = table.locator('xpath=..');
        const overflow = await scroller.evaluate(
            (element) => element.scrollWidth - element.clientWidth,
        );
        expect(overflow).toBeLessThanOrEqual(0);

        // The select is wide enough for "Asked for a quote" between its padding, which holds the arrow.
        const status = section.getByLabel(
            `Quote status of ${sourcing.askedSupplier}`,
        );
        await expect(status).toHaveValue('asked');
        const room = await status.evaluate((select: HTMLSelectElement) => {
            const style = getComputedStyle(select);
            const context = document.createElement('canvas').getContext('2d')!;
            context.font = `${style.fontWeight} ${style.fontSize} ${style.fontFamily}`;

            return (
                select.clientWidth -
                parseFloat(style.paddingLeft) -
                parseFloat(style.paddingRight) -
                context.measureText(select.selectedOptions[0].text).width
            );
        });
        expect(room).toBeGreaterThanOrEqual(0);

        // A note being typed keeps the table within the page, in a box wide enough to read what is typed.
        // Typed but not saved, so the other tests find the note as seeded.
        await section
            .getByRole('button', {
                name: `Edit the note about ${sourcing.askedSupplier}`,
            })
            .click();
        const note = section.getByRole('textbox', {
            name: `Note about ${sourcing.askedSupplier}`,
        });
        await note.fill(`${'x'.repeat(100)} and some ordinary words`);
        expect((await note.boundingBox())!.width).toBeGreaterThanOrEqual(160);
        expect(
            await scroller.evaluate(
                (element) => element.scrollWidth - element.clientWidth,
            ),
        ).toBeLessThanOrEqual(0);
        await note.press('Escape');
    });
});

test.describe('at 1280 pixels wide', () => {
    test.use({ viewport: { width: 1280, height: 720 } });

    test('the quote status shows its whole text, and a long note being typed keeps the table its width', async ({
        page,
    }) => {
        await openPackage(page, sourcing.blockedPackage);
        const section = page.getByRole('region', { name: 'Suppliers' });

        // Room for the longest status between the select's padding, which holds the arrow. The status is made
        // longer first: another browser's font, or another language, makes it wider than here.
        const status = section.getByLabel(
            `Quote status of ${sourcing.askedSupplier}`,
        );
        await expect(status).toHaveValue('asked');
        const room = await status.evaluate((select: HTMLSelectElement) => {
            select.selectedOptions[0].text += ' – a longer text';
            const style = getComputedStyle(select);
            const context = document.createElement('canvas').getContext('2d')!;
            context.font = `${style.fontWeight} ${style.fontSize} ${style.fontFamily}`;
            const widest = Math.max(
                ...Array.from(select.options).map(
                    (option) => context.measureText(option.text).width,
                ),
            );

            return (
                select.clientWidth -
                parseFloat(style.paddingLeft) -
                parseFloat(style.paddingRight) -
                widest
            );
        });
        expect(room).toBeGreaterThanOrEqual(0);

        // Typed but not saved, so the other tests find the note as seeded.
        await section
            .getByRole('button', {
                name: `Edit the note about ${sourcing.askedSupplier}`,
            })
            .click();
        const note = section.getByRole('textbox', {
            name: `Note about ${sourcing.askedSupplier}`,
        });
        await expect(note).toBeFocused();
        const table = section.getByRole('table');
        const widthBefore = (await table.boundingBox())!.width;
        await note.fill('x'.repeat(400));
        expect((await table.boundingBox())!.width).toBe(widthBefore);
        await note.press('Escape');
    });
});
