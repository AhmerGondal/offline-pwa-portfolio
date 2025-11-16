<?php 
/* ogp_RT.php — Run Ticket (online-first hydration, offline-aware, per-ticket drafts_v2, outbox dedupe, S3 upload) */
declare(strict_types=1);

$activeitem="E";
$authorized = "P,A,O,T";
include('functions/ogp_session.php');

if (session_status() == PHP_SESSION_NONE) {
  session_start();
}
$user    = $_SESSION['ogp_user']  ?? '';
$role    = $_SESSION['ogp_role']  ?? '';
$group   = $_SESSION['ogp_group'] ?? '';
$message = $_SESSION['ogp_message'] ?? '';

include("functions/ogp_required.php");
ogLog("ogp_RT");

/* ---------- Params ---------- */
$LeaseID   = isset($_GET['LeaseID'])  ? (string)$_GET['LeaseID']  : "-1";
$Src       = isset($_GET['Src'])      ? (string)$_GET['Src']      : "-1";
$GaugeDate = isset($_GET['GaugeDate'])? (string)$_GET['GaugeDate']: "-1";
$GaugeID1  = isset($_GET['GaugeID1']) ? (string)$_GET['GaugeID1'] : "-1";
$GaugeID2  = isset($_GET['GaugeID2']) ? (string)$_GET['GaugeID2'] : "-1";

include('functions/ogp_queries.php');
include('functions/ogp_queries_rt.php');

/* --- Normalize and return a fetchable URL for DB imagelocation values. --- */
function imgSrc(string $img, string $baseDir): string {
  $raw = trim($img);
  if ($raw === '') return '';
  if (stripos($raw, 'http://') === 0 || stripos($raw, 'https://') === 0) return $raw;

  if (stripos($raw, 's3://') === 0) {
    $parts = parse_url($raw);
    $key = ltrim((string)($parts['path'] ?? ''), '/');
    if ($key !== '') {
      try { return FileManager::signedUrl($key, '+10 minutes'); } catch (Throwable $e) {
        error_log(date('c')." [ogp_RT] presign fail for s3uri {$key}: ".$e->getMessage());
      }
    }
  } else {
    try { return FileManager::signedUrl($raw, '+10 minutes'); } catch (Throwable $e) {
      error_log(date('c')." [ogp_RT] presign fail for key {$raw}: ".$e->getMessage());
    }
  }
  return rtrim($baseDir, '/').'/'.$raw; // legacy local path fallback
}
?>
<!DOCTYPE HTML>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta http-equiv="X-UA-Compatible" content="IE=edge">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="description" content="ogPumper">
  <meta name="keywords" content="">
  <meta name="author" content="ogEndeavors, LLC">
  <title>ogPumper - Run Ticket</title>

  <link href="https://<REDACTED_HOST>" integrity="sha384-AysaV+vQoT3kOAXZkl02PThvDr8HYKPZhNT5h/CXfBThSRXQ6jW5DO2ekP5ViFdi" crossorigin="anonymous" rel="stylesheet">
  <link href="https://<REDACTED_HOST>" rel="stylesheet">
  <link rel="stylesheet" href="https://<REDACTED_HOST>">
  <link rel="stylesheet" href="https://<REDACTED_HOST>">
  <link href="assets/css/toolkit-light.css" rel="stylesheet">
  <link href="assets/css/application.css" rel="stylesheet">
  <link href="assets/css/narrow-jumbotron.css" rel="stylesheet">
  <link href="styles/sticky-footer-navbar.css" rel="stylesheet">

  <style>
    body { width:1px; min-width:100%; *width:100%; }
    body > container { padding-top:60px; }
    input { text-align:right; width:80px; }
    input[type="time"], input[type="date"] { background-color:#fff; width:135px; height:25px; }
    input[type="file"] { width:260px; }
    input[readonly="readonly"] { tabindex:-1; }
    .row { padding-top:5px; }
    img { height:50px; width:50px; }
    .icon-bar { background-color:#1ca8dd; }
    .offline-pill { display:none; margin-left:8px; }
    .ogp-toast { position:fixed; left:50%; transform:translateX(-50%); bottom:16px; background:#111; color:#fff; padding:8px 14px; border-radius:6px; font-size:14px; z-index:2000; display:none; }
    .ogp-toast.show { display:block; }
  </style>

  <link rel="manifest" href="/manifest.json">
  <meta name="theme-color" content="#1ca8dd">
</head>
<body class="with-top-navbar">

<nav class="navbar navbar-fixed-top bg-faded" style="margin-bottom: 0px">
  <div class="navbar-brand">
    <h3>Run Ticket Entry<small><?php echo '   Logged in as: '.$user; ?></small></h3>
  </div>
  <div class="btn-toolbar">
    <div class="btn-toolbar-item" style="float:right;padding-right:30px">
      <button type="button" class="form-control dontprint" id="btnCancel" style="background:transparent;border:none;font-size:24px">
        <i class="material-icons">cancel</i>
      </button>
    </div>
    <span id="ogpOfflinePill" class="badge badge-danger offline-pill">Offline</span>
  </div>
</nav>

<div class="container-fluid container-fluid-spacious" style="padding-top:35px">
  <div class="row" style="padding-top:5px">
    <div class="col-xs-12">
      <h4><?php echo $LeaseName.'('.$LeaseID.')'; ?></h4>
    </div>
  </div>

  <div class="row">
    <div class="well" style="background:#f7f7f7">

      <form class="form-inline" action="ogp_submit_rt.php" method="POST" id="AddForm" name="AddForm" enctype="multipart/form-data">
        <input type="hidden" name="src" id="src" value="<?php echo isset($_GET['Src'])?$_GET['Src']:'-1'; ?>" />
        <input type="hidden" name="lact" id="lact" value="<?php echo $ShowLACT; ?>" />
        <input name="gaugeid1" type="hidden" id="gaugeid1" value="<?php echo $GaugeID1; ?>" />
        <input name="gaugeid2" type="hidden" id="gaugeid2" value="<?php echo $GaugeID2; ?>" />
        <input type="hidden" name="lid" id="lid" value="<?php echo $LeaseID; ?>" />
        <input name="imagefilename" type="hidden" id="imagefilename" value="" />
        <input type="hidden" name="gdate" id="gdate" value="<?php echo $GaugeDate; ?>" />
        <!-- NOTE: no hard-coded json=1; JS fetch sets Accept: application/json -->

<?php
/* ========================= EXISTING vs NEW =========================== */
if (($GaugeID1!='-1') and ($GaugeID2!='-1')) { // Existing Run Ticket
  $firstrow='Y'; $holdgravity=0; $holdtemp=0; $holdbsw=0;
  do {
    if ($firstrow=='Y') {
      $holdgravity=$row_getRunTkts['Gravity']; $holdtemp=$row_getRunTkts['Temp']; $holdbsw=$row_getRunTkts['BSWPct'];
?>
        <div class="row">
          <div class="col-xs-2"><h5>Action</h5></div>
          <div class="form-group col-xs-10" id="option-group" style="font-size:110%">
            <div class="form-check-inline">
              <input type="radio" class="form-check-input" name="optradio" id="optradio1" value="N" checked style="width:auto"/>
              <label class="form-check-label active" for="optradio1" style="margin-left:2px;">Insert/Edit Ticket</label>
            </div>
            <div class="form-check-inline">
              <input type="radio" class="form-check-input" name="optradio" id="optradio2" value="D" style="width:auto">
              <label class="form-check-label" for="optradio2" style="margin-left:2px;">Delete Ticket</label>
            </div>
          </div>
        </div>

        <div class="row">
          <div class="col-xs-2"><h5>Date</h5></div>
          <div class="col-xs-4"><input name="gaugedate" required type="date" value="<?php echo $row_getRunTkts['GaugeDate']; ?>" /></div>
        </div>

        <div class="row">
          <div class="col-xs-2"><h5>Time</h5></div>
          <div class="col-xs-4">
            <input name="gaugetime" id="gaugetime" required type="time" min="00:00" max="23:59" value="<?php echo $row_getRunTkts['fGaugeTime']; ?>" />
            <label class="form-check-label active" for="gaugetime" style="margin-left:2px;"><small>Multiple Run Tickets cannot be entered with the same time.</small></label>
          </div>
          <div class="col-xs-6">
            <select name="gaugetype">
              <option value="B" <?php if(($row_getRunTkts['GaugeType']=='B')||($row_getRunTkts['GaugeType']=='E')) echo ' selected=selected'; ?>>Run Before Pumper Gauge</option>
              <option value="R" <?php if(($row_getRunTkts['GaugeType']=='R')||($row_getRunTkts['GaugeType']=='W')) echo ' selected=selected'; ?>>Run After Pumper Gauge</option>
            </select>
          </div>
        </div>

        <div class="row">
          <div class="col-xs-2"><h5>Ticket # (required)</h5></div>
          <div class="col-xs-4"><input name="comments" required style="text-align:left" type="text" value="<?php echo $row_getRunTkts["Comment"];?>" /></div>
          <div class="col-xs-2"><h5>Product</h5></div>
          <div class="col-xs-4">
            <select name="tickettype">
              <option value="S" <?php if(($row_getRunTkts['GaugeType']=='B')||($row_getRunTkts['GaugeType']=='R')) echo ' selected=selected'; ?>>Sell Oil</option>
              <option value="B" <?php if(($row_getRunTkts['GaugeType']=='E')||($row_getRunTkts['GaugeType']=='W')) echo ' selected=selected'; ?>>BS&amp;W</option>
            </select>
          </div>
        </div>
        <hr/>

        <div class="row" style="background-color: <?php echo $clrOil; ?>">
          <div class="col-xs-2"><h5>Tank</h5></div>
          <div class="col-xs-10">
            <select name="tankid">
<?php do {
  echo '<option value="'.$row_getTanksForLease['TankID'].'"';
  if ($row_getRunTkts['TankID']==$row_getTanksForLease['TankID']) echo ' selected=selected';
  echo '>'.$row_getTanksForLease['TankID'].'</option>';
} while ($row_getTanksForLease = mysqli_fetch_assoc($getTanksForLease));
$rows = mysqli_num_rows($getTanksForLease);
if ($rows > 0) { mysqli_data_seek($getTanksForLease, 0); $row_getTanksForLease = mysqli_fetch_assoc($getTanksForLease); }
?>
            </select>
          </div>
        </div>

        <div class="row" style="background-color: <?php echo $clrOil; ?>">
          <div class="col-xs-2"><input name="opengaugeid" type="hidden" value="<?php echo $row_getRunTkts['GaugeID']; ?>" /><h5>Open</h5></div>
<?php if ($ShowLACT=='Y') { ?>
          <div class="col-xs-10"><input name="openlact" required type="number" min=0 max=99999999 style="text-align:right" value="<?php echo $row_getRunTkts["LMeter"]; ?>"/><small>meter</small></div>
<?php } else { ?>
          <div class="col-xs-6">
            <input name="opengaugeft" required type="number" min=0 max=30 style="text-align:right" value="<?php echo $row_getRunTkts['GaugeFt']; ?>" /><small>ft</small>
            <input name="opengaugein" required type="number" min=0.00 max=11.75 step=0.25 style="text-align:right" value="<?php echo $row_getRunTkts['GaugeIn']?>" /><small>in</small>
          </div>
          <div class="col-xs-4"><p><small>Specify inches as decimal</small></p></div>
<?php } ?>
        </div>
<?php
      $firstrow='N';
    } else { /* close row */ ?>
        <div class="row" style="background-color: <?php echo $clrOil; ?>">
          <div class="col-xs-2"><input name="closegaugeid" type="hidden" value="<?php echo $row_getRunTkts['GaugeID']; ?>" /><h5>Close</h5></div>
<?php if ($ShowLACT=='Y') { ?>
          <div class="col-xs-10"><input name="closelact" required type="number" min=0 max=99999999 style="text-align:right" value="<?php echo $row_getRunTkts["LMeter"]; ?>"/><small>meter</small></div>
<?php } else { ?>
          <div class="col-xs-6">
            <input name="closegaugeft" required type="number" min=0 max=30 style="text-align:right" value="<?php echo $row_getRunTkts['GaugeFt']; ?>" /><small>ft</small>
            <input name="closegaugein" required type="number" min=0.00 max=11.75 step=0.25 style="text-align:right" value="<?php echo $row_getRunTkts['GaugeIn']; ?>" /><small>in</small>
          </div>
          <div class="col-xs-4"><small>ex: 1.00, 1.25, 1.50, 1.75</small></div>
<?php } ?>
        </div>

        <div class="row" style="background-color: <?php echo $clrOil; ?>">
          <div class="col-xs-2"><h5>Override Bbls?</h5></div>
          <div class="col-xs-2">
            <select name="override" onchange="ShowOverride()" id="override_select">
              <option value="N" <?php if ($row_getRunTkts['Override']=='N') echo 'selected="selected"'; ?>>Calculate</option>
              <option value="Y" <?php if ($row_getRunTkts['Override']=='Y') echo 'selected="selected"'; ?>>Override</option>
            </select>
          </div>
          <div class="col-xs-4" id="override_div" style="display:none">
            <input name="overridebbls" type="number" min=0.00 max=999999.99 step=0.01 style="text-align:right;background-color:#FFE8E8" value="<?php echo $row_getRunTkts['OverrideBbls']; ?>" />
            <small>bbls override</small>
          </div>
          <div class="col-xs-4"><small>Select Override to manually enter bbls (ex: backgauge)</small></div>
        </div>

        <div class="row">
          <div class="col-xs-2"><h5>Gravity</h5></div>
          <div class="col-xs-10"><input name="gravity" type="number" min=0 max=100.0 step=0.1 style="text-align:right" value="<?php echo $holdgravity; ?>" /><small>(example: 40.0)</small></div>
        </div>

        <div class="row">
          <div class="col-xs-2"><h5>Temp</h5></div>
          <div class="col-xs-10"><input name="temp" type="number" min=0 max=200 style="text-align:right" value="<?php echo $holdtemp; ?>" /><small>&deg;F</small></div>
        </div>

        <div class="row">
          <div class="col-xs-2"><h5>BS&amp;W</h5></div>
          <div class="col-xs-10"><input name="bsw" type="number" min=0 max=100.000 step=0.0001 style="text-align:right" value="<?php echo $holdbsw; ?>" /><small>&#37;  (example: 0.3)</small></div>
        </div>

<?php if ($UseImages=='Y') { ?>
        <div class="row"></div>
        <div class="row">
          <div class="col-xs-2"></div>
          <div class="col-xs-10">
            <input type="file" id="image_upload" name="image_upload" accept=".jpg, .jpeg, .png, .pdf" capture="environment"/>
          </div>
        </div>
        <div class="row">
          <div class="col-xs-2"></div>
          <div class="col-xs-10">
            <div class="preview">
              <p><img id="image_preview" <?php if ($totalRows_getImg > 0): ?>src="<?= htmlspecialchars(imgSrc($row_getImg['imagelocation'], $imagesPath)) ?>"<?php endif; ?>/></p>
            </div>
          </div>
        </div>
<?php } ?>

<?php
    } /* end else close row */
  } while ($row_getRunTkts = mysqli_fetch_assoc($getRunTkts));
} else { // New Run Ticket
?>
        <div class="form-group col-xs-10" id="option-group" style="font-size:110%" hidden>
          <div class="form-check-inline">
            <input type="radio" class="form-check-input" name="optradio" id="optradio1" value="N" checked style="width:auto"/>
            <label class="form-check-label active" for="optradio1" style="margin-left:2px;">Insert/Edit Ticket</label>
          </div>
          <div class="form-check-inline">
            <input type="radio" class="form-check-input" name="optradio" id="optradio2" value="D" style="width:auto">
            <label class="form-check-label" for="optradio2" style="margin-left:2px;">Delete Ticket</label>
          </div>
        </div>

        <input name="gaugeid1" type="hidden" id="gaugeid1" value="<?php echo $GaugeID1; ?>" />
        <input name="gaugeid2" type="hidden" id="gaugeid2" value="<?php echo $GaugeID2; ?>" />

        <div class="row">
          <div class="col-xs-2"><h5>Date</h5></div>
          <div class="col-xs-4"><input name="gaugedate" required type="date" value="<?php echo $GaugeDate; ?>" /></div>
        </div>

        <div class="row">
          <div class="col-xs-2"><h5>Time</h5></div>
          <div class="col-xs-4">
            <input name="gaugetime" required type="time" min="00:00" max="23:59" value="00:00"/>
            <label class="form-check-label active" for="gaugetime" style="margin-left:2px;"><small>Multiple Run Tickets cannot be entered with the same time.</small></label>
          </div>
          <div class="col-xs-6">
            <select name="gaugetype">
              <option value="B" selected="selected">Run Before Pumper Gauge</option>
              <option value="R">Run After Pumper Gauge</option>
            </select>
          </div>
        </div>

        <div class="row">
          <div class="col-xs-2"><h5>Ticket # (required)</h5></div>
          <div class="col-xs-4"><input name="comments" required style="text-align:left" type="text" /></div>
          <div class="col-xs-2"><h5>Product</h5></div>
          <div class="col-xs-4">
            <select name="tickettype">
              <option value="S" selected="selected">Sell Oil</option>
              <option value="B">BS&amp;W</option>
            </select>
          </div>
        </div>

        <div class="row" style="background-color: <?php echo $clrOil; ?>">
          <div class="col-xs-2"><h5>Tank</h5></div>
          <div class="col-xs-10">
            <select name="tankid">
<?php do {
  echo '<option value="'.$row_getTanksForLease['TankID'].'"';
  if (($GaugeID1!='-1') and ($row_getRunTkts['TankID']==$row_getTanksForLease['TankID'])) echo ' selected=selected';
  echo '>'.$row_getTanksForLease['TankID'].'</option>';
} while ($row_getTanksForLease = mysqli_fetch_assoc($getTanksForLease));
$rows = mysqli_num_rows($getTanksForLease);
if ($rows > 0) { mysqli_data_seek($getTanksForLease, 0); $row_getTanksForLease = mysqli_fetch_assoc($getTanksForLease); }
?>
            </select>
          </div>
        </div>

        <div class="row" style="background-color: <?php echo $clrOil; ?>">
          <div class="col-xs-2"><h5>Open</h5></div>
<?php if ($ShowLACT=='Y') { ?>
          <div class="col-xs-10"><input name="openlact" required type="number" min=0 max=99999999 style="text-align:right" value=0 /><small>meter</small></div>
<?php } else { ?>
          <div class="col-xs-6">
            <input name="opengaugeft" required type="number" min=0 max=30 style="text-align:right" value=0 /><small>ft</small>
            <input name="opengaugein" required type="number" min=0.00 max=11.75 step=0.25 style="text-align:right" value=0.00 /><small>in</small>
          </div>
          <div class="col-xs-4"><small>Specify inches as decimal</small></div>
<?php } ?>
        </div>

        <div class="row" style="background-color: <?php echo $clrOil; ?>">
          <div class="col-xs-2"><h5>Close</h5></div>
<?php if ($ShowLACT=='Y') { ?>
          <div class="col-xs-10"><input name="closelact" required type="number" min=0 max=99999999 style="text-align:right" value=0 /><small>meter</small></div>
<?php } else { ?>
          <div class="col-xs-6">
            <input name="closegaugeft" required type="number" min=0 max=30 style="text-align:right" value=0 /><small>ft</small>
            <input name="closegaugein" required type="number" min=0.00 max=11.75 step=0.25 style="text-align:right" value=0.00 /><small>in</small>
          </div>
          <div class="col-xs-4"><small>ex: 1.00, 1.25, 1.50, 1.75</small></div>
<?php } ?>
        </div>

        <div class="row" style="background-color: <?php echo $clrOil; ?>">
          <div class="col-xs-2"><h5>Override Bbls?</h5></div>
          <div class="col-xs-2">
            <select name="override" onchange="ShowOverride()" id="override_select">
              <option value="N" selected="selected"> Calculate</option>
              <option value="Y"> Override</option>
            </select>
          </div>
          <div class="col-xs-4" id="override_div" style="display:none">
            <input name="overridebbls" type="number" min=0.00 max=999999.99 step=0.01 style="text-align:right;background-color:#FFE8E8" value=0.00 />
            <small>bbls override</small>
          </div>
          <div class="col-xs-4"><small>Select Override to manually enter bbls (ex: backgauge)</small></div>
        </div>

        <div class="row">
          <div class="col-xs-2"><h5>Gravity</h5></div>
          <div class="col-xs-10"><input name="gravity" required type="number" min=0 max=100.0 step=0.1 style="text-align:right" value=0.0 /><small>(example: 40.0)</small></div>
        </div>

        <div class="row">
          <div class="col-xs-2"><h5>Temp</h5></div>
          <div class="col-xs-10"><input name="temp" required type="number" min=0 max=200 style="text-align:right" value=0 /><small>&deg;F</small></div>
        </div>

        <div class="row">
          <div class="col-xs-2"><h5>BS&amp;W</h5></div>
          <div class="col-xs-10"><input name="bsw" required type="number" min=0 max=100.000 step=0.0001 style="text-align:right" value=0.000 /><small>&#37;  (example: 0.3)</small></div>
        </div>

<?php if ($UseImages=='Y') { ?>
        <div class="row"></div>
        <div class="row">
          <div class="col-xs-2"></div>
          <div class="col-xs-10">
            <input type="file" id="image_upload" name="image_upload" accept=".jpg, .jpeg, .png, .pdf" capture="environment"/>
          </div>
        </div>
        <div class="row">
          <div class="col-xs-2"></div>
          <div class="col-xs-10">
            <div class="preview"><p><img id="image_preview"/></p></div>
          </div>
        </div>
<?php } ?>

<?php } /* end new */ ?>

        <div style="text-align:center;margin-top:15px">
          <button type="submit" id="submitbtn" class="btn btn-primary btn-lg" style="display:block;margin:0 auto">Submit</button>
        </div>
      </form>

    </div>
  </div>
</div>

<div id="ogpToast" class="ogp-toast" role="status" aria-live="polite"></div>

<?php include("ogp_Footer.php"); ?>
<script>
/* jQuery-ready tweaks (selectionStart guard on <input type="number">) */
$(document).ready(function(){
  // Keep hidden gdate synchronized with visible gaugedate for correctness
  const gdateHidden = document.getElementById('gdate');
  const gdateVisible = document.querySelector('input[name="gaugedate"]');
  if (gdateHidden && gdateVisible) {
    gdateVisible.addEventListener('change', ()=>{ gdateHidden.value = gdateVisible.value || gdateHidden.value; });
  }

  // Select on click for text-like fields only
  $('input[type!=hidden]').on('click', function(){
    const t = (this.type||'').toLowerCase();
    if (['text','email','tel','url','search','password'].includes(t)) {
      if (typeof this.select === 'function') this.select();
    }
  });

  // Select-on-focus for text-like only
  $('input[type!=hidden]').focus(function(){
    const el = this;
    const t = (el.type||'').toLowerCase();
    if (!['text','email','tel','url','search','password'].includes(t)) return;
    setTimeout(function(){
      try {
        if (typeof el.setSelectionRange === 'function') {
          const v = (el.value||'');
          el.setSelectionRange(0, v.length);
        } else if (typeof el.select === 'function') {
          el.select();
        }
      } catch(_) {}
    },100);
  });
});
</script>

<script>
/* Image preview (client only) */
(function(){
  const input = document.querySelector('input[type="file"]');
  const preview = document.getElementById('image_preview');
  if (!input) return;
  input.addEventListener('change', (e)=>{
    const files = e.target.files || [];
    if (!files.length) return;
    const f = files[0];
    try {
      const rd = new FileReader();
      rd.onload = ()=>{ if (preview) preview.src = rd.result; };
      rd.readAsDataURL(f);
    } catch(_){}
  }, false);
})();
</script>

<script>
/* === S3 direct upload helper (online only; offline skips image upload) === */
async function downscaleIfNeeded(file, maxDim=1600, quality=0.75) {
  try {
    if (!/^image\//.test(file.type)) return file;
    const img = await new Promise((res, rej)=>{ const i=new Image(); i.onload=()=>res(i); i.onerror=rej; i.src=URL.createObjectURL(file); });
    const w=img.naturalWidth,h=img.naturalHeight, scale=Math.min(1, maxDim/Math.max(w,h));
    if (scale >= 1) return file;
    const c=document.createElement('canvas'); c.width=Math.round(w*scale); c.height=Math.round(h*scale);
    c.getContext('2d').drawImage(img,0,0,c.width,c.height);
    const blob = await new Promise(r=>c.toBlob(r,'image/jpeg',quality));
    return new File([blob], file.name.replace(/\.\w+$/, '.jpg'), {type:'image/jpeg'});
  } catch { return file; }
}
function putWithProgress(url, headers, file, onProgress){
  return new Promise((resolve,reject)=>{
    const xhr = new XMLHttpRequest();
    xhr.open('PUT', url, true);
    try { xhr.setRequestHeader('Content-Type', file.type||'application/octet-stream'); } catch(_){}
    if (headers) for (const [k,v] of Object.entries(headers)) { try { xhr.setRequestHeader(k, v); } catch(_){ } }
    xhr.upload.onprogress = (e)=>{ if (e.lengthComputable && typeof onProgress==='function') onProgress(e.loaded,e.total); };
    xhr.onload = ()=> (xhr.status>=200 && xhr.status<300) ? resolve() : reject(new Error('S3 PUT '+xhr.status));
    xhr.onerror = ()=> reject(new Error('S3 PUT network error'));
    xhr.send(file);
  });
}
async function directUploadToS3(file, leaseId){
  file = await downscaleIfNeeded(file, 1600, 0.75);
  const init = await fetch('ogp_image_put_init.php', { method:'POST', body:new URLSearchParams({ leaseId, filename:file.name }) }).then(r=>r.json());
  if (!init || !init.ok || !init.request || !init.request.url) throw new Error('Presign failed');
  await putWithProgress(init.request.url, init.request.headers, file);
  return init.key; // S3 key
}
</script>
<script>
/* === ogp_RT: ONLINE-FIRST hydration, offline queue + redirect to Entry + per-ticket drafts_v2 (outbox dedupe, v13 unified) === */
(function(){
  // ---- Form & page wiring ----
  const form = document.getElementById('AddForm');                      // must exist
  const submitBtn = document.getElementById('submitbtn') || form.querySelector('[type="submit"]');
  const LeaseIDEl = document.getElementById('lid');
  const LeaseID   = LeaseIDEl ? (LeaseIDEl.value || '') : '';
  const Src       = (document.getElementById('src')?.value || '').toString();
  const ShowLACT  = (document.getElementById('lact')?.value || 'N') === 'Y';

  // Helpers to read CURRENT date/time/ticket from form (not initial)
  function currentDate(){ const el=document.querySelector('input[name="gaugedate"]'); return (el && el.value)|| (document.getElementById('gdate')?.value||''); }
  function currentTime(){ const el=document.querySelector('input[name="gaugetime"]'); return (el && el.value)||'00:00'; }
  function currentTicket(){ const el=document.querySelector('input[name="comments"]'); return el && el.value ? String(el.value).trim() : ''; }

  // ---- URL params ----
  const urlParams = new URLSearchParams(location.search);
  const TicketParam = (urlParams.get('Ticket') || '').trim();
  const GaugeID1Param = (urlParams.get('GaugeID1') || '').trim();
  const GaugeID2Param = (urlParams.get('GaugeID2') || '').trim();
  const isEditingExisting = (GaugeID1Param && GaugeID1Param !== '-1') && (GaugeID2Param && GaugeID2Param !== '-1');

  // ---- IDB helpers (drafts_v2 keyed per ticket) ----
  const DB_NAME='ogp-offline', DB_VERSION=12;
  const STORE_DRAFTS='drafts_v2', STORE_OUTBOX='outbox', STORE_RT_MAP='rt_map';

  function openDB(){
    return new Promise((res)=>{ try{
      const r=indexedDB.open(DB_NAME, DB_VERSION);
      r.onupgradeneeded=()=>{const db=r.result;
        // drafts_v2: keyPath ['LeaseID','GaugeDate','ticket']
        if(!db.objectStoreNames.contains(STORE_DRAFTS)){
          const s=db.createObjectStore(STORE_DRAFTS,{keyPath:['LeaseID','GaugeDate','ticket']});
          try{s.createIndex('byLease','LeaseID',{unique:false});}catch(_){}
          try{s.createIndex('byTicket',['LeaseID','GaugeDate','ticket'],{unique:true});}catch(_){}
        }
        if(!db.objectStoreNames.contains(STORE_OUTBOX)){
          db.createObjectStore(STORE_OUTBOX,{keyPath:'id',autoIncrement:true});
        }
        if(!db.objectStoreNames.contains(STORE_RT_MAP)){
          const s=db.createObjectStore(STORE_RT_MAP,{keyPath:['LeaseID','GaugeDate','ticket']});
          try{s.createIndex('byDay',['LeaseID','GaugeDate'],{unique:false});}catch(_){}
        } else {
          try{
            const s=r.transaction.objectStore(STORE_RT_MAP);
            if(!s.indexNames.contains('byDay')) s.createIndex('byDay',['LeaseID','GaugeDate'],{unique:false});
          }catch(_){}
        }
      };
      r.onsuccess=()=>res(r.result||null); r.onerror=()=>res(null);
    }catch(_){ res(null); }});
  }

  function idbGetExactDraft(db, leaseId, date, ticket){
    return new Promise(res=>{
      if(!ticket){ res(null); return; }
      try{
        const tx=db.transaction(STORE_DRAFTS,'readonly');
        const rq=tx.objectStore(STORE_DRAFTS).get([leaseId,date,ticket]);
        rq.onsuccess=()=>res(rq.result||null); rq.onerror=()=>res(null);
      }catch(_){res(null);}
    });
  }
  function idbPutDraft(db, payload){
    return new Promise(res=>{
      try{
        const tx=db.transaction(STORE_DRAFTS,'readwrite');
        tx.objectStore(STORE_DRAFTS).put(payload);
        tx.oncomplete=()=>res(true); tx.onerror=()=>res(false);
      }catch(_){res(false);}
    });
  }
  function idbDelExactDraft(db, leaseId, date, ticket){
    return new Promise(res=>{
      try{
        const tx=db.transaction(STORE_DRAFTS,'readwrite');
        tx.objectStore(STORE_DRAFTS).delete([leaseId,date,ticket]);
        tx.oncomplete=()=>res(true); tx.onerror=()=>res(false);
      }catch(_){res(false);}
    });
  }
  function idbAllOutbox(db){
    return new Promise(res=>{
      try{
        const tx=db.transaction(STORE_OUTBOX,'readonly');
        const rq=tx.objectStore(STORE_OUTBOX).getAll();
        rq.onsuccess=()=>res(rq.result||[]); rq.onerror=()=>res([]);
      }catch(_){res([]);}
    });
  }

  // ---- Matrix snapshot/apply ----
  function snapshotFormMatrix(formEl){
    const els = formEl.querySelectorAll('input[name],textarea[name],select[name]');
    const map = {};
    els.forEach(el=>{
      const name=el.name; if(!name) return;
      if(!map[name]) map[name]=[];
      const tag = el.tagName.toLowerCase();
      const type= (el.type||'').toLowerCase();
      let value=null, checked=null;
      if(tag==='select' && el.multiple){
        value = Array.from(el.selectedOptions).map(o=>o.value);
      } else if(type==='checkbox'){
        value = el.value || 'on'; checked = !!el.checked;
      } else if(type==='radio'){
        value = el.value; checked = !!el.checked;
      } else {
        value = el.value;
      }
      map[name].push({tag,type,value,checked});
    });
    return { matrix: map, updatedAt: Date.now() };
  }
  function applyMatrixConservative(matrix){
    if(!matrix) return;
    const isEmptyLike=(el)=>{
      const t=(el.type||'').toLowerCase();
      const v=(el.value ?? '').toString().trim();
      if (t==='number') return v==='' || v==='0' || v==='0.0' || v==='0.00' || v==='0.000';
      return v==='';
    };
    for(const [name, arr] of Object.entries(matrix)){
      const nodes = document.querySelectorAll(`[name="${CSS.escape(name)}"]`);
      if(!nodes.length) continue;
      arr.forEach((entry, idx)=>{
        const el = nodes[idx]; if(!el) return;
        if (!isEmptyLike(el)) return;
        const tag =(entry.tag||'').toLowerCase();
        const type=(entry.type||'').toLowerCase();
        if(tag==='select' && el.multiple && Array.isArray(entry.value)){
          for(const opt of el.options){ opt.selected = entry.value.includes(opt.value); }
        } else if(type==='checkbox'){
          el.checked = !!entry.checked;
        } else if(type==='radio'){
          el.checked = !!entry.checked;
        } else {
          if(entry.value != null) el.value = entry.value;
        }
      });
    }
    if (typeof window.ShowOverride==='function') window.ShowOverride();
  }
  function applyMatrix(matrix){
    if(!matrix) return;
    for(const [name, arr] of Object.entries(matrix)){
      const nodes = document.querySelectorAll(`[name="${CSS.escape(name)}"]`);
      if(!nodes.length) continue;
      arr.forEach((entry, idx)=>{
        const el = nodes[idx]; if(!el) return;
        const type=(entry.type||'').toLowerCase();
        const tag =(entry.tag||'').toLowerCase();
        if(tag==='select' && el.multiple && Array.isArray(entry.value)){
          for(const opt of el.options){ opt.selected = entry.value.includes(opt.value); }
        } else if(type==='checkbox'){
          el.checked = !!entry.checked;
        } else if(type==='radio'){
          el.checked = !!entry.checked;
        } else {
          if(entry.value != null) el.value = entry.value;
        }
      });
    }
    if (typeof window.ShowOverride==='function') window.ShowOverride();
  }

  // ---- Entry redirect builder (reads CURRENT form values) ----
  function entryRedirectURL(){
    const date = currentDate();
    const srcParam = Src ? '&Src='+encodeURIComponent(Src.charAt(0)) : '';
    return `ogp_Entry.php?LeaseID=${encodeURIComponent(LeaseID)}&GaugeDate=${encodeURIComponent(date)}${srcParam}`;
  }

  // ---------- NEW: offline-friendly navigation helpers ----------
  async function isHtmlCached(url){
    try{
      const req = new Request(url, { method:'GET', credentials:'include' });
      const res = await caches.match(req);
      if (!res) return false;
      const ct = (res.headers.get('content-type') || '').toLowerCase();
      return ct.includes('text/html');
    }catch(_){ return false; }
  }
  async function warmEntryIfOnline(){
    try{
      if (!navigator.onLine) return;
      const url = entryRedirectURL();
      const req = new Request(url, { method:'GET', credentials:'include', cache:'reload' });
      const res = await fetch(req);
      if (res && res.ok && ((res.headers.get('content-type')||'').toLowerCase().includes('text/html'))) {
        const cache = await caches.open('ogp-dyn-v13'); // unified to v13
        try { await cache.put(req, res.clone()); } catch(_){}
      }
    }catch(_){}
  }
  async function navigateToEntryPreferHtml(){
    const url = entryRedirectURL();
    if (navigator.onLine) { location.replace(url); return; }
    if (await isHtmlCached(url)) { location.replace(url); return; }
    showToast('Saved offline. Entry page is not cached; staying on Run Ticket.');
  }

  // Warm Entry proactively when online and when date changes
  (function setupWarmers(){
    warmEntryIfOnline(); // initial
    const dateEl = document.querySelector('input[name="gaugedate"]');
    if (dateEl) dateEl.addEventListener('change', warmEntryIfOnline);
  })();

  // After an offline submit, remember where to go once back online
  window.addEventListener('online', ()=>{
    const pending = localStorage.getItem('ogp.lastRedirectAfterSubmit');
    if (pending) {
      localStorage.removeItem('ogp.lastRedirectAfterSubmit');
      location.replace(pending);
    }
  });

  // ---- Hydration sources (used OFFLINE ONLY per ONLINE-FIRST policy) ----
  function normalizeDateStr(s){
    if (/^\d{4}-\d{2}-\d{2}$/.test(s)) return s;
    try{ const d=new Date(s); if(!isNaN(d)) return d.toISOString().slice(0,10);}catch(_){}
    return '';
  }
  function formArrayToMap(arr){ const m={}; for(const [k,v] of arr) if(m[k]==null) m[k]=v; return m; }
  function taskFields(t){
    if (!t) return {};
    if (Array.isArray(t.form)) return formArrayToMap(t.form);
    if (t.json && typeof t.json==='object') return t.json;
    return {};
  }
  function matrixFromFields(f){
    const gd = normalizeDateStr(f.gdate||f.gaugedate||currentDate());
    const m={};
    const set=(n,v,tag='input',type='text')=>{
      if (v==null) return;
      if (!m[n]) m[n]=[];
      m[n].push({tag,type,value:String(v)});
    };
    set('gdate',      gd,'input','hidden');
    set('gaugedate',  gd,'input','date');
    set('gaugetime',  f.gaugetime||currentTime(),'input','time');
    set('gaugetype',  f.gaugetype||'B','select','');
    set('tickettype', f.tickettype||'S','select','');
    set('tankid',     f.tankid||'','select','');
    set('comments',   f.comments||'','input','text');
    set('lid',        f.lid||f.LeaseID||LeaseID,'input','hidden');
    set('gaugeid1',   f.gaugeid1||'-1','input','hidden');
    set('gaugeid2',   f.gaugeid2||'-1','input','hidden');

    if (ShowLACT){
      set('openlact',  f.openlact ?? f.openlmeter ?? 0,'input','number');
      set('closelact', f.closelact ?? f.closelmeter ?? 0,'input','number');
    } else {
      set('opengaugeft',  f.opengaugeft ?? 0,'input','number');
      set('opengaugein',  f.opengaugein ?? 0,'input','number');
      set('closegaugeft', f.closegaugeft ?? 0,'input','number');
      set('closegaugein', f.closegaugein ?? 0,'input','number');
    }
    set('gravity',      f.gravity ?? 0,'input','number');
    set('temp',         f.temp    ?? 0,'input','number');
    set('bsw',          f.bsw     ?? 0,'input','number');
    set('override',     f.override || 'N','select','');
    set('overridebbls', f.overridebbls ?? 0,'input','number');
    return m;
  }

  async function hydrateFromSW(leaseId, date, ticket){
    try{
      const u=new URL('/__sw/drafts', location.origin);
      u.searchParams.set('LeaseID', leaseId); u.searchParams.set('GaugeDate', date);
      if (ticket) u.searchParams.set('Ticket', ticket);
      const r=await fetch(u.toString(), {cache:'no-store'});
      if(!r.ok) return false;
      const j=await r.json(); if (!j) return false;
      const draftTicket = (j.ticket||'').trim();
      if (ticket && draftTicket && draftTicket !== ticket) return false;
      if (j.matrix){ if (isEditingExisting) applyMatrixConservative(j.matrix); else applyMatrix(j.matrix); return true; }
      return false;
    }catch{ return false; }
  }
  async function hydrateFromIDBExact(leaseId, date, ticket){
    if(!ticket) return false;
    const db=await openDB(); if(!db) return false;
    const d=await idbGetExactDraft(db, leaseId, date, ticket);
    if (d && d.matrix){ applyMatrix(d.matrix); return true; }
    return false;
  }
  async function hydrateFromOutbox(leaseId, date, ticket){
    const db=await openDB(); if(!db) return false;
    let tasks = await idbAllOutbox(db);
    if (!Array.isArray(tasks) || !tasks.length) {
      try { tasks = JSON.parse(localStorage.getItem('ogp.outbox')||'[]') || []; } catch(_) { tasks=[]; }
    }
    for (const t of tasks){
      if (!t || !t.url || !/ogp_submit_rt\.php$/i.test(t.url)) continue;
      const f = taskFields(t);
      const lid=(f.lid||f.LeaseID||''); if (String(lid)!==String(leaseId)) continue;
      const gd = normalizeDateStr(f.gdate||f.gaugedate||''); if (gd!==String(date)) continue;
      const ticketFromTask = String(f.comments||'').trim();
      if (ticket && (ticketFromTask !== ticket)) continue;
      const matrix = matrixFromFields(f);
      if (isEditingExisting) applyMatrixConservative(matrix); else applyMatrix(matrix);
      try { await idbPutDraft(db, { LeaseID: leaseId, GaugeDate: date, ticket: ticketFromTask, matrix, updatedAt: Date.now() }); } catch(_){}
      return true;
    }
    return false;
  }

  // === ONLINE-FIRST: only hydrate from drafts when OFFLINE ===
  async function hydrate(){
    if (navigator.onLine) { // ONLINE-FIRST guard
      return; // Respect server-rendered state; do not apply drafts
    }
    const leaseId = LeaseID;
    const date = currentDate();
    const ticket = TicketParam || currentTicket();
    if (await hydrateFromIDBExact(leaseId, date, ticket)) return;
    if (await hydrateFromSW(leaseId, date, ticket)) return;
    if (await hydrateFromOutbox(leaseId, date, ticket)) return;
    // No generic fill — avoids wrong-ticket bleed
  }

  // ---- Save-as-you-type (per-ticket only; always allowed; drafts used only offline)
  function scheduleSave(){
    let t=null;
    return async ()=>{ if (t) clearTimeout(t);
      t=setTimeout(async ()=>{
        const ticket = currentTicket();
        if (!ticket) return; // per-ticket drafts only
        const snap=snapshotFormMatrix(form);
        const db=await openDB(); if(!db) return;
        const payload = { LeaseID: LeaseID, GaugeDate: currentDate(), ticket, matrix: snap.matrix, updatedAt: Date.now() };
        await idbPutDraft(db, payload);
        // also mirror into rt_map so Entry panel reflects this ticket immediately
        try{
          const tx=db.transaction(STORE_RT_MAP,'readwrite');
          tx.objectStore(STORE_RT_MAP).put({
            LeaseID:String(LeaseID),
            GaugeDate:String(currentDate()),
            ticket,
            status:'queued',
            gaugeid1:Number(snap.matrix.gaugeid1?.[0]?.value||-1),
            gaugeid2:Number(snap.matrix.gaugeid2?.[0]?.value||-1),
            time:String(snap.matrix.gaugetime?.[0]?.value||''),
            matrix:snap.matrix,
            updatedAt:Date.now()
          });
        }catch(_){}
      }, 150);
    };
  }

  // ---- Minimal offline UX ----
  const toast = document.getElementById('ogpToast');
  function showToast(msg){ if(!toast) return; toast.textContent=msg; toast.classList.add('show'); setTimeout(()=>toast.classList.remove('show'), 2200); }
  function pill(show){ var el=document.getElementById('ogpOfflinePill'); if(!el) return; el.style.display=show?'inline-block':'none'; }
  addEventListener('online', ()=>pill(false));
  addEventListener('offline',()=>pill(true));
  if (navigator.onLine===false) pill(true);

  if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register('/sw.js',{scope:'/'}).catch(()=>{});
    navigator.serviceWorker.addEventListener('message', (ev)=>{
      const d = ev.data || {};
      if (d.type === 'OUTBOX_FLUSHED') {
        if (d.completed && d.completed.length) {
          showToast('Saved run ticket online.');
          if (d.lastRedirect) { location.replace(d.lastRedirect); }
        }
      }
    });
  }

  // ---- Submit handler: online JSON-first; offline queue (with outbox de-dupe) ----
  async function queueOffline(fd){
    // Persist exact draft (per ticket) + mirror to rt_map
    try{
      const db=await openDB(); if (db){
        const snap=snapshotFormMatrix(form);
        const ticket = currentTicket();
        if (ticket) {
          const payload = { LeaseID: LeaseID, GaugeDate: currentDate(), ticket, matrix: snap.matrix, updatedAt: Date.now() };
          await idbPutDraft(db, payload);
          try{
            const tx=db.transaction(STORE_RT_MAP,'readwrite');
            tx.objectStore(STORE_RT_MAP).put({
              LeaseID:String(LeaseID),
              GaugeDate:String(currentDate()),
              ticket,
              status:'queued',
              gaugeid1:Number(snap.matrix.gaugeid1?.[0]?.value||-1),
              gaugeid2:Number(snap.matrix.gaugeid2?.[0]?.value||-1),
              time:String(snap.matrix.gaugetime?.[0]?.value||''),
              matrix:snap.matrix,
              updatedAt:Date.now()
            });
          }catch(_){}
        }
      }
    }catch{}

    // Serializable payload (skip File)
    const pairs = [];
    let ticketForMeta = '';
    fd.forEach((v,k)=>{ if (v instanceof File) return; if (k==='comments') ticketForMeta = String(v); pairs.push([k, String(v)]); });

    const redirectAfter = entryRedirectURL();
    const task = { url:'ogp_submit_rt.php', method:'POST', form:pairs, headers:{'Accept':'application/json','X-OGP-No-Redirect':'1'}, meta:{ redirect: redirectAfter, ticket: ticketForMeta, LeaseID: LeaseID, GaugeDate: currentDate() }, createdAt: Date.now() };

    // Outbox de-dupe by (url, LeaseID, GaugeDate, ticket)
    try{
      const db=await openDB(); if (db) {
        const all=await idbAllOutbox(db);
        const match = (all||[]).find(x=>{
          if (!x || !x.url || !x.meta) return false;
          if (!/ogp_submit_rt\.php$/i.test(x.url)) return false;
          return String(x.meta.LeaseID)===String(task.meta.LeaseID) &&
                 String(x.meta.GaugeDate)===String(task.meta.GaugeDate) &&
                 String((x.meta.ticket||'').trim())===String((task.meta.ticket||'').trim());
        });
        if (match) {
          // Replace existing (simple: delete and re-add)
          await new Promise((res)=>{ const tx=db.transaction(STORE_OUTBOX,'readwrite'); tx.objectStore(STORE_OUTBOX).delete(match.id); tx.oncomplete=()=>res(); tx.onerror=()=>res(); });
        }
        await new Promise((res)=>{ const tx=db.transaction(STORE_OUTBOX,'readwrite'); tx.objectStore(STORE_OUTBOX).add(task); tx.oncomplete=()=>res(); tx.onerror=()=>res(); });
        showToast(match?'Updated offline draft in outbox.':'Saved offline. Will sync automatically.');
      } else {
        // Fallback: localStorage
        const k='ogp.outbox'; const arr = JSON.parse(localStorage.getItem(k)||'[]');
        const i = (arr||[]).findIndex(x=> x && x.url && /ogp_submit_rt\.php$/.test(x.url) && x.meta && x.meta.LeaseID===task.meta.LeaseID && x.meta.GaugeDate===task.meta.GaugeDate && (x.meta.ticket||'')===(task.meta.ticket||''));
        if (i>=0) arr[i]=task; else arr.push(task);
        localStorage.setItem(k, JSON.stringify(arr||[]));
        showToast('Saved offline (fallback). Open app online to sync.');
      }
    }catch(_){}

    // Nudge SW sync if available
    try {
      const reg = await navigator.serviceWorker.ready;
      if ('sync' in reg) reg.sync.register('ogp-flush');
    } catch(_){}
  }

  form.addEventListener('submit', async function(e){
    e.preventDefault();
    if (submitBtn){ submitBtn.disabled = true; submitBtn.textContent = 'Submitting…'; }

    // Optional image — only when online
    const fileInput = document.getElementById('image_upload');
    if (navigator.onLine && fileInput && fileInput.files && fileInput.files.length) {
      try {
        const file = fileInput.files[0];
        const leaseId = LeaseID || 'unknown';
        const key = await directUploadToS3(file, leaseId);
        document.getElementById('imagefilename').value = key;
      } catch (err) {
        console.warn('Direct S3 upload failed:', err);
        try {
          const fd2 = new FormData(); fd2.append('file', fileInput.files[0]);
          const data = await fetch('ogp_image_get.php', { method:'POST', body:fd2 }).then(r=>r.json());
          document.getElementById('imagefilename').value = data.message || '';
          if (data.s3) { const img = document.getElementById('image_preview'); if (img) img.src = data.s3; }
        } catch (fallbackErr) {
          console.warn('Legacy image relay failed:', fallbackErr);
        }
      }
    }

    const fd = new FormData(form);

    // ---------- OFFLINE: queue + only navigate if cached HTML exists ----------
    if (!navigator.onLine) {
      await queueOffline(fd);

      const entryUrl = entryRedirectURL();
      // Remember for auto-redirect once back online
      try { localStorage.setItem('ogp.lastRedirectAfterSubmit', entryUrl); } catch(_){}

      if (await isHtmlCached(entryUrl)) {
        location.replace(entryUrl);
      } else {
        showToast('Saved offline. Entry page not cached; staying here.');
        if (submitBtn){ submitBtn.disabled = false; submitBtn.textContent = 'Submit'; }
        // Keep user on RT; no JSON page.
      }
      return;
    }

    // ---------- ONLINE: JSON-first then redirect ----------
    try {
      const resp = await fetch(form.action || 'ogp_submit_rt.php', { method:'POST', body:fd, credentials:'include', headers:{'Accept':'application/json','X-Requested-With':'fetch'} });
      if (resp.ok) {
        let j=null; try { j = await resp.json(); } catch(_){}
        // On success: clear this exact per-ticket draft (if any)
        try{
          const db=await openDB(); if(db){
            const ticket = currentTicket();
            if (ticket) await idbDelExactDraft(db, LeaseID, currentDate(), ticket);
          }
        }catch(_){}
        if (j && (j.ok || j.success==='yes') && j.redirect) {
          location.replace(j.redirect); return;
        }
        location.replace(entryRedirectURL()); return;
      }
      // Server error → keep as draft and queue
      showToast('Server error; saved draft locally.');
      await queueOffline(fd);
      // Prefer HTML cache if available; otherwise stay
      if (await isHtmlCached(entryRedirectURL())) {
        location.replace(entryRedirectURL());
      } else {
        if (submitBtn){ submitBtn.disabled = false; submitBtn.textContent = 'Submit'; }
      }
    } catch (err) {
      // Network error → queue & prefer cached HTML
      await queueOffline(fd);
      if (await isHtmlCached(entryRedirectURL())) {
        location.replace(entryRedirectURL());
      } else {
        showToast('Saved offline. Entry page not cached; staying here.');
        if (submitBtn){ submitBtn.disabled = false; submitBtn.textContent = 'Submit'; }
      }
    }
  });

  // Cancel button: prefer cached Entry HTML (don’t show JSON in offline)
  document.getElementById('btnCancel').addEventListener('click', function(){
    navigateToEntryPreferHtml();
  });

  // Override UI toggle
  window.ShowOverride = function(){
    const sel = document.getElementById('override_select');
    const div = document.getElementById('override_div');
    if (!sel || !div) return;
    div.style.display = (sel.value === 'Y') ? 'block' : 'none';
  };

  // Draft save on change (per-ticket only)
  const debouncedSave = scheduleSave();
  form.addEventListener('input',  debouncedSave);
  form.addEventListener('change', debouncedSave);

  // === ONLINE-FIRST kickoff: hydrate only when OFFLINE ===
  if (document.readyState==='loading'){
    document.addEventListener('DOMContentLoaded', ()=>{
      if (navigator.onLine) {
        ShowOverride();
      } else {
        hydrate().then(()=>ShowOverride());
      }
    });
  } else {
    if (navigator.onLine) {
      ShowOverride();
    } else {
      hydrate().then(()=>ShowOverride());
    }
  }
})();
</script>



<script>
/* === Network-first self-refresh, then dynamic-cache this page for offline (v13 unified) === */
(async function warmThisPage(){
  try{
    if (!navigator.onLine) return;
    const req = new Request(location.href, { method:'GET', credentials:'include', cache:'reload' });
    const res = await fetch(req);
    if (res && res.ok) {
      const cache = await caches.open('ogp-dyn-v13');
      try { await cache.put(req, res.clone()); } catch(_){}
      if (navigator.serviceWorker && navigator.serviceWorker.controller){
        try { navigator.serviceWorker.controller.postMessage({ type:'PAGE_WARMED', url: location.href, via:'network-first' }); } catch(_){}
      }
    }
  } catch(_) { /* noop */ }
})();
</script>


</body>
</html>
