/// <reference types="node" />

// Helpers for QA scripts run with bin/agents/qa-app. A QA tester explores the app the way a person
// would; these only take care of signing in, screenshots, the accessibility check and emails.
import { mkdirSync } from 'node:fs';

import AxeBuilder from '@axe-core/playwright';
import {
    chromium,
    devices,
    firefox,
    selectors,
    webkit,
} from '@playwright/test';
import type { Browser, BrowserContextOptions, Page } from '@playwright/test';

import {
    manager,
    password,
    platformAdmin,
    users,
} from '../../Browser/support/test-data.ts';
import { twoFactorCode } from '../../Browser/support/totp.ts';

export * from '../../Browser/support/test-data.ts';

export const baseURL = 'http://localhost:8001';

// The same test ids as the browser tests (playwright.config.ts), so getByTestId works here too.
selectors.setTestIdAttribute('data-test');

export const workDir = `tests/Qa/.work/${process.env.QA_NAME ?? 'unnamed'}`;

// Mailpit, the development mail catcher. The QA copies share it, so look for addresses of your own.
const mailpit = 'http://mailpit:8025/api/v1';

export type Engine = 'chromium' | 'firefox' | 'webkit';

export type Account =
    | keyof typeof users
    | 'manager'
    | 'platform'
    | { email: string; password?: string; twoFactorSecret?: string };

export type PageOptions = {
    // A Playwright device name, for example 'iPhone 15' or 'Pixel 7'.
    device?: keyof typeof devices;
    viewport?: { width: number; height: number };
};

/** What went wrong in the background while a page was used: errors in the browser console and failed requests. */
export type BackgroundProblems = { console: string[]; requests: string[] };

const backgroundProblems = new WeakMap<Page, BackgroundProblems>();

export async function openBrowser(
    engine: Engine = 'chromium',
): Promise<Browser> {
    return { chromium, firefox, webkit }[engine].launch();
}

/** A new page, signed out, with its background problems recorded (see problemsOn). */
export async function newPage(
    browser: Browser,
    options: PageOptions = {},
): Promise<Page> {
    const contextOptions: BrowserContextOptions = {
        baseURL,
        ...(options.device ? devices[options.device] : {}),
        ...(options.viewport ? { viewport: options.viewport } : {}),
    };
    // A device's own browser engine is chosen with openBrowser, not here.
    delete (contextOptions as { defaultBrowserType?: string })
        .defaultBrowserType;
    // Firefox can't pretend to be a phone browser; it keeps the phone's screen size and user agent.
    if (browser.browserType().name() === 'firefox') {
        delete contextOptions.isMobile;
    }

    const page = await (await browser.newContext(contextOptions)).newPage();
    const problems: BackgroundProblems = { console: [], requests: [] };

    page.on('console', (message) => {
        if (message.type() === 'error') {
            problems.console.push(`${page.url()}: ${message.text()}`);
        }
    });
    page.on('pageerror', (error) =>
        problems.console.push(`${page.url()}: ${error.message}`),
    );
    page.on('response', (response) => {
        if (response.status() >= 400) {
            problems.requests.push(
                `${response.status()} ${response.request().method()} ${response.url()}`,
            );
        }
    });
    backgroundProblems.set(page, problems);

    return page;
}

/** A new page signed in as one of the browser test accounts, or as an account of your own. */
export async function signedInPage(
    browser: Browser,
    account: Account,
    options: PageOptions = {},
): Promise<Page> {
    const page = await newPage(browser, options);
    const { email, secret } = credentialsOf(account);
    const accountPassword =
        typeof account === 'object' && account.password
            ? account.password
            : password;

    await page.goto('/login');
    await page.getByLabel('Email address').fill(email);
    await page.getByLabel('Password', { exact: true }).fill(accountPassword);
    await page.getByTestId('login-button').click();

    if (secret) {
        await page.waitForURL(/\/two-factor-challenge$/);
        // The code box takes the typing once the page has drawn it.
        await page
            .getByRole('button', { name: 'Continue' })
            .waitFor({ state: 'visible' });
        await page.keyboard.type(twoFactorCode(secret));
        await page.getByRole('button', { name: 'Continue' }).click();
    }

    await page.waitForURL(
        (url) => !url.pathname.match(/^\/(login|two-factor-challenge)$/),
    );

    // Platform pages ask for the password again; signing in doesn't count as entering it.
    if (account === 'platform') {
        await page.getByRole('textbox', { name: 'Password' }).fill(password);
        await page.getByRole('button', { name: 'Confirm password' }).click();
        await page.waitForURL(/\/platform\/companies$/);
    }

    // Lets the landing page finish, so the script's next visit doesn't cut it off mid-load.
    await page.waitForLoadState('networkidle');

    return page;
}

function credentialsOf(account: Account): { email: string; secret?: string } {
    if (typeof account === 'object') {
        return { email: account.email, secret: account.twoFactorSecret };
    }

    if (account === 'platform') {
        return {
            email: platformAdmin.email,
            secret: platformAdmin.twoFactorSecret,
        };
    }

    return { email: account === 'manager' ? manager : users[account] };
}

/** Saves a full-page screenshot in the work folder and returns its path, to open with the Read tool. */
export async function screenshot(page: Page, name: string): Promise<string> {
    const path = `${workDir}/shots/${name}.png`;
    mkdirSync(`${workDir}/shots`, { recursive: true });
    // Pages draw after their data arrives; a shot taken sooner shows an empty page.
    await page.waitForLoadState('networkidle');
    await page.screenshot({ path, fullPage: true });

    return path;
}

/** The background problems on a page since it opened, emptied after reading. */
export function problemsOn(page: Page): BackgroundProblems {
    const problems = backgroundProblems.get(page) ?? {
        console: [],
        requests: [],
    };
    const copy = {
        console: [...problems.console],
        requests: [...problems.requests],
    };
    problems.console.length = 0;
    problems.requests.length = 0;

    return copy;
}

export type AccessibilityProblem = {
    rule: string;
    impact: string;
    help: string;
    elements: string[];
};

/** WCAG 2.1 A and AA problems axe-core finds on the page as it is now. */
export async function accessibilityProblems(
    page: Page,
): Promise<AccessibilityProblem[]> {
    const results = await new AxeBuilder({ page })
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
        .analyze();

    return results.violations.map((violation) => ({
        rule: violation.id,
        impact: violation.impact ?? 'unknown',
        help: violation.help,
        elements: violation.nodes
            .slice(0, 5)
            .map((node) => node.target.join(' ')),
    }));
}

export type Email = {
    subject: string;
    sentAt: string;
    text: string;
    links: string[];
};

/** The emails Mailpit holds for an address, newest first, with the links in each. */
export async function emailsTo(address: string): Promise<Email[]> {
    const search = await fetch(
        `${mailpit}/search?query=${encodeURIComponent(`to:"${address}"`)}`,
    );
    const { messages } = (await search.json()) as {
        messages: { ID: string; Subject: string; Created: string }[];
    };

    return Promise.all(
        messages.map(async (message) => {
            const response = await fetch(`${mailpit}/message/${message.ID}`);
            const { Text } = (await response.json()) as { Text: string };

            return {
                subject: message.Subject,
                sentAt: message.Created,
                text: Text,
                links: [...Text.matchAll(/https?:\/\/[^\s)\]>]+/g)].map(
                    (match) => match[0],
                ),
            };
        }),
    );
}
