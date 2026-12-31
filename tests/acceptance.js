// Mutates the seeded DB: start a dedicated local instance, never use a live site.
const assert = require('node:assert/strict');
const {randomBytes} = require('node:crypto');
const base = (process.env.NX_TLS === 'yes' ? 'https://127.0.0.1:18764' : 'http://127.0.0.1:18763') + '/api/api.php?type=';
let passed = 0;

// Validate both HTTP status and response shape; do not log tokens or user records.
async function api(token, endpoint, body, expected = 200, method = body ? 'POST' : 'GET') {
    const response = await fetch(base + endpoint, {
        method, headers:{'Content-Type':'application/json', ...(token ? {Authorization:'Bearer '+token} : {})},
        body:JSON.stringify(body)
    });
    const text = await response.text();
    assert.equal(response.status,expected,method+' '+endpoint.split('&')[0]+' '+response.status+' '+(response.ok?'':text.slice(0,120)));
    const data = text && JSON.parse(text);
    if (expected === 200) assert.ok(data && !data.error, endpoint);
    passed++;
    return data;
}

// Check seeded lists and distinct role boundaries before creating training content.
async function run() {
    assert.equal(process.env.DISPOSABLE_DB, 'yes');
    const admin = (await api(null,'login',{username:'admin',password:process.env.DEMO_PASSWORD})).token;
    assert.ok(admin);
    await api(null,'projects',undefined,401);
    for (const name of ['departments','users','projects','knowledge','notifications','templates',
        'bookmarks','plans','learning','skill-maps&department_id=1','ojt-plans&department_id=1',
        'reports&id=dashboard&action=overview','system-settings','audit','approval-settings','approval-routes']) {
        await api(admin,name);
    }
    for (const role of ['viewer','editor']) {
        const username = role+randomBytes(5).toString('hex');
        const password = randomBytes(20).toString('hex');
        await api(admin,'users',{username,password,role,email:username+'@example.org',department_id:2,is_active:1});
        const {token} = await api(null,'login',{username,password});
        assert.ok(token);
        await api(token,'departments');
        await api(token,'users');
        await api(token,'users',{},403);
        await api(token,'departments',{name:'Denied'},403);
        await api(token,'system-settings',undefined,403);
        await api(token,'worktasks',{project_id:1,instruction:'Denied'},403);
        await api(token,'narrations&id=1&action=project',undefined,403);
        if (role === 'viewer') {
            for (const resource of ['plans','media','steps','subtitles','knowledge','templates','quizzes']) {
                await api(token,resource,{},403);
            }
        }
    }
    const item = {title:'QA example',department_id:1,default_language:'en',content_language_code:'en'};
    // Concurrent audit writers must not fork the chain or conceal earlier issues.
    const before = await api(admin,'audit&action=verify');
    await Promise.all(Array.from({length:8},(_,i)=>api(admin,'plans',{...item,title:'Parallel '+i})));
    const after = await api(admin,'audit&action=verify');
    assert.equal(after.checked_count,before.checked_count+8);
    assert.deepEqual(after.invalid_items,before.invalid_items);
    const project_id = 1;
    const form = new FormData();
    form.set('project_id','1');
    form.set('file',new Blob(['plain text'],{type:'video/mp4'}),'invalid.mp4');
    const rejected = await fetch(base+'media',{method:'POST',headers:{Authorization:'Bearer '+admin},body:form});
    assert.equal(rejected.status,400);
    assert.match((await rejected.json()).error,/Unsupported media content/);
    passed++;
    const {id} = await api(admin,'projects',{...item,visibility:'company',status:'draft'});
    await api(admin,'share&id='+id,{},400);
    await api(admin,'projects&id='+id,{...item,status:'published'},200,'PUT');
    const {share_key} = await api(admin,'share&id='+id,{});
    assert.ok(share_key);
    assert.equal(Number((await api(null,'share&id='+share_key)).id),Number(id));
    await api(admin,'projects&id='+id,{...item,status:'draft'},200,'PUT');
    await api(null,'share&id='+share_key,undefined,400);
    await api(admin,'knowledge',{...item,asset_type:'note',visibility:'private',body:'QA body'});
    await api(admin,'plans',item);
    await api(admin,'worktasks',{project_id,instruction:'Inspect',assigned_to:1});
    await api(admin,'steps',{project_id,step_time:1,step_text:'Inspect'});
    await api(admin,'elements',{project_id,element_type:'text',content:'Inspect'});
    await api(admin,'subtitles',{project_id,start_time:1,end_time:3,subtitle_text:'Inspect',language_code:'en'});
    await api(admin,'quizzes',{project_id,question:'Ready?',choice_a:'Yes',choice_b:'No',correct_choice:'A'});
    for (const name of ['steps','quizzes','subtitles','worktasks']) {
        assert.ok((await api(admin,name+'&id=1&action=project')).length);
    }
    await api(admin,'logs',{project_id,event_type:'open'});
    await api(admin,'reports&id=1&action=project');
    const maps = await api(admin,'skill-maps&department_id=1');
    if (!maps.length) await api(admin,'skill-maps',{...item,version_month:'2026-10'});
    assert.ok((await api(admin,'skill-maps&department_id=1')).length);
    const {map} = await api(admin,'skill-maps',{title:'QA map',department_id:2,version_month:new Date().toISOString().slice(0,7)});
    const mapUrl = 'skill-maps&id='+map.id;
    const {categories} = await api(admin,mapUrl+'&action=items',{categories:[
        {name:'Inspection',items:['Visual','Measure'].map(name=>({name,difficulty:2,target_count:3}))}
    ]});
    const {members} = await api(admin,mapUrl);
    assert.ok(members.length);
    const entries = categories[0].items.map(row=>({skill_item_id:row.id,user_id:members[0].user_id || members[0].id,acquired_count:2}));
    assert.equal(entries.length,2);
    assert.equal((await api(admin,'skill-progress&action=bulk',{entries})).updated_count,2);
    await api(admin,mapUrl,undefined,200,'DELETE');
    const {plan} = await api(admin,'ojt-plans',item);
    assert.ok((await api(admin,'ojt-tasks',{plan_id:plan.id,title:'Check progress'})).task.id);
    await workflows(admin,item);
    await api(admin,'logout',{});
    await api(admin,'projects',undefined,401);
    console.log(passed,'HTTP checks passed');
}

// Round-trip the department CSV, approval decision and learning assignment.
async function workflows(admin,item) {
    const {plan} = await api(admin,'ojt-plans',{title:'Orientation',department_id:1});
    const {task} = await api(admin,'ojt-tasks',{plan_id:plan.id,title:'Inspect'});
    const endpoint = 'ojt-tasks&id='+task.id;
    await api(admin,endpoint,{progress:75,status:'in_progress'},200,'PUT');
    const list = 'ojt-tasks&plan_id='+plan.id;
    const saved = (await api(admin,list)).tasks.find(row=>row.id===task.id);
    assert.equal(Number(saved.progress),75);
    assert.equal(saved.status,'in_progress');
    await api(admin,endpoint,undefined,200,'DELETE');
    assert.equal((await api(admin,list)).tasks.length,0);
    await api(admin,'ojt-plans&id='+plan.id,undefined,200,'DELETE');
    const {csv} = await api(admin,'csv-template&target=departments');
    const form = new FormData();
    form.set('target','departments');
    const name = 'QA-'+randomBytes(5).toString('hex');
    form.set('file',new Blob([csv.trimEnd()+'\r\n'+name+',Demo,Operations,\r\n'],{type:'text/csv'}),'qa.csv');
    const result = await fetch(base+'csv-import',{method:'POST',body:form,headers:{Authorization:'Bearer '+admin}});
    assert.equal(result.status,200);
    assert.equal((await result.json()).created_count,1);
    passed++;
    const {id} = await api(admin,'projects',{...item,visibility:'company',approval_required:1});
    const route = 'approvals&id='+id+'&action=';
    assert.equal((await api(admin,route+'submit',{})).approval_status,'pending');
    await api(admin,'share&id='+id,{},400);
    assert.equal((await api(admin,route+'approve',{})).approval_status,'approved');
    const assignment = await api(admin,'learning&action=assign',{project_id:id,user_ids:[1],due_date:'2035-01-01'});
    assert.equal(assignment.created_count,1);
    await api(admin,'logs',{project_id:id,event_type:'complete'});
}
run().catch(e=>{console.error(passed,'passed before failure',e.message);process.exitCode=1});
