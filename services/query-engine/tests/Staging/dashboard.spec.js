import { test, expect } from '@playwright/test';
import { assertStaging, signIn } from './helpers.js';
import { accountSignIn, createAccount, api } from './account-helpers.js';

const link = (scope, name) => scope.getByRole('link', { name, exact: true });
const button = (scope, name) => scope.getByRole('button', { name, exact: true });
const summary = (scope, title) => scope.locator('summary').filter({ hasText: title });
const fits = async page => expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);

test.beforeEach(async ({ request, page, isMobile }) => {
    await assertStaging(request);
    if (isMobile) await page.setViewportSize({ width: 320, height: 800 });
});

async function create(page, name, template) {
    await page.getByLabel('Navigator name', { exact: true }).fill(name);
    await page.getByLabel('Dashboard template').selectOption(template);
    await button(page, 'Create Navigator').click();
    await expect(page.getByRole('heading', { name, exact: true })).toBeVisible();
    return new URL(page.url()).pathname;
}

test('template, reordered widgets, pinned composer and private following survive another sign-in', async ({ page, request }, testInfo) => {
    const { email, username } = await createAccount(request);
    await page.goto('/navigators');
    await accountSignIn(page, email);
    const path = await create(page, 'Weather desk', 'personal');
    await link(page, 'Customize').click();
    await page.getByLabel('Default feed').selectOption('following');
    await page.locator('input[name="pins[]"][value="general"]').check();
    await page.getByLabel('Followed tags').fill(`#${username}`);
    await page.locator('#column-questions').selectOption('1');
    await page.locator('#position-feed').selectOption('2');
    await page.locator('#column-events').selectOption('hidden');
    await fits(page);
    await button(page, 'Save dashboard').click();
    const center = page.locator('.mf-dash-lane-1 h2');
    await expect(center).toHaveText(['Open questions', 'Community feed']);
    await expect(page.locator('#widget-events')).toHaveCount(0);
    await fits(page);
    await summary(page, 'Write an original post').click();
    await page.getByLabel('Post to a pinned community').selectOption('general');
    await page.getByLabel('Post title').fill(`Field notes ${username}`);
    await page.getByLabel('Post text').fill('Comparing station locations.');
    await page.getByLabel('Tags (optional)').fill(username);
    await button(page, 'Publish post').click();
    await expect(page).toHaveURL(/\/threads\/\d+$/);
    await page.goto(path);
    await expect(link(page, `Field notes ${username}`)).toBeVisible();
    await fits(page);
    await page.screenshot({ path: testInfo.outputPath('dashboard.png') });
    await button(page, 'Trending').click();
    await expect(button(page, 'Trending')).toHaveAttribute('aria-pressed', 'true');
    await summary(page, 'New Navigator').click();
    await create(page, 'Quiet desk', 'blank');
    await expect(link(page, 'Add widgets')).toBeVisible();
    await expect(page.locator('#widget-feed')).toHaveCount(0);
    await link(page, 'Navigators').click();
    await expect(page.getByRole('heading', { name: 'Quiet desk', exact: true })).toBeVisible();
    await summary(page, 'Switch Navigator').click();
    await link(page, 'Weather desk').click();
    await expect(button(page, 'Following')).toHaveAttribute('aria-pressed', 'true');
    await button(page, 'Sign out').click();
    await page.goto(path);
    await accountSignIn(page, email);
    await expect(center).toHaveText(['Open questions', 'Community feed']);
    await expect(page.locator('#widget-pins')).toContainText(`#${username}`);
});

test('canonical watches and direct replies share a private inbox with read controls', async ({ page, request }) => {
    const reader = await createAccount(request);
    const sender = await createAccount(request);
    const source = `https://example.test/dashboard/${reader.username}`;
    const post = async title => {
        const response = await api(request, 'post', '/threads', {
            title, community_slug: 'general', source_url: source,
        }, sender.token);
        expect(response.status()).toBe(201);
    };
    const thread = await api(request, 'post', '/threads', {
        title: `Original ${reader.username}`, community_slug: 'general', source_url: source,
    }, reader.token);
    const id = (await thread.json()).data.id;
    await page.goto('/navigators');
    await accountSignIn(page, reader.email);
    await create(page, 'Stations', 'project');
    await link(page, 'Watches').click();
    const watches = page.url();
    await page.getByLabel('Page URL').fill(`${source}#section`);
    await button(page, 'Watch URL').click();
    await expect(button(page, 'Stop watching')).toBeVisible();
    await link(page, 'Inbox').click();
    await button(page, 'Turn on reply alerts').click();
    await post('Observed rainfall');
    expect((await api(request, 'post', `/posts/${id}/comments`, { body: 'An observation.' }, sender.token)).status()).toBe(201);
    await page.reload();
    await expect(page.locator('.mf-message')).toHaveCount(2);
    await expect(page.getByText('Activity · 2 unread')).toBeVisible();
    await expect(page.locator('.mf-message a').first()).toHaveAttribute('href', /#comment-\d+$/);
    await fits(page);
    await page.locator('.mf-message').filter({ hasText: 'Observed rainfall' }).getByText('Mark read').click();
    await expect(page.getByText('Activity · 1 unread')).toBeVisible();
    await page.goto(watches);
    await expect(page.getByText('Activity · 0 unread')).toBeVisible();
    await button(page, 'Stop watching').click();
    await post('More observations');
    await page.reload();
    await expect(page.getByText('No activity yet.')).toBeVisible();
    await fits(page);
});

test.describe('HTML-only calendar', () => {
    test.use({ javaScriptEnabled: false });
    test('community and event selections show one live workshop through edits and cancellation', async ({ page, request, browser, baseURL }, testInfo) => {
        const reader = await createAccount(request);
        const board = `Calendar lab ${reader.username.slice(-8)}`;
        await page.goto('/sign-in?return_to=%2Fcommunities');
        await signIn(page);
        await page.getByLabel('Community name', { exact: true }).fill(board);
        await page.getByLabel('Technology', { exact: true }).check();
        await button(page, 'Create community').click();
        await link(page, 'Calendar').click();
        await summary(page, 'Create event').click();
        const editor = page.locator('details[open]');
        await editor.getByLabel('Event title').fill('Sensor workshop');
        await editor.getByLabel('Location or meeting link').fill('Science hall');
        const date = new Date(Date.now() + 86400000 * 30).toISOString().slice(0, 10);
        await editor.getByLabel('Starts (UTC)').fill(`${date}T12:00`);
        await editor.getByLabel('Ends (UTC)').fill(`${date}T14:00`);
        await fits(page);
        await button(page, 'Publish event').click();
        await expect(page.getByText('Event published.')).toBeVisible();
        const event = page.url();
        const guest = await browser.newPage({ baseURL, javaScriptEnabled: false, viewport: page.viewportSize() });
        try {
            await guest.goto('/navigators');
            await accountSignIn(guest, reader.email);
            await create(guest, 'Meetups', 'community');
            for (const [action, submit] of [['Add community calendar', 'Add calendar'], ['Save event to Navigator', 'Save event']]) {
                await guest.goto(event);
                await expect(summary(guest, 'Edit event')).toHaveCount(0);
                await summary(guest, action).click();
                const save = guest.locator('details[open]');
                await expect(save.getByRole('combobox').locator('option:checked')).toHaveText('Meetups');
                await expect(save.getByRole('checkbox')).not.toBeChecked();
                await save.getByRole('checkbox').check();
                await button(save, submit).click();
                await expect(guest.locator('.mf-event-link')).toHaveCount(1);
            }
            await guest.getByLabel('Filter by community').selectOption({ label: board });
            await button(guest, 'Apply').click();
            await expect(guest.locator('.mf-event-link')).toContainText('Sensor workshop');
            await fits(guest);
            await summary(page, 'Edit event').click();
            await editor.getByLabel('Event title').fill('Revised workshop');
            await button(page, 'Update event').click();
            await expect(page.getByText('Event updated.')).toBeVisible();
            await link(guest, 'Calendar').click();
            await expect(guest.locator('.mf-event-link')).toContainText('Revised workshop');
            await summary(page, 'Cancel event').click();
            await button(page, 'Confirm cancellation').click();
            await expect(page.getByText('Event cancelled.')).toBeVisible();
            await guest.reload();
            await expect(guest.locator('.mf-event-link')).toContainText('Cancelled');
            await guest.screenshot({ path: testInfo.outputPath('calendar.png') });
            await guest.locator('.mf-inbox-link').click();
            await expect(guest.getByText('Activity · 2 unread')).toBeVisible();
        } finally {
            await guest.close();
        }
    });
});
