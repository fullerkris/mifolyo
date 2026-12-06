import { randomUUID } from 'node:crypto';
import { test, expect } from '@playwright/test';
import { assertStaging, navigate } from './helpers.js';
import { accountSignIn, createAccount, createAccountThread, password, submitAccount } from './account-helpers.js';

test.beforeEach(async ({ request }) => assertStaging(request));

async function registration(page, topics = []) {
    const username = `topics_${randomUUID().replaceAll('-', '').slice(0, 12)}`;
    const email = `${username}@staging.mifolyo.test`;
    await submitAccount(page, 'Create account', async () => {
        await page.getByLabel('Display name', { exact: true }).fill('Topic reader');
        await page.getByLabel('Username', { exact: true }).fill(username);
        await page.getByLabel('Email', { exact: true }).fill(email);
        await page.getByLabel('Password', { exact: true }).fill(password);
        await page.getByLabel('Confirm password', { exact: true }).fill(password);
        for (const topic of topics) await page.getByRole('checkbox', { name: topic, exact: true }).check();
    });
    await expect(page.getByRole('button', { name: 'Sign out', exact: true })).toBeVisible();
    return { username, email };
}

async function layouts(page, name, info) {
    for (const width of info.project.name === 'mobile' ? [320] : [768, 1440]) {
        await page.setViewportSize({ width, height: 1000 });
        for (const theme of ['light', 'dark']) {
            if (await page.locator('html').getAttribute('data-theme') !== theme) await page.locator('[data-theme-toggle]').click();
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
            await page.screenshot({ path: info.outputPath(`${name}-${width}-${theme}.png`), fullPage: true, animations: 'disabled' });
        }
    }
}

test('optional registration interests drive real source suggestions and survive another browser', async ({ page, browser, baseURL }, info) => {
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const destination = '/search/exact?q=staging&page=2';
    await page.goto('/register?'+new URLSearchParams({ return_to: destination }));
    await expect(page.getByRole('checkbox')).toHaveCount(8);
    await layouts(page, 'registration', info);
    const account = await registration(page, ['Science', 'Technology']);
    await expect(page).toHaveURL(baseURL+destination);
    await page.goto('/account?'+new URLSearchParams({ return_to: destination }));
    await expect(page.getByRole('checkbox', { name: 'Science', exact: true })).toBeChecked();
    await expect(page.getByRole('checkbox', { name: 'Technology', exact: true })).toBeChecked();
    const writing = page.getByRole('checkbox', { name: 'Writing', exact: true });
    await writing.focus();
    await page.keyboard.press('Space');
    await expect(writing).toBeChecked();
    await page.getByRole('checkbox', { name: 'General', exact: true }).check();
    await page.getByRole('button', { name: 'Save interests' }).click();
    await expect(page.getByRole('alert')).toContainText('3');
    await page.getByRole('checkbox', { name: 'General', exact: true }).uncheck();
    await writing.uncheck();
    await page.getByRole('button', { name: 'Save interests' }).click();
    await expect(page.getByRole('status').filter({ hasText: 'Your interests are saved.' })).toBeVisible();
    await expect(page.getByRole('link', { name: '← Back to browsing', exact: true })).toHaveAttribute('href', destination);
    await layouts(page, 'settings', info);

    const source = `https://example.test/topics/${account.username}`;
    const discussion = '/discussions?'+new URLSearchParams({ url: source, from: destination });
    await page.goto(discussion);
    await expect(page.locator('[data-thread-empty]')).toBeVisible();
    await page.locator('summary').filter({ hasText: 'Start a thread' }).click();
    await page.getByLabel('Discussion topic').selectOption('science');
    const title = `Staging source assessment ${account.username}`;
    await page.getByLabel('Discussion title').fill(title);
    await page.getByLabel('Body optional').fill('Synthetic staging example: which evidence supports the source?');
    await page.getByRole('button', { name: 'Start thread', exact: true }).click();
    await expect(page.locator('[data-create-status]')).toContainText('Thread created.');
    await expect(page.locator('[data-thread-empty]')).toBeHidden();
    const threadHref = await page.getByRole('link', { name: 'Open your conversation →' }).getAttribute('href');
    await page.goto('/topics?'+new URLSearchParams({ from: destination }));
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Discussions for your interests');
    const suggestion = page.getByRole('link', { name: title, exact: true });
    await expect(suggestion).toHaveAttribute('href', baseURL+threadHref);
    expect((await page.locator('main .mf-thread .mf-eyebrow').allTextContents()).every(t => ['Science', 'Technology'].includes(t.trim()))).toBe(true);
    await layouts(page, 'suggestions', info);
    await suggestion.click();
    await expect(page.locator('.mf-thread-detail .mf-eyebrow')).toHaveText('Science');
    await expect(page.locator('.mf-thread-detail .mf-source-link')).toHaveAttribute('href', source);
    await expect(page.getByRole('link', { name: 'Back to results', exact: false })).toHaveAttribute('href', destination+'#mf-return');
    await expect(page.locator('.mf-comments')).toContainText('No replies yet.');

    const second = await browser.newContext({ baseURL });
    try {
        const reader = await second.newPage();
        await reader.goto('/sign-in?return_to=%2Faccount');
        await accountSignIn(reader, account.email);
        await expect(reader.getByRole('checkbox', { name: 'Science', exact: true })).toBeChecked();
        await expect(reader.getByRole('checkbox', { name: 'Technology', exact: true })).toBeChecked();
        await reader.getByRole('checkbox', { name: 'Science', exact: true }).uncheck();
        await reader.getByRole('checkbox', { name: 'Technology', exact: true }).uncheck();
        await reader.getByRole('button', { name: 'Save interests' }).click();
        await reader.reload();
        await expect(reader.locator('[name="interests[]"]:checked')).toHaveCount(0);
        await reader.goto('/topics');
        await expect(reader.getByRole('heading', { level: 1 })).toHaveText('Explore discussions');
    } finally { await second.close(); }
    expect(errors).toEqual([]);
});

test('skipping interests and ordinary settings forms retain the exact thread reply destination without JavaScript', async ({ browser, baseURL, isMobile, request }) => {
    const author = await createAccount(request);
    const { thread, comment } = await createAccountThread(request, author);
    const from = '/images?q=staging&page=2';
    const destination = `/threads/${thread}?${new URLSearchParams({ from, reply_to: String(comment) })}#comment-${comment}`;
    const context = await browser.newContext({ baseURL, javaScriptEnabled: false, viewport: { width: isMobile ? 320 : 1440, height: 1000 } });
    try {
        const page = await context.newPage();
        await page.goto('/register?'+new URLSearchParams({ return_to: destination }));
        await registration(page);
        await expect(page).toHaveURL(baseURL+destination);
        await page.goto('/account?'+new URLSearchParams({ return_to: destination }));
        await expect(page.locator('[name="interests[]"]:checked')).toHaveCount(0);
        await page.getByRole('checkbox', { name: 'General', exact: true }).check();
        await page.getByRole('button', { name: 'Save interests' }).click();
        await page.reload();
        await expect(page.getByRole('checkbox', { name: 'General', exact: true })).toBeChecked();
        await expect(page.getByRole('link', { name: '← Back to browsing', exact: true })).toHaveAttribute('href', destination);
        await page.getByRole('link', { name: 'See suggested discussions →' }).click();
        await expect(page.getByRole('heading', { level: 1 })).toHaveText('Discussions for your interests');
        await expect(page.locator('.mf-topic-thread').first()).toBeVisible();
        await page.getByRole('link', { name: 'Next →', exact: true }).click();
        await expect(page.getByRole('navigation', { name: 'Topic discussion pages' })).toContainText('Page 2');
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    } finally { await context.close(); }
});

test('guidelines and empty states offer useful next steps with retained reading context', async ({ page }, info) => {
    const query = `missing${randomUUID().replaceAll('-', '')}`;
    const origin = '/search/exact?'+new URLSearchParams({ q: query });
    await navigate(page, () => page.goto(origin));
    await expect(page.getByRole('heading', { name: 'No results found', exact: true })).toBeVisible();
    await expect(page.getByRole('searchbox')).toHaveValue(query);
    await layouts(page, 'search-empty', info);
    await page.getByRole('link', { name: 'Explore discussions by topic', exact: true }).click();
    await expect(page.getByRole('link', { name: '← Back to browsing', exact: true })).toHaveAttribute('href', origin);
    await page.getByRole('navigation', { name: 'Discussion topics' }).getByRole('link', { name: 'Creative', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'No discussions in these topics yet', exact: true })).toBeVisible();
    await layouts(page, 'topics-empty', info);
    const topicURL = new URL(page.url());
    await page.locator('main').getByRole('link', { name: 'Community guidelines', exact: true }).click();
    await expect(page.locator('.mf-guidelines-list li')).toHaveCount(8);
    await expect(page.getByRole('link', { name: '← Back to browsing', exact: true })).toHaveAttribute('href', topicURL.pathname+topicURL.search);
    await layouts(page, 'guidelines', info);
    await navigate(page, () => page.goto('/images?'+new URLSearchParams({ q: query, from: origin })));
    await expect(page.getByRole('heading', { name: 'No images found', exact: true })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Search the web for this subject' })).toHaveAttribute('href', /\/search\?q=missing/);
    await expect(page.getByRole('link', { name: /Back to results/ })).toHaveAttribute('href', origin+'#mf-return');
    const source = `https://example.test/empty/${query}`;
    await page.goto('/discussions?'+new URLSearchParams({ url: source, from: origin }));
    await expect(page.locator('[data-thread-empty]')).toContainText('What makes this source useful?');
    await expect(page.getByRole('link', { name: 'Sign in to start a thread' })).toBeVisible();
    await page.locator('[data-thread-guidelines]').click();
    const back = new URL(await page.getByRole('link', { name: '← Back to browsing', exact: true }).getAttribute('href'), page.url());
    expect(back.searchParams.get('url')).toBe(source);
    expect(back.searchParams.get('from')).toBe(origin);
});
