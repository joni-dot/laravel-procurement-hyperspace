import AxeBuilder from '@axe-core/playwright';
import type { Page } from '@playwright/test';
import { expect } from './test';

/**
 * The page's structure, which axe files under best practice rather than WCAG, so its WCAG tags leave these
 * out: a main heading, one main landmark, landmarks a screen reader user can jump between, and nothing
 * outside a landmark.
 */
export const pageStructureRules = [
    'page-has-heading-one',
    'landmark-one-main',
    'landmark-no-duplicate-main',
    'landmark-main-is-top-level',
    'landmark-banner-is-top-level',
    'landmark-contentinfo-is-top-level',
    'landmark-complementary-is-top-level',
    'landmark-no-duplicate-banner',
    'landmark-no-duplicate-contentinfo',
    'landmark-unique',
    'region',
];

// An open menu or popover is drawn at the end of the page, outside the landmarks, and reached from its button,
// which is inside one. The region rule doesn't know that; every other rule still checks it.
const OPEN_POPUP = '[data-reka-popper-content-wrapper';

function problemLines(
    results: Awaited<ReturnType<AxeBuilder['analyze']>>,
): string[] {
    return results.violations.flatMap((violation) =>
        violation.nodes
            .filter(
                (node) =>
                    violation.id !== 'region' ||
                    !node.target.join(' ').includes(OPEN_POPUP),
            )
            .map((node) => `${violation.id}: ${node.target.join(' ')}`),
    );
}

/**
 * Waits until nothing fades or moves any more. A new page fades in, and half-faded text measures as too
 * little contrast. Animations without an end, such as a spinner, are not waited for.
 */
async function waitForAnimations(page: Page): Promise<void> {
    await page.evaluate(async () => {
        const ending = document
            .getAnimations()
            .filter(
                (animation) =>
                    animation.effect?.getComputedTiming().endTime !== Infinity,
            );
        // One that is cancelled, because its element went away, is over too.
        await Promise.allSettled(ending.map((animation) => animation.finished));
    });
}

/**
 * What the accessibility checker (axe-core) finds against WCAG 2.1 AA and the page structure rules on the
 * page as it is now, as "rule: element" lines, so a failure names both.
 */
export async function accessibilityProblems(page: Page): Promise<string[]> {
    await waitForAnimations(page);
    const results = await new AxeBuilder({ page })
        // Rules switched on by name run besides those of the tags.
        .options({
            rules: Object.fromEntries(
                pageStructureRules.map((rule) => [rule, { enabled: true }]),
            ),
        })
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
        .analyze();

    return problemLines(results);
}

export async function expectNoAccessibilityProblems(page: Page): Promise<void> {
    expect(await accessibilityProblems(page)).toEqual([]);
}

/**
 * Only the structure rules, quick enough to check every page: exactly one main heading (axe asks for at
 * least one), and the landmarks.
 */
export async function expectSoundPageStructure(page: Page): Promise<void> {
    const mainHeading = page.locator('h1');
    await expect(mainHeading).toHaveCount(1);
    // Seen, not only read out: a screen-reader-only heading is a pixel high.
    expect((await mainHeading.boundingBox())?.height ?? 0).toBeGreaterThan(8);
    const results = await new AxeBuilder({ page })
        .withRules(pageStructureRules)
        .analyze();
    expect(problemLines(results)).toEqual([]);
}
