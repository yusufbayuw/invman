const paceLogin=require('./login-pace.cjs');
function redact(s){return String(s).replace(/([?&](?:signature|token|key|secret)=)[^\s&"\\]+/gi,"$1[REDACTED]");}
const {chromium}=require('../../../output/operational-uat-runtime/browser/node_modules/playwright');
const fs=require('node:fs/promises'),path=require('node:path'),assert=require('node:assert/strict');
const root=path.resolve(__dirname,'../../..'),out=path.join(root,'docs/operational-readiness/evidence/2026-11-04'),qa=path.join(root,'output/operational-uat-runtime/app'),base='http://127.0.0.1:8876';
const mobile = process.env.UAT_VIEWPORT === 'mobile';
const viewport = mobile ? { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true } : { viewport: { width: 1366, height: 900 } };
const controls = [];
async function closeMobileSidebar(page, evidence) {
    if (!mobile) return;
    const overlay = page.locator('.fi-sidebar-close-overlay');
    if (!await overlay.waitFor({ state: 'visible', timeout: 1500 }).then(() => true, () => false)) return;
    if (evidence) await page.screenshot({ path: path.join(out, evidence + '-sidebar-before-tap.png'), mask: [page.locator('img[alt^="QR"]')] });
    const box = await overlay.boundingBox();
    assert.ok(box, 'Mobile sidebar backdrop must provide a dismissible touch target');
    await overlay.tap({ position: { x: box.width - 12, y: Math.min(300, box.height / 2) } });
    await overlay.waitFor({ state: 'hidden' });
}
async function press(page, locator, evidence) {
    if (!mobile) return locator.click();
    await locator.scrollIntoViewIfNeeded();
    const box = await locator.boundingBox();
    const screen = page.viewportSize();
    const label = (await locator.innerText()).trim().split(/\s+/).join(' ').slice(0, 100);
    const withinViewport = !!box && box.x >= -1 && box.y >= -1 && box.x + box.width <= screen.width + 1 && box.y + box.height <= screen.height + 1;
    controls.push({ label, box, withinViewport });
    if (evidence) await page.screenshot({ path: evidence, mask: [page.locator('img[alt^="QR"]')] });
    assert.ok(withinViewport, `Control outside ${screen.width}×${screen.height}: ${label} ${JSON.stringify(box)}`);
    await locator.tap();
}

let browser,password;const results=[];const slug=s=>s.replace(/[^a-z0-9-]/gi,'-');
async function save(){await fs.writeFile(path.join(out,'browser-loan-lifecycle.json'),JSON.stringify({scope:'normal real-browser login and two-party loan lifecycle; synthetic data only',viewport: viewport.viewport, touch: mobile, controls, results},null,2));}
async function screenshotNextStep(page, name) {
    const file = name + '-next-step.png';
    await page.getByTestId('return-next-step').scrollIntoViewIfNeeded();
    await page.screenshot({ path: path.join(out, file), mask: [page.locator('img[alt^="QR"]')] });
    return file;
}
async function expectReturnNextStep(page, canConfirm) {
    const next = page.getByTestId('return-next-step');
    await next.getByText('Langkah berikutnya', { exact: true }).waitFor();
    await next.getByText('Pengelola aset', { exact: true }).waitFor();
    const action = page.getByRole('button', { name: 'Konfirmasi Pengembalian', exact: true });
    if (canConfirm) {
        await action.waitFor();
        await next.getByText('Konfirmasi Pengembalian', { exact: true }).waitFor();
    } else {
        await next.getByText('Belum ada tindakan yang perlu Anda lakukan.', { exact: false }).waitFor();
        assert.equal(await action.count(), 0);
        assert.equal(await next.getByText('Konfirmasi Pengembalian', { exact: true }).count(), 0);
    }
}
async function expectOverrideMenu(page) {
    const override = page.getByText('Override Konfirmasi Pengembalian', { exact: true });
    const otherActions = page.getByRole('button', { name: 'Tindakan lainnya', exact: true });
    assert.equal(await override.isVisible(), false);
    await press(page, otherActions);
    await override.waitFor();
    await press(page, otherActions);
    await override.waitFor({ state: 'hidden' });
}
async function screenshot(p,name){const file=slug(name)+'.png';await p.screenshot({path:path.join(out,file),fullPage:true,mask:[p.locator('img[alt^="QR"]')]});return file;}
async function scenario(p,id,description,steps,expected,fn){const r={id,description,preconditions:'Synthetic isolated QA, borrower Sarpras SD, manager Administrator, separately authenticated browser contexts',steps,expected,status:'BLOCKED',evidence:[]};try{r.actual=await fn(r);r.status='PASS';}catch(e){r.actual=redact(e.message);r.body=(await p.locator('body').innerText().catch(()=>'' )).slice(-5000);r.evidence.push(await screenshot(p,id+'-error').catch(()=>''));}results.push(r);await save();return r;}
async function dismiss(p){await p.waitForFunction(()=>!document.querySelector('#pwa-onboarding')||document.querySelector('#pwa-onboarding [data-pwa-status]')?.textContent!=='Memeriksa dukungan perangkat…',{},{timeout:8000}).catch(()=>{});const d=p.locator('.pwa-onboarding__close');if(await d.isVisible())await d.click();}
async function login(username){await paceLogin();const c=await browser.newContext(viewport),p=await c.newPage();p.setDefaultTimeout(15000);await p.goto(base+'/admin/login',{waitUntil:'domcontentloaded'});await p.locator('input[id="data.email"]').fill(username);await p.locator('input[type=password]').fill(password);await p.waitForFunction(()=>!!document.querySelector('input[name="cf-turnstile-response"]')?.value,{},{timeout:30000});await press(p,p.getByRole('button',{name:'Masuk',exact:true}));await p.waitForURL(base+'/admin',{timeout:30000});await dismiss(p);await closeMobileSidebar(p);return{c,p,username};}
async function select(p,suffix,label){await p.waitForFunction(s=>{const e=[...document.querySelectorAll('select')].find(e=>e.id.endsWith('.'+s));return e&&(e.closest('.choices')||e.options.length>0)},suffix);const field=p.locator('select[id$=".'+suffix+'"]').last(),widget=p.locator('.choices').filter({has:p.locator('select[id$=".'+suffix+'"]')}).last();if(await widget.count()){await widget.locator('.choices__inner').click();await widget.locator('.choices__list--dropdown .choices__item--choice').filter({hasText:label}).first().click();}else{await field.selectOption({label});}}
async function confirm(p,label,evidence,fill=async()=>{}){await press(p,p.getByRole('button',{name:label,exact:true}),path.join(out,evidence+'-touch.png'));const d=p.locator('.fi-modal-window:visible').last();await d.waitFor();await fill(d);await press(d.page(),d.locator('button[type=submit]').last());await d.waitFor({state:'hidden',timeout:30000});}
(async()=>{password=(await fs.readFile(path.join(qa,'.env'),'utf8')).match(/^SEEDED_USER_PASSWORD="([^"]+)"/m)[1];browser=await chromium.launch({...(process.env.UAT_BROWSER_CHANNEL==='chromium'?{}:{channel:'msedge'}),headless:true});const borrower=await login('sarpras.sd');const manager=await login('admin');
 for(const type of['item','room','vehicle']){
  const purpose='QA Browser '+type+' lifecycle';const asset=type==='item'?'QA Stock 10':type==='room'?'QA Room Ready':'QA Vehicle';let handover;
  await scenario(borrower.p,'LOAN-'+type+'-CREATE','Request '+type+' through normal form',['Choose asset','Enter purpose','Submit'],'Submitted reservation saved',async r=>{await borrower.p.goto(base+'/admin/peminjaman-cepat?type='+type);await closeMobileSidebar(borrower.p,type+'-request');await select(borrower.p,'asset_id',asset);if(type==='item')await borrower.p.locator('input[id="data.quantity"]').fill('3');await borrower.p.locator('input[id="data.purpose"]').fill(purpose);r.evidence.push(await screenshot(borrower.p,type+'-request-before'));await dismiss(borrower.p);await borrower.p.getByRole('button',{name:'Ajukan Sekarang',exact:true}).click();await borrower.p.waitForURL(u=>u.pathname.startsWith('/admin/activity/'));r.evidence.push(await screenshot(borrower.p,type+'-request-after'));return'Normal submitted request';});
  const approval=await scenario(manager.p,'LOAN-'+type+'-APPROVE','Manager approves '+type+' reservation',['Find borrower row','Approve using manager account','Assign crew for vehicle'],'Approved reservation and handover action available',async r=>{await manager.p.goto(base+'/admin/peminjaman-saya');await closeMobileSidebar(manager.p,type+'-approval');await manager.p.locator('.fi-ta-search-field input[type=search]').fill(purpose);const row=manager.p.locator('tr.fi-ta-row[wire\\:key]').filter({hasText:purpose});await row.waitFor();r.evidence.push(await screenshot(manager.p,type+'-approve-before'));await row.getByRole('button',{name:'Setujui',exact:true}).click();if(type==='vehicle'){const d=manager.p.locator('.fi-modal-window:visible').last();await d.waitFor();await select(manager.p,'driver_id','Synthetic qa.driver');const assistant=manager.p.locator('select[id$=".assistant_id"]');if(await assistant.count())await select(manager.p,'assistant_id','QA Assistant');await press(d.page(),d.locator('button[type=submit]').last());await d.waitFor({state:'hidden'});}const link=row.getByRole('link',{name:'Pinjamkan',exact:true});await link.waitFor();handover=await link.getAttribute('href');r.evidence.push(await screenshot(manager.p,type+'-approve-after'));return{actor:'admin',borrower:'sarpras.sd',crewAssigned:type==='vehicle'};});if(approval.status!=='PASS')continue;
  const begin=await scenario(manager.p,'LOAN-'+type+'-HANDOVER','Manager records initial condition for '+type,['Open handover page','Inspect assigned assets','Record initial condition'],'Await borrower confirmation, no final checkout yet',async r=>{await manager.p.goto(handover);await closeMobileSidebar(manager.p,type+'-manager-handover');if(type==='vehicle')await manager.p.locator('input[id="data.checkout_odometer"]').fill('10000');await manager.p.locator('textarea[id="data.receipt_notes"]').fill('Synthetic physical inspection before handover');r.evidence.push(await screenshot(manager.p,type+'-handover-before'));await press(manager.p,manager.p.getByRole('button',{name:'Catat Kondisi Awal & Serahkan',exact:true}),path.join(out,type+'-handover-touch.png'));await manager.p.getByText('Kondisi awal dicatat; menunggu peminjam menerima',{exact:true}).waitFor();r.evidence.push(await screenshot(manager.p,type+'-handover-after'));return'Initial inspection recorded by manager; pending borrower';});if(begin.status!=='PASS')continue;
  await scenario(manager.p,'QR-'+type+'-AUTH','QR requires normal authentication',['Open signed QR URL in new unauthenticated context'],'Redirect to login with no automatic state transition',async r=>{const link=await manager.p.getByRole('link',{name:'Buka Tautan QR',exact:true}).getAttribute('href');const anonymous=await browser.newContext();const p=await anonymous.newPage();await p.goto(link,{waitUntil:'domcontentloaded'});assert.equal(new URL(p.url()).pathname,'/admin/login');await anonymous.close();return'Unauthenticated QR visit required login; token not logged';});
  const accepted=await scenario(borrower.p,'LOAN-'+type+'-BORROWER-ACCEPT','Borrower confirms receipt of '+type,['Open own reservation','Confirm receipt in modal'],'Two-party checkout completed',async r=>{await borrower.p.goto(handover);await closeMobileSidebar(borrower.p,type+'-borrower-handover');await confirm(borrower.p,'Konfirmasi Penerimaan',type+'-accepted');await borrower.p.getByText('Aset telah diterima; status Sedang Dipakai',{exact:true}).waitFor();r.evidence.push(await screenshot(borrower.p,type+'-borrower-accepted'));assert.equal(await borrower.p.getByRole('button',{name:'Konfirmasi Penerimaan',exact:true}).count(),0);return'Borrower accepted; confirmation cannot be repeated through UI';});if(accepted.status!=='PASS')continue;
  const returned=await scenario(borrower.p,'LOAN-'+type+'-RETURN-REQUEST','Borrower requests return of '+type,['Inspect returned condition','Mark one item damaged for item loan','Submit return'],'Await independent manager confirmation',async r=>{await borrower.p.reload();await closeMobileSidebar(borrower.p,type+'-return');if(type==='vehicle')await borrower.p.locator('input[id="data.return_odometer"]').fill('10125');if(type==='item'){await borrower.p.locator('button[id$=".is_ok"]').first().click();await borrower.p.locator('textarea[id$=".notes"]').first().fill('Synthetic damage observed during return');}await borrower.p.locator('textarea[id="data.receipt_notes"]').fill('Synthetic return requested by borrower');r.evidence.push(await screenshot(borrower.p,type+'-return-before'));await press(borrower.p,borrower.p.getByRole('button',{name:'Catat Pengembalian',exact:true}),path.join(out,type+'-return-touch.png'));await borrower.p.getByText('Pengembalian dicatat; menunggu konfirmasi pihak kedua',{exact:true}).waitFor();r.evidence.push(await screenshot(borrower.p,type+'-return-pending'));await expectReturnNextStep(borrower.p,false);if(type==='item')r.evidence.push(await screenshotNextStep(borrower.p,'item-return-borrower'));return{awaitsSecondParty:true,damagedInstance:type==='item'};});if(returned.status!=='PASS')continue;
  await scenario(manager.p,'LOAN-'+type+'-RETURN-CONFIRM','Manager confirms returned '+type,['Inspect return','Confirm as second party','Refresh and verify replay action absent'],'Return completes exactly once; damaged stock remains unavailable',async r=>{await manager.p.goto(handover);await closeMobileSidebar(manager.p,type+'-manager-handover');await expectReturnNextStep(manager.p,true);if(type==='item'){r.evidence.push(await screenshotNextStep(manager.p,'item-return-manager'));await expectOverrideMenu(manager.p);}await confirm(manager.p,'Konfirmasi Pengembalian',type+'-returned');await manager.p.getByText('Pengembalian berhasil dikonfirmasi',{exact:true}).waitFor();await manager.p.reload();assert.equal(await manager.p.getByRole('button',{name:'Konfirmasi Pengembalian',exact:true}).count(),0);assert.ok((await manager.p.locator('body').innerText()).includes('Pengembalian selesai'));assert.equal(await manager.p.getByTestId('return-next-step').count(),0);r.evidence.push(await screenshot(manager.p,type+'-return-completed'));const previewLink=manager.p.getByRole('link',{name:'Lihat Bukti PDF',exact:true});const previewUrl=await previewLink.getAttribute('href');const previousUrl=manager.p.url();await press(manager.p,previewLink);const dialog=manager.p.locator('#file-preview-modal[open]');await dialog.locator('iframe[src^="blob:"]').waitFor({timeout:30000});assert.equal(manager.p.url(),previousUrl);const downloadUrl=await dialog.locator('[data-preview-download]').getAttribute('href');assert.ok(previewUrl?.includes('preview=1'));assert.ok(downloadUrl);const preview=await manager.c.request.get(new URL(previewUrl,base).toString()),response=await manager.c.request.get(new URL(downloadUrl,base).toString());assert.equal(preview.status(),200);assert.equal(response.status(),200);assert.match(preview.headers()['content-disposition'],/inline/i);assert.match(response.headers()['content-disposition'],/attachment/i);const previewData=await preview.body(),data=await response.body();assert.equal(previewData.subarray(0,4).toString(),'%PDF');assert.equal(data.subarray(0,4).toString(),'%PDF');r.evidence.push(await screenshot(manager.p,type+'-pdf-modal'));await press(manager.p,dialog.locator('button[data-preview-close]').first());await dialog.waitFor({state:'hidden'});return{completed:true,pdfStatus:200,pdfBytes:data.length,previewBytes:previewData.length};});
 }
 for(const {p}of[borrower,manager]){await p.goto(base+'/admin');await closeMobileSidebar(p);await p.getByRole('button',{name:'Menu pengguna',exact:true}).click();await p.getByRole('button',{name:'Keluar',exact:true}).click();await p.waitForURL(base+'/admin/login');}
 await browser.close();console.log(JSON.stringify({total:results.length,pass:results.filter(r=>r.status==='PASS').length,blocked:results.filter(r=>r.status!=='PASS').map(r=>({id:r.id,actual:r.actual}))},null,2));if(results.some(r=>r.status!=='PASS'))process.exitCode=1;
})().catch(async e=>{console.error(redact(e.message));if(browser)await browser.close().catch(()=>{});process.exit(1)});


