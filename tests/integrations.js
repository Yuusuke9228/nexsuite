// Requires an isolated HTTPS demo, local English STT and Tesseract.
const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const host = 'https://127.0.0.1:18764';
const base = host + '/api/api.php?type=';
let token;

// Submit a fixture through the public API without logging credentials.
async function api(type, body) {
    const form = body instanceof FormData;
    const response = await fetch(base+type, {
        method:body?'POST':'GET',
        headers:{...(token?{Authorization:'Bearer '+token}:{}),...(form?{}:{'Content-Type':'application/json'})},
        body:form?body:JSON.stringify(body)
    });
    assert.equal(response.status,200,type);
    return response.json();
}

// Exercise real speech recognition and OCR, not a mocked provider.
async function run() {
    assert.equal(process.env.DISPOSABLE_DB,'yes');
    for (const path of ['/sql/schema.sql','/api/config.local.php','/installed.lock','/deploy/fpm.conf']) {
        assert.equal((await fetch(host+path)).status,404,path);
    }
    token = (await api('login',{username:'admin',password:process.env.DEMO_PASSWORD})).token;
    assert.ok(token);
    const video = new FormData();
    video.set('project_id','1');
    video.set('file',new Blob([fs.readFileSync(process.argv[2])],{type:'video/mp4'}),'speech.mp4');
    const media = await api('media',video);
    assert.ok(media.id);
    const subtitles = await api('stt&id=1&action=project',{media_id:media.id,language_code:'en'});
    assert.match(subtitles.map(s=>s.subtitle_text).join(' '),/package.*label.*result/i);
    console.log('Speech to subtitles OK');
    const asset = await api('knowledge',{title:'Synthetic document',visibility:'private',asset_type:'note',body:'QA'});
    assert.ok(asset.id);
    const browser = await chromium.launch({channel:'chrome'});
    try {
        const page = await browser.newPage({viewport:{width:800,height:160}});
        await page.setContent('<h1 style="font:48px sans-serif">WAREHOUSE INVENTORY</h1>');
        const image = new FormData();
        image.set('asset_id',String(asset.id));
        image.set('file',new Blob([await page.screenshot()],{type:'image/png'}),'scan.png');
        assert.ok((await api('knowledge-files',image)).id);
        const results = await api('knowledge&q=WAREHOUSE');
        assert.ok(results.some(row=>Number(row.id)===Number(asset.id)));
        console.log('Attachment to OCR search OK');
    } finally {
        await browser.close();
    }
}
run().catch(error=>{console.error(error);process.exitCode=1});
