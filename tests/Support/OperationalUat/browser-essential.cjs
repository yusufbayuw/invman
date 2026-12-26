const { chromium } = require('../../../output/operational-uat-runtime/browser/node_modules/playwright');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs/promises');
const path = require('node:path');
const assert = require('node:assert/strict');
const paceLogin = require('./login-pace.cjs');

const root = path.resolve(__dirname, '../../..');
const runtime = path.join(root, 'output/operational-uat-runtime');
const out = path.join(root, 'docs/operational-readiness/evidence/2026-11-04');
const base = 'http://127.0.0.1:8876';
const results = [];
let browser, password, page;
const errors = [];
const cli = mode => execFileSync(process.env.UAT_PHP || 'php', [path.join(__dirname, 'maintenance-v4-fixture.php'), mode], {
    encoding: 'utf8', timeout: 60000, env: { ...process.env, INVMAN_V4_BROWSER_QA: '1' },
});
const redact = text => String(text).replace(/Qa![a-f0-9]{32}/g, '[REDACTED]')
    .replace(/([?&](?:signature|token|key|secret)=)[^\s&"\\]+/gi, '$1[REDACTED]');

async function save() {
    await fs.writeFile(path.join(out, 'browser-essential.json'), JSON.stringify({
        scope: 'Normal browser login; representative desktop/mobile roles; G-I and one V4 procurement decision; database state readback',
        results, errors, pass: results.length === 4 && results.every(r => r.status === 'PASS') && !errors.length,
    }, null, 2));
}

async function open(url, status = 200) {
    const dest = new URL(url, base);
    assert.equal(dest.origin, base);
    const response = await page.goto(dest.toString(), { waitUntil: 'domcontentloaded' });
    assert.equal(response.status(), status, dest.pathname);
    if (status !== 200) return;
    const close = page.locator('.pwa-onboarding__close');
    if (await close.isVisible()) await close.click();
    const overlay = page.locator('.fi-sidebar-close-overlay');
    if (await overlay.isVisible()) {
        const box = await overlay.boundingBox();
        assert.ok(box);
        await overlay.click({ position: { x: box.width - 12, y: Math.min(300, box.height / 2) } });
        await overlay.waitFor({ state: 'hidden' });
    }
}

// Check rendered dimensions rather than just CSS classes; works for square and wide logos.
async function assertBrandLogo(selector, maxWidth, maxHeight) {
    const logo = page.locator(selector + ':visible');
    await logo.first().waitFor({ state: 'visible' });
    assert.equal(await logo.count(), 1, 'Expected one visible brand logo');
    await logo.evaluate(img => img.decode());
    const size = await logo.evaluate(img => {
        const rect = img.getBoundingClientRect();
        return { width: rect.width, height: rect.height, naturalWidth: img.naturalWidth, naturalHeight: img.naturalHeight };
    });
    assert.ok(size.width > 0 && size.height > 0 && size.width <= maxWidth + 1 && size.height <= maxHeight + 1,
        'Logo exceeds bounds: ' + JSON.stringify(size));
    assert.ok(Math.abs(size.width / size.height - size.naturalWidth / size.naturalHeight) < 0.04,
        'Distorted logo: ' + JSON.stringify(size));
}

async function login(user, mobile = false) {
    await paceLogin();
    const context = await browser.newContext(mobile
        ? { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true }
        : { viewport: { width: 1366, height: 900 } });
    page = await context.newPage();
    page.setDefaultTimeout(15000);
    page.on('pageerror', error => errors.push(redact(error.message)));
    page.on('response', response => {
        const url = new URL(response.url());
        if (url.origin === base && response.status() >= 500) errors.push(url.pathname + ' HTTP ' + response.status());
    });
    await open('/');
    await assertBrandLogo('img.invman-brand-logo-navigation', 144, 40);
    await open('/admin/login');
    await assertBrandLogo('img.invman-brand-logo-auth', 208, 88);
    await page.locator('input[id="data.email"]').fill(user);
    await page.locator('input[type=password]').fill(password);
    await page.waitForFunction(() => !!document.querySelector('input[name="cf-turnstile-response"]')?.value, {}, { timeout: 30000 });
    await page.getByRole('button', { name: 'Masuk', exact: true }).click();
    await page.waitForURL(base + '/admin', { waitUntil: 'domcontentloaded', timeout: 45000 });
    await open('/admin');
    await page.getByRole('heading', { level: 1 }).first().waitFor();
    if (!mobile) await assertBrandLogo('img.invman-brand-logo-navigation', 144, 40);
    return context;
}

async function select(scope, suffix, label) {
    const field = scope.locator('select[id$=".' + suffix + '"]').last();
    await field.waitFor({ state: 'attached' });
    const widget = scope.locator('.choices:has(select[id$=".' + suffix + '"])').last();
    if (await widget.count()) {
        await widget.locator('.choices__inner').click();
        await widget.locator('.choices__list--dropdown .choices__item--choice').filter({ hasText: label }).first().click();
    } else {
        await field.selectOption({ label });
    }
}

async function layout() {
    const size = await page.evaluate(() => ({ viewport: innerWidth, document: document.documentElement.scrollWidth }));
    assert.ok(size.document <= size.viewport + 1, 'Horizontal document overflow: ' + JSON.stringify(size));
}

async function check(id, user, mobile, fn) {
    let context;
    try {
        context = await login(user, mobile);
        await fn();
        assert.equal(errors.length, 0, 'Unexpected browser/runtime errors');
        results.push({ id, status: 'PASS', viewport: page.viewportSize() });
    } catch (error) {
        results.push({ id, status: 'FAIL', error: redact(error.message) });
        if (page) await page.screenshot({ path: path.join(out, id + '-error.png'), timeout: 10000,
            mask: [page.locator('img[alt^="QR"]')] }).catch(() => {});
        throw error;
    } finally {
        if (context) await context.close();
        await save();
    }
}

(async () => {
    assert.equal(process.env.INVMAN_V4_BROWSER_QA, '1', 'Explicit synthetic QA required');
    cli('prepare');
    const fixture = JSON.parse(await fs.readFile(path.join(runtime, 'maintenance-v4-fixture.json'), 'utf8'));
    const legacy = JSON.parse(await fs.readFile(path.join(out, 'fixtures.json'), 'utf8'));
    password = (await fs.readFile(path.join(runtime, 'app/.env'), 'utf8')).match(/^SEEDED_USER_PASSWORD="([^"]+)"$/m)?.[1];
    assert.ok(password);
    browser = await chromium.launch({ headless: true });

    await check('admin-report-and-preset', 'admin', false, async () => {
        await page.locator('nav[aria-label="Pekerjaan sehari-hari"]').getByRole('link', { name: /Tiket Perlu Ditinjau/ }).waitFor();
        await open('/admin/tiket?activeTab=approval');
        await page.getByText('Tiket Perlu Ditinjau', { exact: true }).first().waitFor();
        await open('/admin/ringkasan-perawatan');
        await page.getByText(/Saat ini · semua periode/).first().waitFor();
        await page.getByText(/Periode dipilih ·/).first().waitFor();
        await page.getByText('Laporan Masuk', { exact: true }).waitFor();
        await page.getByText('Pekerjaan yang Melewati Tenggat', { exact: true }).waitFor();
        await page.locator('canvas').first().waitFor({ state: 'visible' });
        await layout();
        await page.screenshot({ path: path.join(out, 'essential-report-desktop.png') });
        await open('/admin/tiket/' + fixture.repair.id);
        const previewLink = page.locator('a[href*="/perawatan/pdf"][href*="preview=1"]:visible').first();
        await previewLink.waitFor();
        const beforePreview = page.url();
        await previewLink.click();
        const viewer = page.locator('#file-preview-modal[open]');
        await viewer.locator('iframe[src^="blob:"]').waitFor({ timeout: 30000 });
        assert.equal(page.url(), beforePreview, 'Document preview must not navigate away');
        assert.ok(!(await viewer.locator('[data-preview-download]').getAttribute('href')).includes('preview=1'));
        assert.ok((await viewer.locator('[data-preview-direct]').getAttribute('href')).includes('preview=1'));
        assert.equal(await viewer.locator('[data-preview-direct]').getAttribute('target'), '_blank');
        await page.keyboard.press('Escape');
        await viewer.waitFor({ state: 'hidden' });
        const comment = page.locator('[data-ticket-comment]').filter({ hasText: 'Synthetic compact conversation preview.' });
        await comment.waitFor();
        assert.equal(await comment.locator('strong').textContent(), 'Synthetic V4 Reporter:');
        assert.equal(await comment.locator('img').count(), 0);
        await comment.getByRole('link', { name: 'Lampiran', exact: true }).click();
        const commentViewer = page.locator('#file-preview-modal[open]');
        const commentImage = commentViewer.locator('img[src^="blob:"]');
        await commentImage.waitFor({ state: 'visible' });
        await commentImage.evaluate(img => img.decode());
        assert.equal(await commentImage.evaluate(img => img.naturalWidth), 36);
        assert.equal(page.url(), beforePreview);
        await commentViewer.locator('[data-preview-close]').last().click();
        await commentViewer.waitFor({ state: 'hidden' });
        await open('/admin/item-instance-checklist/' + legacy.viewer_checklist_id);
        const photoUrl = page.url();
        await page.getByRole('link', { name: 'Lihat foto', exact: true }).click();
        const photoViewer = page.locator('#file-preview-modal[open]');
        const photo = photoViewer.locator('img[src^="blob:"]');
        await photo.waitFor({ state: 'visible' });
        await photo.evaluate(img => img.decode());
        assert.equal(await photo.evaluate(img => img.naturalWidth), 32);
        assert.equal(page.url(), photoUrl);
        assert.ok((await photoViewer.locator('[data-preview-download]').getAttribute('href')).includes('download=1'));
        assert.equal(await photoViewer.locator('[data-preview-direct]').isVisible(), true);
        await photoViewer.locator('[data-preview-close]').last().click();
        await photoViewer.waitFor({ state: 'hidden' });
        await open('/admin/item-instance-checklist/' + legacy.viewer_checklist_id + '/edit');
        await page.getByRole('link', { name: 'Lihat file tersimpan', exact: true }).click();
        await page.locator('#file-preview-modal[open] img[src^="blob:"]').evaluate(img => img.decode());
        await page.keyboard.press('Escape');
        await page.locator('#file-preview-modal[open]').waitFor({ state: 'hidden' });
        await open('/admin/work-order-workflows/create');
        await page.getByRole('button', { name: 'Gunakan Alur Standar V4', exact: true }).click();
        const dialog = page.locator('.fi-modal-window:visible').last();
        await dialog.waitFor();
        await select(dialog, 'staff_title_id', 'Staf Fasilitas');
        await select(dialog, 'supervisor_title_id', 'Supervisor Fasilitas');
        await select(dialog, 'manager_title_id', 'Manager Fasilitas');
        await dialog.getByRole('button', { name: 'Isi draft', exact: true }).click();
        await dialog.waitFor({ state: 'hidden' });
        await page.waitForFunction(() => [...document.querySelectorAll('input[id$=".label"]')].map(input => input.value).join('|')
            === 'Persetujuan Supervisor|Persetujuan Manajer');
        for (const flag of ['require_initial_assessment', 'material_procurement_v4', 'cash_settlement_v4', 'execution_qc_v4', 'budget_backlog_v4']) {
            assert.equal(await page.locator('button[role="switch"][id="data.' + flag + '"]').getAttribute('aria-checked'), 'true');
        }
        await page.screenshot({ path: path.join(out, 'essential-preset.png') });
        // Never save or publish this draft. The real write/authorization tests are in PHPUnit.
    });

    await check('supervisor-shortcut-and-decision', fixture.actors.supervisor.username, false, async () => {
        const shortcut = page.locator('nav[aria-label="Pekerjaan sehari-hari"]').getByRole('link', { name: /Putuskan Pengadaan/ });
        await shortcut.waitFor({ state: 'visible' });
        await shortcut.click();
        await page.waitForURL(url => url.pathname === new URL(fixture.urls.procurement, base).pathname);
        const row = page.locator('tr').filter({ hasText: fixture.repair.number }).first();
        await row.getByRole('button', { name: 'Keputusan Supervisor', exact: true }).click();
        const dialog = page.locator('.fi-modal-window:visible').last();
        await dialog.waitFor();
        await select(dialog, 'decision', 'Setujui');
        await dialog.locator('textarea[id$=".reason"]').fill('Synthetic essential browser approval.');
        await dialog.locator('button[type=submit]').last().click();
        await dialog.waitFor({ state: 'hidden' });
        const state = JSON.parse(cli('state').trim().split('\n').at(-1));
        assert.equal(state.order_status, 'manager_review');
        await open('/admin');
        assert.equal(await page.locator('nav[aria-label="Pekerjaan sehari-hari"]').getByRole('link', { name: /Putuskan Pengadaan/ }).count(), 0);
    });

    await check('reporter-mobile-scope', fixture.actors.reporter.username, true, async () => {
        const workspace = page.locator('nav[aria-label="Pekerjaan sehari-hari"]');
        const primary = workspace.locator('section[aria-label="Tindakan Cepat"]');
        assert.equal(await primary.getByRole('link', { name: /Ajukan Peminjaman/ }).count(), 1);
        assert.equal(await primary.locator('a[href$="/admin/ajukan-peminjaman"]').count(), 0);
        await primary.getByRole('link', { name: /Ajukan Peminjaman/ }).click();
        await page.waitForURL(base + '/admin/peminjaman-cepat');
        const multi = page.getByRole('link', { name: 'Opsi lanjutan: multi-aset' });
        await multi.waitFor();
        await layout();
        // The clean path is one click, before any form data is entered.
        await multi.click();
        await page.waitForURL(base + '/admin/ajukan-peminjaman');
        await page.getByText('Tambah kebutuhan', { exact: true }).waitFor();
        await open('/admin/peminjaman-cepat');
        const purpose = page.locator('input[id="data.purpose"]');
        await purpose.fill('Synthetic unsaved purpose');
        await purpose.press('Tab');
        const dirty = page.waitForEvent('dialog', { timeout: 15000 }).then(async dialog => {
            assert.equal(dialog.type(), 'beforeunload');
            await dialog.dismiss();
        });
        await Promise.all([dirty, multi.click({ noWaitAfter: true })]);
        assert.equal(page.url(), base + '/admin/peminjaman-cepat');
        assert.equal(await purpose.inputValue(), 'Synthetic unsaved purpose');
        const discard = page.waitForEvent('dialog', { timeout: 15000 }).then(dialog => dialog.accept());
        await Promise.all([discard, multi.click({ noWaitAfter: true })]);
        await page.waitForURL(base + '/admin/ajukan-peminjaman');
        await open('/admin/tiket?activeTab=reported');
        await page.getByText('Laporan Saya', { exact: true }).first().waitFor();
        await open('/admin/ringkasan-perawatan');
        await page.getByText('Laporan Masuk', { exact: true }).waitFor();
        await page.getByText('Pekerjaan yang Melewati Tenggat', { exact: true }).waitFor();
        await layout();
        await page.screenshot({ path: path.join(out, 'essential-report-mobile.png') });
        await open('/admin/tiket/' + fixture.repair.id);
        await page.getByText('Pantau tahap dan riwayat penanganan. Tindakan berikutnya muncul sesuai kewenangan Anda.', { exact: true }).waitFor();
        assert.equal(await page.getByText(/Periksa tab Kebutuhan Material dan pembelian yang tersedia/).count(), 0);
        await open('/admin/work-order-workflows/create', 403);
        const foreign = legacy.tickets.find(ticket => ticket.title === 'QA Operational sd');
        assert.ok(foreign);
        await open('/admin/tiket/' + foreign.id, 404);
    });

    await check('technician-mobile-scope', fixture.actors.team.username, true, async () => {
        const workspace = page.locator('nav[aria-label="Pekerjaan sehari-hari"]');
        await workspace.getByRole('link', { name: /Tugas Saya/ }).first().waitFor();
        assert.equal(await workspace.getByRole('link', { name: /Ajukan Peminjaman/ }).count(), 0);
        await open('/admin/tiket?activeTab=mine');
        await page.getByText('Tugas Saya', { exact: true }).first().waitFor();
        await open('/admin/tiket/' + fixture.repair.id);
        await page.getByText('Periksa tab Kebutuhan Material dan pembelian yang tersedia. Tindak lanjuti sesuai kewenangan Anda.', { exact: true }).waitFor();
        await open('/admin/ringkasan-perawatan', 403);
    });
    assert.equal(results.length, 4);
    assert.equal(errors.length, 0);
    console.log(JSON.stringify({ pass: true, scenarios: results.length }));
})().catch(error => {
    console.error(redact(error.message));
    process.exitCode = 1;
}).finally(async () => {
    if (browser) await browser.close();
    await save();
});
