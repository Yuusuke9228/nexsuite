// Disposable HTTPS instance only. See docs/validation.md for the storage fixture.
const fs = require('node:fs');
const assert = require('node:assert/strict');
const {randomUUID} = require('node:crypto');
const {chromium} = require('playwright');
const origin='https://127.0.0.1:18764';
const base=origin+'/api/api.php?type=';
let token;

// Check every response without logging secrets.
async function api(endpoint,body,code=200,method=body?'POST':'GET') {
    const form=body instanceof FormData;
    const r=await fetch(base+endpoint,{method,headers:{...(token?{Authorization:'Bearer '+token}:{}),
        ...(form?{}:{'Content-Type':'application/json'})},body:form?body:JSON.stringify(body)});
    assert.equal(r.status,code,endpoint.split('&')[0]+' '+r.status);
    return r.json();
}

// Simulate exhausted free space after receiving a part, then retry assembly.
async function run() {
    assert.equal(process.env.DISPOSABLE_DB,'yes');
    const marker=process.env.NX_TEST_MARKER;
    token=(await api('login',{username:'admin',password:process.env.DEMO_PASSWORD})).token;
    const item={title:'Synthetic training',visibility:'company',department_id:1};
    const {id}=await api('projects',item);
    const bytes=fs.readFileSync(process.argv[2]);
    const part=new FormData();
    const upload_id=randomUUID();
    for (const [key,value] of Object.entries({project_id:id,upload_id,chunk_index:0,total_chunks:1,
        chunk_size:bytes.length,file_name:'speech.mp4',file_type:'video/mp4',file_size:bytes.length})) part.set(key,String(value));
    part.set('file',new Blob([bytes],{type:'video/mp4'}),'speech.mp4');
    await api('media&action=chunk',part);
    const finish=new FormData();
    finish.set('upload_id',upload_id);
    finish.set('project_id',String(id));
    fs.writeFileSync(marker,'',{flag:'wx'});
    try {
        await api('media&action=complete',finish,507);
        assert.deepEqual((await api('media&action=status',finish)).received_chunks,[0]);
    } finally {fs.unlinkSync(marker);}
    const media=await api('media&action=complete',finish);
    assert.ok(bytes.equals(fs.readFileSync('.'+media.file_path)));
    console.log('507, retained part and retry OK');
    await api('projects&id='+id,{...item,status:'published'},200,'PUT');
    const share='share&id='+id;
    const key=(await api(share,{})).share_key;
    const browser=await chromium.launch({channel:'chrome'});
    try {
        const page=await browser.newPage({ignoreHTTPSErrors:true});
        const url=origin+media.file_path;
        assert.equal((await page.request.get(url)).status(),404);
        await page.goto(origin+'/api/setup.php?action=status');
        assert.equal((await page.request.get(base+'share&id='+key)).status(),200);
        assert.equal((await page.request.get(url,{headers:{Range:'bytes=0-31'}})).status(),206);
        await page.evaluate(async src=>{
            const video=document.createElement('video');
            video.muted=true;
            video.src=src;
            document.body.append(video);
            await video.play();
            await new Promise(resolve=>video.requestVideoFrameCallback(resolve));
        },url);
        await api(share,undefined,200,'DELETE');
        assert.equal((await page.request.get(url)).status(),404);
        console.log('Shared playback and revocation OK');
    } finally {await browser.close();}
    const times=[];
    await Promise.all(Array.from({length:8},async()=>{
        for(let i=0;i<10;i++){
            const start=performance.now();
            assert.ok(Array.isArray(await api('departments')));
            times.push(performance.now()-start);
        }
    }));
    console.log('8 readers, 80 requests, p95 ms',Math.round(times.sort((a,b)=>a-b)[75]));
}
run().catch(err=>{console.error(err);process.exitCode=1});
