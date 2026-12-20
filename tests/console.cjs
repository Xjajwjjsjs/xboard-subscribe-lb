// Run with Node and Playwright installed. Every request, including writes, stays in the mock.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const playwright = require('playwright');
const html = fs.readFileSync(path.resolve(__dirname, '../resources/console.html'), 'utf8').replaceAll('__SECURE_PATH__','test');
const now = 1750000000;
const server = id => ({
  id, name:'节点 ' + id, host:`edge-${id}.example.net`, port:443, type:'anytls', rate:1,
  group_ids:[1], sort:id, show:true, probeable:true, last_check_at:now-20
});
function group(id) {
  const size = id===1 ? 1800 : 50;
  const state = id===2 ? 'disabled' : id===3 ? 'empty' : 'ok';
  return {
    id, name:'组 ' + id, entry_id:id+100, sort:id, interval_seconds:3600, strategy:'random',
    health_mode:'heartbeat', state, enabled:state!=='disabled', warnings:id===3?['提示 <test>']:[],
    bandwidth_limits:'1=1000\n2=1000/合计', relay_destination:{country:'JP',area:'asia'},
    summary:{active:size,active_healthy:size,draining:0,draining_healthy:0,blocked:0},
    assigned_total:100, member_count:size
  };
}
function detail(g) {
  const members = Array.from({length:g.member_count},(_,i)=>{
    const id = g.id * 10000 + i;
    return {
      id,server_id:id,server:i===4 ? null : server(id),status:i===3 ? 'draining' : 'active',
      weight:1,assigned:3,standalone:false,probe_state:'up',probe_checked_at:now-6,
      eval:i===4 ? {blocked:'server_unavailable'} : {healthy:true,candidate:true,signals:{heartbeat:'up',probe:'up'}}
    };
  });
  members[0].server.name = '东京 <test> ' + 'A'.repeat(70);
  members[1].health_note = 'test'.repeat(40);
  members[1].health_override = 'down';
  if (g.id !== 1) return {...g,members};
  const keys = ['exit-a','exit-b'];
  const origins = keys.map((_,i)=>({id:101+i,ports:'443',paths:900}));
  members.forEach((m,i)=>m.origin_id=101+i%2);
  const meters = Object.fromEntries(keys.map(key=>[key,{
    name:key, registered:true, capacity_gb:1000, used:250e9, at:now-30, ok:true
  }]));
  const rows = keys.map(meter=>({meter,capacity_gb:1000,weight:10000,left:750e9,paths:900,status:'正常'}));
  return {...g,members,egress:{meters,rows,origins,mapping:{101:keys[0],102:keys[1]},
    mode:'按余量分配',revision:'a'.repeat(64),unmapped:0}};
}
const meta = {
  installed:true, now, last_check_at:now-24, groups:Array.from({length:40},(_,i)=>group(i+1)),
  states:{ok:'正常',disabled:'已停用',empty:'无可用成员，组不下发'},
  strategies:[{key:'random',label:'随机'}], health_modes:{heartbeat:'心跳'},
  statuses:{active:'活跃',draining:'维护中（不接新分配）',disabled:'停用（立即失效）'},
  probe_rules:{heartbeat_window:300,up_after:3,down_after:2,stale_after:300}
};
const events = Array.from({length:500},(_,i)=>({
  group_id:1,server_id:10000,created_at:now-i*200,level:i%2?'info':'warning',
  type:'change',detail:'event'.repeat(60)
}));
async function test(browser,width) {
  const page = await browser.newPage({viewport:{width,height:820}, isMobile:width<=480, hasTouch:width<=480});
  page.setDefaultTimeout(5000);
  const errors = [], requests = [], writes = [];
  page.on('pageerror',e=>errors.push(e.message));
  await page.addInitScript(dark=>{
    localStorage.setItem('XBOARD_ACCESS_TOKEN',JSON.stringify({value:'test'}));
    if (dark) localStorage.setItem('vite-ui-theme','dark');
  },width===320);
  let failSave = true, failDetail = true;
  await page.route('**/*',async route=>{
    const request = route.request(), url = new URL(request.url()), params = url.searchParams;
    if (request.resourceType()==='document') return route.fulfill({contentType:'text/html',body:html});
    const name = url.pathname.split('/sub-lb/')[1];
    if (!name || request.headers().authorization!=='test') { errors.push('Unexpected route'); return route.abort(); }
    requests.push(name);
    const ok = data => route.fulfill({json:{data}});
    if (request.method()==='POST') {
      writes.push([name,request.postDataJSON()]);
      if (failSave) {
        failSave = false;
        return route.fulfill({status:422,json:{message:'模拟校验失败'}});
      }
      return ok({deleted:1});
    }
    if (name==='fetch') {
      if (params.get('view')==='summary') return ok(meta);
      if (failDetail) { failDetail=false; return route.fulfill({status:503,json:{message:'加载失败'}}); }
      return ok({...meta,groups:[detail(group(+params.get('group_id')))]});
    }
    if (name==='servers') {
      const free = Array.from({length:26},(_,i)=>server(i+1));
      return ok(params.has('available') ? free : [...free,{...server(9876),lb_group_id:2}]);
    }
    if (name==='events') return ok(events);
    if (name==='user') return ok({user:{id:1,email:'demo@example.net',available:true},
      assignments:[{group_id:1,server_id:123,assigned_at:now-10}],preview:{1:{...server(123),server_id:123,reason:'preview'}}});
    errors.push(name);
    return route.abort();
  });
  const first = s=>page.locator(s).first(), click = s=>first(s).click();
  const wait = s=>first(s).waitFor({state:'visible'});
  const fit = async () => {
    const overflow = await page.evaluate(()=>[...document.querySelectorAll('html,dialog[open],.dlg-b,.picker,.member,.record,.group-toggle,.tools,.pager,.member .actions')]
      .filter(e=>e.clientWidth && e.scrollWidth>e.clientWidth+1)
      .map(e=>[e.className||e.tagName,e.scrollWidth,e.clientWidth]));
    assert.deepEqual(overflow,[], 'Overflow at '+width+': '+JSON.stringify(overflow));
    assert.deepEqual(errors,[]);
  };
  const submit = async () => {
    await click('dialog[open] [value=ok]');
    await page.waitForSelector('dialog[open]',{state:'detached'});
    await wait('#btnReload:enabled');
  };
  await page.goto('https://example.invalid/test/sub-lb');
  await wait('.group-toggle');
  assert.deepEqual(requests,['fetch']);
  assert.equal(await page.locator('.member').count(),0);
  assert.equal(await page.locator('.group').count(),12);
  await fit();
  await click('[data-filter=issue]');
  assert.equal(await page.locator('.group').count(),1);
  await click('[data-filter=all]');
  await page.fill('#groupQ','missing');
  await click('[data-act=clear]');
  await click('#groupPager button:last-child');
  assert.equal(await first('.group').getAttribute('data-gid'),'13');
  await click('#groupPager button:first-child');
  await click('.group-toggle');
  await click('[data-act=retry]');
  await wait('.member');
  assert.equal(await page.locator('.member').count(),12);
  assert.equal(await page.locator('test').count(),0);
  await fit();
  const original = await first('.member').elementHandle();
  await page.fill('#groupQ','组 1');
  assert(await original.evaluate(e=>e.isConnected));
  await page.fill('#groupQ','');
  await page.fill('.member-pager input','150');
  await page.press('.member-pager input','Enter');
  assert.equal(await first('.member').getAttribute('data-mid'),'11788');
  await page.selectOption('.member-filter','draining');
  assert.equal(await page.locator('.member').count(),1);
  await page.selectOption('.member-filter','');
  await page.fill('.member-q','edge-11799');
  assert.equal(await page.locator('.member').count(),1);
  await click('[data-act=weight]');
  await page.fill('[name=weight]','5');
  await click('#dlgWeight [value=ok]');
  await wait('#dlgWeight .dlg-error');
  assert.equal(await page.inputValue('[name=weight]'),'5');
  await submit();
  assert.deepEqual(writes.at(-1),['member/update',{id:11799,weight:5}]);
  assert.equal(await page.inputValue('.member-q'),'edge-11799');
  await page.fill('.member-q','');
  await click('.member-pager button:last-child');
  await click('#btnReload');
  await wait('#btnReload:enabled');
  await wait('.group:not([aria-busy]) .member');
  assert.equal(await first('.member').getAttribute('data-mid'),'10012');
  await click('[data-act=health]');
  await fit();
  await page.selectOption('[name=override]','down');
  await submit();
  assert.deepEqual(writes.at(-1),['member/health',{id:10012,override:'down',note:null}]);
  await first('[data-act=status]').selectOption('disabled'); // 默认取消确认
  assert.equal(await first('[data-act=status]').inputValue(),'active');
  await first('[data-act=status]').selectOption('draining');
  await wait('#btnReload:enabled');
  assert.deepEqual(writes.at(-1),['member/update',{id:10012,status:'draining'}]);
  assert.equal(await first('.quota-card strong').textContent(),'50.00%');
  await click('[data-act=quota]');
  await fit();
  assert.equal(await page.locator('#quotaLimits input:visible').count(),2);
  await page.selectOption('#quotaMap select[data-origin="102"]','exit-a');
  assert.equal(await page.locator('#quotaLimits input:visible').count(),1);
  await click('#dlgQuota [value=ok]');
  assert.match(await page.textContent('#dlgQuota .dlg-error'),/至少/);
  await page.selectOption('#quotaMap select[data-origin="102"]','exit-b');
  await page.fill('[data-meter="exit-a"]','0');
  assert.equal(await page.locator('#dlgQuota input:invalid').count(),1);
  await page.fill('[data-meter="exit-a"]','2000');
  page.once('dialog',dialog=>dialog.accept());
  await submit();
  assert.deepEqual(writes.at(-1),['group/save',{id:1,egress_quota:{revision:'a'.repeat(64),
    mapping:{101:'exit-a',102:'exit-b'},capacity_gb:{'exit-a':2000,'exit-b':1000}}}]);
  await wait('.group:not([aria-busy]) [data-act=quota]');
  await click('[data-act=quota]');
  await click('[name=quota_on]');
  page.once('dialog',dialog=>dialog.accept());
  await submit();
  assert.deepEqual(writes.at(-1)[1].egress_quota.mapping,{});
  await wait('.group:not([aria-busy]) [data-act=edit]');
  await click('[data-act=edit]');
  await fit();
  assert.equal(await page.inputValue('[name=relay_area]'),'asia');
  assert.equal(await page.inputValue('[name=bandwidth_limits]'),'1=1000\n2=1000/合计');
  await submit();
  assert.equal(writes.at(-1)[1].id,1);
  await wait('.group:not([aria-busy]) [data-act=addMembers]');
  await click('[data-act=addMembers]');
  await wait('#dlgMembers .picker input');
  await fit();
  await click('#dlgMembers .picker input');
  await click('#dlgMembers .picker-pager button:last-child');
  await click('#dlgMembers .picker input');
  await click('#dlgMembers .picker-all');
  await page.fill('#dlgMembers .pickerQ','9876');
  await wait('#dlgMembers .picker .taken');
  assert(await first('#dlgMembers .picker input').isDisabled());
  await submit();
  assert.deepEqual(writes.at(-1),['member/add',{group_id:1,server_ids:[1,13],status:'active'}]);
  await click('#btnNew');
  await wait('#dlgGroup .picker input');
  await page.fill('[name=gname]','新组');
  await click('#dlgGroup .picker input');
  await fit();
  await submit();
  assert.equal(writes.at(-1)[1].sort,1);
  assert.deepEqual(writes.at(-1)[1].server_ids,[1]);
  await click('[data-panel=history]');
  await wait('#events .record');
  await click('#evOld');
  await page.selectOption('#evLevel','warning');
  assert.equal(requests.filter(r=>r==='events').length,1);
  await fit();
  await click('[data-panel=lookup]');
  await page.fill('#userQ','1');
  await click('#btnUser');
  await wait('#userResult .record');
  await fit();
  await click('[data-panel=rules]');
  assert.equal(await page.textContent('.r-hb'),'300');
  await click('[data-panel=overview]');
  await click('#btnFoldAll');
  await page.waitForFunction(()=>document.querySelectorAll('.member').length===144);
  await click('#btnFoldAll');
  assert.equal(await page.locator('.member').count(),0);
  await fit();
  await page.close();
  console.log(browser.browserType().name(),width,'OK');
}
(async()=>{
  for(const engine of process.argv.slice(2).length ? process.argv.slice(2) : ['chromium','webkit']){
    const browser=await playwright[engine].launch();
    try { for (const width of [320,390,768,1366]) await test(browser,width); }
    finally { await browser.close(); }
  }
})().catch(e=>{ console.error(e);process.exitCode=1; });
