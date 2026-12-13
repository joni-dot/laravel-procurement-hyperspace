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

test('"Skip to content" is the first thing the keyboard reaches and moves focus to the page, also after a page change', async ({
    page,
}) => {
    await page.goto(`${company}/suppliers`);
    const skipLink = page.getByRole('link', { name: 'Skip to content' });
    const content = page.getByTestId('page-content');
    // From the top of a drawn page: on a slow runner the first Tab came before the page was ready.
    await expect(
        page.getByRole('heading', { level: 1, name: 'Suppliers' }),
    ).toBeVisible();
    await page.evaluate(() =>
        (document.activeElement as HTMLElement | null)?.blur(),
    );

    await page.keyboard.press('Tab');
    await expect(skipLink).toBeFocused();
    // Shown while it has focus, not only read out.
    expect((await skipLink.boundingBox())?.width ?? 0).toBeGreaterThan(40);
    await page.keyboard.press('Enter');
    await expect(content).toBeFocused();
    await page.keyboard.press('Tab');
    expect(
        await content.evaluate((element) =>
            element.contains(document.activeElement),
        ),
    ).toBe(true);

    // The layout stays across page changes; the link takes the keyboard to the new page's content.
    await page
        .getByRole('navigation', { name: 'Main menu' })
        .getByRole('link', { name: 'Projects', exact: true })
        .click();
    await expect(
        page.getByRole('heading', { level: 1, name: 'Projects' }),
    ).toBeVisible();
    await skipLink.focus();
    await page.keyboard.press('Enter');
    await expect(content).toBeFocused();
    await expect(content.getByRole('heading', { level: 1 })).toHaveText(
        'Projects',
    );
    // The page's address keeps no #fragment, so Back goes to the previous page.
    expect(new URL(page.url()).hash).toBe('');
});

test('the sidebar is a named navigation landmark beside the one main landmark', async ({
    page,
}) => {
    await page.goto(company);

    const menu = page.getByRole('navigation', { name: 'Main menu' });
    await expect(
        menu.getByRole('link', { name: 'Suppliers', exact: true }),
    ).toBeVisible();
    await expect(page.getByRole('main')).toHaveCount(1);
    await expect(
        page.getByRole('main').getByRole('heading', { level: 1 }),
    ).toHaveText('Home');
});
