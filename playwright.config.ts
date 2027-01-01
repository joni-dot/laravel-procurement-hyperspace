/// <reference types="node" />

import { defineConfig, devices } from '@playwright/test';

const roles = ['admin', 'buyer', 'viewer'] as const;

// Each worker has a copy of the app with its own database (tests/Browser/serve.sh), so tests that run at
// the same time never see each other's changes. Playwright numbers its workers from 0 and loads this file
// again in each one; a worker that replaces another after a failure takes over its number, and its copy.
const copies = Number(process.env.BROWSER_APP_COPIES ?? 1);
const copy = Number(process.env.TEST_PARALLEL_INDEX ?? 0) + 1;
const signedIn = `tests/Browser/.auth/${copy}`;

export default defineConfig({
    testDir: 'tests/Browser',
    outputDir: 'tests/Browser/.output',
    workers: copies,
    forbidOnly: Boolean(process.env.CI),
    reporter: [['list']],
    use: {
        baseURL: `http://localhost:${8000 + copy}`,
        testIdAttribute: 'data-test',
        // A step-by-step recording of each failed test. It slows every test down by about a fifth, so here
        // it is only made when asked for (--trace retain-on-failure).
        trace: process.env.CI ? 'retain-on-failure' : 'off',
        screenshot: 'only-on-failure',
        ...devices['Desktop Chrome'],
    },
    projects: [
        // Signs in on every copy, whichever worker runs it.
        {
            name: 'sign-in',
            testMatch: 'sign-in.setup.ts',
            fullyParallel: true,
        },
        { name: 'signed-out', testMatch: 'login.spec.ts' },
        ...roles.map((role) => ({
            name: role,
            testMatch: `${role}/*.spec.ts`,
            dependencies: ['sign-in'],
            use: { storageState: `${signedIn}/${role}.json` },
        })),
        {
            name: 'platform',
            testMatch: 'platform/*.spec.ts',
            dependencies: ['sign-in'],
            use: { storageState: `${signedIn}/platform.json` },
        },
    ],
});
