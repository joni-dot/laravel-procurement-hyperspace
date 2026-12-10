import AxeBuilder from '@axe-core/playwright';
import type { Page } from '@playwright/test';
import { expect } from './test';

/**
 * What the accessibility checker (axe-core) finds against WCAG 2.1 AA on the page as it is now, as
 * "rule: element" lines, so a failure names both.
 */
export async function accessibilityProblems(page: Page): Promise<string[]> {
    const results = await new AxeBuilder({ page })
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
        .analyze();

    return results.violations.flatMap((violation) =>
        violation.nodes.map(
            (node) => `${violation.id}: ${node.target.join(' ')}`,
        ),
    );
}

export async function expectNoAccessibilityProblems(page: Page): Promise<void> {
    expect(await accessibilityProblems(page)).toEqual([]);
}
