// Capture the English UI from an isolated demo installation only.
const {chromium} = require('playwright');
(async () => {
  const browser = await chromium.launch({channel: process.env.CHROME_CHANNEL || undefined});
  try {
    const page = await browser.newPage({viewport:{width:1440,height:900},locale:'en-US'});
    page.on('pageerror', e=>console.error(e.message));
    page.on('response', async r=>{if(r.status()>=400)console.error(r.status(),new URL(r.url()).searchParams.get('type'),(await r.text()).slice(0,120))});
    await page.goto('http://127.0.0.1:18761/index.html?lang=en');
    await page.fill('#login-username','admin');
    await page.fill('#login-password',process.env.DEMO_PASSWORD);
    await page.click('#login-form button');
    await page.getByText('Packing and dispatch',{exact:true}).first().waitFor({timeout:8000});
    await page.waitForTimeout(800);
    await page.screenshot({path:'docs/manuals.png'});
    await page.click('#nav-dashboard');
    await page.waitForTimeout(1200);
    await page.screenshot({path:'docs/analytics.png'});
  } finally {
    await browser.close();
  }
})().catch(e=>{console.error(e); process.exitCode=1});
