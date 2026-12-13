import { test, expect } from '@playwright/test';
import { assertStaging, forumURL, signIn } from './helpers.js';
import { createVotingConversation, votingOrigin } from './voting-helpers.js';
import { api, createAccount, createAccountThread } from './account-helpers.js';

test.beforeEach(async ({ request }) => assertStaging(request));

test('stale deletion requires a fresh confirmation and the source listing shows the new title', async ({ page, context }) => {
    const { source } = await createVotingConversation(page);
    const older = await context.newPage();
    await older.goto(page.url());
    const stale = older.locator('.mf-thread-detail');
    await stale.getByText('Delete thread', { exact: true }).click();
    await stale.getByLabel('Delete this thread permanently').check();
    const thread = page.locator('.mf-thread-detail');
    await thread.getByText('Edit thread', { exact: true }).click();
    await thread.getByLabel('Thread title').fill('Updated before deletion');
    await thread.getByRole('button', { name: 'Save thread' }).click();
    await expect(thread.getByRole('heading')).toHaveText('Updated before deletion');
    await stale.getByRole('button', { name: 'Confirm deletion' }).click();
    await expect(older.getByRole('alert')).toContainText('changed elsewhere');
    await expect(stale.getByLabel('Delete this thread permanently')).not.toBeChecked();
    await expect(stale.getByRole('heading')).toHaveText('Updated before deletion');
    await older.close();
    await page.goto(`/discussions?${new URLSearchParams({ url: source })}`);
    const listing = page.locator('.mf-thread').filter({ hasText: 'Updated before deletion' });
    await expect(listing.locator('.mf-thread-meta')).toContainText('Edited');
});

test.describe('author forms without JavaScript', () => {
    test.use({ javaScriptEnabled: false });

    test('an expired edit returns to the right reply and a stale tab gets one inline error', async ({ page, request, context }) => {
        const { child } = await createVotingConversation(page, true);
        const reply = page.locator(`#comment-${child} > article`);
        await reply.getByText('Edit reply', { exact: true }).click();
        await reply.getByLabel('Reply text').fill('Recover this draft after sign-in');
        const rotation = await api(request, 'post', '/auth/login', {
            email: 'reader@staging.mifolyo.test', password: 'local-staging-only-password',
        });
        expect(rotation.ok()).toBe(true);
        await reply.getByRole('button', { name: 'Save reply' }).click();
        await expect(page).toHaveURL(/\/sign-in\?/);
        await signIn(page);
        expect(new URL(page.url()).hash).toBe(`#comment-${child}`);
        expect(new URL(page.url()).searchParams.get('from')).toBe(votingOrigin);
        await expect(reply.getByLabel('Reply text')).toHaveValue('Recover this draft after sign-in');
        await expect(reply.locator('.mf-comment-body')).toHaveText('A nested voting test comment.');
        const older = await context.newPage();
        await older.goto(page.url());
        const stale = older.locator(`#comment-${child} > article`);
        await stale.getByText('Edit reply', { exact: true }).click();
        await stale.getByLabel('Reply text').fill('Another change');
        await reply.getByRole('button', { name: 'Save reply' }).click();
        await expect(reply.locator('.mf-comment-body')).toHaveText('Recover this draft after sign-in');
        await stale.getByRole('button', { name: 'Save reply' }).click();
        await expect(stale.getByRole('alert')).toContainText('changed elsewhere');
        await expect(older.getByRole('alert')).toHaveCount(1);
        await expect(stale.locator('blockquote')).toContainText('Another change');
        await expect(stale.getByLabel('Reply text')).toHaveValue('Recover this draft after sign-in');
        await older.close();
    });

    test('edit a thread and a nested reply, resolve a conflict and preserve descendants on deletion', async ({ page, request, context }) => {
        const { thread, root, child, source } = await createVotingConversation(page, true);
        const other = await context.newPage();
        await other.goto(page.url());
        const article = page.locator('.mf-thread-detail');
        await article.getByText('Edit thread', { exact: true }).click();
        await article.getByLabel('Thread title').fill('Updated title');
        await article.getByLabel('Thread text').fill('Updated text');
        await article.getByRole('button', { name: 'Save thread' }).click();
        await expect(article.getByRole('heading')).toHaveText('Updated title');
        await expect(article).toContainText('Edited');
        expect(new URL(page.url()).searchParams.get('from')).toBe(votingOrigin);
        await other.getByText('Edit thread', { exact: true }).click();
        await other.getByLabel('Thread title').fill('Unsaved title');
        await other.getByRole('button', { name: 'Save thread' }).click();
        await expect(other.getByRole('alert')).toContainText('changed elsewhere');
        await expect(other.locator('.mf-contribution blockquote')).toContainText('Unsaved title');
        await expect(other.getByLabel('Thread title')).toHaveValue('Updated title');
        await other.close();

        const nested = page.locator(`#comment-${child} > article`);
        await nested.getByText('Edit reply', { exact: true }).click();
        await nested.getByLabel('Reply text').fill('Keep this nested reply');
        await nested.getByRole('button', { name: 'Save reply' }).click();
        await expect(nested.locator('.mf-comment-body')).toHaveText('Keep this nested reply');
        const parent = page.locator(`#comment-${root} > article`);
        for (const [item, label] of [[parent, 'reply'], [article, 'thread']]) {
            await item.getByText(`Delete ${label}`, { exact: true }).click();
            await item.getByLabel(`Delete this ${label} permanently`).check();
            await item.getByRole('button', { name: 'Confirm deletion' }).click();
            await expect(item).toContainText('Deleted by author');
            await expect(nested.locator('.mf-comment-body')).toHaveText('Keep this nested reply');
            await expect(item.locator('.mf-contribution')).toHaveCount(0);
        }
        await expect(article).toContainText('1 reply');
        await expect(page.getByRole('button', { name: 'Post reply' })).toHaveCount(0);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
        const read = await request.get(`${forumURL}/api/posts/${thread}`);
        expect((await read.json()).data).toMatchObject({ title: '[Thread deleted]', body: null, author: null, comment_count: 1 });
        const counts = await request.post(`${forumURL}/api/threads/counts`, { data: { urls: [source] } });
        expect((await counts.json()).data[0].count).toBe(0);
    });
});

test('concurrent changes to one PostgreSQL revision have one winner', async ({ request }) => {
    const account = await createAccount(request);
    const { thread } = await createAccountThread(request, account);
    const changes = await Promise.all(['First draft', 'Second draft'].map(title =>
        api(request, 'patch', `/posts/${thread}`, { content_revision: 1, title }, account.token)));
    expect(changes.map(r => r.status()).sort()).toEqual([200, 409]);
    const current = (await (await api(request, 'get', `/posts/${thread}`)).json()).data;
    expect(current.content_revision).toBe(2);
    expect(current.title).toBe(changes[0].ok() ? 'First draft' : 'Second draft');
});
