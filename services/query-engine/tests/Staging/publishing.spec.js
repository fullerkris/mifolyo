import { randomUUID } from 'node:crypto';
import { test, expect } from '@playwright/test';
import { assertStaging, forumURL, navigate, signIn, sourceURL } from './helpers.js';
import { accountSignIn, api, createAccount } from './account-helpers.js';

test.beforeEach(async ({ request, page, isMobile }) => {
    await assertStaging(request);
    if (isMobile) await page.setViewportSize({ width: 320, height: 800 });
});

const fits = async page => expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
const button = (scope, name) => scope.getByRole('button', { name, exact: true });
const link = (scope, name) => scope.getByRole('link', { name, exact: true });
const tagName = () => `gauge${randomUUID().slice(0, 8)}`;

test('a tagged web discussion keeps its source and search origin, and only it counts for that URL', async ({ page, request }) => {
    const reader = await createAccount(request);
    const tag = tagName();
    const url = `https://example.test/${tag}#mount`;
    const from = '/search/exact?q=staging&page=2';
    const count = async () => (await (await request.post(`${forumURL}/api/threads/counts`, { data: { urls: [url] } })).json()).data[0].count;
    await page.goto(`/sign-in?${new URLSearchParams({ return_to: `/discussions?${new URLSearchParams({ url, from })}` })}`);
    await accountSignIn(page, reader.email);
    await page.locator('.mf-create-thread summary').click();
    await page.getByLabel('Discussion topic').selectOption('custom');
    await page.getByLabel('Community short name').fill('technology');
    await page.getByLabel('Discussion title').fill(`Test rig ${tag}`);
    await page.getByLabel('Tags (optional)').fill(`#${tag} #calibration`);
    await button(page, 'Start thread').click();
    await expect(link(page.locator('.mf-thread-list'), `#${tag}`)).toBeVisible();
    await link(page, 'Open your conversation →').click();
    await expect(page.locator('.mf-thread-detail .mf-source-link')).toHaveAttribute('href', url);
    await expect(page.getByRole('link', { name: /Back to results/ })).toHaveAttribute('href', `${from}#mf-return`);
    expect(await count()).toBe(1);
    await link(page.locator('.mf-thread-detail'), 'Technology').click();
    await page.getByText('Write an original post', { exact: true }).click();
    await page.getByLabel('Post title').fill(`Workshop log ${tag}`);
    await page.getByLabel('Post text').fill(`The calibration is complete. ${url}`);
    await page.locator('#post-tags').fill(tag);
    await button(page, 'Publish post').click();
    await expect(page.locator('.mf-thread-detail .mf-source-link')).toHaveCount(0);
    expect(await count()).toBe(1);
    await link(page, `#${tag}`).click();
    await expect(page.locator('.mf-discovery-post')).toHaveCount(2);
    await fits(page);
});

test('global tags, relevance, matching replies, follow and filters survive navigation', async ({ page, request }, testInfo) => {
    const reader = await createAccount(request);
    const tag = tagName();
    const keyword = tagName();
    const create = async (slug, title, body) => {
        const response = await api(request, 'post', '/posts', {
            community_slug: slug, title, body, tags: [tag, '#OpenData'],
        }, reader.token);
        expect(response.status()).toBe(201);
        return (await response.json()).data.id;
    };
    const id = await create('technology', `Field measurements ${keyword}`, 'How can we verify the calibration?');
    const second = await create('science', 'Classroom rain gauge', 'Comparing two designs.');
    const reply = await api(request, 'post', `/posts/${second}/comments`, { body: `I checked ${keyword} twice.` }, reader.token);
    expect(reply.ok()).toBe(true);
    await page.goto('/');
    await page.getByRole('searchbox').fill(`#${tag.toUpperCase()}`);
    await page.getByRole('searchbox').press('Enter');
    await expect(page).toHaveURL(new RegExp(`/tags/${tag}$`));
    await expect(page.locator('.mf-discovery-post')).toHaveCount(2);
    await link(page, 'Sign in to follow').click();
    await accountSignIn(page, reader.email);
    await button(page, 'Follow tag').click();
    await link(page, 'Following').click();
    await expect(page.locator('.mf-discovery-post')).toHaveCount(2);
    await page.getByRole('searchbox').fill(keyword);
    await page.getByRole('searchbox').press('Enter');
    await expect(page.locator('.mf-discovery-post').first().locator('h3')).toHaveText(`Field measurements ${keyword}`);
    await link(page, 'Read matching reply →').click();
    await expect(page.locator('.mf-comment-body')).toHaveText(`I checked ${keyword} twice.`);
    await page.getByRole('link', { name: /Back to results/ }).click();
    await page.getByRole('combobox', { name: 'Community', exact: true }).fill('technology');
    await page.getByRole('combobox', { name: 'Sphere', exact: true }).fill('technology');
    await page.getByRole('combobox', { name: 'Posted', exact: true }).selectOption('week');
    await page.getByRole('combobox', { name: 'Sort by' }).selectOption('top');
    await button(page, 'Apply filters').click();
    await expect(page.locator('.mf-discovery-post')).toHaveCount(1);
    await expect(page.locator('.mf-discovery-post h3 a')).toHaveAttribute('href', new RegExp(`/threads/${id}\\?`));
    await fits(page);
    await page.screenshot({ path: testInfo.outputPath('forum-discovery.png'), fullPage: true });
    await link(page.locator('.mf-discovery-post'), `#${tag}`).click();
    await button(page, 'Unfollow tag').click();
    await link(page, 'Following').click();
    await expect(page.locator('.mf-discovery-post')).toHaveCount(0);
});

test('an author retagging an original post invalidates an open moderator decision', async ({ page, request }) => {
    const reader = await createAccount(request);
    const tag = tagName();
    const changed = `${tag}-updated`;
    const post = await api(request, 'post', '/posts', {
        community_slug: 'technology', title: `Field journal ${tag}`, body: 'Comparing the first readings.', tags: [tag],
    }, reader.token);
    expect(post.status()).toBe(201);
    const id = (await post.json()).data.id;
    const report = await api(request, 'post', '/reports', {
        reportable_type: 'post', reportable_id: id, reason: 'Other', details: `Review journal ${tag}`,
    }, reader.token);
    expect(report.status()).toBe(201);
    await page.goto('/sign-in?return_to=%2Fmoderation');
    await signIn(page);
    const item = page.locator('.mf-case').filter({ hasText: `Review journal ${tag}` });
    const decide = async (entry, action) => {
        await entry.getByRole('combobox', { name: 'Decision' }).selectOption(action);
        await entry.getByLabel('Review note').fill('Reviewed the sample journal.');
        await button(entry, 'Apply decision').click();
    };
    await expect(link(item, `#${tag}`)).toBeVisible();
    const other = await page.context().newPage();
    await other.goto('/moderation');
    const stale = other.locator('.mf-case').filter({ hasText: `Review journal ${tag}` });
    await expect(link(stale, `#${tag}`)).toBeVisible();
    const edit = await api(request, 'patch', `/posts/${id}`, { content_revision: 1, tags: [changed] }, reader.token);
    expect(edit.status()).toBe(200);
    await decide(stale, 'dismiss');
    await expect(other.getByRole('alert')).toContainText('Check the queue before acting again');
    await other.close();
    await decide(item, 'remove');
    await expect(page.getByRole('alert')).toContainText('Check the queue before acting again');
    await page.goto(`/tags/${changed}`);
    await expect(link(page, `Field journal ${tag}`)).toBeVisible();
    await page.goto('/moderation');
    await expect(link(item, `#${changed}`)).toBeVisible();
    await decide(item, 'remove');
    await expect(page.getByText('Post removed.')).toBeVisible();
    await page.goto(`/tags/${changed}`);
    await expect(page.getByText('No matching posts')).toBeVisible();
    await expect(page.getByRole('heading', { name: '0 posts' })).toBeVisible();
});

test.describe('HTML forms', () => {
    test.use({ javaScriptEnabled: false });
    test('retagging, voting, replying and deleting an original post update search and bookmarks', async ({ page, request }) => {
        const reader = await createAccount(request);
        const tag = tagName();
        await page.goto('/sign-in?return_to=%2Fcommunities%2Fscience');
        await accountSignIn(page, reader.email);
        await page.getByText('Write an original post', { exact: true }).click();
        await page.getByLabel('Post title').fill(`My experiment ${tag}`);
        await page.getByLabel('Post text').fill('The housing leaked in cold weather.');
        await page.locator('#post-tags').fill(`#${tag} ${tag.toUpperCase()}`);
        await fits(page);
        await button(page, 'Publish post').click();
        const thread = page.url();
        await expect(link(page, `#${tag}`)).toHaveCount(1);
        await button(page, 'Upvote thread').click();
        await expect(button(page, 'Upvote thread')).toHaveAttribute('aria-pressed', 'true');
        await page.getByLabel('Your reply').fill('A gasket fixed it.');
        await button(page, 'Post reply').click();
        await page.getByText('Edit thread', { exact: true }).click();
        await page.getByLabel('Tags (optional)').fill(`${tag}-new`);
        await button(page, 'Save thread').click();
        await expect(link(page, `#${tag}-new`)).toBeVisible();
        await button(page, 'Save discussion').click();
        await page.getByLabel('New Navigator name').fill('Gauges');
        await button(page, 'Save to Navigator').click();
        await expect(page.getByText('Discussion saved.')).toBeVisible();
        await page.goto(`/tags/${tag}`);
        await expect(page.locator('.mf-discovery-post')).toHaveCount(0);
        await page.goto(thread);
        await page.getByText('Delete thread', { exact: true }).click();
        await page.getByLabel('Delete this thread permanently').check();
        await button(page, 'Confirm deletion').click();
        await expect(page.locator('.mf-thread-detail')).toContainText('Deleted by author');
        await expect(page.locator('.mf-comment-body')).toHaveText('A gasket fixed it.');
        await expect(button(page, 'Save discussion')).toHaveCount(0);
        await page.goto(`/tags/${tag}-new`);
        await expect(page.locator('.mf-discovery-post')).toHaveCount(0);
        await link(page, 'Navigators').click();
        await expect(page.getByRole('heading', { name: 'Gauges', exact: true })).toBeVisible();
        await link(page, 'Saved & search').click();
        await page.locator('summary').filter({ hasText: /Saved discussions/ }).click();
        await expect(page.getByText('Discussion unavailable')).toBeVisible();
        await expect(link(page, `My experiment ${tag}`)).toHaveCount(0);
        await fits(page);
    });

    test('combined Navigator search restricts hosts and boards, deduplicates and privately reruns saved filters', async ({ request, page }, testInfo) => {
        const reader = await createAccount(request);
        const saved = await api(request, 'post', '/navigator-sources', {
            name: 'Field research', source_url: `${sourceURL}#part`, title: 'Staging field notes', note: 'Personal record',
        }, reader.token);
        const id = (await saved.json()).data.navigator_id;
        const title = `Staging research ${reader.username}`;
        const post = await api(request, 'post', '/posts', {
            community_slug: 'science', title, body: 'Comparing two instruments.',
        }, reader.token);
        expect(post.ok()).toBe(true);
        await page.goto(`/navigators/${id}`);
        await accountSignIn(page, reader.email);
        await page.getByRole('searchbox', { name: 'Search this Navigator' }).fill('staging');
        await page.getByLabel('Search scope').selectOption('combined');
        await page.getByText('Limit sites or communities').click();
        await page.getByLabel('Web domains').fill('mozilla.org');
        await page.getByLabel('Community short names').fill('science');
        await button(page, 'Search').click();
        await expect(page).toHaveURL(new RegExp(`/navigators/${id}$`));
        await expect(page.locator('.mf-nav-source')).toContainText('Personal record');
        await expect(page.locator('.mf-nav-found')).toHaveCount(2);
        await expect(page.getByText(/Already in your research/)).toBeVisible();
        await expect(page.locator('.mf-nav-found .mf-result-card')).toHaveCount(0);
        await expect(page.locator('.mf-discovery-post h3').filter({ hasText: title })).toBeVisible();
        await expect(page.locator('.mf-nav-found a[href*="staging"]')).toHaveCount(0);
        await fits(page);
        await page.screenshot({ path: testInfo.outputPath('combined.png'), fullPage: true });
        await page.locator('.mf-nav-save-search summary').click();
        await page.getByLabel('Search name', { exact: true }).fill('Field review');
        await button(page, 'Save this search').click();
        await button(page, 'Field review').click();
        await expect(page.getByLabel('Web domains')).toHaveValue('mozilla.org');
        await expect(page.getByLabel('Community short names')).toHaveValue('science');
        await page.getByLabel('Search scope').selectOption('indexed');
        await page.getByLabel('Web domains').fill('laravel.com');
        await button(page, 'Search').click();
        await expect(page.locator('.mf-result-card')).toHaveCount(12);
        await expect(page.locator('.mf-discovery-post')).toHaveCount(0);
        await button(page, 'Next').click();
        await expect(page.getByText('Page 2 of 2')).toBeVisible();
        await expect(page.getByLabel('Web domains')).toHaveValue('laravel.com');
        await fits(page);
        await navigate(page, () => page.goto('/search/exact?q=staging'));
        await page.getByRole('navigation', { name: 'Search type' }).getByRole('link', { name: 'Forum' }).click();
        await expect(page.getByRole('searchbox')).toHaveValue('staging');
    });

    test('second-page web and forum matches return to their own saved notes by private POST', async ({ page, request }) => {
        const reader = await createAccount(request);
        const phrase = 'seeded staging';
        const save = async (destination, url, note) => {
            const response = await api(request, 'post', '/navigator-sources', {
                ...destination, source_url: `${url}#example`, title: phrase, note,
            }, reader.token);
            expect(response.status()).toBe(201);
            return (await response.json()).data;
        };
        const mdn = await save({ name: 'Reference notes' }, sourceURL, 'My URL notes');
        const id = mdn.navigator_id;
        const manual = await save({ navigator_id: id }, 'https://laravel.com/docs/12.x/testing', 'My testing notes');
        await page.goto(`/navigators/${id}`);
        await accountSignIn(page, reader.email);
        await page.getByRole('searchbox', { name: 'Search this Navigator' }).fill(phrase);
        await page.getByLabel('Search scope').selectOption('combined');
        await page.getByText('Limit sites or communities').click();
        await page.getByLabel('Web domains').fill('laravel.com');
        await page.getByLabel('Community short names').fill('general');
        await button(page, 'Search').click();
        const returnToSource = async (control, source, note) => {
            await button(page, 'Next').click();
            await expect(page.locator('.mf-nav-source')).toHaveCount(0);
            await expect(control).toBeVisible();
            const navigation = page.waitForRequest(req => req.isNavigationRequest());
            await control.click();
            const sent = await navigation;
            expect(sent.method()).toBe('POST');
            expect(new URL(sent.url()).search).toBe('');
            await expect(page).toHaveURL(new RegExp(`/navigators/${id}#saved-${source.id}$`));
            await expect(page.locator(`#saved-${source.id} .mf-nav-note`)).toHaveText(note);
            await expect(page.getByLabel('Web domains')).toHaveValue('laravel.com');
            await expect(page.getByLabel('Community short names')).toHaveValue('general');
        };
        await returnToSource(page.getByRole('button', { name: /Already in your research: Laravel: Testing/ }), manual, 'My testing notes');
        await returnToSource(page.getByRole('button', { name: /View saved source and notes/ }).first(), mdn, 'My URL notes');
        await fits(page);
    });
});
