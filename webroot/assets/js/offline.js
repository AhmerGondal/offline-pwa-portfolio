offline.js 
/* assets/js/offline.js — v13
   - Registers /sw.js
   - queuePost() buffers until SW controls the page (localStorage buffer)
   - Relays SW events → CustomEvents
   - On online or controller ready, requests FLUSH_OUTBOX and CLEAN_OLD_CACHES
   - Exposes small helper API on window.OGPOffline to integrate with Entry/RT pages
*/
(function(){
  'use strict';

  /* =========================
   *  Service worker register
   * ========================= */
  if ('serviceWorker' in navigator) {
    // Best-effort register; scope at root so /__sw/drafts and page warm work
    navigator.serviceWorker.register('/sw.js', { scope:'/' }).catch(()=>{});
  }

  /* =========================
   *  Controller readiness
   * ========================= */
  function whenControllerReady(timeoutMs=4000, intervalMs=50){
    return new Promise((resolve)=>{
      if (navigator.serviceWorker && navigator.serviceWorker.controller) return resolve(navigator.serviceWorker.controller);
      const t0 = Date.now();
      const iv = setInterval(()=>{
        if (navigator.serviceWorker && navigator.serviceWorker.controller){
          clearInterval(iv);
          resolve(navigator.serviceWorker.controller);
        } else if (Date.now()-t0 > timeoutMs){
          clearInterval(iv);
          resolve(null);
        }
      }, intervalMs);
    });
  }

  /* =========================
   *  Local buffer for tasks
   *  (used if SW isn't controller yet)
   * ========================= */
  const BUFFER_KEY = 'ogp.outbox.buffer';
  function readBuffer(){
    try { return JSON.parse(localStorage.getItem(BUFFER_KEY)||'[]') || []; }
    catch(_) { return []; }
  }
  function writeBuffer(arr){
    try { localStorage.setItem(BUFFER_KEY, JSON.stringify(arr||[])); } catch(_){}
  }

  async function flushBufferToSW(){
    const ctrl = await whenControllerReady(3000);
    if (!ctrl) return;
    const buf = readBuffer();
    if (!Array.isArray(buf) || !buf.length) {
      // Still ask the SW to clean caches in case versions drifted
      try { ctrl.postMessage({ type:'CLEAN_OLD_CACHES' }); } catch(_){}
      return;
    }
    for (const item of buf){
      try{
        const payload = item && item.payload ? item.payload : {};
        ctrl.postMessage({ type:'OUTBOX_ENQUEUE', url: item.url, payload, createdAt: item.createdAt || Date.now() });
      }catch(_){}
    }
    writeBuffer([]);
    try { ctrl.postMessage({ type:'CLEAN_OLD_CACHES' }); } catch(_){}
  }

  // Re-attempt flush when the active controller changes or network returns
  window.addEventListener('controllerchange', flushBufferToSW);
  window.addEventListener('online', flushBufferToSW);

  /* =========================
   *  Public API namespace
   * ========================= */
  window.OGP = window.OGP || {};
  window.OGPOffline = window.OGPOffline || {};

  /**
   * Enqueue a POST to the SW outbox.
   * Falls back to buffering locally if SW isn't controller yet.
   */
  window.OGPOffline.queuePost = async function(url, payload){
    const ctrl = await whenControllerReady();
    if (ctrl){
      try {
        ctrl.postMessage({ type:'OUTBOX_ENQUEUE', url, payload, createdAt: Date.now() });
        return true;
      } catch {
        // fall through to buffer
      }
    }
    // Buffer until SW controls the page (works fully offline)
    try{
      const buf = readBuffer();
      buf.push({ url, payload, createdAt: Date.now() });
      writeBuffer(buf);
      return true;
    }catch{
      // Last-resort: attempt direct fetch (may fail offline; avoid throwing)
      try{
        const body = new URLSearchParams();
        Object.keys(payload||{}).forEach(k=>body.append(k, String(payload[k])));
        await fetch(url, { method:'POST', body, credentials:'include' });
      }catch{}
      return false;
    }
  };

  /* Optional: Image "queue" placeholders (UI can re-drive later) */
  const _imgQueue = [];
  window.OGPOffline.queueImageUploads = async function(files, meta){
    try{
      const list = Array.from(files||[]);
      for (const f of list) _imgQueue.push({ fileName:f.name, size:f.size, type:f.type, meta:meta||{} });
      return true;
    }catch{ return false; }
  };
  window.OGPOffline.flushImageQueue = function(){ /* UI can drain later */ };
  window.OGPOffline.updateStatusUI  = function(){ /* hook for badge/counter updates */ };

  // Expose controller wait + simple message helper for advanced pages (optional)
  window.OGPOffline.whenControllerReady = whenControllerReady;
  window.OGPOffline.postToSW = async function(msg){
    const ctrl = await whenControllerReady();
    if (ctrl) try { ctrl.postMessage(msg); } catch(_){}
  };

  /* =========================
   *  Ask SW for outbox count
   *  (useful to show a badge)
   * ========================= */
  async function askOutboxCount(){
    const ctrl = await whenControllerReady();
    if (!ctrl) return;
    const id = 'req-'+Math.random().toString(36).slice(2);
    try { ctrl.postMessage({ type:'OUTBOX_COUNT', id }); } catch(_){}
    // Also nudge cleanup to ensure only current caches are alive
    try { ctrl.postMessage({ type:'CLEAN_OLD_CACHES' }); } catch(_){}
  }

  /* =========================
   *  Relay SW → CustomEvents
   * ========================= */
  if (navigator.serviceWorker) {
    navigator.serviceWorker.addEventListener('message', (ev)=>{
      const d = ev.data || {};
      if (d && d.type === 'OUTBOX_COUNT_RESULT') {
        const e = new CustomEvent('ogp:outbox-count', { detail: { count: d.count } });
        window.dispatchEvent(e);
      }
      if (d && (d.type === 'OUTBOX_FLUSHED' || d.type === 'OUTBOX_TASK_RESULT')) {
        const e = new CustomEvent('ogp:outbox-updated', { detail: d });
        window.dispatchEvent(e);
      }
    });
  }

  /* =========================
   *  Auto-flush on connectivity
   * ========================= */
  window.addEventListener('online', async ()=>{
    const ctrl = await whenControllerReady();
    if (ctrl) {
      try { ctrl.postMessage({ type:'FLUSH_OUTBOX' }); } catch(_){}
      try { ctrl.postMessage({ type:'CLEAN_OLD_CACHES' }); } catch(_){}
    }
  });

  /* =========================
   *  Initial kick
   * ========================= */
  if (document.readyState === 'loading'){
    document.addEventListener('DOMContentLoaded', ()=>{ flushBufferToSW().then(askOutboxCount); });
  } else {
    flushBufferToSW().then(askOutboxCount);
  }
})();

