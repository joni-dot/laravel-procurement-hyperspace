import { devices } from '@playwright/test';
import type { Locator } from '@playwright/test';
import { company, projects } from '../support/test-data';
import { expect, test } from '../support/test';

// On a phone the project's tabs scroll sideways; the last ones start out of view.
test.use({ ...devices['Pixel 7'] });

/** Whether the whole tab lies inside the visible part of the tab row. */
async function isInView(tab: Locator): Promise<boolean> {
    return tab.evaluate((element) => {
        const row = element.closest('[data-slot=horizontal-scroll]')!;
        const box = row.getBoundingClientRect();
        const { left, right } = element.getBoundingClientRect();

        // A pixel to spare for rounding.
        return left >= box.left - 1 && right <= box.right + 1;
    });
}

test('on a phone the current project tab is in view, also when it sits far to the right', async ({
    page,
}) => {
    const project = `${company}/projects/${projects.visible.id}`;
    const tabs = page.getByRole('navigation', { name: 'Project' });

    await page.goto(`${project}/history`);
    const history = tabs.getByRole('link', { name: 'History' });
    await expect(history).toHaveAttribute('aria-current', 'page');
    await expect.poll(() => isInView(history)).toBe(true);

    // Chosen in the row: the next page draws the row with the chosen tab in view.
    await tabs.getByRole('link', { name: 'Overview' }).click();
    await expect(page).toHaveURL(new RegExp(`${project}$`));
    const settings = tabs.getByRole('link', { name: 'Project settings' });
    await expect.poll(() => isInView(settings)).toBe(false);
    await settings.scrollIntoViewIfNeeded();
    await settings.click();
    await expect(page).toHaveURL(new RegExp(`${project}/edit$`));
    await expect(settings).toHaveAttribute('aria-current', 'page');
    await expect.poll(() => isInView(settings)).toBe(true);
});
