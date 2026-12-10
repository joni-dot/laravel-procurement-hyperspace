import { company } from '../support/test-data';
import { expect, test } from '../support/test';

test.use({ viewport: { width: 1280, height: 720 } });

test('with the sidebar collapsed to icons, a click on any icon opens its page', async ({
    page,
}) => {
    await page.goto(`${company}/suppliers`);
    await page.getByRole('button', { name: 'Toggle sidebar' }).click();
    await expect(page.locator('[data-state=collapsed]').first()).toBeVisible();

    // Home and Projects sit just above the next group's heading, which is hidden while collapsed.
    for (const [title, address] of [
        ['Home', `${company}$`],
        ['Projects', `${company}/projects$`],
        ['Suppliers', `${company}/suppliers$`],
    ]) {
        const icon = page
            .locator('[data-sidebar=menu-button]')
            .filter({ hasText: new RegExp(`^\\s*${title}\\s*$`) })
            .first();
        const box = await icon.boundingBox();
        expect(box).not.toBeNull();

        // A real click where a person aims: the middle of the icon.
        await page.mouse.click(
            box!.x + box!.width / 2,
            box!.y + box!.height / 2,
        );
        await expect(page).toHaveURL(new RegExp(address));
    }
});
