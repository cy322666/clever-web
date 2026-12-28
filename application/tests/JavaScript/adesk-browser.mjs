// Optional browser acceptance fixture. Requires Playwright and a local Chromium.
import {createRequire} from 'node:module';
import assert from 'node:assert/strict';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
const {chromium} = createRequire(import.meta.url)('playwright');
const widget = fileURLToPath(new URL('../../resources/amocrm/adesk/', import.meta.url));
const browser = await chromium.launch({headless:true, executablePath: process.env.CHROMIUM_PATH});
try {
    const page = await browser.newPage({viewport:{width:1188,height:616}});
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.pathname === '/style.css') return route.fulfill({path:path.join(widget,'style.css'),contentType:'text/css'});
        if (url.pathname === '/leads/detail/12345') return route.fulfill({contentType:'text/html',body:
            '<!doctype html><html lang="ru"><meta charset="utf-8"><body style="margin:0;background:#f4f5f7"><aside style="width:290px"></aside></body></html>'});
        return route.abort();
    });
    await page.goto('https://demo.invalid/leads/detail/12345');
    await page.evaluate(() => {
        window.define = (_, factory) => { window.Widget = factory(); };
        window.card = {today:'2026-12-01',contractor:'Студия «Форма»',project:'Интерьер офиса',
            totals:{budget:30000000,paid:10000000,balance:20000000,percent:33.33,overdue:0},revision:5,
            errors:[],unmatched:[{external_id:555,amount:5000000,date:'2026-12-01'}],
            plans:[0,1,2].map(i=>({uuid:'uuid'+i,open_plan:!!i,amount:10000000,paid:i?0:10000000,paid_date:i?null:'2026-12-01',
                date:['2026-12-01','2026-12-15','2026-12-29'][i],status:i?'waiting':'paid',
                receipts:i?[]:[{external_id:35433,date:'2026-12-01',amount:10000000}]}))};
        window.calls = [];
    });
    await page.addScriptTag({path:path.join(widget,'script.js')});
    await page.evaluate(() => {
        const w = window.widget = new window.Widget();
        w.system = () => ({area:'lcard'});
        w.params = {path:'https://demo.invalid'};
        w.render_template = obj => document.querySelector('aside').innerHTML = obj.render;
        w.$authorizedAjax = o => {
            const data = JSON.parse(o.data);
            window.calls.push(data);
            o.success(data.action === 'options' ? {inn:'1234567890',name:'ООО Тест',contractors:{31:'Студия'},projects:{}} : structuredClone(window.card));
        };
        w.callbacks.render();
    });
    const click = async action => page.locator('[data-action="'+action+'"]').first().click({timeout:3000});
    const last = () => page.evaluate(() => window.calls.at(-1));
    await click('open');
    await page.waitForFunction(() => getComputedStyle(document.querySelector('dialog')).position === 'fixed', null,{timeout:3000});
    assert.equal(await page.locator('tbody tr:not(.ca-details)').count(),3);
    assert.equal(await page.locator('[data-action=cancel]').count(),2);
    assert.equal(await page.locator('.ca-scroll').evaluate(el => el.scrollWidth <= el.clientWidth), true);
    assert.equal(await page.locator('dialog').evaluate(el=>el.scrollHeight <= el.clientHeight),true);
    if (process.env.ADESK_SCREENSHOT) {
        await page.locator('aside').evaluate(el => el.style.visibility = 'hidden');
        await page.screenshot({path:process.env.ADESK_SCREENSHOT});
        await page.locator('aside').evaluate(el => el.style.visibility = 'visible');
    }
    await click('edit');
    await page.fill('form input[type=date]','2026-12-20');
    await page.fill('form input[inputmode=decimal]','85 000,01');
    await page.click('form button[type=submit]');
    assert.deepEqual(await last(),{action:'edit',lead_id:12345,revision:5,uuid:'uuid1',date:'2026-12-20',amount:8500001});
    await click('match');
    await page.selectOption('[name=receipt]','555');
    assert.equal(await page.isChecked('[name=adjust]'),false);
    await page.check('[name=adjust]');
    await page.click('form button[type=submit]');
    assert.equal((await last()).operation_id,555);
    assert.equal((await last()).adjust_plan,true);
    await click('cancel');
    await page.click('form button[type=submit]');
    assert.equal((await last()).action,'cancel');
    await page.evaluate(() => {
        Object.assign(window.card,{contractor:null,project:null,plans:[],revision:0,
            totals:{budget:30000001,paid:0,balance:30000001,percent:0,overdue:0}});
    });
    await click('refresh');
    await click('new');
    await page.fill('[name=count]','3');
    await click('split');
    await page.click('form button[type=submit]');
    assert.deepEqual((await last()).plans,[
        {amount:10000001,date:'2026-12-02'},{amount:10000000,date:'2027-01-01'},{amount:10000000,date:'2027-01-31'}
    ]);
    assert.equal((await last()).contractor_id,31);
    await page.setViewportSize({width:375,height:730});
    await click('new');
    assert.equal(await page.locator('dialog').evaluate(el=>el.scrollWidth <= el.clientWidth),true);
    await page.evaluate(() => window.widget.callbacks.destroy());
    assert.equal(await page.locator('dialog').count(),0);
    assert.deepEqual(errors,[]);
    console.log('OK: summary, schedule, edit, match, cancel, split, narrow screen and cleanup');
} finally {
    await browser.close();
}
