import { company, projects } from '../support/test-data';
import { expect, test } from '../support/test';

const { id } = projects.visible;

const pages = {
    [`${company}/projects`]: 'Projects',
    [`${company}/projects/${id}`]: projects.visible.name,
    [`${company}/projects/${id}/members`]: projects.visible.name,
    [`${company}/projects/${id}/numbering`]: projects.visible.name,
    [`${company}/projects/${id}/edit`]: projects.visible.name,
};

for (const [url, title] of Object.entries(pages)) {
    test(`${url} opens without browser errors`, async ({ page }) => {
        await page.goto(url);

        await expect(
            page.getByRole('heading', { name: title, exact: true }),
        ).toBeVisible();
    });
}

test('an admin creates a project and lands on its overview', async ({
    page,
}) => {
    await page.goto(`${company}/projects`);
    // An admin sees every project, not only their own, and the page says so.
    await expect(
        page.getByText(
            "Every project in this company, including those you aren't a member of",
        ),
    ).toBeVisible();

    await page.getByRole('button', { name: 'New project' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Name').fill('Browser Crane');
    await dialog.getByLabel('Project code').fill('BC3');
    await dialog
        .getByLabel('Project manager')
        .selectOption({ label: 'Browser Admin (admin@browser-test.example)' });
    await dialog.getByRole('button', { name: 'Create project' }).click();

    await expect(page.getByText('Project created.')).toBeVisible();
    await expect(
        page.getByRole('heading', { name: 'Browser Crane', exact: true }),
    ).toBeVisible();
    await expect(page.getByTestId('example-package-number')).toHaveText(
        'BC3-ABC-0001',
    );

    // With no packages yet, the number column is still wide enough for its heading and sort arrow.
    await page.getByRole('link', { name: 'Packages', exact: true }).click();
    const table = page.getByRole('table', { name: 'Packages' });
    await expect(table.getByText('No packages yet.')).toBeVisible();
    // How far the sort arrow reaches past the heading's own cell.
    const overflow = await table
        .getByRole('columnheader', { name: 'Number' })
        .evaluate(
            (heading) =>
                heading.querySelector('svg')!.getBoundingClientRect().right -
                heading.getBoundingClientRect().right,
        );
    expect(overflow).toBeLessThanOrEqual(0);
});

test('the numbering preview matches the numbers the server makes', async ({
    page,
}) => {
    await page.goto(`${company}/projects/${id}/numbering`);

    await page.getByRole('button', { name: 'Add category' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Code').fill('ELE');
    await dialog.getByLabel('Name').fill('Electrical');
    await dialog.getByRole('button', { name: 'Save' }).click();
    await expect(page.getByText('Category added.')).toBeVisible();

    await page.getByLabel('Prefix (optional)').fill('PKG');
    await page.getByLabel('Separator', { exact: true }).selectOption('slash');
    await expect(page.getByTestId('preview-package-number')).toContainText(
        'PKG/BP1/ELE/',
    );
    // A prefix the save would refuse doesn't change the preview either.
    for (const refused of ['PK-G', 'PKGPKGPKGPK', 'Pé']) {
        await page.getByLabel('Prefix (optional)').fill(refused);
        await expect(
            page.getByTestId('preview-package-number'),
        ).not.toContainText(refused);
    }
    await page.getByLabel('Prefix (optional)').fill('PKG');
    await page.getByLabel('Digits', { exact: true }).fill('3');
    await page.getByLabel('First number').fill('42');
    // A number the save would refuse doesn't change the preview: it shows the saved 4 digits.
    await page.getByLabel('Digits', { exact: true }).fill('3,5');
    await expect(page.getByTestId('preview-package-number')).toHaveText(
        'PKG/BP1/ELE/0042',
    );
    // The same for numbers out of the save's range (PackageNumberFormat's limits), at both ends.
    for (const refused of ['9', '0']) {
        await page.getByLabel('Digits', { exact: true }).fill(refused);
        await expect(page.getByTestId('preview-package-number')).toHaveText(
            'PKG/BP1/ELE/0042',
        );
    }
    // The save refuses the 9 the preview ignored.
    await page.getByLabel('Digits', { exact: true }).fill('9');
    await page.getByRole('button', { name: 'Save numbering' }).click();
    await expect(
        page.getByText('Digits must be a whole number from 1 to 8.'),
    ).toBeVisible();
    await page.getByLabel('Digits', { exact: true }).fill('8');
    await expect(page.getByTestId('preview-package-number')).toHaveText(
        'PKG/BP1/ELE/00000042',
    );
    await page.getByLabel('Sub-package digits').fill('5');
    await expect(page.getByTestId('preview-sub-package-number')).toHaveText(
        'PKG/BP1/ELE/00000042.01',
    );
    await page.getByLabel('First number').fill('1000000');
    await expect(page.getByTestId('preview-package-number')).toHaveText(
        'PKG/BP1/ELE/00000001',
    );
    await page.getByLabel('First number').fill('42');
    await page.getByLabel('Digits', { exact: true }).fill('3');
    await page.getByLabel('Sub-package separator').selectOption('hyphen');
    await page.getByLabel('Sub-package digits').fill('3');

    const preview = page.getByTestId('preview-package-number');
    const subPreview = page.getByTestId('preview-sub-package-number');
    await expect(preview).toHaveText('PKG/BP1/ELE/042');
    await expect(subPreview).toHaveText('PKG/BP1/ELE/042-001');

    await page.getByRole('button', { name: 'Save numbering' }).click();
    await expect(page.getByText('Numbering saved.')).toBeVisible();

    await page.getByRole('link', { name: 'Overview' }).click();
    await expect(page.getByTestId('example-package-number')).toHaveText(
        'PKG/BP1/ELE/042',
    );
    await expect(page.getByTestId('example-sub-package-number')).toHaveText(
        'PKG/BP1/ELE/042-001',
    );
});

test('an admin adds a member and changes their role', async ({ page }) => {
    await page.goto(`${company}/projects/${id}/members`);

    await page.getByRole('button', { name: 'Add member' }).click();
    const dialog = page.getByRole('dialog');
    await dialog
        .getByLabel('Person')
        .selectOption({ label: 'Browser Admin (admin@browser-test.example)' });
    await dialog.getByLabel('Role in this project').selectOption('buyer');
    await dialog.getByRole('button', { name: 'Add member' }).click();
    await expect(page.getByText('Member added.')).toBeVisible();

    const role = page.getByLabel('Role of Browser Admin');
    await expect(role).toHaveValue('buyer');
    await role.selectOption('package_owner');
    await expect(page.getByText('Role changed.')).toBeVisible();

    await page.reload();
    await expect(page.getByLabel('Role of Browser Admin')).toHaveValue(
        'package_owner',
    );
});

test('the only project manager cannot be demoted', async ({ page }) => {
    await page.goto(`${company}/projects/${id}/members`);

    await page.getByLabel('Role of Browser Manager').selectOption('viewer');

    await expect(
        page.getByText('A project needs at least one project manager.'),
    ).toBeVisible();
    await expect(page.getByLabel('Role of Browser Manager')).toHaveValue(
        'project_manager',
    );
});
