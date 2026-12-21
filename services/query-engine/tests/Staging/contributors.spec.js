import { test, expect } from '@playwright/test';
import { assertStaging, sourceURL } from './helpers.js';
import { api, createAccount, createAccountThread } from './account-helpers.js';

test.beforeEach(async ({ request, page, isMobile }) => {
    await assertStaging(request);
    if (isMobile) await page.setViewportSize({ width: 320, height: 800 });
});

test('source discussion authors lead to paginated history and a round trip through a thread', async ({ page }, info) => {
    await page.goto(`/discussions?${new URLSearchParams({ url: sourceURL })}`);
    await page.locator('.mf-thread').first().getByRole('link', { name: 'staging_reader', exact: true }).click();
    await expect(page.getByRole('heading', { name: '@staging_reader' })).toBeVisible();
    const entries = page.getByRole('region', { name: 'Posts and replies' }).locator('h2 a');
    await expect(entries).toHaveCount(12);
    const first = await entries.evaluateAll(links => links.map(link => link.href));
    await page.getByRole('link', { name: 'Next →' }).click();
    await expect(page).toHaveURL(/\/contributors\/staging_reader\?page=2#mf-return$/);
    await expect(entries).toHaveCount(12);
    const second = await entries.evaluateAll(links => links.map(link => link.href));
    const key = href => new URL(href).pathname + new URL(href).hash;
    expect(new Set([...first, ...second].map(key)).size).toBe(24);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    await page.screenshot({ path: info.outputPath('contributor.png') });
    await entries.first().click();
    expect(key(page.url())).toBe(key(second[0]));
    await page.getByRole('link', { name: '← Back to contributions' }).click();
    await expect(entries.first()).toHaveAttribute('href', second[0]);
    await page.getByRole('link', { name: '← Previous' }).click();
    await expect(entries.first()).toHaveAttribute('href', first[0]);
});

test.describe('contributor history without JavaScript', () => {
    test.use({ javaScriptEnabled: false });

    test('reply links target the exact comment and deletions remove the links, count and profile', async ({ page, request }) => {
        const account = await createAccount(request);
        const { thread, comment } = await createAccountThread(request, account);
        const profile = `/contributors/${account.username}`;
        await page.goto(`/threads/${thread}`);
        const reply = page.locator(`#comment-${comment}`);
        await reply.getByRole('link', { name: account.username, exact: true }).click();
        await expect(page.getByText(/2 contributions visible to you/)).toBeVisible();
        expect(await page.content()).not.toContain(account.email);
        await page.getByRole('link', { name: 'Reply to An account lifecycle conversation' }).click();
        expect(new URL(page.url()).hash).toBe(`#comment-${comment}`);
        await expect(reply).toContainText('Keep this reply too.');
        const remove = async path => {
            const response = await api(request, 'delete', path, { content_revision: 1 }, account.token);
            expect(response.status()).toBe(200);
        };
        await remove(`/posts/${thread}/comments/${comment}`);
        await page.reload();
        await expect(reply.locator('.mf-author-name')).toHaveCount(0);
        await page.locator('.mf-thread-detail').getByRole('link', { name: account.username, exact: true }).click();
        await expect(page.getByText(/1 contribution visible to you/)).toBeVisible();
        await expect(page.locator('.mf-thread')).toHaveCount(1);
        expect(await page.content()).not.toContain('Keep this reply too.');
        await remove(`/posts/${thread}`);
        expect((await page.goto(profile)).status()).toBe(404);
        await expect(page.getByText('No contributions are visible on this page.')).toBeVisible();
        expect(await page.content()).not.toContain('An account lifecycle conversation');
    });
});
