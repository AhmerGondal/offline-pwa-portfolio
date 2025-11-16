<?php
declare(strict_types=1);

/*───────────────────────────────────────────────────────────────────
  ogp_submit_entry.php — robust Gauge Entry submit (JSON-friendly)

  • Lets native form posts commit DB changes and then redirects
  • JSON responses for XHR/offline queue consumers
  • Updates per-tank gauges; writes day-level metrics to one primary row
  • Safe on refresh (idempotent update-by-ID, not blind insert)
  • BG OCR ping supported via ?bg_ocr=1
────────────────────────────────────────────────────────────────────*/

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/error_log');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

require_once __DIR__ . '/functions/ogp_connect.php';
require_once __DIR__ . '/functions/ogp_required.php';
require_once __DIR__ . '/functions/ogp_action.php';

session_status() === PHP_SESSION_NONE && session_start();
$logUser = (string)($_SESSION['ogp_user'] ?? $_SESSION['uid'] ?? 'system');

/* ---------- helpers ---------- */
function want_json(): bool {
  // Respect explicit signals first
  if (!empty($_POST['ogp_json']) && $_POST['ogp_json'] == '1') return true;
  if (!empty($_SERVER['HTTP_X_OGP_NO_REDIRECT']) && $_SERVER['HTTP_X_OGP_NO_REDIRECT'] == '1') return true;

  // Heuristic based on Accept
  $acc = $_SERVER['HTTP_ACCEPT'] ?? '';
  if (stripos($acc, 'application/json') !== false) return true;

  // XHR hint
  $xhr = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '';
  return $xhr !== '';
}
function json_out(array $obj, int $code = 200): never {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
  header('Pragma: no-cache');
  echo json_encode($obj, JSON_UNESCAPED_SLASHES);
  exit;
}
function norm_date(string $s): string {
  $s = trim($s);
  if ($s === '') return date('Y-m-d');
  if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return $s;
  $ts = strtotime($s);
  return $ts ? date('Y-m-d', $ts) : date('Y-m-d');
}
function norm_time(string $s): string {
  $s = trim($s);
  if ($s === '') return '00:00';
  if (preg_match('/^\d{2}:\d{2}$/', $s)) return $s;
  $ts = strtotime($s);
  return $ts ? date('H:i', $ts) : '00:00';
}
function redirect_for(string $src, string $leaseId, string $gdate, string $fdate, string $tdate): string {
  $g = rawurlencode($gdate);
  $lid = rawurlencode($leaseId);
  $f = rawurlencode($fdate);
  $t = rawurlencode($tdate);

  switch ($src) {
    case 'O24': return "ogp_Current.php?24=Y&GaugeDate={$g}";
    case 'O':   return "ogp_Current.php?GaugeDate={$g}";
    case 'P24': return "ogp_Current.php?24=Y&GaugeDate={$g}";
    case 'P':   return "ogp_Current.php?GaugeDate={$g}";
    case 'GD':  return "ogp_Reports.php?Rpt=D&LeaseID={$lid}&From={$f}&Thru={$t}";
    case 'GT':  return "ogp_Reports.php?Rpt=T&LeaseID={$lid}&From={$f}&Thru={$t}";
    case 'PRR': return "ogp_Reports.php?Rpt=P&LeaseID={$lid}&From={$f}&Thru={$t}";
    case 'PRR24': return "ogp_Reports.php?Rpt=P&24=Y&LeaseID={$lid}&From={$f}&Thru={$t}";
    case 'WT':  return "ogp_Reports.php?Rpt=W&LeaseID={$lid}&From={$f}&Thru={$t}";
    case 'RT':  return "ogp_Reports.php?Rpt=R&LeaseID={$lid}&From={$f}&Thru={$t}";
    case 'WD':  return "ogp_WellsDown.php?Thru={$t}";
    case 'ART': return "ogp_RT.php?LeaseID={$lid}&GaugeDate={$g}";
    case 'AWT': return "ogp_WT.php?LeaseID={$lid}&GaugeDate={$g}";
    default:
      return "ogp_Pumper.php?GaugeDate={$g}&StartLease={$lid}";
  }
}

/* ---------- quick ack from images JS ("bg_ocr" ping) ---------- */
if (isset($_GET['bg_ocr'])) {
  json_out(['success' => 'yes', 'note' => 'bg-ocr-ack']);
}

/* ---------- Merge JSON body into $_POST when Content-Type: application/json ---------- */
$raw = file_get_contents('php://input');
if (!empty($_SERVER['CONTENT_TYPE'])
    && stripos($_SERVER['CONTENT_TYPE'], 'application/json') !== false
    && $raw !== '') {
  $decoded = json_decode($raw, true);
  if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
    $_POST = array_merge($_POST, $decoded);
  }
}

/* ---------- inputs ---------- */
$leaseId   = (string)($_POST['lid'] ?? $_POST['LeaseID'] ?? '');
$gaugeDate = norm_date((string)($_POST['gdate'] ?? $_POST['gaugedate'] ?? ''));
$src       = (string)($_POST['src'] ?? '');
$fromDate  = norm_date((string)($_POST['fdate'] ?? $_POST['From'] ?? $gaugeDate));
$thruDate  = norm_date((string)($_POST['tdate'] ?? $_POST['Thru'] ?? $gaugeDate));
$gaugeTime = norm_time((string)($_POST['gaugetime'] ?? ''));

if ($leaseId === '') {
  if (want_json()) json_out(['success'=>'no','error'=>'missing-lease'], 400);
  header('Location: ogp_Login.php?result=1', true, 303); exit;
}

/* Arrays for oil tanks (non-Water) */
$gaugeIDs       = array_map('intval', (array)($_POST['gaugeid'] ?? []));
$gaugeFt        = array_map('intval', (array)($_POST['gaugeft'] ?? []));
$gaugeIn        = array_map('floatval', (array)($_POST['gaugein'] ?? []));
$colorCutFt     = array_map('intval', (array)($_POST['colorcutft'] ?? []));
$colorCutIn     = array_map('floatval', (array)($_POST['colorcutin'] ?? []));
$overrideFlags  = array_map(static fn($v)=> (string)$v, (array)($_POST['override'] ?? []));
$overrideBbls   = array_map('floatval', (array)($_POST['overridebbls'] ?? []));
$accumOverride  = array_map('floatval', (array)($_POST['accumoverridebbls'] ?? []));

/* Arrays for Water tanks */
$wGaugeIDs = array_map('intval', (array)($_POST['wgaugeid'] ?? []));
$wGaugeFt  = array_map('intval', (array)($_POST['wgaugeft'] ?? []));
$wGaugeIn  = array_map('floatval', (array)($_POST['wgaugein'] ?? []));

/* Day-level values (apply to one primary oil gauge row) */
$pocrtPct   = (int)($_POST['pocrt'] ?? ($_POST['pocrtPct'] ?? 0));
$tbg        = (float)($_POST['tbg'] ?? 0);
$csg        = (float)($_POST['csg'] ?? 0);
$bh         = (float)($_POST['bh'] ?? 0);
$mcf        = (float)($_POST['mcf'] ?? 0);
$mcfAccum   = (float)($_POST['mcfaccum'] ?? 0);
$line       = (float)($_POST['line'] ?? 0);
$gMeter     = (float)($_POST['mcfm'] ?? 0);
$gMeterReset= (string)($_POST['mcfreset'] ?? 'N');
$wMeter     = (float)($_POST['h20m'] ?? 0);
$wMeterReset= (string)($_POST['h20reset'] ?? 'N');
$manualH2O  = (float)($_POST['h20'] ?? 0);
$staticP    = (float)($_POST['static'] ?? 0);
$diffP      = (float)($_POST['diff'] ?? 0);
$flowRate   = (float)($_POST['flowrate'] ?? 0);
$choke      = (float)($_POST['choke'] ?? 0);
$hoursOn    = (float)($_POST['hourson'] ?? 0);
$gasDisp    = (string)($_POST['gasdisp'] ?? '3');
$spcc       = (string)($_POST['spcc'] ?? '');
$initGauges = (string)($_POST['initgauges'] ?? '');
$comments   = trim((string)($_POST['comments'] ?? ''));

/* ---------- Validate: must have at least one gauge row ---------- */
if (empty($gaugeIDs)) {
  ogLog("No gauges to submit. LeaseID: ".$leaseId." Gauge Date: ".$gaugeDate);
  $r_url = redirect_for($src, $leaseId, $gaugeDate, $fromDate, $thruDate);
  if (want_json()) json_out(['success'=>'no','message'=>'no-gauges','redirect'=>$r_url], 400);
  header('Location: '.$r_url, true, 303); exit;
}

ogLog("ogp_submit_entry ".json_encode(['lease'=>$leaseId,'date'=>$gaugeDate]));

/* ---------- Commit ---------- */
try {
  $lnk = connectDB();
  mysqli_begin_transaction($lnk);

  // --- 1) Update oil gauge rows (per tank) ---
  if (!empty($gaugeIDs)) {
    $stmtOil = mysqli_prepare(
      $lnk,
      'UPDATE dailygauges
          SET GaugeDate=?,
              GaugeTime=?,
              GaugeFt=?,
              GaugeIn=?,
              ColorCutFt=?,
              ColorCutIn=?,
              `Override`=?,
              `OverrideBbls`=?,
              `AccumOverrideBbls`=?,
              LogUserID=?,
              LogDateTime=NOW()
        WHERE GaugeID=?'
    );
    for ($i = 0, $n = count($gaugeIDs); $i < $n; $i++) {
      $gid = $gaugeIDs[$i] ?? 0;
      if ($gid <= 0) continue;
      $ft  = $gaugeFt[$i]        ?? 0;
      $in  = $gaugeIn[$i]        ?? 0.0;
      $cft = $colorCutFt[$i]     ?? 0;
      $cin = $colorCutIn[$i]     ?? 0.0;
      $ovr = $overrideFlags[$i]  ?? 'N';
      $ovb = $overrideBbls[$i]   ?? 0.0;
      $aob = $accumOverride[$i]  ?? 0.0;

      mysqli_stmt_bind_param($stmtOil, 'ssidiidddsi',
        $gaugeDate, $gaugeTime, $ft, $in, $cft, $cin, $ovr, $ovb, $aob, $logUser, $gid
      );
      mysqli_stmt_execute($stmtOil);
    }
    mysqli_stmt_close($stmtOil);
  }

  // --- 2) Update water gauge rows (per tank) ---
  if (!empty($wGaugeIDs)) {
    $stmtW = mysqli_prepare(
      $lnk,
      'UPDATE dailygauges
          SET GaugeDate=?,
              GaugeTime=?,
              GaugeFt=?,
              GaugeIn=?,
              LogUserID=?,
              LogDateTime=NOW()
        WHERE GaugeID=?'
    );
    for ($i = 0, $n = count($wGaugeIDs); $i < $n; $i++) {
      $gid = $wGaugeIDs[$i] ?? 0;
      if ($gid <= 0) continue;
      $ft  = $wGaugeFt[$i]  ?? 0;
      $in  = $wGaugeIn[$i]  ?? 0.0;

      mysqli_stmt_bind_param($stmtW, 'ssidsi',
        $gaugeDate, $gaugeTime, $ft, $in, $logUser, $gid
      );
      mysqli_stmt_execute($stmtW);
    }
    mysqli_stmt_close($stmtW);
  }

  // --- 3) Day-level values: write to one primary oil gauge row to avoid double-counting ---
  $primaryGaugeID = 0;
  foreach ($gaugeIDs as $gid) { if ($gid > 0) { $primaryGaugeID = (int)$gid; break; } }

  if ($primaryGaugeID > 0) {
    $stmtDay = mysqli_prepare(
      $lnk,
      'UPDATE dailygauges
          SET GaugeDate=?,
              GaugeTime= ?,
              Mcf= ?,
              LinePressure= ?,
              WMeter= ?,
              MeterReset= ?,
              Water= ?,
              TbgPressure= ?,
              CsgPressure= ?,
              BradenheadPressure= ?,
              GMeter= ?,
              GMeterReset= ?,
              `Static`= ?,
              `Diff`= ?,
              FlowRate= ?,
              Choke= ?,
              McfAccum= ?,
              HoursOn= ?,
              GasDisp= ?,
              Comment= ?,
              SPCC= ?,
              InitialGauge= ?,
              pocrtPct= ?,
              LogUserID= ?,
              LogDateTime=NOW()
        WHERE GaugeID=?'
    );
    mysqli_stmt_bind_param($stmtDay, 'ssdddsddddsddddddsisssisi',
      $gaugeDate, $gaugeTime,
      $mcf, $line, $wMeter, $wMeterReset, $manualH2O,
      $tbg, $csg, $bh,
      $gMeter, $gMeterReset, $staticP, $diffP, $flowRate, $choke,
      $mcfAccum, $hoursOn, $gasDisp,
      $comments, $spcc, $initGauges, $pocrtPct,
      $logUser, $primaryGaugeID
    );
    mysqli_stmt_execute($stmtDay);
    mysqli_stmt_close($stmtDay);
  }

  mysqli_commit($lnk);
  mysqli_close($lnk);

  $redirect = redirect_for($src, $leaseId, $gaugeDate, $fromDate, $thruDate);

  if (want_json()) {
    json_out([
      'success'  => 'yes',
      'redirect' => $redirect,
      'lease'    => $leaseId,
      'date'     => $gaugeDate,
      'time'     => $gaugeTime,
      'primary'  => $primaryGaugeID
    ]);
  }

  header('Location: ' . $redirect, true, 303);
  exit;

} catch (Throwable $e) {
  error_log(date('c') . " [ogp_submit_entry] fatal: " . $e->getMessage());
  if (want_json()) json_out(['success'=>'no','error'=>'server-failure'], 500);
  header('Location: ogp_Login.php?result=1', true, 303);
  exit;
}
