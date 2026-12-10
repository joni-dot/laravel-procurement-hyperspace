import type { Page } from '@playwright/test';
import { company, projects } from '../support/test-data';
import { expect, test } from '../support/test';

const { id } = projects.milestones;

function names(page: Page) {
    return page.getByTestId('milestone-name');
}

function row(page: Page, name: string) {
    return page
        .getByRole('row')
        .filter({ has: page.getByText(name, { exact: true }) });
}

test('an admin edits the milestone list of a project', async ({ page }) => {
    await page.goto(`${company}/projects/${id}`);
    await page.getByRole('link', { name: 'Milestones' }).click();

    await expect(
        page.getByRole('heading', {
            name: projects.milestones.name,
            exact: true,
        }),
    ).toBeVisible();
    await expect(names(page)).toHaveText([
        'Specification ready',
        'Request for quotation sent',
        'Offers received',
        'Order placed',
        'Delivered from supplier',
        'Required on site',
        'Installed / commissioned',
    ]);
    await expect(row(page, 'Required on site')).toContainText('Need date');
    await expect(
        page.getByRole('button', { name: 'Move Specification ready up' }),
    ).toBeDisabled();
    await expect(
        page.getByRole('button', {
            name: 'Move Installed / commissioned down',
        }),
    ).toBeDisabled();

    // Add: new milestones go to the end, and the form is ready for the next one.
    const newName = page.getByLabel('Name of the new milestone');
    await newName.fill('Factory acceptance test');
    await page.getByRole('button', { name: 'Add milestone' }).click();
    await expect(
        page.getByText('Milestone "Factory acceptance test" added.'),
    ).toBeVisible();
    await expect(names(page).last()).toHaveText('Factory acceptance test');
    await expect(newName).toHaveValue('');

    // A name already in the list, whatever its case, is refused.
    await newName.fill('order PLACED');
    await page.getByRole('button', { name: 'Add milestone' }).click();
    await expect(
        page.getByText('The name has already been taken.'),
    ).toBeVisible();
    await newName.fill('');

    // Rename
    await page
        .getByRole('button', { name: 'Rename Factory acceptance test' })
        .click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Name').fill('Site acceptance test');
    await dialog.getByRole('button', { name: 'Save' }).click();
    await expect(page.getByText('Milestone saved.')).toBeVisible();
    await expect(names(page).last()).toHaveText('Site acceptance test');

    // Move up, past the last default milestone.
    await page
        .getByRole('button', { name: 'Move Site acceptance test up' })
        .click();
    await expect(names(page).nth(6)).toHaveText('Site acceptance test');
    await expect(names(page).last()).toHaveText('Installed / commissioned');
    await expect(
        page.getByRole('button', {
            name: 'Move Installed / commissioned down',
        }),
    ).toBeDisabled();

    // Move the need date to another milestone.
    await expect(
        page.getByRole('button', { name: 'Remove Required on site' }),
    ).toBeDisabled();
    await page
        .getByRole('button', {
            name: 'Make Delivered from supplier the need date',
        })
        .click();
    await expect(
        page.getByText('Delivered from supplier is now the need date.'),
    ).toBeVisible();
    await expect(row(page, 'Delivered from supplier')).toContainText(
        'Need date',
    );
    await expect(row(page, 'Required on site')).not.toContainText('Need date');
    await expect(
        page.getByRole('button', { name: 'Remove Delivered from supplier' }),
    ).toBeDisabled();

    // Remove, after confirming.
    await page.getByRole('button', { name: 'Remove Required on site' }).click();
    const confirmation = page.getByRole('dialog');
    await expect(
        confirmation.getByText('Remove the milestone Required on site?'),
    ).toBeVisible();
    await expect(
        confirmation.getByText(
            'No package has dates or a lead time for this milestone yet.',
        ),
    ).toBeVisible();
    await confirmation
        .getByRole('button', { name: 'Remove', exact: true })
        .click();
    await expect(page.getByText('Milestone removed.')).toBeVisible();
    await expect(names(page)).toHaveCount(7);
    await expect(
        page.getByText('Required on site', { exact: true }),
    ).toHaveCount(0);
});

test('names typed while earlier ones are saving are each added, in the order typed', async ({
    page,
}) => {
    // A project of its own, so the seeded milestone list stays as the test above expects it.
    await page.goto(`${company}/projects`);
    await page.getByRole('button', { name: 'New project' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Name').fill('Milestone Queue Project');
    await dialog.getByLabel('Project code').fill('MQ1');
    await dialog
        .getByLabel('Project manager')
        .selectOption({ label: 'Browser Admin (admin@browser-test.example)' });
    await dialog.getByRole('button', { name: 'Create project' }).click();
    await expect(page.getByText('Project created.')).toBeVisible();
    await page.getByRole('link', { name: 'Milestones' }).click();

    // Hold the first save until the next name is typed, so the two always overlap.
    let release = () => {};
    const held = new Promise<void>((resolve) => {
        release = resolve;
    });
    const sent: string[] = [];
    await page.route('**/milestones', async (route) => {
        if (route.request().method() === 'POST') {
            sent.push(
                (route.request().postDataJSON() as { name: string }).name,
            );
            await held;
        }

        await route.fallback();
    });

    const name = page.getByLabel('Name of the new milestone');
    await name.pressSequentially('Factory test');
    await name.press('Enter');
    await expect(name).toHaveValue('');
    await name.pressSequentially('Site test');
    await name.press('Enter');
    await expect(name).toHaveValue('');
    release();

    await expect(names(page)).toContainText(['Factory test', 'Site test']);
    expect(sent).toEqual(['Factory test', 'Site test']);
    await expect(name).toBeFocused();

    // Confirmed next to the box, not by toasts in the corner, which covered the rows just added.
    // The newest one, named, so it can't be read as being about a name refused in the box above it.
    await expect(page.getByTestId('add-queue-added')).toHaveText(
        'Milestone "Site test" added.',
    );
    await expect(
        page
            .getByRole('region', { name: /Notifications/ })
            .getByRole('listitem'),
    ).toHaveCount(0);
    const remove = page.getByRole('button', { name: 'Remove Site test' });
    await remove.scrollIntoViewIfNeeded();
    expect(
        await remove.evaluate((button) => {
            const box = button.getBoundingClientRect();

            return button.contains(
                document.elementFromPoint(
                    box.x + box.width / 2,
                    box.y + box.height / 2,
                ),
            );
        }),
    ).toBe(true);

    // A refused name comes back to the box to be corrected, and doesn't hold up the next one.
    await name.fill('Factory test');
    await name.press('Enter');
    await expect(
        page.getByText('The name has already been taken.'),
    ).toBeVisible();
    await expect(name).toHaveValue('Factory test');
    // Read out with the box, for someone who can't see the message.
    await expect(name).toHaveAccessibleDescription(
        'The name has already been taken.',
    );
    await name.fill('Handover');
    await name.press('Enter');
    await expect(names(page)).toContainText([
        'Factory test',
        'Site test',
        'Handover',
    ]);
    await expect(name).toHaveValue('');
});
