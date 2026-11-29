#!/usr/bin/env node
'use strict';

/**
 * Project: Dabing
 * Repository: klusik/dabing
 * File: scripts/audit-invite-browser.js
 * Module Type: Browser regression audit
 * Purpose: Verify invitation submission uses the intended fetch endpoint.
 * Responsibilities: Log in to an isolated fixture, mock POST requests, and
 *   assert the invitation request URL and transport.
 * Author: Rudolf Klusal
 * License: All rights reserved
 */

const assert = require('node:assert/strict');

/**
 * Run the invitation browser regression against an isolated fixture.
 * @returns {Promise<void>} Resolves when the browser audit passes.
 */
async function main() {
    const [baseUrl, projectId] = process.argv.slice(2);
    const playwrightModule = process.env.DABING_PLAYWRIGHT_MODULE;
    const email = process.env.DABING_INVITE_BROWSER_EMAIL;
    const password = process.env.DABING_INVITE_BROWSER_PASSWORD;
    if (!baseUrl || !projectId || !playwrightModule || !email || !password) {
        throw new Error(
            'Usage: node scripts/audit-invite-browser.js <baseUrl> <projectId> '
            + 'with DABING_PLAYWRIGHT_MODULE and both DABING_INVITE_BROWSER_* values.'
        );
    }

    const { chromium } = require(playwrightModule);
    const fixtureUrl = new URL(baseUrl);
    const expectedUrl = new URL(fixtureUrl.href);
    expectedUrl.search = '';
    expectedUrl.hash = '';
    expectedUrl.searchParams.set('route', 'email-invite');
    expectedUrl.searchParams.set('id', projectId);
    const loginUrl = new URL(fixtureUrl.href);
    loginUrl.search = '';
    loginUrl.searchParams.set('route', 'login');

    let browser;
    try {
        browser = await chromium.launch({ channel: 'chrome', headless: true });
        const page = await browser.newPage();
        await page.goto(loginUrl.href, { waitUntil: 'domcontentloaded' });
        await page.locator('input[name="email"]').fill(email);
        await page.locator('input[name="password"]').fill(password);
        await Promise.all([
            page.waitForURL((url) => url.searchParams.get('route') === 'projects'),
            page.getByRole('button', { name: 'Přihlásit se' }).click(),
        ]);

        const projectUrl = new URL(fixtureUrl.href);
        projectUrl.search = '';
        projectUrl.searchParams.set('route', 'project');
        projectUrl.searchParams.set('id', projectId);
        await page.goto(projectUrl.href, { waitUntil: 'domcontentloaded' });
        await page.getByRole('button', { name: 'Spravovat pozvánky' }).click();
        await page.locator('#invite-panel input[name="email"]')
            .fill('browser-regression@example.test');

        await page.route('**/*', async (route) => {
            const request = route.request();
            if (request.method() === 'POST') {
                await route.fulfill({
                    status: 200,
                    contentType: 'application/json',
                    body: JSON.stringify({
                        ok: true,
                        message: 'Test invitation request intercepted.',
                    }),
                });
                return;
            }
            await route.continue();
        });

        const [response] = await Promise.all([
            page.waitForResponse((candidate) =>
                candidate.request().method() === 'POST'
            ),
            page.locator('#invite-panel')
                .getByRole('button', { name: 'Odeslat', exact: true }).click(),
        ]);
        const request = response.request();
        const actualRequestUrl = request.url();
        const actualResourceType = request.resourceType();

        assert.equal(
            actualRequestUrl,
            expectedUrl.href,
            `Invitation POST URL mismatch. Expected: ${expectedUrl.href}; `
                + `actual: ${actualRequestUrl}`
        );
        assert.equal(
            actualResourceType,
            'fetch',
            `Invitation submission must use fetch. Expected URL: ${expectedUrl.href}; `
                + `actual URL: ${actualRequestUrl}; transport: ${actualResourceType}`
        );
    } finally {
        if (browser) await browser.close();
    }
}

main().catch((error) => {
    process.stderr.write(`${error.message}\n`);
    process.exitCode = 1;
});
