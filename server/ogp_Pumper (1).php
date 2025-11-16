<?php 
    // --- Preserve original top-of-file behavior/vars ---
    $activeitem = "E";
    // Keep original roles (includes T) so the UI shows Transfer when applicable
    $authorized = "P,A,O,T";
    include("ogp_Header.php");

    // --- Light-weight compatibility defaults to avoid PHP notices (no behavior change) ---
    if (session_status() === PHP_SESSION_NONE) session_start();
    if (!isset($mydate1)) { $mydate1 = time(); }
    if (!isset($ShowWaterTanks)) { $ShowWaterTanks = 'Y'; }
    if (!isset($use24)) { $use24 = 'N'; }
    if (!isset($GaugeImportFile)) { $GaugeImportFile = 'N'; }
    if (!isset($subdomain)) { $subdomain = $_SESSION['subdomain'] ?? ''; }

    // --- Feature flags from session (instantiated in functions/ogp_config.php) ---
    $hasOgFiles = !empty($_SESSION['hasOgFiles']); // controls Lease File Explorer UI

    // --- Offline gating identical to your new build ---
    $ogp_user = $_SESSION['ogp_user'] ?? '';
    $user     = isset($user) && $user ? $user : $ogp_user;
    $allowOffline = !empty($_SESSION['perm.ogpumper.offline']); // gate for offline warm
    $todayIso = (new DateTime('now', new DateTimeZone('America/Chicago')))->format('Y-m-d');

    // TT available in doc/src; UI visibility will be controlled client-side by connectivity
    $includeTTWarm = in_array($subdomain, ['doc','src'], true);

    // Company name EXACT as stored in session (no slug trimming) for Explorer breadcrumb & S3 prefix
    $companyNameExact = isset($_SESSION['companyName']) && $_SESSION['companyName'] !== '' 
        ? (string)$_SESSION['companyName'] 
        : (function () {
            $host = $_SERVER['HTTP_HOST'] ?? '';
            $base = preg_replace('/^www\./i', '', $host);
            $parts = explode('.', $base);
            return $parts[0] !== '' ? $parts[0] : 'Default';
        })();
?>

<div class="container" style="margin-top: 5px">

    <?php if (isset($_GET['result'])) {
        $rslt = (int)$_GET['result'];
        if ($rslt == 1) {
            echo '<div class="alert alert-danger" role="alert" id="alertNotify">';
            echo '<p style="text-align: center">';
            echo 'Invalid Gauge Date.  '.date('m/d/Y',$mydate1).' is in the future.';
            echo '</p>';
            echo '</div>';
        } else if ($rslt == 2) {
            echo '<div class="alert alert-danger" role="alert" id="alertNotify">';
            echo '<p style="text-align: center">';
            echo 'An error occurred when submitting '.date('m/d/Y',$mydate1).' gauge entry for Lease '.$_GET['StartLease'].'. Please check gauge data and contact support if you continue to encounter this issue. ';
            echo '</p>';
            echo '</div>';
        } else if ($rslt == 3) {
            echo '<div class="alert alert-danger" role="alert" id="alertNotify">';
            echo '<p style="text-align: center">';
            echo 'Lease not selected.';
            echo '</p>';
            echo '</div>';
        } else if ($rslt == 4) {
            echo '<div class="alert alert-danger" role="alert" id="alertNotify">';
            echo '<p style="text-align: center">';
            echo 'Gauge Date not selected.';
            echo '</p>';
            echo '</div>';
        }
    } ?>

    <div class="well">
        <div class="row" style="display:flex;align-items:center">
            <div class="col-xs-10" style="display:flex;align-items:center;gap:10px">
                <h4 style="text-transform: capitalize; margin:0">Welcome <?php echo htmlspecialchars($user ?: '', ENT_QUOTES, 'UTF-8'); ?></h4>

                <!-- Explorer trigger (little file folder) -->
                <?php if ($hasOgFiles) { ?>
                <button id="btnExplorerOpen" type="button" class="btn btn-default btn-sm" title="Open Lease Files" style="margin-left:8px">
                    <i class="fa fa-folder-open"></i> Lease Files
                </button>
                <?php } ?>

                <?php
                if (!empty($message)) {
                    echo '<p style="margin:0 0 0 12px">'.$message.'</p>';
                }

                $ogp_userautoadvance = 'C';
                if (isset($_SESSION['ogp_userautoadvance'])) {
                    $ogp_userautoadvance = $_SESSION['ogp_userautoadvance'];
                }
                ?>
            </div>
<?php if ((isset($_SESSION['ogp_role']) && ($_SESSION['ogp_role']=='P')) && ($subdomain=='schlachter')) { ?>
            <div class="col-xs-2" style="text-align:right">
                <a href="ogp_Time.php"><i class="fa fa-clock-o fa-3x" aria-hidden="true"></i></a>
            </div>
<?php } ?>
       </div>
    </div>

    <!-- Original form & transition logic preserved -->
    <form class="form" action="ogp_submit_pumper.php" method="POST" id="EntryForm" name="EntryForm">
        <div class="form-group has-feedback">
            <label for="gaugedate">Gauge Date</label>
            <input type="text" id="gaugedate" name="gaugedate" style="font-size: 120%" value="<?php echo date('m/d/Y',$mydate1); ?>" class="form-control" data-provide="datepicker">
            <span class="icon icon-calendar form-control-feedback"></span>
        </div>

        <div class="form-group">
            <label for="lease">Lease/Well</label>
            <select class="form-control" id="lease" name="lease" data-provide="select" style="font-size: 120%; height: auto">
<?php   // --- Original lease pull + auto-advance logic preserved verbatim ---
        $LastLeaseValue = '';
        do { ?>
                <option value="<?php echo $row_getLeasesForPumper['LeaseID']?>"
                <?php
                    if (isset($_GET['StartLease'])) {
                        if (($ogp_userautoadvance=='A') or (($ogp_userautoadvance=='C') and (date('m/d/Y',$mydate1)==date('m/d/Y')))) {
                            if ($LastLeaseValue==$_GET['StartLease']) {
                                echo 'selected="selected"';
                            } else {
                                echo '';
                            }
                        } else {
                            if ($row_getLeasesForPumper['LeaseID']==$_GET['StartLease']) {
                                echo 'selected="selected"';
                            } else {
                                echo '';
                            }
                        }
                    } else {
                        if ($LastLeaseValue=='') { echo 'selected="selected"'; }
                    }
                ?>>
                    <?php echo $row_getLeasesForPumper['LeaseName']?>
                </option>
<?php
            $LastLeaseValue = $row_getLeasesForPumper['LeaseID'];
        } while ($row_getLeasesForPumper = mysqli_fetch_assoc($getLeasesForPumper));
        $rows = mysqli_num_rows($getLeasesForPumper);
        if($rows > 0) {
            mysqli_data_seek($getLeasesForPumper, 0);
            $row_getLeasesForPumper = mysqli_fetch_assoc($getLeasesForPumper);
        } ?>
            </select>
        </div>

        <!-- Keep D, R, and W on the SAME row; TT gets its OWN row (prevents W from bumping into TT row) -->
        <div class="form-group row" style="font-size: 115%; padding-top: 15px; padding-left: 10px">
<?php
    $ogpRole = 'P';
    if (isset($_SESSION['ogp_role'])) {
        $ogpRole = $_SESSION['ogp_role'];
    }

    if ($ShowWaterTanks=='Y') { ?>
            <div class="form-check-inline col-xs-3" style="padding: 0px; text-align: center">
                <label class="form-check-label active" style="padding: 0">
                    <input type="radio" class="form-check-input optradio" name="optradio" value="D" <?php if ($ogpRole=='T') { echo 'disabled'; } else { echo 'checked'; } ?>> Daily Gauges</label>
            </div>
            <div class="form-check-inline col-xs-4" style="padding: 0; text-align: center">
                <label class="form-check-label" style="padding: 0">
                    <input type="radio" class="form-check-input optradio" name="optradio" value="R" <?php if ($ogpRole=='T') { echo 'checked'; } ?>> Add Run Ticket</label>
            </div>
            <!-- WT stays on this SAME row so it never bumps down -->
            <div class="form-check-inline col-xs-4" style="padding: 0; text-align: center">
                <label class="form-check-label" style="padding: 0">
                    <input type="radio" class="form-check-input optradio" name="optradio" value="W"> Add Water Tank Ticket</label>
            </div>
<?php } else { ?>
            <div class="form-check-inline col-xs-3" style="padding: 0px; text-align: center">
                <label class="form-check-label active" style="padding: 0">
                    <input type="radio" class="form-check-input optradio" name="optradio" value="D"  <?php if ($ogpRole=='T') { echo 'disabled'; } else { echo 'checked'; } ?>> Daily Gauges</label>
            </div>
            <div class="form-check-inline col-xs-4" style="padding: 0; text-align: center">
                <label class="form-check-label" style="padding: 0">
                    <input type="radio" class="form-check-input optradio" name="optradio" value="R" <?php if ($ogpRole=='T') { echo 'checked'; } ?>> Add Run Ticket</label>
            </div>
            <!-- WT stays on this SAME row so it never bumps down -->
            <div class="form-check-inline col-xs-4" style="padding: 0; text-align: center">
                <label class="form-check-label" style="padding: 0">
                    <input type="radio" class="form-check-input optradio" name="optradio" value="W"> Add Water Ticket</label>
            </div>
<?php } ?>
        </div>

<?php if ($includeTTWarm) { ?>
        <!-- TT gets its OWN dedicated row that we can hide on offline -->
        <div class="form-group row tt-row" style="font-size: 115%; padding-top: 15px; padding-left: 10px">
            <div class="form-check-inline col-xs-4" style="padding: 0; text-align: center">
                <label class="form-check-label" style="padding: 0">
                    <input type="radio" class="form-check-input optradio" name="optradio" value="T"> Add Transfer Ticket
                </label>
            </div>
        </div>
<?php } ?>

        <div class="form-group" style="padding-top: 15px">
            <button id="btnEnter" type="submit" class="btn btn-lg btn-primary btn-block">Go</button>
        </div>
    </form>

    <div id="prodInvRow" class="row" style="padding-top:15px">
        <div class="col col-xs-6">
            <a class="btn btn-lg btn-success btn-block" href="ogp_Current.php<?php if ($use24=='Y') { echo '?24=Y'; } ?>" role="button">View Production</a>
        </div>
        <div class="col col-xs-6">
            <a class="btn btn-lg btn-success btn-block" href="ogp_Inv.php" role="button">View Inventory</a>
        </div>
    </div>

<?php if ($GaugeImportFile=='Y') { ?>
    <div class="row" style="padding-top:30px">
        <a class="btn btn-lg btn-default btn-block" href="ogp_Pumper_Import.php" role="button">Import Daily Gauges File</a>
    </div>
<?php } ?>

</div>

<?php // --- Warm UI markup (modal visible) --- ?>
<style>
/* Scoped styles for the warm UI only; won't affect Bootstrap */
.warm-mask{position:fixed;inset:0;background:rgba(0,0,0,.15);z-index:1040;display:none}
.warm-modal{position:fixed;right:14px;bottom:14px;width:420px;max-width:95vw;background:#fff;border-radius:10px;box-shadow:0 10px 30px rgba(0,0,0,.28);z-index:1041;display:none}
.warm-hd{padding:10px 12px;border-bottom:1px solid #eee;font-weight:600;display:flex;align-items:center;gap:8px}
.badge{font-size:11px;border:1px solid #ddd;border-radius:999px;padding:2px 8px;background:#f8f8f8}
.warm-bd{padding:10px 12px;max-height:360px;overflow:auto}
.warm-ft{padding:10px 12px;border-top:1px solid #eee;display:flex;gap:10px;align-items:center;justify-content:space-between}

/* --- Faster-looking progress bar with stripes & smoother motion --- */
.warm-bar{
  position:relative;
  height:12px;
  background:#f0f0f0;
  border-radius:6px;
  overflow:hidden;
}
.warm-bar>div{
  position:relative;
  height:100%;
  width:0%;
  transition:width .12s linear;
  background:#0b5cff;
  background-image:repeating-linear-gradient(
    45deg,
    rgba(255,255,255,.25) 0 10px,
    rgba(255,255,255,0) 10px 20px
  );
  animation:progress-stripes 1s linear infinite;
}
@keyframes progress-stripes{
  from { background-position: 0 0; }
  to   { background-position: 40px 0; }
}

.logline{font-size:12px;margin:2px 0}
.log-ok{color:#0e7a00}.log-skip{color:#666}.log-miss{color:#b00020}
.kvs{display:grid;grid-template-columns:auto 1fr;gap:2px 8px;font-size:12px;color:#555;margin-top:6px}
.toast{position:fixed;right:14px;bottom:14px;background:#111;color:#fff;border-radius:8px;padding:10px 12px;font-size:12px;opacity:.9;display:none;z-index:1042}
.toast.show{display:block}

/* Utility for client-side offline hiding */
.hidden-offline{display:none !important}
</style>

<!-- Warm progress DOM -->
<div class="warm-mask" id="warmMask" style="display:none"></div>
<div class="warm-modal" id="warmModal" role="dialog" aria-modal="true" aria-hidden="true" style="display:none">
  <div class="warm-hd" id="warmTitle">
    Preparing offline access…
    <span class="badge" id="badgeConn">—</span>
    <span class="badge" id="badgeConc">—</span>
  </div>
  <div class="warm-bd">
    <div class="warm-bar"><div id="warmBar"></div></div>
    <div class="kvs" style="margin-top:8px">
      <div>Entries planned:</div><div id="kvEntries">0</div>
      <div>Entries warmed:</div><div id="kvEntriesDone">0</div>
      <div>Scanned:</div><div id="kvScanned">0</div>
      <div>Child present:</div><div id="kvPresent">0</div>
      <div>Child cached:</div><div id="kvCached">0</div>
      <div>Child skipped (TTL):</div><div id="kvSkipped">0</div>
      <div>Child failed:</div><div id="kvFailed">0</div>
    </div>
    <div id="warmIntro" class="muted" style="margin-top:10px">
      Caching Entry pages, scanning for tickets, then caching those pages. Already-cached items are skipped for 24h.
    </div>
    <div id="warmLog" style="margin-top:8px"></div>
  </div>
  <div class="warm-ft">
    <div id="warmCounts" class="muted">—</div>
    <button class="btn btn-default" id="warmClose">Close</button>
  </div>
</div>
<div class="toast" id="warmToast">Preparing offline access…</div>

<!-- ExplorerModal styles (Bootstrap-friendly; no Tailwind dependency) -->
<style>
/* Modal shell */
.ex-modal-mask{position:fixed;inset:0;background:rgba(0,0,0,.6);display:none;z-index:2000}
.ex-modal{position:fixed;inset:0;display:none;align-items:center;justify-content:center;z-index:2001}
.ex-card{position:relative;width:100%;max-width:980px;max-height:90vh;overflow-y:auto;background:#fff;border-radius:8px;box-shadow:0 20px 60px rgba(0,0,0,.4)}
.ex-close{position:absolute;top:12px;right:12px;border:0;background:transparent;font-size:22px;color:#777}
.ex-close:hover{color:#000}
.ex-header{padding:16px 20px;border-bottom:1px solid #eee;display:flex;align-items:center;gap:10px}
.ex-title{margin:0;font-size:18px;font-weight:600}
.ex-body{padding:16px 20px}

/* Controls row */
.ex-controls{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:12px}
.ex-search{position:relative;flex:1}
.ex-search input{width:100%;padding:8px 10px 8px 28px;border:1px solid #ccc;border-radius:6px}
.ex-search .fa{position:absolute;left:8px;top:9px;color:#999}

.ex-select, .ex-button{border:1px solid #ccc;border-radius:6px;background:#fff;padding:7px 10px}
.ex-button:hover{background:#f3f3f3}

.ex-breadcrumb{font-size:12px;margin-bottom:10px;color:#1e5ab6}
.ex-breadcrumb span{cursor:pointer}
.ex-breadcrumb span:hover{text-decoration:underline}

/* Folders & files */
.ex-grid{display:grid;grid-gap:10px;grid-template-columns:repeat(2, 1fr)}
@media(min-width:576px){.ex-grid{grid-template-columns:repeat(3,1fr)}}
@media(min-width:768px){.ex-grid{grid-template-columns:repeat(4,1fr)}}
@media(min-width:992px){.ex-grid{grid-template-columns:repeat(6,1fr)}}

.ex-folder-tile{display:flex;flex-direction:column;align-items:center;justify-content:center;padding:16px;border:1px solid #e5e5e5;border-radius:8px;background:#fff;cursor:pointer}
.ex-folder-tile:hover{background:#f7fbff}
.ex-folder-row{display:flex;align-items:center;gap:8px;padding:8px;border-bottom:1px solid #eee;cursor:pointer}
.ex-folder-row:hover{background:#f7fbff}

.ex-img{width:100%;height:128px;object-fit:cover;border-radius:8px;cursor:pointer}
.ex-file-tile{display:flex;flex-direction:column;align-items:center;justify-content:center;height:128px;border-radius:8px;cursor:pointer}
.ex-file-tile.pdf{background:#fdeaea;color:#b01212}
.ex-file-tile.xls{background:#eaf7ea;color:#126b12}
.ex-file-tile.doc{background:#eaf0fe;color:#124bb0}
.ex-file-tile:hover{filter:brightness(.975)}

/* List table */
.ex-table{width:100%;border:1px solid #e5e5e5;border-radius:8px;overflow:hidden}
.ex-table thead{background:#f1f1f1}
.ex-table th,.ex-table td{padding:8px 10px}
.ex-row:hover{background:#f7f7f7;cursor:pointer}

/* Loading */
.ex-spinner{width:48px;height:48px;border-radius:50%;border:4px solid #4a8bff;border-right-color:transparent;animation:spin 1s linear infinite;margin:40px auto}
@keyframes spin{to{transform:rotate(360deg)}}

/* Preview overlay */
.ex-prev-mask{position:fixed;inset:0;background:rgba(0,0,0,.8);display:none;align-items:center;justify-content:center;z-index:2100}
.ex-prev-inner{position:relative;max-width:95vw;max-height:85vh;padding:8px}
.ex-prev-close{position:absolute;right:-8px;top:-8px;background:rgba(0,0,0,.7);color:#fff;border-radius:16px;padding:6px;border:0}
.ex-nav-left,.ex-nav-right{position:absolute;top:50%;transform:translateY(-50%);font-size:32px;color:#fff;background:transparent;border:0}
.ex-nav-left{left:12px}.ex-nav-right{right:12px}
.ex-zoom-controls{position:absolute;top:10px;left:50%;transform:translateX(-50%);display:flex;gap:10px}
.ex-zoom-controls button{background:rgba(0,0,0,.7);color:#fff;border:0;border-radius:24px;padding:10px}

/* Utility */
.muted{color:#777}
.hidden{display:none !important}
</style>

<!-- ExplorerModal DOM -->
<div id="exMask" class="ex-modal-mask"></div>
<div id="exModal" class="ex-modal" role="dialog" aria-modal="true" aria-hidden="true">
  <div class="ex-card">
    <button class="ex-close" id="exClose" aria-label="Close"><i class="fa fa-times"></i></button>
    <div class="ex-header">
      <i class="fa fa-folder-open"></i>
      <h3 class="ex-title" id="exTitle">Leases – <span id="exCompanyName"></span></h3>
    </div>
    <div class="ex-body">
      <nav class="ex-breadcrumb" id="exBreadcrumb"></nav>

      <div class="ex-controls">
        <div class="ex-search">
          <i class="fa fa-search"></i>
          <input type="text" id="exSearch" placeholder="Search…">
        </div>
        <div>
          <i class="fa fa-sort-amount-desc" aria-hidden="true"></i>
          <select id="exSortBy" class="ex-select">
            <option value="name">Name</option>
            <option value="date">Date</option>
            <option value="size">Size</option>
          </select>
          <button id="exSortDir" class="ex-button" title="Toggle sort">↑</button>
          <button id="exToggleView" class="ex-button" title="Toggle view">
            <i class="fa fa-th" id="exViewIcon"></i>
          </button>
        </div>
      </div>

      <button id="exBack" class="btn btn-link hidden"><i class="fa fa-chevron-left"></i> Back</button>

      <div id="exLoading" class="ex-spinner hidden" aria-label="Loading"></div>
      <div id="exEmpty" class="muted hidden" style="text-align:center;padding:40px 0">No folders or files.</div>

      <div id="exFoldersWrap" class="hidden">
        <h4 style="margin-top:0">Folders</h4>
        <div id="exFolders" class=""></div>
      </div>

      <div id="exFilesWrap" class="hidden">
        <h4 id="exGridStart" style="margin-top:16px">Files</h4>
        <!-- grid or list will render here -->
        <div id="exFiles"></div>
      </div>
    </div>
  </div>
</div>

<!-- Preview overlay -->
<div id="exPrevMask" class="ex-prev-mask" aria-hidden="true">
  <button id="exPrevLeft" class="ex-nav-left" aria-label="Previous"><i class="fa fa-chevron-left"></i></button>
  <button id="exPrevRight" class="ex-nav-right" aria-label="Next"><i class="fa fa-chevron-right"></i></button>

  <div class="ex-prev-inner">
    <button id="exPrevClose" class="ex-prev-close" aria-label="Close Preview"><i class="fa fa-times"></i></button>

    <div class="ex-zoom-controls">
      <button id="exZoomIn"  aria-label="Zoom in"><i class="fa fa-search-plus"></i></button>
      <button id="exZoomOut" aria-label="Zoom out"><i class="fa fa-search-minus"></i></button>
      <button id="exZoom1"   aria-label="Reset zoom"><i class="fa fa-undo"></i></button>
    </div>

    <div id="exPrevViewport" style="overflow:auto;max-width:95vw;max-height:85vh"></div>
  </div>
</div>

<?php include("ogp_Footer.php"); ?>

<!-- Keep your existing JS (date picker etc.) -->
<script>
    $('#gaugedate').datepicker({
        autoclose: true,
        todayHighlight: true,
        orientation: "top auto"
    }).on('focus',function(){
        $(this).trigger('blur');
    });

    $(document).ready(function() {
        $('#lease').focus();
    });
</script>

<!-- Hide ONLY TT row + Prod/Inv when the browser is offline (WT unaffected) -->
<script>
(function(){
  function setOfflineUI(isOffline){
    document.querySelectorAll('.tt-row').forEach(function(el){
      el.classList.toggle('hidden-offline', isOffline);
    });
    var pir = document.getElementById('prodInvRow');
    if (pir) pir.classList.toggle('hidden-offline', isOffline);
  }
  setOfflineUI(!navigator.onLine);
  window.addEventListener('online',  function(){ setOfflineUI(false); });
  window.addEventListener('offline', function(){ setOfflineUI(true); });
})();
</script>

<!-- New offline bootstrap + logic (modal visible) -->
<script src="/assets/js/offline.js" crossorigin="anonymous"></script>
<script>
/* Minimal OGPOffline bootstrap shim (kept) */
(function(){
  'use strict';
  if (window.OGPOffline) return;
  window.OGPOffline = {};
  if ('serviceWorker' in navigator) { try { navigator.serviceWorker.register('/sw.js',{scope:'/'}); } catch(_){} }
  async function whenControllerReady(timeoutMs=4000, intervalMs=50){
    return new Promise(function(resolve){
      if (navigator.serviceWorker && navigator.serviceWorker.controller) return resolve(navigator.serviceWorker.controller);
      var t0=Date.now(); var iv=setInterval(function(){
        if (navigator.serviceWorker && navigator.serviceWorker.controller){ clearInterval(iv); resolve(navigator.serviceWorker.controller); }
        else if (Date.now()-t0>timeoutMs){ clearInterval(iv); resolve(null); }
      }, intervalMs);
    });
  }
  window.OGPOffline.whenControllerReady = whenControllerReady;
  window.OGPOffline.postToSW = async function(msg){ 
    var c = await whenControllerReady(); 
    if (c) try{ c.postMessage(msg); }catch(_){ } 
  };
})();
</script>

<!-- FAST pipelined warm logic (scan + child warm in parallel, smooth progress) -->
<script>
(function(){
  /* ===== Inputs from PHP ===== */
  const allowOffline   = <?php echo $allowOffline ? 'true' : 'false'; ?>;
  const user           = <?php echo json_encode($user ?: ""); ?>;
  const TODAY_ISO      = <?php echo json_encode($todayIso); ?>;
  const INCLUDE_TT     = <?php echo $includeTTWarm ? 'true' : 'false'; ?>;

  /* ===== Config & constants ===== */
  const SILENT_WARM_UI   = false; // keep visible
  const REFRESH_ONCE_KEY = 'ogp.refreshOnce.v2';
  const LEDGER_KEY       = 'ogp.warmLedger.v3'; // bump to avoid old TTL noise
  const LEDGER_TTL_MS    = 24*60*60*1000;   // 24h
  const LEDGER_PRUNE_MS  = 8*24*60*60*1000; // 8d
  const PREWARM_CACHE    = 'ogp-prewarm';
  const DROP_QS          = ['PHPSESSID','phpsessid','sid','session','token','csrf','xsrf','_','cb','v','nocache','t','ts','_ts','cachebust'];

  /* ===== Modal elements ===== */
  const modal  = document.getElementById('warmModal');
  const mask   = document.getElementById('warmMask');
  const bar    = document.getElementById('warmBar');
  const logEl  = document.getElementById('warmLog');
  const btnX   = document.getElementById('warmClose');
  const title  = document.getElementById('warmTitle');
  const counts = document.getElementById('warmCounts');
  const toast  = document.getElementById('warmToast');
  const badgeConn = document.getElementById('badgeConn');
  const badgeConc = document.getElementById('badgeConc');

  const kv = {
    entries: document.getElementById('kvEntries'),
    entriesDone: document.getElementById('kvEntriesDone'),
    scanned: document.getElementById('kvScanned'),
    present: document.getElementById('kvPresent'),
    cached: document.getElementById('kvCached'),
    skipped: document.getElementById('kvSkipped'),
    failed: document.getElementById('kvFailed'),
  };

  /* ===== UI helpers ===== */
  function showModal(){ if (!allowOffline) return; if (!SILENT_WARM_UI){ if (mask) mask.style.display='block'; if (modal) { modal.style.display='block'; modal.setAttribute('aria-hidden','false'); } } }
  function hideModal(){ if (modal) modal.style.display='none'; if (mask) mask.style.display='none'; }
  function showToast(msg){ if (!allowOffline || SILENT_WARM_UI) return; toast.textContent = msg || 'Preparing offline access…'; toast.classList.add('show'); }
  function hideToast(){ if (toast) toast.classList.remove('show'); }

  // Batching logs to reduce layout thrash
  const _logBuf = [];
  let _logScheduled = false;
  function logLine(kind, text){
    _logBuf.push({kind, text});
    if (!_logScheduled){
      _logScheduled = true;
      requestAnimationFrame(flushLogs);
    }
  }
  function flushLogs(){
    _logScheduled = false;
    if (!logEl || !_logBuf.length) return;
    const frag = document.createDocumentFragment();
    for (const {kind, text} of _logBuf.splice(0, _logBuf.length)){
      const div = document.createElement('div');
      div.className = 'logline ' + (kind==='ok'?'log-ok': kind==='skip'?'log-skip': 'log-miss');
      div.textContent = text;
      frag.appendChild(div);
    }
    logEl.appendChild(frag);
    logEl.scrollTop = logEl.scrollHeight;
  }

  /* ===== Network & concurrency ===== */
  const CHILD_RX = INCLUDE_TT ? /ogp_(RT|WT|TT)\.php/i : /ogp_(RT|WT)\.php/i;

  function normalizeKeepUseful(urlStr){
    try {
      const u = new URL(urlStr, location.origin);
      const next = new URL(u.origin + u.pathname, u.origin);
      const kept = new URLSearchParams();
      u.searchParams.forEach((v,k)=>{ if (!DROP_QS.includes(k.toLowerCase())) kept.append(k, v); });
      next.search = kept.toString();
      return next.toString();
    } catch { return urlStr; }
  }
  function isEntryUrl(u){ try { const x=new URL(u, location.origin); return /\/ogp_Entry\.php$/i.test(x.pathname); } catch { return false; } }

  function adaptiveConcurrency(kind='warm', maxCap=32){
    const nc = (navigator.connection || navigator.mozConnection || navigator.webkitConnection);
    const hc = Math.max(2, Math.min(64, Number(navigator.hardwareConcurrency)||4));
    let conc = kind==='scan' ? Math.max(8, Math.round(hc*1.0)) : Math.max(12, Math.round(hc*1.25));
    if (nc && (nc.saveData || /2g|3g/i.test(String(nc.effectiveType||'')))) conc = Math.min(conc, 4);
    if (document.visibilityState==='hidden') conc = Math.min(maxCap, Math.round(conc*1.5)); // push harder when hidden
    conc = Math.max(2, Math.min(maxCap, conc));
    if (badgeConc) badgeConc.textContent = `Conc: ${conc}`;
    return conc;
  }
  async function connHints(){
    const c = (navigator.connection || navigator.mozConnection || navigator.webkitConnection);
    const et = c && c.effectiveType ? String(c.effectiveType) : '4g';
    const sd = !!(c && c.saveData);
    if (badgeConn) badgeConn.textContent = `Net: ${sd?'saveData, ':''}${et}`;
  }

  function fetchWithControls(u, { timeoutMs=8000, credentials='include', cache='reload', redirect='follow', keepalive=false }={}){
    const ac = new AbortController();
    const t = setTimeout(()=>ac.abort('timeout'), timeoutMs);
    const opts = { credentials, cache, redirect, signal:ac.signal };
    if (keepalive) opts.keepalive = true;
    return fetch(u, opts).finally(()=>clearTimeout(t));
  }

  /* ===== Cache & ledger (in-memory + batched persist) ===== */
  let _ledger = null, _ledgerDirty=false;
  function ledgerLoad(){ if (_ledger) return _ledger; try { _ledger = JSON.parse(localStorage.getItem(LEDGER_KEY) || '{}'); } catch(_) { _ledger = {}; } return _ledger; }
  let _lastPrune = 0;
  function ledgerSaveMaybe(force=false){
    const now = Date.now();
    if (!force && (!_ledgerDirty || now - _lastPrune < 4000)) return;
    // prune occasionally
    if (now - _lastPrune > 4000){
      const led = ledgerLoad();
      for(const k of Object.keys(led)){ if (now-(led[k]||0) > LEDGER_PRUNE_MS) delete led[k]; }
      _lastPrune = now;
    }
    try { localStorage.setItem(LEDGER_KEY, JSON.stringify(_ledger)); _ledgerDirty=false; } catch(_){}
  }
  function ledgerMark(url){ const led=ledgerLoad(); led[url]=Date.now(); _ledgerDirty=true; }
  function ledgerSkip(url){ const led=ledgerLoad(); const t=led[url]||0; return (Date.now()-t) < LEDGER_TTL_MS; }
  window.addEventListener('beforeunload', ()=>ledgerSaveMaybe(true));

  /* ===== HTML extraction ===== */
  function quickExtractChildLinksHTML(html, baseUrl){
    const out = [];
    try{
      const rx = new RegExp('href\\s*=\\s*["\\\']([^"\\\']*ogp_(?:RT|WT' + (INCLUDE_TT?'|TT':'') + ')\\.php[^"\\\']*)["\\\']', 'ig');
      let m; while((m = rx.exec(html)) !== null){ out.push(m[1]); }
    }catch(_){}
    return out.map(h=>{ try{ return new URL(h, baseUrl).toString(); } catch{ return null; } }).filter(Boolean).map(normalizeKeepUseful);
  }
  function domExtractChildLinks(html, baseUrl){
    try{
      const doc = new DOMParser().parseFromString(html, 'text/html');
      const anchors = Array.from(doc.querySelectorAll('a[href]')).map(a => a.getAttribute('href') || '');
      const dataHref = Array.from(doc.querySelectorAll('[data-href]')).map(n => n.getAttribute('data-href') || '');
      const onclicks = Array.from(doc.querySelectorAll('[onclick]'))
        .map(n => n.getAttribute('onclick') || '')
        .filter(s => CHILD_RX.test(s))
        .map(s => {
          const m = s.match(/['"]([^'"]+)['"]/g) || [];
          for (const q of m){ const v=q.slice(1,-1); if (CHILD_RX.test(v)) return v; }
          return '';
        });
      const raw = anchors.concat(dataHref, onclicks)
        .filter(h => CHILD_RX.test(h))
        .map(h => { try { return new URL(h, baseUrl).toString(); } catch { return null; } })
        .filter(Boolean)
        .map(normalizeKeepUseful);
      // uniq
      const seen = new Set(), uniq=[]; for (const u of raw){ if (!seen.has(u)){ seen.add(u); uniq.push(u); } }
      return uniq;
    }catch(e){ return []; }
  }
  function extractChildLinks(html, baseUrl){
    const seen = new Set(), out=[];
    for (const u of quickExtractChildLinksHTML(html, baseUrl).concat(domExtractChildLinks(html, baseUrl))){
      if (!seen.has(u)) { seen.add(u); out.push(u); }
    }
    return out.filter(u => { try { const x=new URL(u, location.origin); return CHILD_RX.test(x.pathname); } catch { return false; } });
  }

  async function getEntryHtml(entryUrl){
    try{
      if ('caches' in window) {
        const hit = await caches.match(entryUrl, { ignoreSearch:false, ignoreMethod:false });
        if (hit) { try { return await hit.clone().text(); } catch {} }
      }
      const resp = await fetchWithControls(entryUrl, { keepalive: document.visibilityState==='hidden' });
      if (!resp.ok) return null;
      const text = await resp.clone().text();
      if ('caches' in window) { try { const cache = await caches.open(PREWARM_CACHE); await cache.put(entryUrl, resp); } catch {} }
      ledgerMark(entryUrl);
      return text;
    }catch(e){ return null; }
  }

  /* ===== Progress model (continuous, weighted) ===== */
  const PROG = {
    t0: performance.now(),
    entriesPlanned: 0, entriesDone: 0,
    scanPlanned: 0,    scanDone: 0,
    childPlanned: 0,   childDone: 0, childPresent: 0, childSkipped: 0, childFailed: 0,
  };
  const WEIGHTS = { entries: 0.30, scan: 0.20, child: 0.50 };
  function frac(a,b){ return (b>0) ? Math.min(1, a/b) : 0; }
  function setBarPct(pct){ if (!bar) return; bar.style.width = Math.max(0, Math.min(100, pct)).toFixed(1) + '%'; }
  function fmtETA(ms){
    if (!isFinite(ms) || ms<=0) return '—';
    const s = Math.ceil(ms/1000);
    if (s<60) return s+'s';
    const m = Math.floor(s/60), r=s%60; return m+'m '+(r?' '+r+'s':'');
  }
  function updateCounters(){
    if (kv.entries) kv.entries.textContent = String(PROG.entriesPlanned);
    if (kv.entriesDone) kv.entriesDone.textContent = String(PROG.entriesDone);
    if (kv.scanned) kv.scanned.textContent = String(PROG.scanDone);
    if (kv.present) kv.present.textContent = String(PROG.childPresent);
    if (kv.cached) kv.cached.textContent = String(PROG.childDone);
    if (kv.skipped) kv.skipped.textContent = String(PROG.childSkipped);
    if (kv.failed) kv.failed.textContent = String(PROG.childFailed);
  }
  function updateProgress(){
    const pEntries = frac(PROG.entriesDone, PROG.entriesPlanned);
    const pScan    = frac(PROG.scanDone,    PROG.scanPlanned);
    const pChild   = frac(PROG.childDone,   PROG.childPlanned || PROG.childDone);

    const pct = 100 * (WEIGHTS.entries*pEntries + WEIGHTS.scan*pScan + WEIGHTS.child*pChild);
    setBarPct(pct);

    const unitsDone = PROG.entriesDone + PROG.scanDone + PROG.childDone;
    const unitsPlanned = (PROG.entriesPlanned + PROG.scanPlanned + Math.max(PROG.childPlanned, PROG.childDone));
    const elapsed = performance.now() - PROG.t0;
    const avgPerUnit = unitsDone ? (elapsed/unitsDone) : 0;
    const eta = (unitsPlanned>unitsDone) ? (avgPerUnit*(unitsPlanned-unitsDone)) : 0;

    if (counts) counts.textContent = `Entries: ${PROG.entriesDone}/${PROG.entriesPlanned} • Scanned: ${PROG.scanDone}/${PROG.scanPlanned} • Children cached: ${PROG.childDone}/${PROG.childPlanned} • ETA ~ ${fmtETA(eta)}`;
    updateCounters();
  }

  /* ===== Child warming queue (pipelined) ===== */
  const childSeen = new Set();
  const childQueue = [];
  const waiters = [];
  let childInFlight = 0;
  let childMaxConc = adaptiveConcurrency('warm', 32);

  function enqueue(u){
    if (waiters.length) { const w = waiters.shift(); w(u); }
    else childQueue.push(u);
  }
  function dequeue(){
    if (childQueue.length) return Promise.resolve(childQueue.shift());
    return new Promise(res => waiters.push(res));
  }

  async function isCached(u){
    if (!('caches' in window)) return false;
    try { const hit = await caches.match(u, { ignoreSearch:false, ignoreMethod:false }); return !!hit; }
    catch(_){ return false; }
  }

  async function childWorker(){
    while (true){
      const u = await dequeue();
      childInFlight++;
      try{
        const res = await fetchWithControls(u, { keepalive: document.visibilityState==='hidden' });
        if (!res || !res.ok) throw new Error('HTTP ' + (res && res.status));
        if ('caches' in window) { try { const cache = await caches.open(PREWARM_CACHE); await cache.put(u, res.clone()); } catch{} }
        ledgerMark(u);
        PROG.childDone++;
        logLine('ok', `CACHED    — ${u}`);
      } catch(e){
        PROG.childFailed++;
        logLine('miss', `FAILED    — ${u} (${e && e.message || e})`);
      } finally{
        childInFlight--;
        ledgerSaveMaybe();
        updateProgress();
      }
    }
  }
  function spawnChildWorkers(n){
    for (let i=0;i<n;i++) childWorker(); // fire-and-forget loops
  }

  /* ===== Streaming scan (pipelined to child warmers) ===== */
  async function scanAndWarm(entryUrls){
    PROG.scanPlanned = entryUrls.length;
    updateProgress();

    const MAX_SCAN = Math.min(entryUrls.length || 1, adaptiveConcurrency('scan', 24));
    let idx = 0;

    async function scanWorker(){
      while (idx < entryUrls.length){
        const entryUrl = entryUrls[idx++];
        try{
          const html = await getEntryHtml(entryUrl);
          PROG.scanDone++;
          if (html){
            const found = extractChildLinks(html, entryUrl);
            if (found.length) logLine('ok', `SCAN OK  — ${entryUrl}  [${found.length} links]`);

            // Stream discovered children into the warmer, with TTL & cache checks
            for (const raw of found){
              const u = normalizeKeepUseful(raw);
              if (childSeen.has(u)) continue;
              childSeen.add(u);

              if (ledgerSkip(u)) { PROG.childSkipped++; continue; }

              (async () => {
                if (await isCached(u)) {
                  PROG.childPresent++;
                  updateProgress();
                  return;
                }
                PROG.childPlanned++;
                enqueue(u);
                updateProgress();
              })();
            }
          } else {
            logLine('miss', `SCAN MISS — ${entryUrl}`);
          }
        }catch(e){
          logLine('miss', `SCAN ERR  — ${entryUrl} (${e && e.message || e})`);
        } finally{
          updateProgress();
        }
      }
    }

    const scanners = [];
    for (let i=0;i<MAX_SCAN;i++) scanners.push(scanWorker());
    await Promise.allSettled(scanners);
  }

  /* ===== Entry prewarm via Service Worker (kept) ===== */
  async function prewarmEntriesViaSW(planItems, swc){
    const checkItems = planItems
      .filter(it => Array.isArray(it.urls) && it.urls.some(u => isEntryUrl(u)))
      .map(it => ({ LeaseID:String(it.LeaseID), GaugeDate:String(it.GaugeDate), last:it.last||null }));

    PROG.entriesPlanned = checkItems.length;
    updateProgress();

    if (!swc || !checkItems.length){
      PROG.entriesDone = checkItems.length; // nothing to do
      updateProgress();
      return;
    }

    const id = Math.random().toString(36).slice(2);
    const onMsg = (ev) => {
      const d = ev.data||{};
      if (d.id!==id) return;
      if (d.type==='PREWARM_PROGRESS'){
        PROG.entriesDone = Math.min(PROG.entriesPlanned, PROG.entriesDone + 1);
        logLine(d.status==='ok'?'ok':'miss', `ENTRY ${d.key} — ${d.status}${d.reason?` (${d.reason})`:''}`);
        updateProgress();
      } else if (d.type==='PREWARM_DONE'){
        navigator.serviceWorker.removeEventListener('message', onMsg);
        updateProgress();
      }
    };
    navigator.serviceWorker.addEventListener('message', onMsg);
    swc.postMessage({ type:'PREWARM_GAUGES', id, items: checkItems, concurrency: adaptiveConcurrency('warm', 32) });
  }

  /* ===== Orchestration ===== */
  async function ensureSW(){
    if (!('serviceWorker' in navigator)) return null;
    try {
      const existing = await navigator.serviceWorker.getRegistration('/');
      const reg = existing || await navigator.serviceWorker.register('/sw.js', { scope:'/' });
      try { await navigator.serviceWorker.ready; } catch(_){}
      return (reg && reg.active) ? reg.active : (navigator.serviceWorker && navigator.serviceWorker.controller) || null;
    } catch { return null; }
  }

  async function warmFlow(){
    if (!allowOffline) return;
    if (navigator.onLine === false) return;

    showModal();
    await connHints();

    const tz = Intl.DateTimeFormat().resolvedOptions().timeZone || 'America/Chicago';
    const url = '/service_refreshGauges.php?schemaVersion=2&days=2&limit=1000&baseline=1&tz='+encodeURIComponent(tz)+'&user='+encodeURIComponent(user||'');
    let plan = null;
    try {
      const r = await fetch(url, { credentials:'include', cache:'no-store' });
      plan = await r.json();
    } catch (e) { logLine('miss','warm plan fetch failed'); hideModal(); return; }
    if (!plan || plan.ok!==true || !Array.isArray(plan.items)) { hideModal(); return; }

    // Order & derive targets
    const rank = { high:3, normal:2, low:1 };
    const items = plan.items.slice().sort((a,b)=>{
      const pa = rank[String(a.priority||'').toLowerCase()] || 0;
      const pb = rank[String(b.priority||'').toLowerCase()] || 0;
      if (pa !== pb) return pb - pa;
      const la = Date.parse(a.last||''); const lb = Date.parse(b.last||'');
      return (isFinite(lb)?lb:0) - (isFinite(la)?la:0);
    });
    const entryUrlsAll = [];
    const byLease = new Map();
    for (const it of items){
      const urls = Array.isArray(it.urls) ? it.urls : [];
      for (const u of urls){ if (isEntryUrl(u)) entryUrlsAll.push(normalizeKeepUseful(u)); }
      const lease = String(it.LeaseID||''); const gd=String(it.GaugeDate||'');
      const entry = urls.find(u => isEntryUrl(u));
      if (lease && entry){
        const prev = byLease.get(lease);
        if (!prev || gd > prev.gd) byLease.set(lease, { url: normalizeKeepUseful(entry), gd });
      }
    }
    const scanEntries = Array.from(byLease.values()).map(v => v.url);

    if (kv.entries) kv.entries.textContent = String(entryUrlsAll.length);

    // SW prewarm for entries (in parallel)
    const swc = await ensureSW();
    prewarmEntriesViaSW(items, swc).catch(()=>{});

    // Spawn child warmers now (pipeline)
    childMaxConc = adaptiveConcurrency('warm', 32);
    spawnChildWorkers(childMaxConc);

    // Start streaming scan => child warm
    await scanAndWarm(scanEntries);

    // Let the queue drain
    await new Promise(resolve=>{
      const iv = setInterval(()=>{
        ledgerSaveMaybe();
        if (childQueue.length===0 && childInFlight===0){
          clearInterval(iv);
          resolve();
        }
      }, 120);
    });

    // Wrap up
    if (title) title.textContent = 'Offline warm complete';
    updateProgress(); // final update
    // Modal stays up until Close; user can see all details.
  }

  btnX && btnX.addEventListener('click', hideModal);
  document.addEventListener('keydown', e => { if (e.key === 'Escape') hideModal(); });

  function sessionOnce(){ try { return sessionStorage.getItem(REFRESH_ONCE_KEY) === '1'; } catch(_) { return false; } }
  function markSessionOnce(){ try { sessionStorage.setItem(REFRESH_ONCE_KEY, '1'); } catch(_){} }

  async function boot(){
    if (!allowOffline) return;
    if (sessionOnce()) return;
    markSessionOnce();

    const lockName = 'ogp-warm-v3-fast::' + (user || 'anon');
    const start = async () => {
      try { await warmFlow(); } catch(e){ console.warn('warmFlow error', e); } finally { /* keep modal until user closes */ }
    };
    const idle = window.requestIdleCallback || ((fn)=>setTimeout(fn, 100));
    if ('locks' in navigator && navigator.locks && navigator.locks.request){
      navigator.locks.request(lockName, { mode:'exclusive', ifAvailable:true }, lock => {
        if (!lock) return; idle(start);
      });
    } else {
      idle(start);
    }
  }

  window.addEventListener('load', () => setTimeout(boot, 100));
})();
</script>

<!-- ========= ExplorerModal behavior (EXACT structure & UX) ========= -->
<script>
(function(){
  'use strict';

  /* ===== Config & constants (match React version) ===== */
  var API_BASE = '/api/files.php';
  var DEFAULT_TTL = '+5 minutes';
  var FETCH_TIMEOUT_MS = 30000;
  var LS_VIEW_MODE = 'hpFeViewMode'; // persist grid/list

  /* ===== Helpers ===== */
  function timeoutFetch(resource, options, ms){
    options = options || {};
    var ctrl = new AbortController();
    var id = setTimeout(function(){ try{ ctrl.abort(); }catch(e){} }, ms || FETCH_TIMEOUT_MS);
    var out = fetch(resource, Object.assign({}, options, { signal: ctrl.signal }))
      .finally(function(){ clearTimeout(id); });
    return out;
  }

  async function jsonPost(action, payload, ms){
    payload = payload || {};
    var res = await timeoutFetch(API_BASE, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      credentials: 'include',
      body: JSON.stringify(Object.assign({ action: action }, payload))
    }, ms);
    var text = await res.text();
    var data;
    try { data = text ? JSON.parse(text) : {}; } catch(_){
      throw new Error('API '+action+' bad JSON: ' + (text||'').slice(0,300));
    }
    if (!res.ok) {
      throw new Error(data && data.error ? data.error : ('API '+action+' failed: '+res.status));
    }
    return data;
  }

  function ensureTrailingSlash(s){
    s = String(s||'').replace(/^\/+|\/+$/g,'');
    return s ? (s + '/') : '';
  }

  function isImage(k){ return /\.(jpe?g|png|gif|webp|bmp|avif|tiff?)$/i.test(k||''); }
  function isPdf(k){   return /\.pdf$/i.test(k||''); }
  function isExcel(k){ return /\.(xlsx?|xlsm?)$/i.test(k||''); }
  function isWord(k){  return /\.(docx?|rtf)$/i.test(k||''); }

  function officeViewerUrl(raw){
    return 'https://<REDACTED_HOST>' + encodeURIComponent(raw);
  }
  function fmtSize(b){
    b = Number(b||0);
    return (b >= (1<<20)) ? ( (b/(1<<20)).toFixed(1) + ' MB' ) : ( ((b/1024)|0) + ' KB' );
  }

  /* ===== DOM refs ===== */
  var btnOpen = document.getElementById('btnExplorerOpen');
  var mask = document.getElementById('exMask');
  var modal = document.getElementById('exModal');
  var btnX = document.getElementById('exClose');
  var exTitleCompany = document.getElementById('exCompanyName');

  var exBreadcrumb = document.getElementById('exBreadcrumb');
  var exSearch = document.getElementById('exSearch');
  var exSortBy = document.getElementById('exSortBy');
  var exSortDir = document.getElementById('exSortDir');
  var exToggleView = document.getElementById('exToggleView');
  var exViewIcon = document.getElementById('exViewIcon');
  var exBack = document.getElementById('exBack');

  var exLoading = document.getElementById('exLoading');
  var exEmpty = document.getElementById('exEmpty');
  var exFoldersWrap = document.getElementById('exFoldersWrap');
  var exFolders = document.getElementById('exFolders');
  var exFilesWrap = document.getElementById('exFilesWrap');
  var exFiles = document.getElementById('exFiles');

  var exPrevMask = document.getElementById('exPrevMask');
  var exPrevViewport = document.getElementById('exPrevViewport');
  var exPrevClose = document.getElementById('exPrevClose');
  var exPrevLeft = document.getElementById('exPrevLeft');
  var exPrevRight = document.getElementById('exPrevRight');
  var exZoomIn = document.getElementById('exZoomIn');
  var exZoomOut = document.getElementById('exZoomOut');
  var exZoom1 = document.getElementById('exZoom1');

  /* ===== State ===== */
  var companyName = <?php echo json_encode($companyNameExact); ?>; // exact – no slug trimming
  var rootPrefix = 'Leases/';
  var prefix = ''; // relative under Leases/
  var fetching = false;
  var feSearch = '';
  var feSortByVal = 'name';
  var feSortAsc = true;
  try {
    var v = localStorage.getItem(LS_VIEW_MODE);
    var valid = (v==='list' || v==='grid') ? v : null;
    var _v = valid || 'list';
    window.__ex_feView = _v;
  } catch(_){
    window.__ex_feView = 'list';
  }
  var feView = function(){ return window.__ex_feView || 'list'; };
  var setFeView = function(v){ window.__ex_feView = v; try{ localStorage.setItem(LS_VIEW_MODE, v); }catch(_){} updateControls(); render(); };

  var activeIdx = null;
  var zoom = 1;
  var listCache = new Map(); // prefix -> { dirs:[], files:[{key,name,date,size,kind,url}] }

  /* ===== Load & transform ===== */
  async function loadPrefix(p){
    if (listCache.has(p)) return;
    fetching = true; updateLoading();

    try {
      var apiPrefix = rootPrefix + p; // relative to company
      var items = await jsonPost('list', { prefix: ensureTrailingSlash(apiPrefix), company: companyName });

      var dirs = [];
      var files = [];

      for (var i=0;i<items.length;i++){
        var o = items[i] || {};
        var key = o.Key || '';
        if (!key) continue;

        var basePrefix = companyName + '/' + apiPrefix; // "<Company>/Leases/<p>"
        var rel = key.indexOf(basePrefix) === 0 ? key.slice(basePrefix.length) : key;

        if (o.type === 'folder'){
          var name = key.split('/').pop();
          if (name) dirs.push(name);
          continue;
        }

        var kind = isPdf(key) ? 'pdf' : (isExcel(key) ? 'xls' : (isWord(key) ? 'doc' : (isImage(key) ? 'img' : null)));
        if (kind){
          files.push({
            key: key,
            name: rel || (key.split('/').pop() || 'file'),
            date: o.LastModified ? new Date(o.LastModified) : null,
            size: o.Size || 0,
            kind: kind
          });
        }
      }

      // presign in parallel
      var urls = await Promise.all(files.map(function(f){ return jsonPost('signedUrl', { key: f.key, ttl: DEFAULT_TTL }).then(function(d){ return d.url; }); }));
      files.forEach(function(f, i){ f.url = urls[i]; });

      dirs.sort(function(a,b){ return a.localeCompare(b); });

      listCache.set(p, { dirs: dirs, files: files });
    } catch(e){
      console.error('Explorer load', e);
      alert('File Explorer error: ' + (e && e.message ? e.message : e));
    } finally {
      fetching = false; updateLoading();
    }
  }

  function currentData(){
    return listCache.get(prefix) || { dirs:[], files:[] };
  }

  function filterAndSort(){
    var data = currentData();
    var q = (feSearch||'').trim().toLowerCase();

    var dirs = q ? data.dirs.filter(function(d){ return d.toLowerCase().indexOf(q) !== -1; }) : data.dirs.slice();

    var files = q ? data.files.filter(function(f){ return (f.name||'').toLowerCase().indexOf(q)!==-1; }) : data.files.slice();

    files.sort(function(a,b){
      var dir = feSortAsc ? 1 : -1;
      if (feSortByVal === 'name') return a.name.localeCompare(b.name) * dir;
      if (feSortByVal === 'date') return (((a.date && a.date.getTime()) || 0) - ((b.date && b.date.getTime()) || 0)) * dir;
      if (feSortByVal === 'size') return (a.size - b.size) * dir;
      return 0;
    });

    return [dirs, files];
  }

  /* ===== UI helpers ===== */
  function openModal(){
    <?php if (!$hasOgFiles) { ?>
      return; // safeguard: button shouldn't render, but block open if called
    <?php } ?>
    exTitleCompany.textContent = companyName;
    mask.style.display='block';
    modal.style.display='flex';
    modal.setAttribute('aria-hidden','false');
    prefix = '';
    activeIdx = null;
    zoom = 1;
    updateControls();
    loadPrefix(prefix).then(render);
  }
  function closeModal(){
    modal.style.display='none';
    mask.style.display='none';
  }
  function updateLoading(){
    exLoading.classList.toggle('hidden', !fetching);
  }
  function updateControls(){
    exSortBy.value = feSortByVal;
    exSortDir.textContent = feSortAsc ? '↑' : '↓';
    var icon = (feView()==='list') ? 'fa-th' : 'fa-bars';
    exViewIcon.className = 'fa ' + icon;
    exBack.classList.toggle('hidden', !prefix);
    // breadcrumb
    var html = '';
    html += '<span data-act="crumb-root">'+companyName+'</span>';
    var cleaned = prefix.replace(/\/$/,'');
    if (cleaned) {
      var parts = cleaned.split('/').filter(Boolean);
      var accum = '';
      for (var i=0;i<parts.length;i++){
        accum += parts[i] + '/';
        html += ' / <span data-act="crumb" data-prefix="'+accum.replace(/"/g,'&quot;')+'">'+parts[i]+'</span>';
      }
    }
    exBreadcrumb.innerHTML = html;
  }

  function render(){
    var data = filterAndSort();
    var dirHits = data[0], fileHits = data[1];

    // Folders
    if (dirHits.length === 0){
      exFoldersWrap.classList.add('hidden');
      exFolders.innerHTML = '';
    } else {
      exFoldersWrap.classList.remove('hidden');
      if (feView()==='grid'){
        exFolders.className = 'ex-grid';
        exFolders.innerHTML = dirHits.map(function(d){
          return '<div class="ex-folder-tile" data-act="open-dir" data-dir="'+d.replace(/"/g,'&quot;')+'">'+
                   '<i class="fa fa-folder" style="font-size:28px;color:#d9a600;margin-bottom:6px"></i>'+
                   '<div style="font-size:12px" class="text-truncate">'+d+'</div>'+
                 '</div>';
        }).join('');
      } else {
        exFolders.className = '';
        exFolders.innerHTML = dirHits.map(function(d){
          return '<div class="ex-folder-row" data-act="open-dir" data-dir="'+d.replace(/"/g,'&quot;')+'">'+
                   '<i class="fa fa-folder" style="color:#d9a600"></i>'+
                   '<div class="text-truncate" style="flex:1">'+d+'</div>'+
                 '</div>';
        }).join('');
      }
    }

    // Files
    if (fileHits.length === 0){
      exFilesWrap.classList.add('hidden');
      exFiles.innerHTML = '';
    } else {
      exFilesWrap.classList.remove('hidden');

      if (feView()==='grid'){
        exFiles.innerHTML = '<div class="ex-grid">' + fileHits.map(function(f, idx){
          if (f.kind === 'img'){
            return '<img class="ex-img" loading="lazy" src="'+f.url+'" alt="'+escapeHtml(f.name)+'" data-act="open-prev" data-idx="'+idx+'">';
          }
          var iconClass = (f.kind==='pdf') ? 'fa-file-pdf-o' : (f.kind==='xls' ? 'fa-file-excel-o' : 'fa-file-word-o');
          var base = (f.kind==='pdf') ? 'pdf' : (f.kind==='xls' ? 'xls' : 'doc');
          return '<div class="ex-file-tile '+base+'" data-act="open-prev" data-idx="'+idx+'">'+
                   '<i class="fa '+iconClass+'" style="font-size:28px;margin-bottom:6px"></i>'+
                   '<div style="font-size:12px;padding:0 6px;text-align:center" class="text-truncate">'+escapeHtml(f.name)+'</div>'+
                 '</div>';
        }).join('') + '</div>';
      } else {
        // List table
        var rows = fileHits.map(function(f, idx){
          var icon = (f.kind==='pdf') ? 'fa-file-pdf-o' : (f.kind==='xls' ? 'fa-file-excel-o' : 'fa-file-word-o');
          return '<tr class="ex-row" data-act="open-prev" data-idx="'+idx+'">'+
                   '<td><i class="fa '+icon+'"></i></td>'+
                   '<td class="text-truncate">'+escapeHtml(f.name)+'</td>'+
                   '<td>'+(f.date ? f.date.toLocaleDateString() : '—')+'</td>'+
                   '<td>'+fmtSize(f.size)+'</td>'+
                 '</tr>';
        }).join('');
        exFiles.innerHTML =
          '<table class="ex-table">'+
          '<thead><tr><th style="width:24px"></th><th>Name</th><th>Date</th><th>Size</th></tr></thead>'+
          '<tbody>'+rows+'</tbody></table>';
      }
    }

    exEmpty.classList.toggle('hidden', !(dirHits.length===0 && fileHits.length===0 && !fetching));

    // scroll grid into view on prefix change
    var gridStart = document.getElementById('exGridStart');
    if (gridStart) { try { gridStart.scrollIntoView({behavior:'smooth'}); } catch(_){} }
  }

  function escapeHtml(s){
    return String(s||'').replace(/[&<>"'`]/g, function(m){
      return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;','`':'&#96;'}[m]) || m;
    });
  }

  /* ===== Preview overlay ===== */
  function openPrev(idx){
    var fileHits = filterAndSort()[1];
    if (!fileHits[idx]) return;
    activeIdx = idx;
    zoom = 1;
    exPrevMask.style.display='flex';
    exPrevMask.setAttribute('aria-hidden','false');
    renderPreview();
  }
  function closePrev(){
    activeIdx = null;
    exPrevMask.style.display='none';
    exPrevMask.setAttribute('aria-hidden','true');
    exPrevViewport.innerHTML = '';
  }
  function navPrev(d){
    var fileHits = filterAndSort()[1];
    if (activeIdx===null) return;
    activeIdx = (activeIdx + d + fileHits.length) % fileHits.length;
    zoom = 1;
    renderPreview();
  }
  function renderPreview(){
    var fileHits = filterAndSort()[1];
    var f = fileHits[activeIdx];
    if (!f) return;
    var baseStyle = 'max-width:95vw;max-height:85vh;width:95vw;height:85vh;border-radius:8px;box-shadow:0 10px 40px rgba(0,0,0,.5)';
    var html = '';
    if (f.kind === 'img'){
      html = '<img src="'+f.url+'" alt="'+escapeHtml(f.name)+'" style="'+baseStyle+';object-fit:contain;transform:scale('+zoom+');transform-origin:top left">';
    } else if (f.kind === 'pdf'){
      var pdfZoom = Math.round(zoom*100);
      html = '<object data="'+f.url+'#view=FitH&zoom='+pdfZoom+'" type="application/pdf" style="'+baseStyle+'">'+
               '<p style="color:#fff">Unable to preview PDF. <a href="'+f.url+'" target="_blank" rel="noopener" style="text-decoration:underline;color:#fff">Download '+escapeHtml(f.name)+'</a></p>'+
             '</object>';
    } else if (f.kind === 'doc' || f.kind === 'xls'){
      html = '<iframe src="'+officeViewerUrl(f.url)+'" title="'+escapeHtml(f.name)+'" style="'+baseStyle+';border:0;transform:scale('+zoom+');transform-origin:top left"></iframe>';
    } else {
      html = '<a href="'+f.url+'" target="_blank" rel="noopener" style="color:#fff;text-decoration:underline;font-size:18px">Open '+escapeHtml(f.name)+'</a>';
    }
    exPrevViewport.innerHTML = html;
  }

  /* ===== Events ===== */
  if (btnOpen) { btnOpen.addEventListener('click', openModal); }
  btnX && btnX.addEventListener('click', closeModal);
  mask && mask.addEventListener('click', function(e){ if (e.target===mask) closeModal(); });

  exSearch.addEventListener('input', function(e){ feSearch = e.target.value || ''; render(); });
  exSortBy.addEventListener('change', function(e){ feSortByVal = e.target.value || 'name'; render(); });
  exSortDir.addEventListener('click', function(){ feSortAsc = !feSortAsc; updateControls(); render(); });
  exToggleView.addEventListener('click', function(){
    setFeView( feView()==='list' ? 'grid' : 'list' );
  });
  exBack.addEventListener('click', function(){
    if (!prefix) return;
    prefix = prefix.replace(/[^\/]+\/$/,'');
    updateControls();
    loadPrefix(prefix).then(render);
  });

  exBreadcrumb.addEventListener('click', function(e){
    var t = e.target;
    if (t && t.dataset && t.dataset.act === 'crumb-root'){
      prefix = '';
      updateControls();
      loadPrefix(prefix).then(render);
    } else if (t && t.dataset && t.dataset.act === 'crumb'){
      prefix = t.dataset.prefix || '';
      updateControls();
      loadPrefix(prefix).then(render);
    }
  });

  // Delegated clicks for folders + files
  document.getElementById('exModal').addEventListener('click', function(e){
    var t = e.target;
    // bubble to element with data-act if inner icon/text used
    while (t && t !== this && !t.dataset.act) t = t.parentElement;
    if (!t || t===this) return;

    var act = t.dataset.act;
    if (act === 'open-dir'){
      var d = t.dataset.dir || '';
      if (!d) return;
      prefix = prefix + d + '/';
      updateControls();
      loadPrefix(prefix).then(render);
    } else if (act === 'open-prev'){
      var idx = Number(t.dataset.idx || '0')|0;
      openPrev(idx);
    }
  });

  // Preview overlay
  exPrevClose.addEventListener('click', closePrev);
  exPrevMask.addEventListener('click', function(e){ if (e.target === exPrevMask) closePrev(); });
  exPrevLeft.addEventListener('click', function(){ navPrev(-1); });
  exPrevRight.addEventListener('click', function(){ navPrev(1); });
  exZoomIn.addEventListener('click', function(){ zoom = Math.min(5, zoom + 0.25); renderPreview(); });
  exZoomOut.addEventListener('click', function(){ zoom = Math.max(0.5, zoom - 0.25); renderPreview(); });
  exZoom1.addEventListener('click', function(){ zoom = 1; renderPreview(); });

  // Keyboard shortcuts in preview
  window.addEventListener('keydown', function(e){
    if (exPrevMask.style.display !== 'flex') return;
    if (e.key === 'Escape') closePrev();
    if (e.key === 'ArrowRight') navPrev(1);
    if (e.key === 'ArrowLeft') navPrev(-1);
    if (e.key === '+' || e.key === '='){ zoom = Math.min(5, zoom + 0.25); renderPreview(); }
    if (e.key === '-' || e.key === '_'){ zoom = Math.max(0.5, zoom - 0.25); renderPreview(); }
    if (e.key === '0'){ zoom = 1; renderPreview(); }
  });

})();
</script>
