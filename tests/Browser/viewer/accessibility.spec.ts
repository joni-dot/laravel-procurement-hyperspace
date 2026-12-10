import { company, dashboardProject } from '../support/test-data';
import { expect, test } from '../support/test';
import { expectNoAccessibilityProblems } from '../support/accessibility';

// The accessibility checker finds nothing on the pages a viewer uses most: text keeps WCAG AA contrast
// (red risk badges, overdue warnings, sidebar headings), and links are named after what they show.

test('Home, with an overdue action and red projects, has no accessibility problems', async ({
    page,
}) => {
    await page.goto(company);
    await expect(page.getByTestId('next-actions')).toBeVisible();

    await expectNoAccessibilityProblems(page);
});

test('the supplier list, with its risk badges, has no accessibility problems', async ({
    page,
}) => {
    await page.goto(`${company}/suppliers`);
    await expect(page.getByRole('row').nth(1)).toBeVisible();

    await expectNoAccessibilityProblems(page);
});

test('the project overview names each category count after what it shows', async ({
    page,
}) => {
    await page.goto(`${company}/projects/${dashboardProject.id}`);
    const red = page.getByTestId('count-red').first();
    await expect(red).toBeVisible();

    // A voice-control user says what they see ("click Red: 2"); the name starts with it.
    const shown = (await red.innerText()).trim();
    await expect(red).toHaveAccessibleName(
        new RegExp(`^${shown.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}`),
    );
    await expectNoAccessibilityProblems(page);
});

test('with a menu open, the page behind is not hidden from screen readers while it can take focus', async ({
    page,
}) => {
    await page.goto(`${company}/suppliers`);
    await page.getByRole('button', { name: 'Columns' }).click();
    await expect(page.getByRole('menu')).toBeVisible();

    await expectNoAccessibilityProblems(page);

    // The menu still closes with Escape and gives focus back to its button.
    await page.keyboard.press('Escape');
    await expect(page.getByRole('menu')).toBeHidden();
    await expect(page.getByRole('button', { name: 'Columns' })).toBeFocused();
});

test('the theme choice tells screen readers which theme is chosen', async ({
    page,
}) => {
    await page.goto('/settings/appearance');
    const choices = page.getByRole('group', { name: 'Theme' });
    await expect(
        choices.getByRole('button', { name: 'System' }),
    ).toHaveAttribute('aria-pressed', 'true');
    await expectNoAccessibilityProblems(page);

    await choices.getByRole('button', { name: 'Dark' }).click();
    await expect(choices.getByRole('button', { name: 'Dark' })).toHaveAttribute(
        'aria-pressed',
        'true',
    );
    await expect(
        choices.getByRole('button', { name: 'System' }),
    ).toHaveAttribute('aria-pressed', 'false');

    // Back to following the system, as the other tests expect.
    await choices.getByRole('button', { name: 'System' }).click();
    await expect(
        choices.getByRole('button', { name: 'System' }),
    ).toHaveAttribute('aria-pressed', 'true');
});
