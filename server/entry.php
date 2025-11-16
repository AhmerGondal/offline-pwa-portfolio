<script src="/assets/js/offline.js"></script>
<script src="assets/js/ogp_images.js"></script>

<!-- ===== Images: modal + upload (Gauge category), normalized date, live count, thumbs, limits ===== -->
<script>
(function(){
  'use strict';

  const PUT_INIT_ENDPOINT = 'ogp_image_put_init.php';
  const DELETE_ENDPOINT   = 'ogp_ImagesDelete.php';
  const RECORD_ENDPOINT   = 'ogp_image_record.php';
  const AJAX_LIST_PARAM   = '?ajax=images';
  const ACCEPT_EXT        = ['.jpg', '.jpeg', '.png', '.pdf'];
  const MAX_FILES_AT_ONCE = 8, MAX_FILE_MB = 15;
  const BG_OCR_ENDPOINT   = 'ogp_submit_entry.php';

  function qs(s, r=document){ return r.querySelector(s); }
  function bytesToMB(b){ return Math.round((b/1048576)*10)/10; }
  function isAccepted(n){
    n = (n || '').toLowerCase();
    return ACCEPT_EXT.some(e => n.endsWith(e));
  }
  function normalizeDateStr(s){
    const raw = String(s || '').trim();
    if (/^\d{2}\/\d{2}\/\d{4}$/.test(raw)){
      const [mm, dd, yy] = raw.split('/');
      return `${yy}-${mm.padStart(2,'0')}-${dd.padStart(2,'0')}`;
    }
    if (/^\d{4}-\d{2}-\d{2}$/.test(raw)) return raw;
    try{
      const d = new Date(raw);
      if (!isNaN(d)) return d.toISOString().slice(0,10);
    }catch{}
    return raw;
  }
  function setModalInfo(m){
    const el = qs('#imageModalInfo');
    if (el) el.textContent = String(m || '');
  }
  function appendModalInfo(m){
    const el = qs('#imageModalInfo');
    if (el) el.textContent = (el.textContent ? el.textContent + ' ' : '') + String(m || '');
  }
  function updateCountBadge(n){
    const b = qs('#imageCountBadge');
    if (!b) return;
    const v = Number(n) || 0;
    b.dataset.count = String(v);
    b.textContent   = String(v);
  }
  async function fetchJSON(url, opts){
    const r = await fetch(url, Object.assign({credentials:'same-origin'}, opts || {}));
    if (!r.ok) throw new Error('HTTP ' + r.status);
    const ct = (r.headers.get('content-type') || '').toLowerCase();
    return ct.includes('application/json') ? r.json() : r.text().then(t => ({ raw:t }));
  }
  async function listImages(leaseId, gdate){
    const url = `${location.pathname}${AJAX_LIST_PARAM}&LeaseID=${encodeURIComponent(String(leaseId))}&GaugeDate=${encodeURIComponent(String(gdate))}&_=${Date.now()}`;
    return fetchJSON(url);
  }
  async function recordNewImage(leaseId, gdate, key){
    const body = new URLSearchParams();
    body.set('LeaseID', String(leaseId));
    body.set('GaugeDate', String(gdate));
    body.set('Key', String(key));
    const r = await fetch(RECORD_ENDPOINT, {
      method:'POST',
      headers:{'Content-Type':'application/x-www-form-urlencoded'},
      credentials:'same-origin',
      body: body.toString()
    });
    const j = await r.json().catch(()=>null);
    if (!r.ok || !j || j.success !== 'yes') throw new Error(j && j.message ? j.message : 'record failed');
    return j.item;
  }
  function renderThumbInto(el, item){
    const isEntry = (el.id === 'entryThumbGrid');

    if (item.isPdf === 'Y'){
      const a = document.createElement('a');
      a.href   = item.url;
      a.target = '_blank';
      a.rel    = 'noopener';
      a.className = isEntry ? 'thumb-bg' : 'img-thumb';
      a.style.display         = 'flex';
      a.style.alignItems      = 'center';
      a.style.justifyContent  = 'center';
      a.style.textDecoration  = 'none';
      a.style.color           = '#333';
      a.textContent           = 'PDF';
      el.appendChild(a);
      return;
    }

    if (isEntry){
      const tile  = document.createElement('a');
      tile.href   = item.url;
      tile.target = '_blank';
      tile.rel    = 'noopener';
      tile.className = 'thumb-bg';
      tile.style.backgroundImage = `url('${item.url}')`;

      const probe = new Image();
      probe.crossOrigin   = 'anonymous';
      probe.referrerPolicy = 'no-referrer';
      probe.onerror = () => { if (tile.parentNode) tile.parentNode.removeChild(tile); };
      probe.src = item.url;

      el.appendChild(tile);
    } else {
      const wrap = document.createElement('div');
      wrap.className = 'img-thumb';

      const a = document.createElement('a');
      a.href   = item.url;
      a.target = '_blank';
      a.rel    = 'noopener';

      const img = document.createElement('img');
      img.alt            = item.key;
      img.loading        = 'lazy';
      img.crossOrigin    = 'anonymous';
      img.referrerPolicy = 'no-referrer';
      img.src            = item.url;
      img.onerror        = () => { if (wrap.parentNode) wrap.parentNode.removeChild(wrap); };

      a.appendChild(img);
      wrap.appendChild(a);
      el.appendChild(wrap);
    }
  }
  async function refreshEntryThumbsAndCount(){
    const leaseId = qs('#lid')?.value || '';
    let gdate     = qs('#gdate')?.value || '';
    gdate = normalizeDateStr(gdate);
    try{
      const j     = await listImages(leaseId, gdate);
      const items = (j && j.items) ? j.items : [];
      updateCountBadge(items.length);
      const grid = qs('#entryThumbGrid');
      if (grid){
        grid.innerHTML = '';
        items.slice(0,6).forEach(it => renderThumbInto(grid, it));
      }
    }catch{}
  }
  async function initSignedPut(filename, leaseId){
    const fd = new FormData();
    fd.append('filename', filename);
    fd.append('leaseId', String(leaseId));
    fd.append('category', 'Gauge');
    const data = await fetchJSON('ogp_image_put_init.php', { method:'POST', body: fd });
    if (!data || data.ok !== true || !data.request || !data.key) throw new Error((data && data.error) || 'Signer failed');
    return data;
  }
  function resolveSignedUrl(req){
    if (typeof req === 'string') return { url:req, headers:{} };
    if (req && typeof req.url === 'string') return { url:req.url, headers:(req.headers && typeof req.headers === 'object') ? req.headers : {} };
    throw new Error('Invalid signed request');
  }
  async function uploadWithSignedRequest(request, file){
    const { url, headers } = resolveSignedUrl(request);
    const putHeaders = Object.assign({}, headers, { 'Content-Type': file.type || 'application/octet-stream' });
    const r = await fetch(url, { method:'PUT', headers: putHeaders, body: file });
    if (!r.ok) throw new Error('S3 PUT HTTP ' + r.status);
  }
  function addTileToModalGrid(item){
    const grid = qs('#imageGrid');
    if (!grid) return;

    const wrap = document.createElement('div');
    wrap.className = 'img-thumb';
    wrap.style.position = 'relative';

    const del = document.createElement('button');
    del.type = 'button';
    del.className = 'btn btn-danger btn-xs';
    del.textContent = 'Delete';
    del.style.position = 'absolute';
    del.style.top  = '6px';
    del.style.right= '6px';
    del.onclick = function(){ deleteImage(item.key, wrap); };
    wrap.appendChild(del);

    if (item.isPdf === 'Y'){
      const a = document.createElement('a');
      a.href = item.url; a.target = '_blank'; a.rel='noopener';
      a.textContent = 'Open PDF';
      a.style.display = 'inline-block';
      a.style.marginBottom = '6px';

      const frame = document.createElement('iframe');
      frame.src = item.url;
      frame.style.width = '100%';
      frame.style.minHeight = '320px';

      wrap.appendChild(a);
      wrap.appendChild(frame);
    } else {
      const a = document.createElement('a');
      a.href = item.url; a.target = '_blank'; a.rel='noopener';
      const img = document.createElement('img');
      img.src = item.url; img.alt = item.key; img.loading = 'lazy'; img.referrerPolicy = 'no-referrer';
      a.appendChild(img);
      wrap.appendChild(a);
    }

    grid.appendChild(wrap);
    const empty = qs('#imageEmpty');
    if (empty) empty.style.display = 'none';
  }
  async function triggerBackgroundOCR(imageKey, leaseId){
    try{
      const u = new URL(BG_OCR_ENDPOINT, location.origin);
      u.searchParams.set('bg_ocr','1');
      u.searchParams.set('imageKey', String(imageKey));
      u.searchParams.set('leaseId', String(leaseId));
      fetch(u.toString(), { method:'GET', credentials:'same-origin' }).catch(()=>{});
    }catch{}
  }
  async function handleFilesInModal(files){
    const modalEl = qs('#imageModal');
    let leaseId   = (modalEl && modalEl.dataset.leaseId) ? modalEl.dataset.leaseId : (qs('#lid')?.value || '');
    let gdate     = (modalEl && modalEl.dataset.gdate) ? modalEl.dataset.gdate : normalizeDateStr(qs('#gdate')?.value || '');

    const userMsgPrefix = files.length > MAX_FILES_AT_ONCE ? `Only first ${MAX_FILES_AT_ONCE} file(s) will be processed. ` : '';
    const list = Array.from(files).slice(0, MAX_FILES_AT_ONCE);

    const tooBig = [], badType = [], ok = [];
    list.forEach(f=>{
      if (!isAccepted(f.name)) badType.push(f);
      else if (f.size > MAX_FILE_MB*1024*1024) tooBig.push(f);
      else ok.push(f);
    });

    if (!navigator.onLine){
      if (window.OGPOffline?.queueImageUploads){
        await window.OGPOffline.queueImageUploads(ok, { leaseId, gdate });
        setModalInfo(`Saved ${ok.length} file(s) to offline queue. They'll upload when you're back online.`);
        window.OGPOffline.updateStatusUI?.();
        return;
      }
    }

    if (badType.length || tooBig.length){
      const parts = [];
      if (badType.length) parts.push(`Unsupported type: ${badType.map(x=>x.name).join(', ')}`);
      if (tooBig.length)  parts.push(`Too large (> ${MAX_FILE_MB} MB): ${tooBig.map(x=>x.name+' '+bytesToMB(x.size)+'MB').join(', ')}`);
      setModalInfo(userMsgPrefix + parts.join(' | '));
    } else {
      setModalInfo(userMsgPrefix + `Uploading ${ok.length} file(s)…`);
    }

    for (const f of ok){
      try{
        const signed = await initSignedPut(f.name, leaseId);
        await uploadWithSignedRequest(signed.request, f);
        appendModalInfo(`\n${f.name}: uploaded`);
        const item = await recordNewImage(leaseId, gdate, signed.key);
        addTileToModalGrid(item);

        const j     = await listImages(leaseId, gdate);
        const items = (j && j.items) ? j.items : [];
        updateCountBadge(items.length);
        setModalInfo(`Showing ${items.length} file(s).`);

        triggerBackgroundOCR(signed.key, leaseId);
      }catch(err){
        appendModalInfo(`\n${f.name}: ERROR – ${err.message}`);
        if (window.OGPOffline?.queueImageUploads){
          await window.OGPOffline.queueImageUploads([f], { leaseId, gdate });
          appendModalInfo(' (saved offline)');
          window.OGPOffline.updateStatusUI?.();
        }
      }
    }
  }

  window.openImageModal = function(btn){
    const leaseId   = btn.getAttribute('data-img-lease');
    const leaseName = btn.getAttribute('data-img-leasename') || leaseId;
    let gdate       = btn.getAttribute('data-img-gdate') || '';
    gdate = normalizeDateStr(gdate);

    const lbl = qs('#imageModalLabel');
    if (lbl) lbl.textContent = 'Images — ' + leaseName + ' — ' + gdate;

    setModalInfo('Fetching images...');
    const empty = qs('#imageEmpty'); if (empty) empty.style.display = 'none';
    const grid  = qs('#imageGrid');  if (grid)  grid.innerHTML = '';

    const modalEl = qs('#imageModal');
    modalEl.dataset.leaseId   = leaseId;
    modalEl.dataset.gdate     = gdate;
    modalEl.dataset.leaseName = leaseName;

    if (window.jQuery && typeof jQuery.fn.modal === 'function'){
      jQuery('#imageModal').modal('show');
    }

    listImages(leaseId, gdate).then(j=>{
      const items = (j && j.items) ? j.items : [];
      if (!items.length){
        setModalInfo('');
        const e = qs('#imageEmpty');
        if (e) e.style.display = '';
        return;
      }
      setModalInfo(`Showing ${items.length} file(s).`);
      const g = qs('#imageGrid');
      items.forEach(it => addTileToModalGrid(it));
    }).catch(()=> setModalInfo('Unable to load images.'));
  };

  window.deleteImage = function(key, tileEl){
    if (!confirm('Delete this file?')) return;
    const modalEl = qs('#imageModal');
    const leaseId = modalEl.dataset.leaseId;
    const gdate   = modalEl.dataset.gdate;
    const body    = 'LeaseID=' + encodeURIComponent(leaseId)
                  + '&GaugeDate=' + encodeURIComponent(gdate)
                  + '&Key=' + encodeURIComponent(key);

    fetch(DELETE_ENDPOINT, {
      method:'POST',
      headers:{'Content-Type':'application/x-www-form-urlencoded'},
      credentials:'same-origin',
      body
    })
    .then(r => r.json())
    .then(async j=>{
      if (j && j.success === 'yes'){
        if (tileEl && tileEl.parentNode) tileEl.parentNode.removeChild(tileEl);
        try{
          const jj    = await listImages(leaseId, gdate);
          const items = (jj && jj.items) ? jj.items : [];
          setModalInfo(items.length ? `Showing ${items.length} file(s).` : '');
          const e = qs('#imageEmpty'); if (e && !items.length) e.style.display = '';
          updateCountBadge(items.length);
          refreshEntryThumbsAndCount();
        }catch{}
      } else {
        alert('Delete failed.');
      }
    })
    .catch(()=> alert('Delete failed.'));
  };

  document.addEventListener('click', function(e){
    const addBtn = e.target.closest('#imageAddBtn,[data-action="imageAdd"]');
    if (!addBtn) return;
    const fi = document.createElement('input');
    fi.type     = 'file';
    fi.accept   = ACCEPT_EXT.join(',');
    fi.multiple = true;
    fi.style.display = 'none';
    document.body.appendChild(fi);
    fi.addEventListener('change', function(){
      const files = fi.files || [];
      handleFilesInModal(files).finally(()=>{ document.body.removeChild(fi); });
    });
    fi.click();
  });

  document.addEventListener('DOMContentLoaded', function(){
    refreshEntryThumbsAndCount();
  });

  addEventListener('online', function(){
    try{
      navigator.serviceWorker?.controller?.postMessage({ type:'FLUSH_OUTBOX' });
      window.OGPOffline?.flushImageQueue?.();
    }catch{}
  });
})();
</script>

<!-- ===== Offline-aware flags used elsewhere ===== -->
<script>
  window.OGP = window.OGP || {};
  window.OGP.REQUIRE_WELL_REASON = "<?php echo isset($RequireWellReason) ? $RequireWellReason : 'N'; ?>";
</script>

<!-- ===== Queue RT from Entry helper (compat, now PAIRS) ===== -->
<script>
async function queueRunTicketFromEntry(formEl){
  // Preserve duplicates exactly as submitted
  const pairs = [];
  new FormData(formEl).forEach((v,k)=>{ if(!(v instanceof File)) pairs.push([k, (typeof v==='string')?v:String(v)]); });
  if (!pairs.some(([k])=>k==='client_id')) pairs.push(['client_id', Math.random().toString(36).slice(2) + Date.now().toString(36)]);
  if (!pairs.some(([k])=>k==='ogp_json'))  pairs.push(['ogp_json','1']);

  if (window.OGPOffline && typeof window.OGPOffline.queuePostPairs === 'function') {
    await window.OGPOffline.queuePostPairs('ogp_submit_rt.php', pairs);
  } else if (navigator.serviceWorker && navigator.serviceWorker.controller) {
    navigator.serviceWorker.controller.postMessage({ type:'OUTBOX_ENQUEUE', url:'ogp_submit_rt.php', formPairs: pairs });
  } else {
    // Fallback to localStorage (kept as pairs)
    const k = 'ogp.outbox';
    let arr = [];
    try{ arr = JSON.parse(localStorage.getItem(k) || '[]') || []; }catch(_){}
    arr.push({
      url:'ogp_submit_rt.php',
      method:'POST',
      form: pairs,
      headers:{ 'Accept':'application/json', 'X-OGP-No-Redirect':'1', 'X-Requested-With':'fetch' },
      createdAt: Date.now()
    });
    try{ localStorage.setItem(k, JSON.stringify(arr)); }catch(_){}
  }
}
</script>

<!-- ===== ENTRY OFFLINE-DATA (robust drafts + JSON-first submit & safe redirect) ===== -->
<script>
(function(){
  'use strict';

  /* Polyfill for CSS.escape */
  if (!window.CSS || typeof window.CSS.escape !== 'function') {
    window.CSS = window.CSS || {};
    window.CSS.escape = function(value) {
      return String(value)
        .replace(/[\0-\x1F\x7F]/g, '\uFFFD')
        .replace(/(^-?\d)|[^a-zA-Z0-9_\-]/g, function(ch, lead){
          if (lead) return '\\3' + lead + ' ';
          return '\\' + ch;
        });
    };
  }

  /* Toast */
  (function ensureToastStyle(){
    if (document.getElementById('ogpToastStyle')) return;
    const s = document.createElement('style');
    s.id = 'ogpToastStyle';
    s.textContent = '.ogp-toast{position:fixed;left:50%;transform:translateX(-50%);bottom:16px;background:#111;color:#fff;padding:8px 14px;border-radius:6px;font-size:14px;z-index:2000;display:none}.ogp-toast.show{display:block}';
    document.head.appendChild(s);
  })();
  function ensureToast(){
    let t = document.getElementById('entryToast');
    if (!t){
      t = document.createElement('div');
      t.id = 'entryToast';
      t.className = 'ogp-toast';
      document.body.appendChild(t);
    }
    return t;
  }
  function showToast(msg){
    const t = ensureToast();
    t.textContent = msg;
    t.classList.add('show');
    setTimeout(()=> t.classList.remove('show'), 2000);
  }

  /* Draft storage */
  const ENTRY_DB_NAME    = 'ogp-entry-drafts';
  const ENTRY_DB_VERSION = 1;
  const STORE_DRAFTS     = 'drafts_entry';
  const LS_KEY           = 'ogp.entry.drafts.v1';

  function lsRead(){
    try{ return JSON.parse(localStorage.getItem(LS_KEY) || '{}') || {}; }catch(_){ return {}; }
  }
  function lsWrite(obj){
    try{ localStorage.setItem(LS_KEY, JSON.stringify(obj || {})); }catch(_){}
  }
  function openEntryDB(){
    return new Promise((res)=>{
      if (!('indexedDB' in window)) { res(null); return; }
      let req;
      try { req = indexedDB.open(ENTRY_DB_NAME, ENTRY_DB_VERSION); }
      catch(err){ res(null); return; }

      req.onupgradeneeded = () => {
        const db = req.result;
        if (!db.objectStoreNames.contains(STORE_DRAFTS)){
          const s = db.createObjectStore(STORE_DRAFTS, { keyPath:['LeaseID','GaugeDate'] });
          try{s.createIndex('byLease','LeaseID',{unique:false});}catch(_){}
          try{s.createIndex('byDate','GaugeDate',{unique:false});}catch(_){}
        }
      };
      req.onsuccess = () => res(req.result || null);
      req.onerror   = () => res(null);
    });
  }
  async function idbGetDraft(leaseId, gaugeDate){
    const db = await openEntryDB();
    if (!db){
      const bag = lsRead();
      return bag[`${leaseId}|${gaugeDate}`] || null;
    }
    return new Promise((res)=>{
      try{
        const tx = db.transaction(STORE_DRAFTS, 'readonly');
        const r  = tx.objectStore(STORE_DRAFTS).get([leaseId, gaugeDate]);
        r.onsuccess = ()=> res(r.result || null);
        r.onerror   = ()=> res(null);
      }catch(_){ res(null); }
    });
  }
  async function idbPutDraft(payload){
    const db = await openEntryDB();
    if (!db){
      const bag = lsRead();
      bag[`${payload.LeaseID}|${payload.GaugeDate}`] = payload;
      lsWrite(bag);
      return true;
    }
    return new Promise((res)=>{
      try{
        const tx = db.transaction(STORE_DRAFTS, 'readwrite');
        tx.objectStore(STORE_DRAFTS).put(payload);
        tx.oncomplete = ()=> res(true);
        tx.onerror    = ()=> res(false);
      }catch(_){ res(false); }
    });
  }
  async function idbAllDraftsByLease(leaseId){
    const db = await openEntryDB();
    if (!db){
      const out = [];
      const bag = lsRead();
      for (const k of Object.keys(bag)){
        if (k.startsWith(`${leaseId}|`)) out.push(bag[k]);
      }
      return out;
    }
    return new Promise((res)=>{
      try{
        const tx  = db.transaction(STORE_DRAFTS, 'readonly');
        const idx = tx.objectStore(STORE_DRAFTS).index('byLease');
        const rq  = idx.getAll(leaseId);
        rq.onsuccess = ()=> res(rq.result || []);
        rq.onerror   = ()=> res([]);
      }catch(_){ res([]); }
    });
  }
  async function idbDelDraft(leaseId, gaugeDate){
    const db = await openEntryDB();
    if (!db){
      const bag = lsRead();
      delete bag[`${leaseId}|${gaugeDate}`];
      lsWrite(bag);
      return true;
    }
    return new Promise((res)=>{
      try{
        const tx = db.transaction(STORE_DRAFTS, 'readwrite');
        tx.objectStore(STORE_DRAFTS).delete([leaseId, gaugeDate]);
        tx.oncomplete = ()=> res(true);
        tx.onerror    = ()=> res(false);
      }catch(_){ res(false); }
    });
  }

  function snapshotFormMatrix(form){
    const els = form.querySelectorAll('input[name],textarea[name],select[name]');
    const byName = {};
    els.forEach(el=>{
      const name = el.name;
      if (!name) return;
      if (!byName[name]) byName[name] = [];
      const tag  = el.tagName.toLowerCase();
      const type = (el.type || '').toLowerCase();
      let value = null, checked = null;

      if (tag === 'select' && el.multiple){
        value = Array.from(el.selectedOptions).map(o=>o.value);
      } else if (type === 'checkbox'){
        value   = el.value || 'on';
        checked = !!el.checked;
      } else if (type === 'radio'){
        value   = el.value;
        checked = !!el.checked;
      } else {
        value = el.value;
      }
      byName[name].push({ tag, type, value, checked });
    });
    return { matrix: byName, updatedAt: Date.now() };
  }
  function applyMatrix(matrix){
    if (!matrix) return;
    for (const [name, arr] of Object.entries(matrix)){
      const nodes = document.querySelectorAll(`[name="${CSS.escape(name)}"]`);
      if (!nodes.length) continue;
      arr.forEach((entry, idx)=>{
        const el = nodes[idx];
        if (!el) return;
        const tag  = (entry.tag  || '').toLowerCase();
        const type = (entry.type || '').toLowerCase();
        if (tag === 'select' && el.multiple && Array.isArray(entry.value)){
          for (const opt of el.options){ opt.selected = entry.value.includes(opt.value); }
        } else if (type === 'checkbox'){
          el.checked = !!entry.checked;
        } else if (type === 'radio'){
          el.checked = !!entry.checked;
        } else {
          if (entry.value != null) el.value = entry.value;
        }
      });
    }
    if (typeof window.ShowOverride === 'function') window.ShowOverride();
  }

  const params    = new URLSearchParams(location.search);
  const LeaseID   = params.get('LeaseID')   || '';
  const GaugeDate = params.get('GaugeDate') || '';

  function redirectFor(src, leaseId, gdate, fdate, tdate){
    const enc = encodeURIComponent;
    switch (src) {
      case 'O24':   return `ogp_Current.php?24=Y&GaugeDate=${enc(gdate)}`;
      case 'O':     return `ogp_Current.php?GaugeDate=${enc(gdate)}`;
      case 'P24':   return `ogp_Current.php?24=Y&GaugeDate=${enc(gdate)}`;
      case 'P':     return `ogp_Current.php?GaugeDate=${enc(gdate)}`;
      case 'GD':    return `ogp_Reports.php?Rpt=D&LeaseID=${enc(leaseId)}&From=${enc(fdate)}&Thru=${enc(tdate)}`;
      case 'GT':    return `ogp_Reports.php?Rpt=T&LeaseID=${enc(leaseId)}&From=${enc(fdate)}&Thru=${enc(tdate)}`;
      case 'PRR':   return `ogp_Reports.php?Rpt=P&LeaseID=${enc(leaseId)}&From=${enc(fdate)}&Thru=${enc(tdate)}`;
      case 'PRR24': return `ogp_Reports.php?Rpt=P&24=Y&LeaseID=${enc(leaseId)}&From=${enc(fdate)}&Thru=${enc(tdate)}`;
      case 'WT':    return `ogp_Reports.php?Rpt=W&LeaseID=${enc(leaseId)}&From=${enc(fdate)}&Thru=${enc(tdate)}`;
      case 'RT':    return `ogp_Reports.php?Rpt=R&LeaseID=${enc(leaseId)}&From=${enc(fdate)}&Thru=${enc(tdate)}`;
      case 'WD':    return `ogp_WellsDown.php?Thru=${enc(tdate)}`;
      case 'ART':   return `ogp_RT.php?LeaseID=${enc(leaseId)}&GaugeDate=${enc(gdate)}`;
      case 'AWT':   return `ogp_WT.php?LeaseID=${enc(leaseId)}&GaugeDate=${enc(gdate)}`;
      default:      return `ogp_Pumper.php?GaugeDate=${enc(gdate)}&StartLease=${enc(leaseId)}`;
    }
  }
  function computeRedirectUrlFromForm(form){
    const src     = (form.elements['src']?.value || '').toString();
    const leaseId = form.elements['lid']?.value || LeaseID || '';
    const gdate   = form.elements['gdate']?.value || form.elements['gaugedate']?.value || GaugeDate || '';
    const fdate   = form.elements['fdate']?.value || gdate;
    const tdate   = form.elements['tdate']?.value || fdate;
    return redirectFor(src, leaseId, gdate, fdate, tdate);
  }

  async function isHtmlCached(url){
    try{
      const req = new Request(url, { method:'GET', credentials:'include' });
      const res = await caches.match(req);
      if (!res) return false;
      const ct = (res.headers.get('content-type') || '').toLowerCase();
      return ct.includes('text/html');
    }catch(_){ return false; }
  }
  async function warmUrlIfOnline(url){
    try{
      if (!navigator.onLine) return;
      const req = new Request(url, { method:'GET', credentials:'include', cache:'reload' });
      const res = await fetch(req);
      if (res && res.ok && ((res.headers.get('content-type')||'').toLowerCase().includes('text/html'))){
        const cache = await caches.open('ogp-dyn-v13');
        try{ await cache.put(req, res.clone()); }catch(_){}
      }
    }catch(_){}
  }

  async function hydrateFromDraftsByLease(){
    const exact = await idbGetDraft(String(LeaseID), String(GaugeDate));
    if (exact && exact.matrix){ applyMatrix(exact.matrix); return true; }
    const drafts = await idbAllDraftsByLease(String(LeaseID));
    if (!Array.isArray(drafts) || !drafts.length) return false;
    drafts.sort((a,b)=> Number(b.updatedAt||0) - Number(a.updatedAt||0));
    const pick = drafts.find(d => d && d.matrix);
    if (pick && pick.matrix){ applyMatrix(pick.matrix); return true; }
    return false;
  }
  function scheduleSave(form){
    let t = null;
    const doSave = async ()=>{
      const snap = snapshotFormMatrix(form);
      const payload = { LeaseID:String(LeaseID), GaugeDate:String(GaugeDate), ...snap };
      await idbPutDraft(payload);
    };
    return ()=>{
      if (t) clearTimeout(t);
      t = setTimeout(doSave, 150);
    };
  }

  // === Pairs helpers (preserve duplicate keys exactly) ===
  function fdToPairs(fd){
    const pairs = [];
    fd.forEach((v,k)=>{ if(!(v instanceof File)) pairs.push([k, (typeof v === 'string') ? v : String(v)]); });
    if (!pairs.some(([k])=>k==='client_id')) pairs.push(['client_id', Math.random().toString(36).slice(2) + Date.now().toString(36)]);
    if (!pairs.some(([k])=>k==='ogp_json'))  pairs.push(['ogp_json','1']);
    return pairs;
  }
  async function enqueueSubmitEntryPairs(pairs){
    if (window.OGPOffline?.queuePostPairs){
      await window.OGPOffline.queuePostPairs('ogp_submit_entry.php', pairs);
    } else if (navigator.serviceWorker && navigator.serviceWorker.controller){
      navigator.serviceWorker.controller.postMessage({
        type:'OUTBOX_ENQUEUE',
        url:'ogp_submit_entry.php',
        formPairs: pairs,
        createdAt: Date.now()
      });
    } else {
      const k = 'ogp.outbox';
      let arr = [];
      try{ arr = JSON.parse(localStorage.getItem(k) || '[]') || []; }catch(_){}
      arr.push({
        url:'ogp_submit_entry.php',
        method:'POST',
        form: pairs, // keep as pairs
        headers:{ 'Accept':'application/json', 'X-OGP-No-Redirect':'1', 'X-Requested-With':'fetch' },
        createdAt: Date.now()
      });
      try{ localStorage.setItem(k, JSON.stringify(arr)); }catch(_){}
    }
  }

  async function wire(){
    const form =
      document.getElementById('EntrySaveForm')
      || document.querySelector('form#EntrySaveForm')
      || document.querySelector('form[action*="ogp_submit_entry"]')
      || document.querySelector('form[action*="ogp_UpdateEntry"]')
      || document.querySelector('form');
    if (!form) return;
    if (form.dataset.offlineWired === '1') return;
    form.dataset.offlineWired = '1';

    await hydrateFromDraftsByLease();
    warmUrlIfOnline(computeRedirectUrlFromForm(form));

    const debounced = scheduleSave(form);
    form.addEventListener('input',  debounced);
    form.addEventListener('change', debounced);

    form.addEventListener('submit', async (e)=>{
      e.preventDefault();
      e.stopPropagation();
      e.stopImmediatePropagation();

      const fd            = new FormData(form);
      const pairs         = fdToPairs(fd);
      const redirectAfter = computeRedirectUrlFromForm(form);
      const submitBtn     = form.querySelector('[type="submit"]');
      const btnLabel      = submitBtn ? submitBtn.textContent : '';

      if (submitBtn){ submitBtn.disabled = true; submitBtn.textContent = 'Saving…'; }

      const action = (form.getAttribute('action') || 'ogp_submit_entry.php').replace(/^\.\//, '');

      if (navigator.onLine !== false){
        try{
          // Online → POST true FormData to server so PHP arrays are reconstructed natively
          const resp = await fetch(action, {
            method:'POST',
            body: fd,
            credentials:'include',
            headers: { 'Accept':'application/json', 'X-OGP-No-Redirect':'1', 'X-Requested-With':'fetch' }
          });
          if (resp.ok){
            let j = null;
            try{ j = await resp.json(); }catch(_){}
            if (j && (j.ok === true || j.success === 'yes') && j.redirect){
              await idbDelDraft(String(LeaseID), String(GaugeDate));
              location.replace(j.redirect);
              return;
            }
            location.replace(redirectAfter);
            return;
          }
          // Server unhappy → queue pairs to outbox
          await enqueueSubmitEntryPairs(pairs);
          try{ localStorage.setItem('ogp.lastRedirectAfterSubmitEntry', redirectAfter); }catch(_){}
          if (await isHtmlCached(redirectAfter)) location.replace(redirectAfter);
          else showToast('Saved offline (server error). Redirect not cached; staying here.');
        } catch (_){
          // Network error → queue pairs
          await enqueueSubmitEntryPairs(pairs);
          try{ localStorage.setItem('ogp.lastRedirectAfterSubmitEntry', redirectAfter); }catch(_){}
          if (await isHtmlCached(redirectAfter)) location.replace(redirectAfter);
          else showToast('Saved offline. Redirect not cached; staying here.');
        } finally {
          if (submitBtn){ submitBtn.disabled = false; submitBtn.textContent = btnLabel; }
        }
        return;
      }

      // Offline → queue pairs
      try{
        await enqueueSubmitEntryPairs(pairs);
        try{ localStorage.setItem('ogp.lastRedirectAfterSubmitEntry', redirectAfter); }catch(_){}
        if (await isHtmlCached(redirectAfter)) location.replace(redirectAfter);
        else showToast('Saved offline. Redirect page not cached; staying here.');
      } catch (_){
        showToast('Saved offline (fallback).');
      } finally {
        if (submitBtn){ submitBtn.disabled = false; submitBtn.textContent = btnLabel; }
      }
    });

    window.addEventListener('ogp:outbox-updated', async (ev)=>{
      const d = ev.detail || {};
      if (d.type !== 'OUTBOX_TASK_RESULT') return;
      const t = d.task || {};
      if (!t || !/ogp_submit_entry\.php$/i.test(String(t.url || ''))) return;

      const p = {};
      (t.form || []).forEach(([k,v])=> p[k]=v); // form is pairs

      const lid  = String(p.lid || p.LeaseID || '');
      const gdate= String(p.gdate || p.gaugedate || '');

      const ok = d.responseJSON && (d.responseJSON.ok === true || d.responseJSON.success === 'yes');
      if (ok && lid === String(LeaseID) && gdate === String(GaugeDate)){
        await idbDelDraft(String(LeaseID), String(GaugeDate));
        const r = d.responseJSON.redirect || localStorage.getItem('ogp.lastRedirectAfterSubmitEntry');
        if (r){
          try{ localStorage.removeItem('ogp.lastRedirectAfterSubmitEntry'); }catch(_){}
          location.replace(r);
        }
      }
    });

    window.addEventListener('online', ()=>{
      const trigger = ()=>navigator.serviceWorker?.controller?.postMessage({type:'FLUSH_OUTBOX'});
      try{
        const r = localStorage.getItem('ogp.lastRedirectAfterSubmitEntry');
        if (r){
          localStorage.removeItem('ogp.lastRedirectAfterSubmitEntry');
          location.replace(r);
          return; // redirect will navigate away
        }
      }catch(_){}
      if (navigator.serviceWorker?.controller) {
        setTimeout(trigger, 250);
      } else if (navigator.serviceWorker?.ready) {
        navigator.serviceWorker.ready.then(()=> setTimeout(trigger, 250));
      }
    });
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', wire);
  else wire();
})();
</script>

<!-- === Warm this page into the same dynamic cache as SW (v13) === -->
<script>
(async function warmThisPage(){
  try{
    if (!navigator.onLine) return;
    const req = new Request(location.href, { method:'GET', credentials:'include', cache:'reload' });
    const res = await fetch(req);
    if (res && res.ok){
      const c = await caches.open('ogp-dyn-v13');
      await c.put(req, res.clone());
      if (navigator.serviceWorker && navigator.serviceWorker.controller){
        navigator.serviceWorker.controller.postMessage({
          type:'PAGE_WARMED',
          url: location.href,
          via: 'network-first'
        });
      }
    }
  }catch(_){}
})();
</script>

<!-- ===== ENTRY TABLES: augment inline tables from offline drafts/outbox (NO pending panels) ===== -->
<script>
(function(){
  'use strict';

  const LeaseID   = "<?php echo addslashes($LeaseID); ?>";
  const GaugeDate = "<?php echo addslashes($GaugeDate); ?>";
  const showWaterTanks = <?php echo ($ShowWaterTanks == 'Y') ? 'true' : 'false'; ?>;

  // CSS.escape polyfill (local scope)
  if (!window.CSS || typeof window.CSS.escape !== 'function') {
    window.CSS = window.CSS || {};
    window.CSS.escape = function(value) {
      return String(value)
        .replace(/[\0-\x1F\x7F]/g, '\uFFFD')
        .replace(/(^-?\d)|[^a-zA-Z0-9_\-]/g, function(ch, lead){
          if (lead) return '\\3' + lead + ' ';
          return '\\' + ch;
        });
    };
  }

  function esc(s){
    return String(s).replace(/[&<>"']/g, function(c){
      return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];
    });
  }

  function hideEmptyFor(tableId){
    if (tableId === 'runTicketsTable'){
      const e = document.getElementById('runTicketsEmpty'); if (e) e.style.display = 'none';
    } else if (tableId === 'waterTicketsTable'){
      const e = document.getElementById('waterTicketsEmpty'); if (e) e.style.display = 'none';
    }
  }

  function rowExists(tableId, ticket){
    if (!ticket) return false;
    const sel = `#${CSS.escape(tableId)} tr[data-queued="1"][data-ticket="${CSS.escape(ticket)}"]`;
    return !!document.querySelector(sel);
  }

  function appendRow(tableId, htmlCells, ticket){
    const t = document.getElementById(tableId);
    if (!t) return;
    if (ticket && rowExists(tableId, ticket)) return; // dedupe

    const tb = t.tBodies && t.tBodies[0] ? t.tBodies[0] : t;
    const tr = document.createElement('tr');
    tr.style.textAlign = 'right';
    tr.setAttribute('data-queued','1');
    if (ticket) tr.setAttribute('data-ticket', String(ticket));
    tr.innerHTML = htmlCells;
    tb.appendChild(tr);

    hideEmptyFor(tableId);
  }

  function rtRowCells(p){
    const ticket  = p.comments || p.ticket || '(no #)';
    const time    = p.gaugetime || p.time || '';
    const tank    = p.tankid || '';
    const product = (String(p.tickettype||'S').toUpperCase()==='B') ? 'BS&W' : 'Sell Oil';

    const href = 'ogp_RT.php'
               + '?LeaseID='   + encodeURIComponent(LeaseID)
               + '&GaugeDate=' + encodeURIComponent(GaugeDate)
               + '&Ticket='    + encodeURIComponent(ticket);

    return ''
      + '<td width="10%" style="text-align:left">' + esc(product) + '</td>'
      + '<td width="10%" style="text-align:left">' + esc(time) + '</td>'
      + '<td width="10%" style="text-align:center">' + esc(tank) + '</td>'
      + '<td colspan="5" style="text-align:center; background-color:#fff3cd">'
      +   '<a href="'+href+'">Edit Run Ticket ' + esc(ticket) + ' (queued)</a>'
      + '</td>';
  }

  function wtRowCells(p){
    const ticket = p.comments || p.ticket || '(no #)';
    const time   = p.gaugetime || p.time || '';
    const tank   = p.tankid || '';

    const href = 'ogp_WT.php'
               + '?LeaseID='   + encodeURIComponent(LeaseID)
               + '&GaugeDate=' + encodeURIComponent(GaugeDate)
               + '&Ticket='    + encodeURIComponent(ticket);

    return ''
      + '<td width="10%" style="text-align:left">Water</td>'
      + '<td width="10%" style="text-align:left">' + esc(time) + '</td>'
      + (showWaterTanks
          ? '<td width="10%" style="text-align:center">' + esc(tank) + '</td>'
          : '<td width="10%"></td>')
      + '<td colspan="5" style="text-align:center; background-color:#fff3cd">'
      +   '<a href="'+href+'">Edit Water Ticket ' + esc(ticket) + ' (queued)</a>'
      + '</td>';
  }

  // ---- Offline sources -------------------------------------------------------
  async function fetchJSON(url){
    try{
      const r = await fetch(url, { cache:'no-store', credentials:'include' });
      if (!r.ok) return null;
      return await r.json().catch(()=>null);
    }catch(_){ return null; }
  }

  async function getFromSWDrafts(){
    const u = new URL('/__sw/drafts', location.origin);
    u.searchParams.set('LeaseID', String(LeaseID));
    u.searchParams.set('GaugeDate', String(GaugeDate));
    const j = await fetchJSON(u.toString());
    return (j && Array.isArray(j.items)) ? j.items : [];
  }

  async function getFromSWOutbox(){
    const u = new URL('/__sw/outbox', location.origin);
    u.searchParams.set('LeaseID', String(LeaseID));
    u.searchParams.set('GaugeDate', String(GaugeDate));
    const j = await fetchJSON(u.toString());
    return (j && Array.isArray(j.items)) ? j.items : [];
  }

  async function getFromLocalOutbox(){
    try{
      const raw = localStorage.getItem('ogp.outbox') || '[]';
      const arr = JSON.parse(raw);
      return Array.isArray(arr) ? arr : [];
    }catch(_){ return []; }
  }

  function ticketFromPayload(p){
    return String(p.comments || p.ticket || '').trim();
  }

  async function getFromWTDraftsMap(){
    const u = new URL('/__sw/wt_drafts', location.origin);
    u.searchParams.set('LeaseID', String(LeaseID));
    u.searchParams.set('GaugeDate', String(GaugeDate));
    const j = await fetchJSON(u.toString());
    return (j && Array.isArray(j.items)) ? j.items : [];
  }

  function normalizeTaskToPayloads(items){
    const rt = [], wt = [];
    (items || []).forEach(it=>{
      const url = String(it.url || '');
      const payload = it.payload || (()=>{
        const kv = {}; (it.form || []).forEach(([k,v])=>{ kv[k]=v; });
        return Object.keys(kv).length ? kv : null;
      })() || {};

      if (/ogp_submit_rt\.php$/i.test(url)) rt.push(payload);
      else if (/ogp_submit_wt\.php$/i.test(url)) wt.push(payload);
      else if (String(it.kind||'').toLowerCase()==='rt') rt.push(payload);
      else if (String(it.kind||'').toLowerCase()==='wt') wt.push(payload);
    });
    return { rt, wt };
  }

  function normalizeWTDrafts(items){
    const wt = [];
    (items||[]).forEach(row=>{
      const p = row.payload || {};
      if (!p.ticket && row.ticket) p.ticket = row.ticket;
      if (!p.gaugetime && row.gaugetime) p.gaugetime = row.gaugetime;
      if (!p.tankid && row.tankid) p.tankid = row.tankid;
      wt.push(p);
    });
    return wt;
  }

  async function populateInlineTables(){
    const [drafts, outbox, localOut, wtMap] = await Promise.all([
      getFromSWDrafts(),
      getFromSWOutbox(),
      getFromLocalOutbox(),
      getFromWTDraftsMap()
    ]);

    // Merge & normalize
    const a = normalizeTaskToPayloads(drafts);
    const b = normalizeTaskToPayloads(outbox);
    const c = normalizeTaskToPayloads(localOut);
    const wtExtra = normalizeWTDrafts(wtMap);

    // Use sets to dedupe by ticket id
    const seenRT = new Set();
    const seenWT = new Set();

    function addRT(p){
      const t = ticketFromPayload(p);
      if (t && seenRT.has(t)) return;
      appendRow('runTicketsTable', rtRowCells(p), t);
      if (t) seenRT.add(t);
    }
    function addWT(p){
      const t = ticketFromPayload(p);
      if (t && seenWT.has(t)) return;
      appendRow('waterTicketsTable', wtRowCells(p), t);
      if (t) seenWT.add(t);
    }

    // Apply in priority order: SW drafts -> SW outbox -> local outbox
    [...a.rt, ...b.rt, ...c.rt].forEach(addRT);
    [...a.wt, ...b.wt, ...c.wt].forEach(addWT);

    // Ensure wt_map is included (independent of drafts/outbox)
    wtExtra.forEach(addWT);
  }

  // Remove inline queued row when SW reports success
  function handleTaskResult(d){
    const t = d.task || {};
    const url = String(t.url || '');
    const kv = {};
    (t.form || []).forEach(([k,v])=> { kv[k]=v; });
    Object.assign(kv, t.payload || {});
    const ticket = ticketFromPayload(kv);
    const ok = d.responseJSON && (d.responseJSON.ok === true || d.responseJSON.success === 'yes');
    if (!ok || !ticket) return;

    if (/ogp_submit_rt\.php$/i.test(url)){
      document.querySelectorAll(`#runTicketsTable tr[data-queued="1"][data-ticket="${CSS.escape(ticket)}"]`).forEach(n=> n.remove());
    } else if (/ogp_submit_wt\.php$/i.test(url)){
      document.querySelectorAll(`#waterTicketsTable tr[data-queued="1"][data-ticket="${CSS.escape(ticket)}"]`).forEach(n=> n.remove());
    }
  }

  if (navigator.serviceWorker){
    navigator.serviceWorker.addEventListener('message', function(ev){
      const d = ev.data || {};
      if (d.type === 'OUTBOX_TASK_RESULT') handleTaskResult(d);
    });
  }

  addEventListener('online', function(){
    const send = ()=> navigator.serviceWorker?.controller?.postMessage({type:'FLUSH_OUTBOX'});
    if (navigator.serviceWorker?.controller) {
      setTimeout(send, 250);
    } else if (navigator.serviceWorker?.ready) {
      navigator.serviceWorker.ready.then(()=> setTimeout(send, 250));
    }
  });

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', populateInlineTables);
  } else {
    populateInlineTables();
  }
})();
</script>
