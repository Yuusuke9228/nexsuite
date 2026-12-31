// Exercise local HTTPS through the deployed router with synthetic demo data only.
const {chromium,webkit,firefox} = require('playwright');
const assert = require('node:assert/strict');
assert.equal(process.env.DISPOSABLE_DB,'yes');
const host = process.env.NX_TLS === 'yes' ? 'https://127.0.0.1:18764' : 'http://127.0.0.1:18763';

// Check screen isolation and rich text input on a real browser engine.
async function check(engine, mobile) {
    const browser = await engine.launch(engine === chromium ? {channel:'chrome'} :
        engine === webkit ? {executablePath:process.env.WEBKIT_BIN} : {});
    try {
        const page = await browser.newPage({ignoreHTTPSErrors:true,locale:'en-US',
            viewport:mobile ? {width:390,height:844} : {width:1440,height:900}});
        page.setDefaultTimeout(12000);
        const failures = [];
        page.on('pageerror', error=>failures.push(error.message));
        page.on('response', r=>{if (r.status()>=400 && r.url().startsWith(host))
            failures.push([r.status(),new URL(r.url()).pathname,new URL(r.url()).searchParams.get('type')]);});
        await page.goto(host+'/index.html?lang=en',{waitUntil:'domcontentloaded',timeout:40000});
        await page.fill('#login-username','admin');
        await page.fill('#login-password',process.env.DEMO_PASSWORD);
        await page.click('#login-form button');
        await page.waitForSelector('.edit-project');
        for (const name of ['users','departments','skills','dashboard','system-settings','projects']) {
            if (!await page.locator('#nav-'+name).isVisible()) await page.click('.navbar-toggler');
            await page.click('#nav-'+name);
            await page.waitForSelector('#'+name+'-container');
            if (name==='dashboard') assert.equal(await page.isVisible('#system-settings-container'),false);
            console.log(engine.name(),name);
        }
        await page.locator('.edit-project').first().click();
        await page.waitForSelector('#project-editor-container');
        // Delay the initial list: route restoration must not reset an early draft.
        await page.route('**/api/api.php?type=knowledge*', async route => {
            await new Promise(resolve => setTimeout(resolve, 600));
            await route.continue();
        }, {times:1});
        await page.goto(host+'/knowledge.html?lang=en',{waitUntil:'domcontentloaded',timeout:40000});
        await page.click('#knowledge-new-asset');
        const body = page.locator('#knowledge-body-editor');
        await body.click();
        assert.equal(await body.evaluate(el=>document.activeElement===el),true,'Editor focus: '+await page.evaluate(()=>document.activeElement.id));
        let expected = '';
        for (const part of ['検査','手順','A']) {
            await page.keyboard.insertText(part);
            expected += part;
            assert.equal((await body.innerText()).trim(),expected);
            assert.ok((await page.locator('#knowledge-body').inputValue()).includes(expected));
        }
        await page.waitForTimeout(400);
        assert.equal((await body.innerText()).trim(),'検査手順A','Rich text: '+await body.innerHTML());
        assert.deepEqual(failures,[]);
        console.log(engine.name(),'editor OK');
    } finally {
        await browser.close();
    }
}
(async()=>{
    for (const engine of [chromium,webkit,firefox]) {
        if (process.argv[2] && engine.name() !== process.argv[2]) continue;
        try { await check(engine,engine===webkit); }
        catch(e) { console.error(engine.name(),e.message.slice(0,500)); process.exitCode=1; }
    }
})();
