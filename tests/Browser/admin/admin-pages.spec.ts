import { company, password } from '../support/test-data';
import { expect, test } from '../support/test';

const pages = {
    '/admin/users': 'Users',
    '/admin/audit-log': 'Audit log',
    '/admin/categories': 'Categories',
    '/admin/certificate-types': 'Certificate types',
    '/admin/contract-types': 'Contract types',
    '/admin/rating-criteria': 'Rating criteria',
    '/admin/settings': 'Supplier settings',
    '/admin/risk-warnings': 'Project risk warnings',
};

for (const [url, title] of Object.entries(pages)) {
    test(`${url} opens without browser errors`, async ({ page }) => {
        await page.goto(`${company}${url}`);

        await expect(
            page.getByRole('heading', { name: title, exact: true }),
        ).toBeVisible();
    });
}

test('an admin can change the project risk warning defaults', async ({
    page,
}) => {
    await page.goto(`${company}/admin/risk-warnings`);

    await page.getByLabel('Amber below').fill('21');
    await page.getByLabel('Red below').fill('3');
    await page.getByRole('button', { name: 'Save' }).click();
    await expect(page.getByText('Settings saved.')).toBeVisible();

    await page.reload();
    await expect(page.getByLabel('Amber below')).toHaveValue('21');
    await expect(page.getByLabel('Red below')).toHaveValue('3');
});

test('an admin can add a category', async ({ page }) => {
    await page.goto(`${company}/admin/categories`);

    await page.getByRole('button', { name: 'Add category' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Name').fill('Browser Test Category');
    await dialog.getByRole('button', { name: 'Save' }).click();

    await expect(dialog).toHaveCount(0);
    await expect(page.getByText('Browser Test Category')).toBeVisible();
});

test('an admin can add an API client, see its secret once and revoke it', async ({
    page,
}) => {
    await page.goto(`${company}/admin/api-clients`);
    await expect(
        page.getByRole('heading', { name: 'Confirm password' }),
    ).toBeVisible();
    await page.getByRole('textbox', { name: 'Password' }).fill(password);
    await page.getByRole('button', { name: 'Confirm password' }).click();
    await expect(
        page.getByRole('heading', { name: 'API clients', exact: true }),
    ).toBeVisible();

    await page.getByRole('button', { name: 'Add API client' }).click();
    const form = page.getByRole('dialog');
    await form.getByLabel('Name').fill('Browser Test Integration');
    // Reading contracts and reading or writing spend give restricted data, and the dialog says so before they are ticked.
    await expect(
        form.getByText(
            'Restricted data: in the app, only buyers and admins see it.',
        ),
    ).toHaveCount(3);
    // Changing suppliers needs reading them: the two are ticked and unticked together.
    await expect(form.getByText('Needs Read suppliers.')).toBeVisible();
    await form.getByLabel('Write suppliers').check();
    await expect(form.getByLabel('Read suppliers')).toBeChecked();
    await form.getByLabel('Read suppliers').uncheck();
    await expect(form.getByLabel('Write suppliers')).not.toBeChecked();
    await form.getByLabel('Read suppliers').check();
    await expect(form.getByLabel('Write suppliers')).not.toBeChecked();
    for (const [write, read] of [
        ['Write certificates', 'Read certificates'],
        ['Write spend', 'Read spend'],
    ]) {
        await expect(form.getByText(`Needs ${read}.`)).toBeVisible();
        await form.getByLabel(write).check();
        await expect(form.getByLabel(read)).toBeChecked();
        await form.getByLabel(read).uncheck();
        await expect(form.getByLabel(write)).not.toBeChecked();
    }
    await form.getByLabel('Responsible person').selectOption({ index: 1 });
    await form.getByRole('button', { name: 'Save' }).click();

    const credentials = page.getByRole('dialog', {
        name: 'Credentials for Browser Test Integration',
    });
    await expect(
        credentials.getByRole('textbox', { name: 'Client secret' }),
    ).toHaveValue(/^[A-Za-z0-9]{40}$/);
    await credentials
        .getByRole('button', { name: 'Copy Client secret' })
        .click();
    await credentials.getByRole('button', { name: 'Done' }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);

    await page.reload();
    await expect(page.getByText('Browser Test Integration')).toBeVisible();
    await expect(page.getByRole('dialog')).toHaveCount(0);

    await page
        .getByRole('button', { name: 'Revoke Browser Test Integration' })
        .click();
    await page
        .getByRole('dialog')
        .getByRole('button', { name: 'Revoke' })
        .click();
    await expect(page.getByText('Revoked', { exact: true })).toBeVisible();
    await expect(
        page.getByRole('button', { name: 'Revoke Browser Test Integration' }),
    ).toHaveCount(0);
});

test('an admin picks the projects an API client may read', async ({ page }) => {
    await page.goto(`${company}/admin/api-clients`);
    // The session may still remember the password from the test before.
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

    await page.getByRole('button', { name: 'Add API client' }).click();
    const form = page.getByRole('dialog');
    await form.getByLabel('Name').fill('Browser Projects Integration');
    await expect(form.getByRole('group', { name: 'Projects' })).toHaveCount(0);
    // Changing packages needs reading them, so ticking it opens the list of projects too.
    await form.getByLabel('Write projects').check();
    await expect(form.getByLabel('Read projects')).toBeChecked();
    await form.getByLabel('Responsible person').selectOption({ index: 1 });

    // Ticked with nothing picked is refused.
    await form.getByRole('button', { name: 'Save' }).click();
    await expect(form.getByText('Pick at least one.')).toBeVisible();

    const projects = form.getByRole('group', { name: 'Projects' });
    await projects
        .getByRole('searchbox', { name: 'Search' })
        .fill('browser project');
    await expect(projects.getByRole('checkbox')).toHaveCount(1);
    await projects.getByLabel('BP1 Browser Project').check();
    await expect(projects.getByText('1 picked')).toBeVisible();
    await form.getByRole('button', { name: 'Save' }).click();

    const credentials = page.getByRole('dialog', {
        name: 'Credentials for Browser Projects Integration',
    });
    await credentials.getByRole('button', { name: 'Done' }).click();

    const row = page
        .getByRole('listitem')
        .filter({ hasText: 'Browser Projects Integration' });
    await expect(row.getByText('Read projects (1 picked)')).toBeVisible();

    await page
        .getByRole('button', { name: 'Edit Browser Projects Integration' })
        .click();
    const edit = page.getByRole('dialog');
    await expect(edit.getByLabel('Read projects')).toBeChecked();
    await expect(edit.getByLabel('BP1 Browser Project')).toBeChecked();
    await edit.getByRole('button', { name: 'Cancel' }).click();

    await page
        .getByRole('button', { name: 'Revoke Browser Projects Integration' })
        .click();
    await page
        .getByRole('dialog')
        .getByRole('button', { name: 'Revoke' })
        .click();
    await expect(
        page.getByRole('button', {
            name: 'Revoke Browser Projects Integration',
        }),
    ).toHaveCount(0);
});

test('a rating weight the save would refuse is not counted in the shares', async ({
    page,
}) => {
    await page.goto(`${company}/admin/rating-criteria`);
    const weight = page.getByLabel('Weight of Quality');
    const row = page.getByRole('listitem').filter({ has: weight });

    // Weights are whole numbers; 2.5 and -5 are refused when saved, so they don't count here either.
    for (const typed of ['2.5', '-5']) {
        await weight.fill(typed);
        await expect(row).toContainText('Does not count');
    }

    // A leading zero is saved without it, so 060 counts like 60.
    await weight.fill('060');
    await expect(row).not.toContainText('Does not count');
    await expect(row).toContainText('% of the score');
});
