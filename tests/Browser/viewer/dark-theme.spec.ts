import AxeBuilder from '@axe-core/playwright';
import { company } from '../support/test-data';
import { expect, test } from '../support/test';

// Appearance follows the system until a person chooses one, so the browser's dark preference is enough.
test.use({ colorScheme: 'dark' });

/** WCAG's contrast ratio of two computed "rgb(...)" colours. */
function contrastRatio(first: string, second: string): number {
    const luminance = (colour: string) => {
        const [red, green, blue] = (colour.match(/[\d.]+/g) ?? [])
            .slice(0, 3)
            .map((channel) => {
                const value = Number(channel) / 255;

                return value <= 0.03928
                    ? value / 12.92
                    : ((value + 0.055) / 1.055) ** 2.4;
            });

        return 0.2126 * red + 0.7152 * green + 0.0722 * blue;
    };
    const [lighter, darker] = [luminance(first), luminance(second)].sort(
        (a, b) => b - a,
    );

    return (lighter + 0.05) / (darker + 0.05);
}

test('in the dark theme the company letter in the switcher is readable', async ({
    page,
}) => {
    await page.goto(company);
    await expect(page.locator('html')).toHaveClass(/dark/);

    const switcher = page.getByRole('button', { name: /switch company/ });
    const square = switcher.locator('[aria-hidden="true"]').first();
    await expect(square).toHaveText('B');

    const { color, background } = await square.evaluate((element) => {
        const style = getComputedStyle(element);

        return { color: style.color, background: style.backgroundColor };
    });
    // WCAG AA for normal text.
    expect(contrastRatio(color, background)).toBeGreaterThanOrEqual(4.5);

    // The company name next to it, on the sidebar's own background.
    const nameColour = await switcher
        .getByText('Browser Test', { exact: false })
        .first()
        .evaluate((element) => getComputedStyle(element).color);
    const sidebarBackground = await page
        .locator('[data-sidebar="sidebar"]')
        .first()
        .evaluate((element) => getComputedStyle(element).backgroundColor);
    expect(contrastRatio(nameColour, sidebarBackground)).toBeGreaterThanOrEqual(
        4.5,
    );

    // The rest of the sidebar's top and the open switcher, as an accessibility checker sees them.
    await switcher.click();
    await expect(
        page.getByRole('menuitem', { name: 'Account settings' }),
    ).toBeVisible();
    const results = await new AxeBuilder({ page })
        .include('[data-sidebar="header"]')
        .include('[role="menu"]')
        .withRules(['color-contrast'])
        .analyze();
    expect(results.violations.flatMap((violation) => violation.nodes)).toEqual(
        [],
    );
});
