/* sw.js — v13 (RT + WT drafting parity; exact LeaseID-safe redirects)
   - Caches: ogp-static-v13 / ogp-dyn-v13 / ogp-prewarm-v13
   - IDB v12: rt_map, wt_map, outbox, kv, pages, drafts_v2
   - CacheStorage fallback ("IDB-fb") when IDB blocked/unavailable
   - All LeaseID/GaugeDate/Ticket values handled as STRINGs (no numeric coercion)
*/
'use strict';

/* ===== Cache names (v13) ===== */
const SW_VERSION    = 'v13';
const STATIC_CACHE  = 'ogp-static-'   + SW_VERSION;
const DYNAMIC_CACHE = 'ogp-dyn-'      + SW_VERSION;
const PREWARM_CACHE = 'ogp-prewarm-'  + SW_VERSION;
/* Fallback persistence cache (for "no IDB" browsers) */
const FB_CACHE      = 'ogp-idbfb-v1';

const STATIC_ASSETS = []; // add static URLs if needed

/* ===== Helpers ===== */
const pathOnly   = (u)=>{ try{ const x=new URL(u); return x.origin + x.pathname; } catch { return u; } };
const isEntry    = (p)=>/\/ogp_Entry\.php$/i.test(p);
const isRt       = (p)=>/\/ogp_RT\.php$/i.test(p);
const isWt       = (p)=>/\/ogp_WT\.php$/i.test(p);
const nowMs      = ()=>Date.now();
let __lastFlushTs = 0;

/* ===== IndexedDB (v12) + CacheStorage fallback ===== */
const DB_NAME='ogp-offline'; const DB_VERSION=12;  // keep 12; WT is added alongside
const STORE_RT_MAP='rt_map', STORE_WT_MAP='wt_map', STORE_OUTBOX='outbox', STORE_KV='kv', STORE_PAGES='pages', STORE_DRAFTS_V2='drafts_v2';
let IDB_DISABLED=false;

/* ---------- CacheStorage ("IDB-fb") helpers ---------- */
function fbKey(store, key){ return new URL(`/__fb/${store}/${encodeURIComponent(key)}`, self.location.origin).toString(); }
async function fbCache(){ return caches.open(FB_CACHE); }
async function fbPut(store, key, obj){
  const c = await fbCache();
  return c.put(fbKey(store,key), new Response(JSON.stringify(obj||null), {headers:{'Content-Type':'application/json'}}));
}
async function fbGet(store, key){
  const c = await fbCache(); const r = await c.match(fbKey(store,key)); if (!r) return null;
  try{ return await r.json(); } catch { return null; }
}
async function fbDel(store, key){
  const c = await fbCache(); return c.delete(fbKey(store,key));
}
async function fbList(store, keyPrefix=null){
  const c = await fbCache(); const reqs = await c.keys(); const out=[];
  for (const req of reqs){
    const u = new URL(req.url);
    const p = u.pathname;
    if (!p.startsWith(`/__fb/${store}/`)) continue;
    const enc = p.slice((`/__fb/${store}/`).length);
    const decKey = decodeURIComponent(enc||'');
    if (keyPrefix && !decKey.startsWith(keyPrefix)) continue;
    const r = await c.match(req); if (!r) continue;
    try{ out.push({ key: decKey, value: await r.json() }); }catch{}
  }
  return out;
}

/* ---------- IDB open with valid upgrade handling ---------- */
function upgradeSchema(db, tx){
  try{
    if(!db.objectStoreNames.contains(STORE_RT_MAP)){
      const s=db.createObjectStore(STORE_RT_MAP,{ keyPath:['LeaseID','GaugeDate','ticket'] });
      try{s.createIndex('byDay',['LeaseID','GaugeDate'],{unique:false});}catch(_){}
    } else if (tx){
      try{
        const s = tx.objectStore(STORE_RT_MAP);
        if (!s.indexNames.contains('byDay')) s.createIndex('byDay',['LeaseID','GaugeDate'],{unique:false});
      }catch(_){}
    }

    // WT map (parallel to RT)
    if(!db.objectStoreNames.contains(STORE_WT_MAP)){
      const s=db.createObjectStore(STORE_WT_MAP,{ keyPath:['LeaseID','GaugeDate','ticket'] });
      try{s.createIndex('byDay',['LeaseID','GaugeDate'],{unique:false});}catch(_){}
    }

    if(!db.objectStoreNames.contains(STORE_OUTBOX)) db.createObjectStore(STORE_OUTBOX, { keyPath:'id', autoIncrement:true });
    if(!db.objectStoreNames.contains(STORE_KV))     db.createObjectStore(STORE_KV, { keyPath:'key' });
    if(!db.objectStoreNames.contains(STORE_PAGES))  db.createObjectStore(STORE_PAGES, { keyPath:'url' });
    if(!db.objectStoreNames.contains(STORE_DRAFTS_V2)){
      const s=db.createObjectStore(STORE_DRAFTS_V2,{ keyPath:['LeaseID','GaugeDate','ticket'] });
      try{s.createIndex('byLease','LeaseID',{unique:false});}catch(_){}
      try{s.createIndex('byTicket',['LeaseID','GaugeDate','ticket'],{unique:true});}catch(_){}
    }
  }catch(e){ IDB_DISABLED=true; }
}
function openDB(){
  return new Promise((resolve)=>{
    if(IDB_DISABLED || !('indexedDB' in self)) { resolve(null); return; }
    let req; try{ req = indexedDB.open(DB_NAME, DB_VERSION); } catch(e){ IDB_DISABLED=true; resolve(null); return; }
    req.onupgradeneeded = (ev)=>{ try{ upgradeSchema(req.result, ev.target.transaction || req.transaction || null); } catch(e){ IDB_DISABLED=true; } };
    req.onblocked       = ()=>{/* another tab holds old version */};
    req.onsuccess       = ()=>resolve(req.result||null);
    req.onerror         = ()=>{ IDB_DISABLED=true; resolve(null); };
  });
}

/* ---------- KV ---------- */
async function kvGet(key){
  const db=await openDB(); 
  if (db){
    return new Promise(res=>{ try{ const tx=db.transaction(STORE_KV,'readonly'); const r=tx.objectStore(STORE_KV).get(key); r.onsuccess=()=>res(r.result? r.result.value:null); r.onerror=()=>res(null);}catch(_){res(null);} });
  }
  const v = await fbGet('kv', `rec/${key}`); return v ? v.value : null;
}
async function kvSet(key,val){
  const db=await openDB();
  if (db){
    return new Promise(res=>{ try{ const tx=db.transaction(STORE_KV,'readwrite'); tx.objectStore(STORE_KV).put({key,value:val}); tx.oncomplete=()=>res(); tx.onerror=()=>res(); }catch(_){res();} });
  }
  await fbPut('kv', `rec/${key}`, { value: val });
}

/* ---------- rt_map ---------- */
async function rtGetDay(LeaseID,GaugeDate){
  LeaseID = String(LeaseID); GaugeDate = String(GaugeDate);
  const db=await openDB();
  if (db){
    return new Promise(res=>{
      try{
        const tx=db.transaction(STORE_RT_MAP,'readonly');
        const store=tx.objectStore(STORE_RT_MAP);
        try{
          const idx=store.index('byDay'); const rq=idx.getAll([LeaseID,GaugeDate]);
          rq.onsuccess=()=>res(rq.result||[]); rq.onerror=()=>res([]);
        }catch(_){
          const rqAll=store.getAll();
          rqAll.onsuccess=()=>{ const arr=(rqAll.result||[]).filter(x=>x && String(x.LeaseID)===LeaseID && String(x.GaugeDate)===GaugeDate); res(arr); };
          rqAll.onerror =()=>res([]);
        }
      }catch(_){ res([]); }
    });
  }
  const prefix = `rec/${LeaseID}|${GaugeDate}|`;
  const rows = await fbList('rt_map', prefix);
  return rows.map(x=>x.value);
}
async function rtPut(rec){
  // Ensure stringy keys (prevents numeric coercion issues)
  rec.LeaseID   = String(rec.LeaseID);
  rec.GaugeDate = String(rec.GaugeDate);
  rec.ticket    = String(rec.ticket);
  const db=await openDB();
  if (db){
    return new Promise(res=>{ try{ const tx=db.transaction(STORE_RT_MAP,'readwrite'); tx.objectStore(STORE_RT_MAP).put(rec); tx.oncomplete=()=>res(); tx.onerror=()=>res(); }catch(_){res();} });
  }
  const key = `rec/${rec.LeaseID}|${rec.GaugeDate}|${rec.ticket}`;
  await fbPut('rt_map', key, rec);
}

/* ---------- wt_map ---------- */
async function wtGetDay(LeaseID,GaugeDate){
  LeaseID = String(LeaseID); GaugeDate = String(GaugeDate);
  const db=await openDB();
  if (db){
    return new Promise(res=>{
      try{
        const tx=db.transaction(STORE_WT_MAP,'readonly');
        const store=tx.objectStore(STORE_WT_MAP);
        try{
          const idx=store.index('byDay'); const rq=idx.getAll([LeaseID,GaugeDate]);
          rq.onsuccess=()=>res(rq.result||[]); rq.onerror=()=>res([]);
        }catch(_){
          const rqAll=store.getAll();
          rqAll.onsuccess=()=>{ 
            const arr=(rqAll.result||[]).filter(x=>x && String(x.LeaseID)===LeaseID && String(x.GaugeDate)===GaugeDate); 
            res(arr); 
          };
          rqAll.onerror=()=>res([]);
        }
      }catch(_){ res([]); }
    });
  }
  const prefix = `rec/${LeaseID}|${GaugeDate}|`;
  const rows = await fbList('wt_map', prefix);
  return rows.map(x=>x.value);
}
async function wtPut(rec){
  // Ensure stringy keys (prevents numeric coercion issues)
  rec.LeaseID   = String(rec.LeaseID);
  rec.GaugeDate = String(rec.GaugeDate);
  rec.ticket    = String(rec.ticket);
  const db=await openDB();
  if (db){
    return new Promise(res=>{ 
      try{ const tx=db.transaction(STORE_WT_MAP,'readwrite'); tx.objectStore(STORE_WT_MAP).put(rec); tx.oncomplete=()=>res(); tx.onerror=()=>res(); }catch(_){res();} 
    });
  }
  const key = `rec/${rec.LeaseID}|${rec.GaugeDate}|${rec.ticket}`;
  await fbPut('wt_map', key, rec);
}

/* ---------- Outbox ---------- */
async function obNextIdFB(){
  const r = await fbGet('outbox', '__nextId'); const id = r && r.id ? r.id : 1;
  await fbPut('outbox','__nextId',{id:id+1}); return id;
}
async function obPut(task){
  const db=await openDB();
  if (db){
    return new Promise(res=>{ try{
      const tx=db.transaction(STORE_OUTBOX,'readwrite'); const r=tx.objectStore(STORE_OUTBOX).add({ ...task, createdAt:nowMs() });
      r.onsuccess=()=>res(r.result); r.onerror=()=>res(null);
    }catch(_){res(null);} });
  }
  const id = await obNextIdFB();
  await fbPut('outbox', `item/${id}`, { id, ...task, createdAt: nowMs() });
  return id;
}
async function obAll(){
  const db=await openDB();
  if (db){
    return new Promise(res=>{ try{ const tx=db.transaction(STORE_OUTBOX,'readonly'); const rq=tx.objectStore(STORE_OUTBOX).getAll(); rq.onsuccess=()=>res(rq.result||[]); rq.onerror=()=>res([]); }catch(_){ res([]); }});
  }
  const rows = await fbList('outbox', 'item/'); 
  const list = rows.map(x=>x.value).sort((a,b)=> (a.id||0)-(b.id||0));
  return list;
}
async function obDel(id){
  const db=await openDB();
  if (db){
    return new Promise(res=>{ try{ const tx=db.transaction(STORE_OUTBOX,'readwrite'); const r=tx.objectStore(STORE_OUTBOX).delete(id); tx.oncomplete=()=>res(); tx.onerror=()=>res(); }catch(_){res();} });
  }
  await fbDel('outbox', `item/${id}`);
}

/* ---------- Broadcast ---------- */
async function broadcast(msg){
  const clis=await self.clients.matchAll({ includeUncontrolled:true, type:'window' });
  for (const c of clis) c.postMessage(msg);
}

/* ---------- Clean caches ---------- */
async function cleanCaches(){
  const keep = new Set([STATIC_CACHE, DYNAMIC_CACHE, PREWARM_CACHE, FB_CACHE]);
  const names = await caches.keys();
  await Promise.all(names.map(n=>{
    const isOgp = n.startsWith('ogp-');
    const keepIt = keep.has(n);
    return (!isOgp || keepIt) ? Promise.resolve() : caches.delete(n);
  }));
}

/* ---------- Utils ---------- */
function pairsToObj(pairs){ const o={}; (pairs||[]).forEach(([k,v])=>{ o[k]=v; }); return o; }
function objToMatrix(o){ const m={}; for(const k of Object.keys(o)){ m[k]=[{value:String(o[k])}]; } return m; }

/* ---------- Endpoint kind ---------- */
function endpointKind(u){
  const s = String(u||'');
  if (/ogp_submit_rt\.php$/i.test(s))    return 'rt';
  if (/ogp_submit_wt\.php$/i.test(s))    return 'wt';
  if (/ogp_submit_entry\.php$/i.test(s)) return 'entry';
  return 'other';
}

/* ---------- Send one task ---------- */
async function sendTask(t){
  const kind = endpointKind(t.url);
  const headers = new Headers(t.headers||{});
  if (!headers.has('Accept')) headers.set('Accept','application/json');
  if (!headers.has('X-OGP-No-Redirect')) headers.set('X-OGP-No-Redirect','1');
  if (!headers.has('X-Requested-With')) headers.set('X-Requested-With','fetch');

  let body = null;

  if (t.json) {
    body = JSON.stringify(t.json);
    if (!headers.has('Content-Type')) headers.set('Content-Type','application/json');
  } else if (Array.isArray(t.form)) {
    // t.form is array of [key, value] pairs — preserve duplicates
    const usp = new URLSearchParams();
    let hasJsonFlag = false;
    for (const [k,v] of t.form) {
      usp.append(String(k), String(v));
      const lk = String(k).toLowerCase();
      if (lk === 'ogp_json' || lk === 'json') hasJsonFlag = true;
    }
    if ((kind==='rt' || kind==='wt' || kind==='entry') && !hasJsonFlag) usp.append('ogp_json','1');

    body = usp.toString();
    // Be explicit — some environments don’t auto-set this when custom headers are present
    headers.set('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
  }

  const abs = new URL(t.url, self.location.origin).toString();
  const resp = await fetch(abs, { method: t.method || 'POST', body, headers, credentials:'include' });

  let payload = null;
  try {
    const ct = resp.headers.get('content-type') || '';
    if (ct.includes('application/json')) payload = await resp.json();
  } catch {}

  return { ok: !!(resp && resp.ok), payload };
}

/* ---------- Success checks ---------- */
function rtSuccess(payload){
  return payload && (payload.ok===true || payload.success==='yes') &&
         (payload.gaugeid1!=null || payload.GaugeID1!=null) &&
         (payload.gaugeid2!=null || payload.GaugeID2!=null);
}
function wtSuccess(payload){
  const g1 = (payload && (payload.GaugeID1!=null ? payload.GaugeID1 : payload.gaugeid1));
  const g2 = (payload && (payload.GaugeID2!=null ? payload.GaugeID2 : payload.gaugeid2));
  return payload && (payload.ok===true || payload.success==='yes') && (g1!=null) && (g2!=null);
}
function entrySuccess(payload){
  return payload && (payload.ok===true || payload.success==='yes');
}

/* ---------- Flush Outbox ---------- */
async function flushOutbox(){
  const tasks = await obAll();
  if(!tasks.length) return { completed:[], lastRedirect:null, failures:[] };
  const completed=[], failures=[]; let lastRedirect=null;

  for (const t of tasks) {
    try {
      const { ok, payload } = await sendTask(t);
      const urlStr = String(t.url||'');
      const isRT   = /ogp_submit_rt\.php$/i.test(urlStr);
      const isWT   = /ogp_submit_wt\.php$/i.test(urlStr);
      const isENT  = /ogp_submit_entry\.php$/i.test(urlStr);

      let shouldDelete = false;

      if (ok) {
        if (isRT && rtSuccess(payload)) {
          const p = pairsToObj(t.form||[]);
          const lease  = String(p.lid || p.LeaseID || '');
          const date   = String(p.gaugedate || p.gdate || '');
          const ticket = String(p.comments || '').trim();
          const time   = String((payload && payload.time) || p.gaugetime || '');
          await rtPut({
            LeaseID:lease, GaugeDate:date, ticket, status:'synced',
            gaugeid1:Number(payload.gaugeid1 ?? payload.GaugeID1),
            gaugeid2:Number(payload.gaugeid2 ?? payload.GaugeID2),
            time, matrix: objToMatrix(p), updatedAt: nowMs()
          });
          await broadcast({ type:'OUTBOX_TASK_RESULT', task:t, responseJSON:payload });
          shouldDelete = true;
        } else if (isWT && wtSuccess(payload)) {
          const p = pairsToObj(t.form||[]);
          const lease  = String(p.lid || p.LeaseID || '');
          const date   = String(p.gaugedate || p.gdate || '');
          const ticket = String(p.comments || '').trim();
          const time   = String((payload && payload.time) || p.gaugetime || '');
          const gid1   = (payload && (payload.GaugeID1!=null ? payload.GaugeID1 : payload.gaugeid1)) ?? (p.gaugeid1||-1);
          const gid2   = (payload && (payload.GaugeID2!=null ? payload.GaugeID2 : payload.gaugeid2)) ?? (p.gaugeid2||-1);
          await wtPut({
            LeaseID:lease, GaugeDate:date, ticket, status:'synced',
            gaugeid1:Number(gid1), gaugeid2:Number(gid2),
            time, matrix: objToMatrix(p), updatedAt: nowMs()
          });
          await broadcast({ type:'OUTBOX_TASK_RESULT', task:t, responseJSON:payload });
          shouldDelete = true;
        } else if (isENT && entrySuccess(payload)) {
          await broadcast({ type:'OUTBOX_TASK_RESULT', task:t, responseJSON:payload });
          if (payload && payload.redirect) lastRedirect = payload.redirect;
          shouldDelete = true;
        } else if (!isRT && !isWT && !isENT) {
          // Unknown endpoint: old behavior
          shouldDelete = true;
        }
      }

      if (shouldDelete) {
        await obDel(t.id);
        completed.push(t.id);
      } else {
        failures.push(t.id); // keep for retry
      }
    } catch {
      failures.push(t.id);
    }
  }
  return { completed, lastRedirect, failures };
}

/* ---------- Flush one RT ---------- */
async function flushOneTicket(LeaseID, GaugeDate, ticket){
  LeaseID = String(LeaseID); GaugeDate = String(GaugeDate); ticket = String(ticket);
  let task = null;
  const tasks = await obAll();
  for (const t of tasks){
    if (!t || !/ogp_submit_rt\.php$/i.test(String(t.url||''))) continue;
    const p=pairsToObj(t.form||[]);
    const lid  = String(p.lid || p.LeaseID || '');
    const gdate= String(p.gaugedate || p.gdate || '');
    const tick = String(p.comments || '').trim();
    if (lid===LeaseID && gdate===GaugeDate && tick===ticket) { task=t; break; }
  }

  if (!task){
    const day = await rtGetDay(LeaseID,GaugeDate);
    const rec = (day||[]).find(r=> String(r.ticket)===ticket);
    if (!rec) return { ok:false, reason:'not-found' };
    const p = {}; const m = rec.matrix || {};
    for (const k of Object.keys(m)) {
      const arr = m[k];
      if (Array.isArray(arr) && arr.length && arr[0] && typeof arr[0]==='object') {
        const v = arr[0].value != null ? arr[0].value : arr[0];
        p[k] = String(v);
      }
    }
    p.lid        = p.lid || LeaseID;
    p.LeaseID    = p.LeaseID || LeaseID;
    p.gaugedate  = p.gaugedate || GaugeDate;
    p.gdate      = p.gdate || GaugeDate;
    p.comments   = p.comments || ticket;
    p.ogp_json   = '1';
    task = { url:'ogp_submit_rt.php', method:'POST', form: Object.entries(p), headers:{ 'Accept':'application/json', 'X-OGP-No-Redirect':'1', 'X-Requested-With':'fetch' } };
  }

  try{
    const { ok, payload } = await sendTask(task);
    if (ok && rtSuccess(payload)){
      const p=pairsToObj(task.form||[]);
      const lease  = String(p.lid || p.LeaseID || '');
      const date   = String(p.gaugedate || p.gdate || '');
      const tick   = String(p.comments || '').trim();
      const time   = String((payload && payload.time) || p.gaugetime || '');
      await rtPut({ LeaseID:lease, GaugeDate:date, ticket:tick, status:'synced', gaugeid1:Number(payload.gaugeid1 ?? payload.GaugeID1), gaugeid2:Number(payload.gaugeid2 ?? payload.GaugeID2), time, matrix: objToMatrix(p), updatedAt: nowMs() });
      if (task.id != null) await obDel(task.id);
      await broadcast({ type:'OUTBOX_TASK_RESULT', task, responseJSON:payload });
      return { ok:true };
    }
    await broadcast({ type:'OUTBOX_TASK_RESULT', task, responseJSON:payload||{ ok:false } });
    return { ok:false, reason:'server' };
  }catch(e){
    await broadcast({ type:'OUTBOX_TASK_RESULT', task, responseJSON:{ ok:false } });
    return { ok:false, reason:'network' };
  }
}

/* ---------- Flush one WT ---------- */
async function flushOneWT(LeaseID, GaugeDate, ticket){
  LeaseID = String(LeaseID); GaugeDate = String(GaugeDate); ticket = String(ticket);
  let task = null;
  const tasks = await obAll();
  for (const t of tasks){
    if (!t || !/ogp_submit_wt\.php$/i.test(String(t.url||''))) continue;
    const p=pairsToObj(t.form||[]);
    const lid  = String(p.lid || p.LeaseID || '');
    const gdate= String(p.gaugedate || p.gdate || '');
    const tick = String(p.comments || '').trim();
    if (lid===LeaseID && gdate===GaugeDate && tick===ticket) { task=t; break; }
  }

  if (!task){
    const day = await wtGetDay(LeaseID,GaugeDate);
    const rec = (day||[]).find(r=> String(r.ticket)===ticket);
    if (!rec) return { ok:false, reason:'not-found' };
    const p = {}; const m = rec.matrix || {};
    for (const k of Object.keys(m)) {
      const arr = m[k];
      if (Array.isArray(arr) && arr.length){
        const v = (arr[0] && typeof arr[0]==='object' && 'value' in arr[0]) ? arr[0].value : arr[0];
        p[k] = String(v);
      }
    }
    p.lid       = p.lid || LeaseID;
    p.LeaseID   = p.LeaseID || LeaseID;
    p.gaugedate = p.gaugedate || GaugeDate;
    p.gdate     = p.gdate || GaugeDate;
    p.comments  = p.comments || ticket;
    p.ogp_json  = '1';
    task = { url:'ogp_submit_wt.php', method:'POST', form: Object.entries(p), headers:{ 'Accept':'application/json', 'X-OGP-No-Redirect':'1', 'X-Requested-With':'fetch' } };
  }

  try{
    const { ok, payload } = await sendTask(task);
    if (ok && wtSuccess(payload)){
      const p=pairsToObj(task.form||[]);
      const lease  = String(p.lid || p.LeaseID || '');
      const date   = String(p.gaugedate || p.gdate || '');
      const tick   = String(p.comments || '').trim();
      const time   = String((payload && payload.time) || p.gaugetime || '');
      const gid1   = (payload && (payload.GaugeID1!=null ? payload.GaugeID1 : payload.gaugeid1)) ?? (p.gaugeid1||-1);
      const gid2   = (payload && (payload.GaugeID2!=null ? payload.GaugeID2 : payload.gaugeid2)) ?? (p.gaugeid2||-1);
      await wtPut({ LeaseID:lease, GaugeDate:date, ticket:tick, status:'synced', gaugeid1:Number(gid1), gaugeid2:Number(gid2), time, matrix: objToMatrix(p), updatedAt: nowMs() });
      if (task.id != null) await obDel(task.id);
      await broadcast({ type:'OUTBOX_TASK_RESULT', task, responseJSON:payload });
      return { ok:true };
    }
    await broadcast({ type:'OUTBOX_TASK_RESULT', task, responseJSON:payload||{ ok:false } });
    return { ok:false, reason:'server' };
  }catch(e){
    await broadcast({ type:'OUTBOX_TASK_RESULT', task, responseJSON:{ ok:false } });
    return { ok:false, reason:'network' };
  }
}

/* ===== Install / Activate ===== */
self.addEventListener('install', (event)=>{
  event.waitUntil((async()=>{
    try{
      if (STATIC_ASSETS.length){
        const c=await caches.open(STATIC_CACHE);
        await c.addAll(STATIC_ASSETS.map(u=>new Request(u,{cache:'reload'})));
      }
    }catch{}
    await cleanCaches();
    self.skipWaiting();
  })());
});
self.addEventListener('activate', (event)=>{
  event.waitUntil((async()=>{
    await self.clients.claim();
    await cleanCaches();
  })());
});

/* ===== Inject maps into HTML ===== */
async function injectRtMap(res, urlObj){
  try{
    if(!res || !res.ok) return res;
    if(!(isEntry(urlObj.pathname) || isRt(urlObj.pathname))) return res;
    const LeaseID  = String(urlObj.searchParams.get('LeaseID')||'');
    const GaugeDate= String(urlObj.searchParams.get('GaugeDate')||'');
    if(!LeaseID||!GaugeDate) return res;
    const rtmap = await rtGetDay(LeaseID,GaugeDate);
    if(!rtmap || !rtmap.length) return res;
    const html = await res.clone().text();
    const chunk = `<script id="ogp-offline-rtmap" type="application/json">${JSON.stringify(rtmap)}</script>
<script>(function(){try{var rm=document.getElementById('ogp-offline-rtmap');if(rm){window.__RT_MAP__=JSON.parse(rm.textContent);} }catch(e){}})();</script>`;
    const patched = html.replace(/<\/body>/i, chunk+'\n</body>');
    return new Response(patched, { status:res.status, statusText:res.statusText, headers:new Headers(res.headers) });
  } catch {
    return res;
  }
}
async function injectWtMap(res, urlObj){
  try{
    if(!res || !res.ok) return res;
    if(!(isEntry(urlObj.pathname) || isWt(urlObj.pathname))) return res;
    const LeaseID  = String(urlObj.searchParams.get('LeaseID')||'');
    const GaugeDate= String(urlObj.searchParams.get('GaugeDate')||'');
    if(!LeaseID||!GaugeDate) return res;
    const wtmap = await wtGetDay(LeaseID,GaugeDate);
    if(!wtmap || !wtmap.length) return res;
    const html = await res.clone().text();
    const chunk = `<script id="ogp-offline-wtmap" type="application/json">${JSON.stringify(wtmap)}</script>
<script>(function(){try{var wm=document.getElementById('ogp-offline-wtmap');if(wm){window.__WT_MAP__=JSON.parse(wm.textContent);} }catch(e){}})();</script>`;
    const patched = html.replace(/<\/body>/i, chunk+'\n</body>');
    return new Response(patched, { status:res.status, statusText:res.statusText, headers:new Headers(res.headers) });
  } catch {
    return res;
  }
}

/* ===== Message RPCs ===== */
self.addEventListener('message', (event)=>{
  const d = event.data || {}; const src=event.source;

  if (d.type === 'OUTBOX_ENQUEUE') {
    (async()=>{
      let task = d.task || null;

      // Accept formPairs (exact FormData pairs; preserves duplicates & string values)
      if (!task && d.formPairs && d.url) {
        const safePairs = (Array.isArray(d.formPairs) ? d.formPairs : []).map(([k,v])=>[String(k), String(v)]);
        task = {
          url: d.url,
          method: 'POST',
          form: safePairs,
          headers: { 'Accept':'application/json', 'X-OGP-No-Redirect':'1', 'X-Requested-With':'fetch' }
        };
      }

      if (!task && d.url && d.payload) {
        const form = [];
        const obj  = d.payload && typeof d.payload === 'object' ? d.payload : {};
        for (const k of Object.keys(obj)) {
          const v = obj[k];
          if (Array.isArray(v)) v.forEach(val => form.push([String(k), String(val)]));
          else form.push([String(k), String(v)]);
        }
        task = { url: d.url, method:'POST', form, headers:{ 'Accept':'application/json', 'X-OGP-No-Redirect':'1', 'X-Requested-With':'fetch' } };
      }

      // Ensure JSON flag for known endpoints
      try{
        if (task && Array.isArray(task.form)) {
          const u = String(task.url||'');
          if (/ogp_submit_(rt|wt|entry)\.php$/i.test(u)) {
            const hasJson = task.form.some(([k])=> String(k).toLowerCase()==='ogp_json' || String(k).toLowerCase()==='json');
            if (!hasJson) task.form.push(['ogp_json','1']);
            task.headers = Object.assign({}, task.headers, { 'Accept':'application/json', 'X-OGP-No-Redirect':'1', 'X-Requested-With':'fetch' });
          }
        }
      }catch(_){}

      // Mirror queued RT to rt_map
      try{
        if (task && /ogp_submit_rt\.php$/i.test(String(task.url))) {
          const p = {}; (task.form||[]).forEach(([k,v])=>p[String(k)]=String(v));
          const lease  = String(p.lid || p.LeaseID || '');
          const date   = String(p.gaugedate || p.gdate || '');
          const ticket = String(p.comments || '').trim();
          if (lease && date && ticket) {
            await rtPut({ LeaseID:lease, GaugeDate:date, ticket, status:'queued', gaugeid1: Number(p.gaugeid1||-1), gaugeid2: Number(p.gaugeid2||-1), time: String(p.gaugetime||''), matrix: objToMatrix(p), updatedAt: nowMs() });
          }
        }
      }catch(_){}

      // Mirror queued WT to wt_map
      try{
        if (task && /ogp_submit_wt\.php$/i.test(String(task.url))) {
          const p = {}; (task.form||[]).forEach(([k,v])=>p[String(k)]=String(v));
          const lease  = String(p.lid || p.LeaseID || '');
          const date   = String(p.gaugedate || p.gdate || '');
          const ticket = String(p.comments || '').trim();
          if (lease && date && ticket) {
            await wtPut({ LeaseID:lease, GaugeDate:date, ticket, status:'queued', gaugeid1: Number(p.gaugeid1||-1), gaugeid2: Number(p.gaugeid2||-1), time: String(p.gaugetime||''), matrix: objToMatrix(p), updatedAt: nowMs() });
          }
        }
      }catch(_){}

      if (task) await obPut(task);
      try{ if (self.registration && self.registration.sync) await self.registration.sync.register('ogp-flush'); }catch(_){}

      if (src) src.postMessage({ type:'OUTBOX_ENQUEUED', id:d.id });
      const arr=await obAll();
      if (src) src.postMessage({ type:'OUTBOX_COUNT_RESULT', id:'_push', count:Array.isArray(arr)?arr.length:0 });
    })();
    return;
  }

  if (d.type === 'OUTBOX_COUNT') {
    (async()=>{
      const arr=await obAll();
      if (src) src.postMessage({ type:'OUTBOX_COUNT_RESULT', id:d.id, count:Array.isArray(arr)?arr.length:0 });
    })();
    return;
  }

  if (d.type === 'FLUSH_OUTBOX') {
    (async()=>{
      const r=await flushOutbox();
      await broadcast({ type:'OUTBOX_FLUSHED', completed:r.completed, lastRedirect:r.lastRedirect, failures:r.failures||[] });
      const arr=await obAll();
      await broadcast({ type:'OUTBOX_COUNT_RESULT', id:'_push', count:Array.isArray(arr)?arr.length:0 });
    })();
    return;
  }

  if (d.type === 'FLUSH_ONE_RT') {
    (async()=>{
      const { LeaseID, GaugeDate, ticket } = d;
      await flushOneTicket(String(LeaseID||''), String(GaugeDate||''), String(ticket||'')); // broadcast inside
      const arr=await obAll();
      await broadcast({ type:'OUTBOX_COUNT_RESULT', id:'_push', count:Array.isArray(arr)?arr.length:0 });
    })();
    return;
  }

  if (d.type === 'FLUSH_ONE_WT') {
    (async()=>{
      const { LeaseID, GaugeDate, ticket } = d;
      await flushOneWT(String(LeaseID||''), String(GaugeDate||''), String(ticket||'')); // broadcast inside
      const arr=await obAll();
      await broadcast({ type:'OUTBOX_COUNT_RESULT', id:'_push', count:Array.isArray(arr)?arr.length:0 });
    })();
    return;
  }

  if (d.type === 'CLEAN_OLD_CACHES') {
    (async()=>{ await cleanCaches(); })();
    return;
  }
});

/* ===== Background Sync ===== */
self.addEventListener('sync', (event)=>{
  if (event.tag === 'ogp-flush') {
    event.waitUntil((async()=>{
      const r=await flushOutbox();
      await broadcast({ type:'OUTBOX_FLUSHED', completed:r.completed, lastRedirect:r.lastRedirect, failures:r.failures||[] });
      const arr=await obAll();
      await broadcast({ type:'OUTBOX_COUNT_RESULT', id:'_push', count:Array.isArray(arr)?arr.length:0 });
    })());
  }
});

/* ===== Fetch ===== */
self.addEventListener('fetch', (event)=>{
  const req = event.request; if (req.method !== 'GET') return;
  const url = new URL(req.url); const accept = req.headers.get('accept') || '';
  const isHTML = (req.mode === 'navigate') || accept.includes('text/html');

  // RT drafts endpoint
  if (url.pathname === '/__sw/drafts') {
    event.respondWith((async()=>{
      try{
        const LeaseID = String(url.searchParams.get('LeaseID')||'');
        const GaugeDate = String(url.searchParams.get('GaugeDate')||'');
        const Ticket = String((url.searchParams.get('Ticket')||'').trim());
        if (!LeaseID || !GaugeDate) {
          return new Response(JSON.stringify({ ok:false, reason:'missing params' }), { status:400, headers:{'Content-Type':'application/json'} });
        }
        const day = await rtGetDay(LeaseID,GaugeDate);
        if (!Ticket) return new Response(JSON.stringify({ ok:true, items:day }), { status:200, headers:{'Content-Type':'application/json'} });
        const rec = day.find(r=>String(r.ticket)===Ticket) || null;
        return new Response(JSON.stringify({ ok:true, LeaseID, GaugeDate, ticket:Ticket, matrix: (rec&&rec.matrix)||null }), { status:200, headers:{'Content-Type':'application/json'} });
      }catch(_){
        return new Response(JSON.stringify({ ok:false }), { status:500, headers:{'Content-Type':'application/json'} });
      }
    })());
    return;
  }

  // WT drafts endpoint
  if (url.pathname === '/__sw/wt_drafts') {
    event.respondWith((async()=>{
      try{
        const LeaseID = String(url.searchParams.get('LeaseID')||'');
        const GaugeDate = String(url.searchParams.get('GaugeDate')||'');
        const Ticket = String((url.searchParams.get('Ticket')||'').trim());
        if (!LeaseID || !GaugeDate) {
          return new Response(JSON.stringify({ ok:false, reason:'missing params' }), { status:400, headers:{'Content-Type':'application/json'} });
        }
        const day = await wtGetDay(LeaseID,GaugeDate);
        if (!Ticket) return new Response(JSON.stringify({ ok:true, items:day }), { status:200, headers:{'Content-Type':'application/json'} });
        const rec = day.find(r=>String(r.ticket)===Ticket) || null;
        return new Response(JSON.stringify({ ok:true, LeaseID, GaugeDate, ticket:Ticket, matrix: (rec&&rec.matrix)||null }), { status:200, headers:{'Content-Type':'application/json'} });
      }catch(_){
        return new Response(JSON.stringify({ ok:false }), { status:500, headers:{'Content-Type':'application/json'} });
      }
    })());
    return;
  }

  // Outbox listing endpoint
  if (url.pathname === '/__sw/outbox') {
    event.respondWith((async()=>{
      try{
        const LeaseID  = String(url.searchParams.get('LeaseID')||'');
        const GaugeDate= String(url.searchParams.get('GaugeDate')||'');
        const tasks = await obAll();
        const items = tasks
          .filter(t=>{
            const urlStr = String(t.url||'');
            if (!/ogp_submit_(rt|wt)\.php$/i.test(urlStr)) return false;
            if (!LeaseID && !GaugeDate) return true;
            const p = pairsToObj(t.form||[]);
            const lid  = String(p.lid || p.LeaseID || '');
            const gd   = String(p.gaugedate || p.gdate || '');
            return (!LeaseID || lid===LeaseID) && (!GaugeDate || gd===GaugeDate);
          })
          .map(t=>{
            const p = pairsToObj(t.form||[]);
            return { url: t.url, payload: Object.keys(p).reduce((o,k)=>(o[k]=String(p[k]),o),{}), status:'queued' };
          });
        return new Response(JSON.stringify({ ok:true, items }), { status:200, headers:{'Content-Type':'application/json'} });
      }catch(_){
        return new Response(JSON.stringify({ ok:false }), { status:500, headers:{'Content-Type':'application/json'} });
      }
    })());
    return;
  }

  if (isHTML) {
    event.respondWith((async()=>{
      // opportunistic flush (limits to every 5s)
      event.waitUntil((async()=>{
        try{
          const now=Date.now();
          if (now-__lastFlushTs>5000){
            __lastFlushTs=now;
            const arr = await obAll();
            if (arr && arr.length) await flushOutbox();
          }
        }catch(_){}
      })());
      try{
        const net = await fetch(req, { credentials:'include' });
        try{ const c=await caches.open(DYNAMIC_CACHE); await c.put(req, net.clone()); }catch{}
        let out = net;
        out = await injectRtMap(out, url);
        out = await injectWtMap(out, url);
        return out;
      } catch {
        const cached = await caches.match(req, { ignoreSearch:false, ignoreMethod:false });
        if (cached) {
          let out = cached;
          out = await injectRtMap(out, url);
          out = await injectWtMap(out, url);
          return out;
        }
        const cachedPath = await caches.match(pathOnly(req.url), { ignoreSearch:true, ignoreMethod:false });
        if (cachedPath) return cachedPath;
        return new Response(
          '<!doctype html><meta charset="utf-8"><title>Offline</title><h3>Offline</h3><p>This page is unavailable and no cached copy was found.</p>',
          { headers:{ 'Content-Type':'text/html; charset=utf-8' }, status:200 }
        );
      }
    })());
    return;
  }

  // Non-HTML
  event.respondWith((async()=>{
    try {
      const net = await fetch(req);
      try { const c=await caches.open(DYNAMIC_CACHE); c.put(req, net.clone()).catch(()=>{}); } catch {}
      return net;
    } catch {
      const cached = await caches.match(req, { ignoreSearch:false, ignoreMethod:false });
      if (cached) return cached;
      const cachedPath = await caches.match(pathOnly(req.url), { ignoreSearch:true, ignoreMethod:false });
      if (cachedPath) return cachedPath;
      const ct = (req.headers.get('accept')||'').includes('application/json') ? 'application/json' : 'text/plain';
      const body = ct==='application/json' ? JSON.stringify({ ok:false, offline:true }) : 'offline';
      return new Response(body, { status:503, headers:{ 'Content-Type': ct } });
    }
  })());
});
