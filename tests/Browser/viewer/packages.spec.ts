import { company, projects, seededPackage } from '../support/test-data';
import { expect, test } from '../support/test';

const { id } = projects.packages;

test('a viewer can look at packages but not add or edit them', async ({
    page,
}) => {
    await page.goto(`${company}/projects/${id}`);
    await page.getByRole('link', { name: 'Packages', exact: true }).click();

    await expect(
        page.getByRole('link', { name: seededPackage.title }),
    ).toBeVisible();
    await expect(page.getByLabel('Title of the new package')).toHaveCount(0);
    await expect(
        page.getByRole('link', { name: `Edit ${seededPackage.number}` }),
    ).toHaveCount(0);
    await expect(
        page.getByRole('columnheader', { name: 'Float', exact: true }),
    ).toBeVisible();

    await page.getByRole('link', { name: seededPackage.title }).click();
    await expect(
        page.getByRole('heading', { name: seededPackage.title }),
    ).toBeVisible();
    await expect(page.getByRole('link', { name: 'Edit package' })).toHaveCount(
        0,
    );
});

test('a viewer gets no empty actions column in the package list', async ({
    page,
}) => {
    await page.goto(`${company}/projects/${id}/packages`);

    await expect(
        page.getByRole('link', { name: seededPackage.title }),
    ).toBeVisible();
    await expect(
        page.getByRole('columnheader', { name: 'Actions' }),
    ).toHaveCount(0);
});

test(`a package's edit page is forbidden for a viewer of its project`, async ({
    page,
}) => {
    const response = await page.request.get(
        `${company}/projects/${id}/packages/${seededPackage.id}/edit`,
    );

    expect(response.status()).toBe(403);
});

// A project the viewer isn't in is "not found", as if it didn't exist: "forbidden" would tell them it does.
test(`the packages of a project the viewer isn't in are not found`, async ({
    page,
}) => {
    const response = await page.request.get(
        `${company}/projects/${projects.hidden.id}/packages`,
    );

    expect(response.status()).toBe(404);
});
