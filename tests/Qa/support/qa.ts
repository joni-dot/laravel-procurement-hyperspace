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
import type {
    Browser,
    BrowserContextOptions,
    Page,
    Request,
} from '@playwright/test';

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
    // For signedInPage: the first page to open, so the script doesn't load Home first.
    openAt?: string;
};

/** What went wrong in the background while a page was used: errors in the browser console and failed requests. */
export type BackgroundProblems = { console: string[]; requests: string[] };

const backgroundProblems = new WeakMap<Page, BackgroundProblems>();

/** The requests a page is waiting for, and when one last started or ended (see settled). */
type Traffic = {
    open: Set<Request>;
    // Requests of the document a visit is leaving: browsers don't always say when those end.
    left: Set<Request>;
    changedAt: number;
};

const traffic = new WeakMap<Page, Traffic>();

// Longer than the 300 ms a search box waits after the last key before it asks the server.
const QUIET_MS = 400;
const SETTLE_LIMIT_MS = 30_000;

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

    const context = await browser.newContext(contextOptions);
    // Every tab, also one the script or the app opens later, so settled() works on it.
    context.on('page', watchTraffic);
    const page = await context.newPage();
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

function watchTraffic(page: Page): void {
    const state: Traffic = {
        open: new Set(),
        left: new Set(),
        changedAt: Date.now(),
    };
    const ended = (request: Request) => {
        state.open.delete(request);
        state.changedAt = Date.now();
    };

    page.on('request', (request) => {
        if (request.isNavigationRequest()) {
            state.open.forEach((earlier) => state.left.add(earlier));
        }

        state.open.add(request);
        state.changedAt = Date.now();
    });
    page.on('requestfinished', ended);
    page.on('requestfailed', ended);
    page.on('domcontentloaded', () => {
        state.left.forEach((request) => state.open.delete(request));
        state.left.clear();
    });
    traffic.set(page, state);
}

/**
 * Waits until the page has finished what the last step started: no requests for a moment (a search box's
 * pause included) and no running animation. Use it after a click, typing or a visit instead of a fixed wait.
 */
export async function settled(page: Page): Promise<void> {
    const started = Date.now();
    const state = traffic.get(page);

    if (!state) {
        throw new Error(
            'settled() only knows pages of newPage and signedInPage, and tabs opened from them.',
        );
    }

    await page.waitForLoadState('load', { timeout: SETTLE_LIMIT_MS });

    while (
        state.open.size > 0 ||
        Date.now() - Math.max(started, state.changedAt) < QUIET_MS
    ) {
        if (Date.now() - started > SETTLE_LIMIT_MS) {
            const waiting = [...state.open].map((request) => request.url());
            throw new Error(
                `${page.url()} didn't settle; still waiting for: ${waiting.join(', ') || 'new requests to stop'}`,
            );
        }

        await new Promise((resolve) => setTimeout(resolve, 25));
    }

    await page.evaluate(async () => {
        const running = document
            .getAnimations()
            .filter(
                (animation) =>
                    animation.playState === 'running' &&
                    animation.effect?.getComputedTiming().endTime !== Infinity,
            );
        // A cancelled animation is over too.
        await Promise.allSettled(running.map(({ finished }) => finished));
    });
}

/**
 * A new page signed in as one of the browser test accounts, or as an account of your own, with `openAt`
 * open (Home without it). Every call is a new sign-in with a session of its own. It sends the sign-in
 * form's requests without drawing its pages, which takes most of the time; to test signing in itself,
 * open /login on a newPage and fill in the form.
 */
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

    const opened = await page.context().request.get('/login');
    if (!opened.ok()) {
        throw new Error(`The sign-in page answered ${opened.status()}.`);
    }

    const answer = await send(page, '/login', {
        email,
        password: accountPassword,
    });
    const { two_factor: needsCode } = JSON.parse(answer) as {
        two_factor: boolean;
    };

    if (needsCode) {
        if (!secret) {
            throw new Error(`${email} needs a twoFactorSecret to sign in.`);
        }

        await send(page, '/two-factor-challenge', {
            code: twoFactorCode(secret),
        });
    }

    // Platform pages ask for the password again; signing in doesn't count as entering it.
    if (account === 'platform') {
        await send(page, '/user/confirm-password', { password });
    }

    const address =
        options.openAt ??
        (account === 'platform' ? '/platform/companies' : '/');
    await page.goto(address);

    // Some pages ask for the password first, such as Security settings and API clients.
    if (pathOf(page) === '/user/confirm-password') {
        await send(page, '/user/confirm-password', {
            password: accountPassword,
        });
        await page.goto(address);
    }

    if (
        /^\/(login|two-factor-challenge|user\/confirm-password)$/.test(
            pathOf(page),
        )
    ) {
        throw new Error(
            `${email} signed in, but ${address} led to ${pathOf(page)}.`,
        );
    }

    // Lets the page finish, so the script's next visit doesn't cut it off mid-load.
    await settled(page);

    return page;
}

function pathOf(page: Page): string {
    return new URL(page.url()).pathname;
}

/** Sends a form of the app the way its own pages do, and returns the answer. */
async function send(
    page: Page,
    url: string,
    form: Record<string, string>,
): Promise<string> {
    const cookies = await page.context().cookies(baseURL);
    const token = cookies.find(({ name }) => name === 'XSRF-TOKEN')?.value;
    const response = await page.context().request.post(url, {
        headers: {
            Accept: 'application/json',
            'X-XSRF-TOKEN': decodeURIComponent(token ?? ''),
        },
        form,
    });

    if (!response.ok()) {
        throw new Error(
            `${url} refused the sign-in with ${response.status()}: ${await response.text()}`,
        );
    }

    return response.text();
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
    await settled(page);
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
