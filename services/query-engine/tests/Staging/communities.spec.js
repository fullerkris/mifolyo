import { randomUUID } from 'node:crypto';
import { test, expect } from '@playwright/test';
import { assertStaging, signIn } from './helpers.js';
import { accountSignIn, createAccount, createAccountThread } from './account-helpers.js';

test.beforeEach(async ({ request, page, isMobile }) => {
    await assertStaging(request);
    if (isMobile) await page.setViewportSize({ width: 320, height: 800 });
});

const fits = async page => expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
const link = (page, name) => page.getByRole('link', { name, exact: true });
const button = (page, name) => page.getByRole('button', { name, exact: true });
const summary = (scope, title) => scope.locator('summary').filter({ hasText: title });
const switchTo = async (page, path, reader) => {
    await button(page, 'Sign out').click();
    await page.goto(`/sign-in?return_to=${encodeURIComponent(path)}`);
    if (reader) await accountSignIn(page, reader.email);
    else await signIn(page);
};

async function board(page, name, privateBoard = false) {
    await page.goto('/sign-in?return_to=%2Fcommunities');
    await signIn(page);
    await page.getByLabel('Community name', { exact: true }).fill(name);
    await page.getByLabel('Technology', { exact: true }).check();
    await page.getByLabel('Electronics', { exact: true }).check();
    if (privateBoard) await page.getByLabel('Private, by invitation only').check();
    await button(page, 'Create community').click();
    await expect(page.getByRole('heading', { name, exact: true })).toBeVisible();
    return new URL(page.url()).pathname;
}

async function decide(page, marker, action, note) {
    const item = page.locator('.mf-case').filter({ hasText: marker });
    await item.getByRole('combobox', { name: 'Decision' }).selectOption(action);
    await item.getByLabel('Review note').fill(note);
    await item.getByRole('button', { name: 'Apply decision' }).click();
    await expect(item).toHaveCount(0);
}

test('one membership across spheres, owner resources, source discussion, placement review and sub-sphere', async ({ page, request }, testInfo) => {
    const reader = await createAccount(request);
    const name = `Workshop ${randomUUID().slice(0, 8)}`;
    const path = await board(page, name);
    await summary(page, 'Edit homepage').click();
    await page.getByLabel('Pinned welcome').fill('Compare your measurements and explain the setup.');
    await page.getByLabel('Resource 1 name').fill('Measurement guide');
    await page.getByLabel('Resource 1 URL').fill('https://example.test/guide');
    await button(page, 'Save homepage').click();
    await expect(link(page, 'Measurement guide')).toHaveAttribute('href', 'https://example.test/guide');
    await summary(page, 'Start a sub-sphere').click();
    await page.getByLabel('Sub-sphere name').fill(`Sensors ${name}`);
    await button(page, 'Create sub-sphere').click();
    await link(page, `From ${name}`).click();
    await expect(page).toHaveURL(new RegExp(`${path}$`));
    await link(page, `Sensors ${name}`).click();
    await page.getByRole('heading', { name: `Sensors ${name}`, level: 2 }).getByRole('link').click();
    await expect(link(page, `From ${name}`)).toBeVisible();

    await switchTo(page, '/spheres/technology', reader);
    await expect(page.getByText('1 of 30 active days')).toBeVisible();
    await expect(button(page, 'Create community')).toHaveCount(0);
    // Earlier runs can fill the first page with more populous workshops.
    const next = link(page, 'Next →');
    while (!(await link(page, name).count()) && await next.isVisible()) await next.click();
    await link(page, name).click();
    await expect(link(page, 'Manage community')).toHaveCount(0);
    await button(page, 'Join community').click();
    await link(page, 'Sphere: Electronics').click();
    const listing = page.locator('.mf-directory-board').filter({ hasText: name });
    await expect(listing).toContainText('2 members · Member');
    await summary(listing, 'Report community').click();
    await expect(listing.locator('option:checked')).toHaveText('Electronics');
    await listing.getByLabel('Why is this placement incorrect?').fill(`Placement review for ${name}`);
    await fits(page);
    await button(page, 'Send report').click();
    await expect(page.getByText('Report sent to the community moderators.')).toBeVisible();
    await summary(page, 'Start a source discussion').click();
    await page.getByLabel('Source URL').fill(`https://example.test/${reader.username}`);
    await page.getByLabel('Discussion title').fill(`Review ${name}`);
    await button(page, 'Post discussion').click();
    await link(page, name).click();
    await link(page, 'Top').click();
    await expect(link(page, `Review ${name}`)).toBeVisible();
    await fits(page);
    await page.screenshot({ path: testInfo.outputPath('community.png'), fullPage: true });
    await summary(page, 'Report community').click();
    await page.getByLabel('Incorrect sphere placement').selectOption({ label: 'Technology' });
    await page.getByLabel('Why is this placement incorrect?').fill(`Second opinion for ${name}`);
    await button(page, 'Send report').click();
    await expect(page.getByText('Report sent to the community moderators.')).toBeVisible();
    expect((await page.goto('/moderation')).status()).toBe(403);
    await switchTo(page, '/moderation');
    await decide(page, `Second opinion for ${name}`, 'dismiss', `Keep Technology for ${name}`);
    await link(page, 'Dismissed').click();
    await expect(page.getByText(`Keep Technology for ${name}`)).toBeVisible();
    await link(page, 'Open').click();
    await decide(page, `Placement review for ${name}`, 'remove', 'This workshop belongs in Technology.');
    await expect(page.getByText('Placement removed. The community is still available.')).toBeVisible();
    await page.goto(path);
    await expect(link(page, 'Sphere: Electronics')).toHaveCount(0);
    await expect(link(page, 'Sphere: Technology')).toHaveAttribute('href', /\/spheres\/technology$/);
    await expect(link(page, `Review ${name}`)).toBeVisible();
    await expect(page.getByText(/2 members · Owner/)).toBeVisible();
});

test('moderation blocks open author forms and keeps the decision history private', async ({ request, page, browser, baseURL }, testInfo) => {
    const reader = await createAccount(request);
    const { thread, comment } = await createAccountThread(request, reader);
    const path = `/threads/${thread}`;
    await page.goto(`/sign-in?return_to=${encodeURIComponent(path)}`);
    await accountSignIn(page, reader.email);
    for (const [selector, type] of [['.mf-thread-detail', 'discussion'], [`#comment-${comment}`, 'comment']]) {
        const item = page.locator(selector);
        await summary(item, `Report ${type}`).click();
        await item.getByLabel('Reason for reporting').selectOption('Spam');
        await item.getByLabel('Details (optional)').fill(`${type} review ${reader.username}`);
        await fits(page);
        await item.getByRole('button', { name: 'Send report' }).click();
        await expect(page.getByText('Report sent to the community moderators.')).toBeVisible();
    }
    const reply = page.locator(`#comment-${comment} > article`);
    await summary(reply, 'Edit reply').click();
    await reply.getByLabel('Reply text').fill('Unpublished reply draft');
    const tab = await page.context().newPage();
    await tab.goto(path);
    const post = tab.locator('.mf-thread-detail');
    await summary(post, 'Edit thread').click();
    await post.getByLabel('Thread title').fill('Unpublished thread draft');

    // Use a second session so the author submits the original forms and CSRF tokens.
    const moderator = await browser.newPage({ baseURL, viewport: page.viewportSize() });
    try {
        await moderator.goto('/sign-in?return_to=%2Fmoderation');
        await signIn(moderator);
        await fits(moderator);
        await moderator.screenshot({ path: testInfo.outputPath('moderation.png'), fullPage: true });
        await decide(moderator, `comment review ${reader.username}`, 'remove', `Removed spam ${reader.username}`);
        await decide(moderator, `discussion review ${reader.username}`, 'lock', `Closed thread ${reader.username}`);
        await link(moderator, 'Action history').click();
        await expect(moderator.getByText(`Removed spam ${reader.username}`)).toBeVisible();
        await expect(moderator.getByText(`Closed thread ${reader.username}`)).toBeVisible();

        await button(reply, 'Save reply').click();
        await expect(reply.getByRole('alert')).toContainText('no longer available');
        await expect(page.getByRole('alert')).toHaveCount(1);
        expect(new URL(page.url()).hash).toBe(`#comment-${comment}`);
        await button(post, 'Save thread').click();
        await expect(post.getByRole('alert')).toContainText('locked');
        await expect(post.getByRole('heading')).toHaveText('An account lifecycle conversation');
        await moderator.goto(path);
        for (const view of [page, tab, moderator]) {
            await expect(view.locator('.mf-contribution')).toHaveCount(0);
            expect(await view.content()).not.toContain('Unpublished');
        }
    } finally {
        await moderator.close();
        await tab.close();
    }
    await button(page, 'Sign out').click();
    await page.goto(path);
    await expect(page.getByText('[Comment removed]')).toBeVisible();
    await expect(page.getByText('This conversation is closed to new replies.')).toBeVisible();
    await expect(page.getByText('Keep this reply too.')).toHaveCount(0);
    await expect(page.getByText(`Removed spam ${reader.username}`)).toHaveCount(0);
});

test.describe('HTML forms', () => {
    test.use({ javaScriptEnabled: false });
    test('a private invitation discloses no posts before acceptance and leaving removes access', async ({ page, request }) => {
        const reader = await createAccount(request);
        const name = `Private ${randomUUID().slice(0, 8)}`;
        const path = await board(page, name, true);
        await summary(page, 'Start a source discussion').click();
        await page.getByLabel('Source URL').fill(`https://example.test/private/${reader.username}`);
        await page.getByLabel('Discussion title').fill(`Confidential ${name}`);
        await page.locator('#discussion-tags').fill(reader.username);
        await button(page, 'Post discussion').click();
        await expect(page.getByRole('heading', { name: `Confidential ${name}` })).toBeVisible();
        const thread = new URL(page.url()).pathname;
        const profile = await page.locator('.mf-thread-detail a.mf-author-name').getAttribute('href');
        const visibleCount = async (member) => {
            await page.goto(profile);
            const title = link(page, `Confidential ${name}`);
            if (member) await expect(title).toBeVisible();
            else expect(await page.content()).not.toContain(name);
            const label = await page.locator('#mf-return p').last().innerText();
            return Number(label.split(' ')[0].replaceAll(',', ''));
        };
        await link(page, name).click();
        await summary(page, 'Manage members and roles').click();
        await page.getByLabel('Exact username').fill(reader.username);
        await page.getByLabel('Membership action').selectOption('invite');
        await button(page, 'Update member').click();
        await expect(page.getByText('Community updated.')).toBeVisible();
        await switchTo(page, '/communities', reader);
        await expect(link(page, name)).toHaveCount(0);
        await page.goto(`/tags/${reader.username}`);
        await expect(page.locator('.mf-discovery-post')).toHaveCount(0);
        expect((await page.goto(thread)).status()).toBe(403);
        await expect(page.getByText(`Confidential ${name}`)).toHaveCount(0);
        const before = await visibleCount(false);
        await page.goto('/communities');
        await button(page, 'Accept invitation').click();
        await expect(page.getByText(/Private · 2 members · Member/)).toBeVisible();
        await expect(link(page, `Confidential ${name}`)).toBeVisible();
        await page.goto(`/tags/${reader.username}`);
        await expect(link(page, `Confidential ${name}`)).toBeVisible();
        expect(await visibleCount(true)).toBe(before + 1);
        await page.goto(path);
        await summary(page, 'Joined').click();
        await button(page, 'Leave community').click();
        await expect(page.getByText('You left the community.')).toBeVisible();
        expect(await visibleCount(false)).toBe(before);
        await page.goto(`/tags/${reader.username}`);
        await expect(page.locator('.mf-discovery-post')).toHaveCount(0);
        expect((await page.goto(path)).status()).toBe(404);
        await expect(page.getByText(name)).toHaveCount(0);
        expect((await page.goto(thread)).status()).toBe(403);
        await expect(page.getByText(`Confidential ${name}`)).toHaveCount(0);
    });
});
