const headerAction = require('./header-action.cjs');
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
const mobile = process.env.UAT_VIEWPORT === 'mobile';
const viewport = mobile ? { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true } : { viewport: { width: 1366, height: 900 } };
const results = [];
const sessions = new Map();
let browser, fixture, password;
const cli = (mode) => execFileSync(process.env.UAT_PHP || 'php', [path.join(__dirname, 'maintenance-v4-fixture.php'), mode], {
    stdio: ['ignore', 'pipe', 'pipe'], env: { ...process.env, INVMAN_V4_BROWSER_QA: '1' },
    timeout: 60000, encoding: 'utf8',
});
const state = () => JSON.parse(cli('state').trim().split('\n').at(-1));
const redact = text => String(text).replace(/([?&](?:signature|token|key|secret)=)[^\s&"\\]+/gi, '$1[REDACTED]').replace(/Qa![a-f0-9]{32}/g, '[REDACTED]');

async function press(locator) {
    await locator.waitFor({ state: 'visible' });
    await locator.scrollIntoViewIfNeeded();
    if (mobile) {
        const box = await locator.boundingBox();
        const screen = locator.page().viewportSize();
        assert.ok(box && box.x >= -1 && box.y >= -1 && box.x + box.width <= screen.width + 1
            && box.y + box.height <= screen.height + 1, 'Mobile control is not fully reachable');
        await locator.tap();
    } else {
        await locator.click();
    }
}

async function closeOverlays(page) {
    if (!mobile) return;
    const pwa = page.locator('.pwa-onboarding__close');
    if (await pwa.isVisible()) await pwa.tap();
    const overlay = page.locator('.fi-sidebar-close-overlay');
    if (await overlay.isVisible()) {
        const box = await overlay.boundingBox();
        assert.ok(box);
        await overlay.tap({ position: { x: box.width - 12, y: Math.min(300, box.height / 2) } });
        await overlay.waitFor({ state: 'hidden' });
    }
}

async function actor(role) {
    if (sessions.has(role)) return sessions.get(role);
    await paceLogin();
    const context = await browser.newContext(viewport);
    const page = await context.newPage();
    page.setDefaultTimeout(20000);
    await page.goto(base + '/admin/login', { waitUntil: 'domcontentloaded' });
    await page.locator('input[id="data.email"]').fill(fixture.actors[role].username);
    await page.locator('input[type=password]').fill(password);
    await page.waitForFunction(() => !!document.querySelector('input[name="cf-turnstile-response"]')?.value, {}, { timeout: 30000 });
    await page.getByRole('button', { name: 'Masuk', exact: true }).click();
    await page.waitForURL(base + '/admin', { waitUntil: 'domcontentloaded', timeout: 45000 });
    await closeOverlays(page);
    sessions.set(role, page);
    return page;
}

async function go(page, url) {
    const dest = new URL(url, base);
    assert.equal(dest.origin, base, 'Browser QA must stay on the isolated application');
    const response = await page.goto(dest.toString(), { waitUntil: 'domcontentloaded' });
    assert.equal(response.status(), 200, 'Unexpected isolated page status');
    await closeOverlays(page);
}

async function ticket(page, kind = 'repair', tab = null) {
    await go(page, '/admin/tiket/' + fixture[kind].id);
    if (tab) {
        await press(page.locator('.fi-tabs-item').filter({ hasText: tab }).first());
        await page.locator('.fi-ta-table').waitFor({ state: 'visible' });
    }
}
const row = (page, text) => page.locator('tr').filter({ hasText: text }).filter({ has: page.locator('td') }).first();

async function named(scope, label) {
    const button = scope.getByRole('button', { name: label, exact: true });
    if (await button.count()) return button.first();
    const link = scope.getByRole('link', { name: label, exact: true });
    if (await link.count()) return link.first();
    return scope.getByText(label, { exact: true }).first();
}
async function modal(page, scope, label, fill = async () => {}, group = null, download = false) {
    if (group) {
        await press(await named(scope, group));
        await press(await named(page.locator('.fi-dropdown-panel:visible').last(), label));
    } else {
        await press(await named(scope, label));
    }
    const dialog = page.locator('.fi-modal-window:visible').last();
    await dialog.waitFor({ state: 'visible' });
    await fill(dialog);
    const promise = download ? page.waitForEvent('download', { timeout: 30000 }) : null;
    await press(dialog.locator('button[type=submit]').last());
    const downloaded = promise ? await promise : null;
    await dialog.waitFor({ state: 'hidden', timeout: 30000 });
    return downloaded;
}
const input = (dialog, field, value) => dialog.locator('input[id$=".' + field + '"]:not([type=hidden])').last().fill(String(value));
const textarea = (dialog, field, value) => dialog.locator('textarea[id$=".' + field + '"]').last().fill(value);

async function choose(dialog, field, value = null) {
    // Filament globally uses searchable, preloaded Choices.js selects.
    // The underlying select initially contains only the selected item or
    // placeholder; available options live in the visible dropdown.
    const native = dialog.locator('select[id$=".' + field + '"]').last();
    const widget = dialog.locator('.choices:has(select[id$=".' + field + '"]):visible').last();
    const visibleNative = dialog.locator('select[id$=".' + field + '"]:visible').last();
    await native.waitFor({ state: 'attached' });
    await widget.or(visibleNative).first().waitFor({ state: 'visible' });

    let selected;
    if (await widget.isVisible()) {
        await press(widget.locator('.choices__inner'));
        const options = widget.locator('.choices__list--dropdown:visible .choices__item--choice[data-choice-selectable]:not([data-value=""]):not(.choices__placeholder):not([aria-disabled="true"])');
        const candidates = value === null ? options : options.and(widget.locator('[data-value=' + JSON.stringify(String(value)) + ']'));
        // Wait for Alpine/Choices hydration and asynchronous option population,
        // not just attachment of the hidden native select.
        await candidates.first().waitFor({ state: 'visible' });
        assert.equal(await candidates.count(), 1, 'Expected one selectable option for ' + field + (value === null ? ' in the synthetic fixture' : ' = ' + value));
        selected = await candidates.first().getAttribute('data-value');
        assert.ok(selected, 'Visible choice must have a non-empty value for ' + field);
        await press(candidates.first());
    } else {
        // A genuinely native visible select may be used by a future form.
        // Never force the hidden Choices.js input.
        const options = visibleNative.locator('option:not([value=""]):not(:disabled)');
        const candidates = value === null ? options : options.and(visibleNative.locator('option[value=' + JSON.stringify(String(value)) + ']'));
        await candidates.first().waitFor({ state: 'attached' });
        assert.equal(await candidates.count(), 1, 'Expected one native selectable option for ' + field);
        selected = await candidates.first().getAttribute('value');
        assert.ok(selected, 'Native option must have a non-empty value for ' + field);
        await visibleNative.selectOption({ value: selected });
    }
    // Verify the value produced by the actual user interaction.
    await dialog.page().waitForFunction(({ field, selected }) => {
        const modal = [...document.querySelectorAll('.fi-modal-window')].filter(e => e.getClientRects().length).at(-1);
        const select = [...(modal?.querySelectorAll('select') ?? [])].find(e => e.id.endsWith('.' + field));
        return select?.value === selected;
    }, { field, selected }, { timeout: 15000 });
}
const radio = (dialog, value) => dialog.locator('input[type=radio][value="' + value + '"]').last().check();
async function upload(page, dialog, file) {
    const response = page.waitForResponse(r => new URL(r.url()).pathname.includes('livewire/upload-file') && r.ok(), { timeout: 30000 });
    await dialog.locator('input[type=file]').first().setInputFiles(path.join(runtime, file));
    await response;
    await dialog.locator('.filepond--item[data-filepond-item-state="processing-complete"]').first().waitFor({ state: 'visible', timeout: 30000 });
}
async function step(page, id, description, action) {
    console.log('START ' + id + ': ' + description);
    const entry = { id, description, status: 'FAIL', evidence: id + '.png' };
    try {
        await action();
        entry.database = state();
        entry.status = 'PASS';
    } catch (error) {
        entry.error = redact(error.message);
        entry.body = redact((await page.locator('body').innerText().catch(() => '')).slice(-3500));
    }
    await page.screenshot({ path: path.join(out, entry.evidence), fullPage: true, mask: [page.locator('img[alt^="QR"]')] }).catch(() => {});
    results.push(entry);
    await fs.writeFile(path.join(out, 'browser-maintenance-v4.json'), JSON.stringify({ scope: 'synthetic staged preparation; actual browser actions for B–E; read-only database checks', viewport: viewport.viewport, touch: mobile, results }, null, 2));
    console.log(entry.status + ' ' + id + (entry.error ? ': ' + entry.error : ''));
    assert.equal(entry.status, 'PASS', id + ': ' + (entry.error ?? ''));
}
const orders = 'Pembelian dan Pemeriksaan Material';
const materials = 'Kebutuhan Material';
const panel = 'Synthetic V4 panel';
const cashGroup = 'Kas Belanja';
const materialGroup = 'Pemakaian Material';
async function orderModal(page, label, fill, group = null) {
    await ticket(page, 'repair', orders);
    await modal(page, row(page, panel), label, fill, group);
}
async function materialModal(page, label, fill, group = null) {
    await ticket(page, 'repair', materials);
    await modal(page, row(page, panel), label, fill, group);
}
async function headerModal(page, kind, label, fill) {
    await ticket(page, kind);
    if (label === 'Persetujuan Work Order') {
        await press(await headerAction(page, 'workOrderApproval', true));
        const dialog = page.locator('.fi-modal-window:visible').last();
        await dialog.waitFor({ state: 'visible' });
        if (fill) await fill(dialog);
        await press(dialog.locator('button[type=submit]').last());
        await dialog.waitFor({ state: 'hidden', timeout: 30000 });
        return;
    }
    await modal(page, page, label, fill);
}

(async () => {
    cli('prepare');
    fixture = JSON.parse(await fs.readFile(path.join(runtime, 'maintenance-v4-fixture.json'), 'utf8'));
    password = (await fs.readFile(path.join(runtime, 'app/.env'), 'utf8')).match(/^SEEDED_USER_PASSWORD="([^"]+)"$/m)[1];
    browser = await chromium.launch({ ...(process.env.UAT_BROWSER_CHANNEL === 'chromium' ? {} : { channel: 'msedge' }), headless: true });

    const supervisor = await actor('supervisor');
    const manager = await actor('manager');
    const staff = await actor('staff');
    const team = await actor('team');
    const reporter = await actor('reporter');
    const inspector = await actor('inspector');

    for (const [page, role, label, next] of [[supervisor, 'supervisor', 'Keputusan Supervisor', 'manager_review'], [manager, 'manager', 'Keputusan Manajer', 'approved']]) {
        await step(page, 'V4-B-' + role, 'Independent procurement decision on the exact revision', async () => {
            await go(page, fixture.urls.procurement);
            await modal(page, row(page, fixture.repair.number), label, async d => {
                await choose(d, 'decision', 'approved');
                await textarea(d, 'reason', 'Synthetic exact revision and funding reviewed.');
            });
            assert.equal(state().order_status, next);
        });
    }

    await step(staff, 'V4-C-advance', 'Cash handover is pending until recipient confirmation', async () => {
        await orderModal(staff, 'Serahkan Uang Belanja', async d => {
            await input(d, 'amount', 1000000); await input(d, 'reference', 'QA-ADV-01');
        }, cashGroup);
        assert.equal(state().cash.pending_advance, 1000000);
        assert.equal(state().cash.received, 0);
    });
    await step(team, 'V4-C-receive', 'Assigned team independently confirms actual receipt', async () => {
        await orderModal(team, 'Konfirmasi Uang Diterima', async d => {
            await choose(d, 'entry_id'); await radio(d, 'confirmed'); await textarea(d, 'reason', 'Synthetic money received in full.');
        }, cashGroup);
        assert.equal(state().cash.received, 1000000);
    });
    await step(staff, 'V4-C-order', 'Authorized ceiling remains distinct from actual expense', async () => {
        await orderModal(staff, 'Catat Pembelian V4', async d => {
            await input(d, 'vendor', 'Synthetic V4 shop'); await input(d, 'reference', 'QA-PO-01');
        });
        assert.equal(state().order_status, 'ordered');
    });
    await step(team, 'V4-C-expense', 'Actual purchase and private invoice via browser upload', async () => {
        await orderModal(team, 'Catat Belanja dan Unggah Nota', async d => {
            await choose(d, 'advance_id'); await input(d, 'amount', 850000); await input(d, 'quantity', 2);
            await input(d, 'vendor', 'Synthetic V4 shop'); await input(d, 'invoice', 'QA-INVOICE-V4'); await upload(team, d, 'v4-invoice.png');
        }, cashGroup);
        assert.equal(state().cash.pending_spend, 850000);
        assert.equal(state().cash.spent, 0);
    });
    await step(staff, 'V4-C-verify-expense', 'Staff verifies expense independently', async () => {
        await orderModal(staff, 'Verifikasi Nota / Terima Uang Sisa', async d => {
            await choose(d, 'entry_id'); await radio(d, 'confirmed'); await textarea(d, 'reason', 'Synthetic invoice and quantities checked.');
        }, cashGroup);
        assert.equal(state().cash.spent, 850000);
        assert.equal(state().cash.outstanding, 150000);
    });
    await step(team, 'V4-C-return', 'Purchasing completion and cash return do not fake receipt', async () => {
        await orderModal(team, 'Belanja Sudah Selesai', d => textarea(d, 'notes', 'All synthetic purchases completed.'), cashGroup);
        await orderModal(team, 'Catat Pengembalian Uang', async d => {
            await choose(d, 'advance_id'); await input(d, 'amount', 150000); await input(d, 'reference', 'QA-RET-01');
        }, cashGroup);
        assert.equal(state().cash.pending_return, 150000);
        assert.equal(state().cash.outstanding, 150000);
    });
    await step(staff, 'V4-C-settle', 'Actual return confirmed and ledger settles', async () => {
        await orderModal(staff, 'Verifikasi Nota / Terima Uang Sisa', async d => {
            await choose(d, 'entry_id'); await radio(d, 'confirmed'); await textarea(d, 'reason', 'Synthetic remaining money physically received.');
        }, cashGroup);
        assert.equal(state().cash.status, 'settled');
        assert.equal(state().cash.outstanding, 0);
    });
    await step(reporter, 'V4-C-private', 'Reporter cannot see procurement or cash controls', async () => {
        await ticket(reporter);
        assert.equal(await reporter.locator('.fi-tabs-item').filter({ hasText: orders }).count(), 0);
        assert.equal(await reporter.getByText('Kas Belanja', { exact: true }).count(), 0);
    });

    await step(staff, 'V4-B-delivery', 'Physical receipt recorded by staff', async () => {
        await orderModal(staff, 'Terima Barang', async d => {
            await input(d, 'quantity', 2); await input(d, 'reference', 'QA-SJ-01');
        });
        assert.equal(state().material.issued, '0.000');
    });
    await step(inspector, 'V4-B-qc', 'Different staff checks delivered goods', async () => {
        await orderModal(inspector, 'Periksa Kesesuaian', async d => {
            await choose(d, 'receipt_id'); await input(d, 'accepted', 2); await textarea(d, 'notes', 'Synthetic goods independently inspected.');
        });
    });
    await step(staff, 'V4-B-issue', 'Staff issues inspected material to assigned team', async () => {
        await materialModal(staff, 'Serahkan ke Petugas', d => input(d, 'quantity', 2));
        assert.equal(state().material.issued, '2.000');
    });
    await step(team, 'V4-D-material', 'Record actual use and return unused material', async () => {
        await materialModal(team, 'Catat Material Terpakai', async d => {
            await input(d, 'quantity', 1); await textarea(d, 'notes', 'One synthetic panel installed.');
        }, materialGroup);
        await materialModal(team, 'Kembalikan Sisa Material', async d => {
            await input(d, 'quantity', 1); await input(d, 'destination', 'Synthetic physical stock'); await textarea(d, 'notes', 'Unused synthetic panel returned.');
        }, materialGroup);
        assert.equal(state().material.pending_return, '1.000');
    });
    await step(staff, 'V4-D-return', 'Staff independently confirms unused material return', async () => {
        await materialModal(staff, 'Periksa Pengembalian', async d => {
            await choose(d, 'entry_id'); await radio(d, 'confirmed'); await textarea(d, 'notes', 'Unused panel physically received.');
        }, materialGroup);
        assert.equal(state().material.unaccounted, '0.000');
    });
    const finish = (number) => headerModal(team, 'repair', 'Catat Hasil Perbaikan', async d => {
        await textarea(d, 'diagnosis', 'Synthetic defect identified, version ' + number);
        await textarea(d, 'actions', 'Synthetic panel repaired and tested, version ' + number);
        await choose(d, 'outcome', 'complete');
        await upload(team, d, 'v4-proof' + number + '.png');
    });
    await step(team, 'V4-D-first-result', 'Progress and first version submitted with new private evidence', async () => {
        await headerModal(team, 'repair', 'Catat Progres', async d => {
            await input(d, 'percent', 75); await textarea(d, 'notes', 'Synthetic finishing in progress.');
        });
        await finish(1);
        assert.equal(state().repair_status, 'resolved');
        assert.equal(state().results[0].proof_count, 1);
    });
    await step(staff, 'V4-D-rework', 'Staff QC rejects first result and preserves it', async () => {
        await headerModal(staff, 'repair', 'QC Hasil Perbaikan', async d => {
            await radio(d, 'rejected'); await textarea(d, 'notes', 'Synthetic finish still requires correction.');
        });
        assert.equal(state().repair_status, 'in_progress');
        assert.equal(state().results[0].decisions[0].decision, 'rejected');
    });
    await step(team, 'V4-D-resubmit', 'New result version and separate evidence after correction', async () => {
        await finish(2);
        assert.equal(state().results.length, 2);
    });
    for (const [page, label, stage] of [[staff, 'QC Hasil Perbaikan', 'staff'], [reporter, 'Verifikasi Hasil V4', 'reporter']]) {
        await step(page, 'V4-D-' + stage + '-accept', 'Independent physical result check', async () => {
            await headerModal(page, 'repair', label, async d => {
                await radio(d, 'accepted'); await textarea(d, 'notes', 'Synthetic corrected result physically verified.');
            });
            assert.ok(state().results[1].decisions.some(d => d.stage === stage && d.decision === 'accepted'));
        });
    }
    for (const [page, stage] of [[supervisor, 'supervisor'], [manager, 'manager']]) {
        await step(page, 'V4-D-' + stage + '-aware', 'Separate managerial acknowledgement', async () => {
            await go(page, fixture.urls.awareness);
            await modal(page, row(page, fixture.repair.number), 'Catat Diketahui', d => textarea(d, 'notes', 'Synthetic result acknowledged by ' + stage + '.'));
            assert.ok(state().results[1].decisions.some(d => d.stage === stage && d.decision === 'acknowledged'));
        });
    }
    await step(staff, 'V4-D-close', 'Only after reconciled cash, materials and all QC, explicitly close safe', async () => {
        await headerModal(staff, 'repair', 'Sahkan Penyelesaian', async d => {
            await press(d.locator('button[id$=".safe"]')); await textarea(d, 'notes', 'Synthetic safe physical result confirmed.');
        });
        assert.equal(state().repair_status, 'closed');
        assert.equal(state().safe_released, true);
    });

    await step(staff, 'V4-E-assessment', 'Manual unavailable budget produces next-year recommendation', async () => {
        await headerModal(staff, 'replace', 'Periksa RKA & Catat Tindak Lanjut', async d => {
            await input(d, 'budget_year', fixture.year); await choose(d, 'availability', 'unavailable');
            await input(d, 'estimate_idr', 3000000); await input(d, 'available_idr', 0);
            await input(d, 'reference', 'QA-RKA-UNAVAILABLE'); await textarea(d, 'budget_notes', 'Synthetic RKA reviewed; no available funds.');
            await input(d, 'target_year', fixture.year + 1); await choose(d, 'risk', 'high');
            await textarea(d, 'recommendation', 'Synthetic replacement requested for next budget year.');
        });
        assert.equal(state().backlog.availability, 'unavailable');
        assert.equal(state().backlog.amount, 3000000);
    });
    for (const [page, stage] of [[supervisor, 'supervisor'], [manager, 'manager']]) {
        await step(page, 'V4-E-' + stage + '-approve', 'Authorized start approval of documented replacement plan', async () => {
            await headerModal(page, 'replace', 'Persetujuan Work Order', async d => {
                await choose(d, 'decision', 'approve'); await textarea(d, 'notes', 'Synthetic budget and replacement recommendation reviewed.');
            });
        });
    }
    await step(reporter, 'V4-E-acknowledge', 'Reporter acknowledges replacement decision rather than fake repair', async () => {
        await headerModal(reporter, 'replace', 'Ketahui Keputusan Tidak Diperbaiki', async () => {});
    });
    await step(staff, 'V4-E-close', 'Administrative closure leaves follow-up open', async () => {
        await headerModal(staff, 'replace', 'Sahkan Penutupan Tanpa Perbaikan', d => textarea(d, 'notes', 'Synthetic replacement remains in RKA backlog.'));
        assert.equal(state().replace_status, 'closed');
        assert.equal(state().replace_has_fake_execution, false);
        assert.equal(state().backlog.status, 'open');
    });
    await step(staff, 'V4-E-carry', 'Carry forward without discarding existing recommendation history', async () => {
        await go(staff, fixture.urls.backlog);
        await modal(staff, row(staff, fixture.replace.number), 'Bawa ke Tahun Berikutnya', async d => {
            await input(d, 'target_year', fixture.year + 2);
            await textarea(d, 'notes', 'Synthetic proposal carried forward to following cycle.');
        }, 'Tindak Lanjut');
        assert.equal(state().backlog.year, fixture.year + 2);
        assert.equal(state().backlog.version, 2);
    });
    await step(staff, 'V4-E-handoff', 'Document manual external handoff', async () => {
        await go(staff, fixture.urls.backlog);
        await modal(staff, row(staff, fixture.replace.number), 'Catat Pengajuan RKA', async d => {
            await input(d, 'reference', 'QA-RKA-HANDOFF'); await textarea(d, 'notes', 'Synthetic external submission reference recorded.');
        }, 'Tindak Lanjut');
        assert.equal(state().backlog.status, 'submitted');
    });
    await step(manager, 'V4-E-export', 'Authorized year-based browser XLSX download', async () => {
        await go(manager, fixture.urls.backlog);
        const download = await modal(manager, manager, 'Ekspor Rekomendasi RKA (.xlsx)', d => choose(d, 'year', fixture.year + 2), null, true);
        const file = path.join(out, 'V4-RKA-handoff.xlsx');
        await download.saveAs(file);
        assert.ok(download.suggestedFilename().endsWith('.xlsx'));
        const contents = execFileSync(process.env.UAT_PHP || 'php', ['-r', 'require $argv[1]; $reader = new \\OpenSpout\\Reader\\XLSX\\Reader; $reader->open($argv[2]); foreach ($reader->getSheetIterator() as $sheet) foreach ($sheet->getRowIterator() as $row) foreach ($row->getCells() as $cell) { if ($cell instanceof \\OpenSpout\\Common\\Entity\\Cell\\FormulaCell) exit(2); echo (string) $cell->getValue(), PHP_EOL; } $reader->close();', path.join(root, 'vendor/autoload.php'), file], { encoding: 'utf8' });
        assert.ok(contents.includes('QA-RKA-HANDOFF') && contents.includes(fixture.replace.number));
        assert.ok(!contents.includes(fixture.repair.number));
    });
    const verified = JSON.parse(cli('verify').trim().split('\n').at(-1));
    assert.equal(verified.pass, true);
    console.log(JSON.stringify({ pass: true, viewport: viewport.viewport, scenarios: results.length }));
    await browser.close();
})().catch(async error => {
    console.error(redact(error.message));
    if (browser) await browser.close().catch(() => {});
    process.exit(1);
});
