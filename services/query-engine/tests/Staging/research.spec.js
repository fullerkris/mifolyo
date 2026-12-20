import { test, expect } from '@playwright/test';
import { randomUUID } from 'node:crypto';
import { assertStaging, signIn } from './helpers.js';
import { api, createAccount, accountSignIn } from './account-helpers.js';

const link = (page, name) => page.getByRole('link', { name, exact: true });
const button = (page, name) => page.getByRole('button', { name, exact: true });
const fits = async page => expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);

test.use({ javaScriptEnabled: false });
test.beforeEach(async ({ request, page, isMobile }) => {
    await assertStaging(request);
    if (isMobile) await page.setViewportSize({ width: 320, height: 800 });
});

async function setup(page, request, reviewed = true) {
    const reader = await createAccount(request);
    const response = await api(request, 'post', '/navigator-sources', {
        name: 'Fieldwork', title: 'Draft heading', note: 'Private memo', passage: 'Secret passage',
        collection: 'My personal folder', source_url: `https://example.test/${reader.username}#source`,
    }, reader.token);
    expect(response.status()).toBe(201);
    const { navigator_id: id, id: source } = (await response.json()).data;
    if (reviewed) {
        const review = await api(request, 'put', `/navigators/${id}/sources/${source}/citation`, {
            revision: 1, title: 'Reviewed guide', authors: 'Smith, Ada',
        }, reader.token);
        expect(review.status()).toBe(200);
    }
    await page.goto(`/navigators/${id}/citations`);
    await accountSignIn(page, reader.email);
    return { reader, id, source };
}

test('review a citation, export RIS and connect a highlight to a private note', async ({ page, request }, testInfo) => {
    const { source } = await setup(page, request, false);
    await page.locator('.mf-reference summary').click();
    await page.getByLabel('Citation title').fill('Reviewed guide');
    await page.getByLabel('Authors').fill('Smith, Ada');
    await page.getByLabel('Publication date').fill('2026-01-02');
    await page.getByLabel('ISBN').fill('9780306406157');
    await fits(page);
    await button(page, 'Save reviewed citation').click();
    await expect(page.locator('.mf-reference-line')).toContainText('Smith, A. (2026, January 2)');
    await page.getByLabel('File format').selectOption('ris');
    const pending = page.waitForEvent('download');
    await button(page, 'Download selection').click();
    const download = await pending;
    expect(download.suggestedFilename()).toBe('references.ris');
    const stream = await download.createReadStream();
    let ris = '';
    for await (const chunk of stream) ris += chunk;
    expect(ris).toContain('TI  - Reviewed guide');
    expect(ris).not.toMatch(/Private memo|Secret passage|My personal folder/);
    await link(page, 'Research map').click();
    await page.getByLabel('From item').selectOption({ label: 'Highlight · Secret passage' });
    await page.getByLabel('To item').selectOption(`note:${source}`);
    await page.getByLabel('Relationship').selectOption('supports');
    await page.getByLabel('Why these are connected').fill('The two readings agree.');
    await button(page, 'Add connection').click();
    await expect(page.locator('#connections')).toContainText('The two readings agree.');
    await page.locator('.mf-map-target button').click();
    await expect(page.locator('.mf-map-focus')).toContainText('Private memo');
    await fits(page);
    await page.screenshot({ path: testInfo.outputPath('research-map.png') });
    await button(page, 'Remove connection').click();
    await expect(page.locator('#connections')).toContainText('No connections yet.');
});

async function preview(page, destination) {
    await link(page, 'Sharing').click();
    await page.getByLabel('Include Reviewed guide').check();
    await page.getByLabel('Share with').selectOption(destination);
    await page.getByLabel('New library title').fill('Public weather references');
    await button(page, 'Preview sharing').click();
    await expect(page.locator('main')).toContainText('Reviewed guide');
    await expect(page.locator('main')).not.toContainText('Private memo');
    await expect(page.locator('main')).not.toContainText('My personal folder');
    await fits(page);
}

test('a guest can read a published snapshot and copy its references after sign-in', async ({ page, request }) => {
    const guest = await createAccount(request);
    await setup(page, request);
    await preview(page, 'public');
    await button(page, 'Publish publicly').click();
    await expect(page).toHaveURL(/\/libraries\/\d+$/);
    const url = page.url();
    await button(page, 'Sign out').click();
    await page.goto(url);
    await expect(page.locator('main')).toContainText('Reviewed guide');
    await expect(page.locator('main')).not.toContainText('Secret passage');
    await link(page, 'Sign in to copy this library').click();
    await accountSignIn(page, guest.email);
    await page.getByText('Copy to a new Navigator', { exact: true }).click();
    await page.getByLabel('New Navigator name').fill('Reading list');
    await button(page, 'Copy references').click();
    await expect(page.locator('.mf-reference')).toContainText('Reviewed guide');
    await link(page, 'Saved & search').click();
    await expect(page.locator('.mf-nav-source')).not.toContainText('Private memo');
    await expect(page.locator('.mf-nav-source')).toContainText('Watch for new discussions');
    await fits(page);
});

test('an invited collaborator accepts before reading and can leave', async ({ page, request }) => {
    const guest = await createAccount(request);
    await setup(page, request);
    await preview(page, 'invite');
    await button(page, 'Share references').click();
    await page.getByLabel('MiFolyo username').fill(guest.username);
    await button(page, 'Invite collaborator').click();
    await expect(page.getByText(`${guest.username} · Invited`)).toBeVisible();
    const url = page.url();
    await button(page, 'Sign out').click();
    expect((await page.goto(url)).status()).toBe(404);
    await page.goto('/sign-in?return_to=%2Flibraries');
    await accountSignIn(page, guest.email);
    await button(page, 'Accept invitation').click();
    await expect(page.locator('main')).toContainText('Reviewed guide');
    await expect(page.locator('main')).not.toContainText('Secret passage');
    await fits(page);
    await button(page, 'Leave library').click();
    expect((await page.goto(url)).status()).toBe(404);
});

test('revoking a collaborator invalidates an open suggestion preview', async ({ page, request, browser, baseURL }) => {
    const peer = await browser.newPage({ baseURL, javaScriptEnabled: false, viewport: page.viewportSize() });
    try {
        const { reader, id } = await setup(peer, request);
        await setup(page, request);
        await preview(page, 'invite');
        await button(page, 'Share references').click();
        const library = new URL(page.url()).pathname;
        await page.getByLabel('MiFolyo username').fill(reader.username);
        await button(page, 'Invite collaborator').click();
        await expect(page.getByText(`${reader.username} · Invited`)).toBeVisible();

        await peer.goto('/libraries');
        await button(peer, 'Accept invitation').click();
        await expect(peer).toHaveURL(new RegExp(`${library}$`));
        await peer.goto(`/navigators/${id}/sharing`);
        await peer.getByLabel('Include Reviewed guide').check();
        await peer.getByLabel('Share with').selectOption(`library:${library.split('/').pop()}`);
        await button(peer, 'Preview sharing').click();
        await expect(button(peer, 'Submit suggestions')).toBeVisible();

        await page.reload();
        await button(page, 'Revoke access').click();
        await expect(button(page, 'Revoke access')).toHaveCount(0);
        await button(peer, 'Submit suggestions').click();
        await expect(peer.getByRole('alert')).toBeVisible();
        expect(await peer.content()).not.toMatch(/Public weather references|Secret passage|Private memo|Reviewed guide/);
        expect((await peer.goto(library)).status()).toBe(404);
        await page.reload();
        await expect(button(page, 'Approve suggestion')).toHaveCount(0);
        await expect(page.locator('main')).not.toContainText(reader.username);
    } finally {
        await peer.close();
    }
});

test('community library suggestions require owner approval and access follows membership', async ({ page, browser, baseURL, request }) => {
    const owner = await api(request, 'post', '/auth/login', {
        email: 'reader@staging.mifolyo.test', password: 'local-staging-only-password',
    });
    expect(owner.status()).toBe(200);
    const { token } = (await owner.json()).data;
    const name = `Field group ${randomUUID().slice(0, 8)}`;
    const created = await api(request, 'post', '/communities', { name, spheres: ['technology'] }, token);
    expect(created.status()).toBe(201);
    const board = (await created.json()).data;
    const saved = await api(request, 'post', '/navigator-sources', {
        name, title: 'Private heading', source_url: 'https://example.test/field-kit',
    }, token);
    expect(saved.status()).toBe(201);
    const source = (await saved.json()).data;
    const review = await api(request, 'put', `/navigators/${source.navigator_id}/sources/${source.id}/citation`, {
        revision: 1, title: 'Field kit',
    }, token);
    expect(review.status()).toBe(200);
    await page.goto(`/navigators/${source.navigator_id}/sharing`);
    await signIn(page);
    await page.getByLabel('Include Field kit').check();
    await page.getByLabel('Share with').selectOption(`community:${board.id}`);
    await page.getByLabel('New library title').fill(name);
    await button(page, 'Preview sharing').click();
    await expect(page.locator('main')).toContainText(`Only current members of ${name}`);
    await button(page, 'Share references').click();
    await expect(page).toHaveURL(/\/libraries\/\d+$/);
    const library = page.url();
    const participant = await browser.newPage({ baseURL, javaScriptEnabled: false, viewport: page.viewportSize() });
    try {
        const { id } = await setup(participant, request);
        const home = `/communities/${board.slug}`;
        await participant.goto(home);
        await expect(participant.locator('#resources')).not.toContainText(name);
        await button(participant, 'Join community').click();
        await participant.locator('#resources').getByRole('link', { name }).click();
        await expect(participant).toHaveURL(library);
        await participant.goto(`/navigators/${id}/sharing`);
        await participant.getByLabel('Include Reviewed guide').check();
        await participant.getByLabel('Share with').selectOption(`library:${library.split('/').pop()}`);
        await button(participant, 'Preview sharing').click();
        await button(participant, 'Submit suggestions').click();
        await expect(participant.getByRole('status')).toContainText('submitted for owner review');
        await expect(participant.locator('main')).not.toContainText('Reviewed guide');
        await page.reload();
        await expect(page.locator('main')).not.toContainText('Secret passage');
        await button(page, 'Approve suggestion').click();
        await participant.reload();
        await expect(participant.locator('main')).toContainText('Reviewed guide');
        await expect(participant.locator('main')).not.toContainText('Private memo');
        await participant.goto(home);
        await participant.locator('summary').filter({ hasText: 'Joined' }).click();
        await button(participant, 'Leave community').click();
        expect((await participant.goto(library)).status()).toBe(404);
    } finally {
        await participant.close();
    }
});
