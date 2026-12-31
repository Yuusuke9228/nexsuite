// Exercise the actual browser uploader against a disposable, seeded local database.
const { chromium } = require('playwright');
const { createHash } = require('node:crypto');
const fs = require('node:fs');
const assert = require('node:assert/strict');
const tls = process.env.NX_TLS === 'yes';
const origin = tls ? 'https://127.0.0.1:18764' : 'http://127.0.0.1:18763';
assert.equal(process.env.DISPOSABLE_DB,'yes');

// Hash incrementally so testing multi-GiB files does not exhaust memory.
async function checksum(path) {
    const digest = createHash('sha256');
    for await (const data of fs.createReadStream(path)) digest.update(data);
    return digest.digest('hex');
}

// Interrupt after three acknowledged chunks, reload, resume and check range playback.
async function run(file) {
    assert.ok(file);
    const size = fs.statSync(file).size;
    const browser = await chromium.launch({channel: process.env.CHROME_CHANNEL || undefined});
    const guest = await browser.newContext({ignoreHTTPSErrors:tls});
    try {
        const page = await browser.newPage({ignoreHTTPSErrors:tls});
        const login = await page.request.post(origin + '/api/api.php?type=login', {
            data:{username:'admin',password:process.env.DEMO_PASSWORD}
        });
        const {token} = await login.json();
        assert.ok(token);
        let chunks = 0;
        page.on('response', r => {
            if (r.url().includes('action=chunk') && r.ok()) chunks++;
        });
        // Use a minimal local page so only the real API module handles the upload.
        await page.route(origin + '/fixture.html', route => route.fulfill({
            contentType:'text/html', body:'<input type="file"><script src="/js/api.js"></script>'
        }));
        for (let pass = 0; pass < 2; pass++) {
            await page.goto(origin + '/fixture.html');
            await page.locator('input').setInputFiles(file);
            const uploading = page.evaluate(token => {
                API.setToken(token);
                return API.uploadChunkedFile('media',document.querySelector('input').files[0],{project_id:1});
            }, token);
            if (!pass) {
                uploading.catch(() => {});
                await Promise.race([uploading, page.waitForFunction(() => Object.keys(localStorage).some(k =>
                    k.startsWith('video-manual-upload') && JSON.parse(localStorage[k]).received_count >= 3))]);
                await page.reload();
                await assert.rejects(uploading);
                console.log('Interrupted after',chunks,'chunks');
                continue;
            }
            const media = await uploading;
            console.log('Uploaded',media.id,media.file_size,media.duration,chunks);
            assert.equal(Number(media.file_size),size);
            assert.equal(Number(media.duration),1200);
            assert.ok(chunks <= Math.ceil(size / 8388608) + 1);
            assert.match(media.file_path, /^\/uploads\/project_1\/[\w.-]+\.mp4$/);
            assert.equal(await checksum('.'+media.file_path),await checksum(file));
            console.log('SHA-256 matched');
            const url = origin + media.file_path;
            assert.equal((await guest.request.get(url,{headers:{Range:"bytes=0-31"}})).status(),404);
            const range = await page.request.get(url,{headers:{Range:'bytes=1048576-1049599'}});
            assert.equal(range.status(),206);
            assert.equal((await range.body()).length,1024);
            assert.equal(range.headers()['content-range'],'bytes 1048576-1049599/'+size);
            console.log('Anonymous denied, range OK');
            // Stop interception before Chrome streams multi-gigabyte range responses.
            await page.unrouteAll();
            const playback = await page.evaluate(async src => {
                const video = document.createElement('video');
                video.muted = true;
                document.body.append(video);
                video.src = src;
                video.currentTime = 1190;
                await video.play();
                await new Promise(resolve => video.requestVideoFrameCallback(resolve));
                video.pause();
                const time = video.currentTime;
                video.removeAttribute('src');
                video.load();
                return time;
            },url);
            assert.ok(playback >= 1190);
            console.log('Decoded at',playback);
        }
    } finally {
        await Promise.all(browser.contexts().map(context => context.close()));
        await browser.close();
        console.log('Browser closed');
    }
}
assert.ok(process.argv.length > 2);
Promise.all(process.argv.slice(2).map(run)).catch(error=>{
    console.error(error);
    process.exitCode=1;
});
