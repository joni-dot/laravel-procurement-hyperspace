import { expect, test } from '../support/test';
import {
    expectNoAccessibilityProblems,
    expectSoundPageStructure,
} from '../support/accessibility';

// The platform's pages have the app's structure too: one main heading, the menu as a landmark.

test('the companies page has one main heading and no accessibility problems', async ({
    page,
}) => {
    await page.goto('/platform/companies');
    await expect(
        page.getByRole('heading', { level: 1, name: 'Companies', exact: true }),
    ).toBeVisible();

    await expectSoundPageStructure(page);
    await expectNoAccessibilityProblems(page);
});
