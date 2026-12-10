import { devices } from '@playwright/test';
import type { Locator } from '@playwright/test';
import { company, projects, seededPackage } from '../support/test-data';
import { expect, test } from '../support/test';

// Safari's engine draws an empty date field as today's date, so on an iPhone it looked filled in.
const { defaultBrowserType: _browser, ...iPhone } = devices['iPhone 15'];
test.use({ browserName: 'webkit', ...iPhone });

/**
 * How many dark pixels (text) the field draws inside its border, read from a screenshot. A muted colour isn't
 * enough: Safari's grey "today" still reads as a date.
 */
async function inkInside(field: Locator): Promise<number> {
    const shot = (await field.screenshot()).toString('base64');
    // A blank page of its own, so the app's Content Security Policy doesn't refuse the picture.
    const reader = await field.page().context().newPage();

    try {
        return await reader.evaluate(async (png) => {
            const image = new Image();
            image.src = `data:image/png;base64,${png}`;
            await image.decode();
            const canvas = document.createElement('canvas');
            canvas.width = image.width;
            canvas.height = image.height;
            const context = canvas.getContext('2d')!;
            context.drawImage(image, 0, 0);
            // The border and the corners stay out.
            const inset = Math.ceil(image.height / 6);
            const { data } = context.getImageData(
                inset,
                inset,
                image.width - 2 * inset,
                image.height - 2 * inset,
            );
            let ink = 0;

            for (let i = 0; i < data.length; i += 4) {
                const lightness =
                    0.299 * data[i] + 0.587 * data[i + 1] + 0.114 * data[i + 2];

                if (lightness < 200) {
                    ink++;
                }
            }

            return ink;
        }, shot);
    } finally {
        await reader.close();
    }
}

test('an empty date field looks empty, and a filled one does not', async ({
    page,
}) => {
    await page.goto(
        `${company}/projects/${projects.packages.id}/packages/${seededPackage.id}/schedule/edit`,
    );
    const forecast = page.getByLabel('Forecast date of Order placed');
    await expect(forecast).toHaveValue('');

    // The colour is checked by class: WebKit only finishes the field's colour transition when it next paints.
    const muted = /(^|\s)text-muted-foreground(\s|$)/;
    await expect(forecast).toHaveClass(muted);

    // Not saved: the other tests expect the package's dates as seeded.
    await forecast.fill('2027-01-10');
    await expect(forecast).not.toHaveClass(muted);
    await forecast.blur();
    const filledInk = await inkInside(forecast);
    expect(filledInk).toBeGreaterThan(20);

    await forecast.fill('');
    await expect(forecast).toHaveClass(muted);

    // Empty and not being typed in, it shows no date at all: Safari's grey "today" still read as a date.
    await forecast.blur();
    await expect.poll(() => inkInside(forecast)).toBeLessThan(filledInk / 10);

    // Focused, it shows its parts to type into.
    await forecast.focus();
    await expect.poll(() => inkInside(forecast)).toBeGreaterThan(filledInk / 2);
    await expect(forecast).toHaveValue('');
});
