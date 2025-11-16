<?php declare(strict_types=1);
/*───────────────────────────────────────────────────────────────────
  ogp_submit_rt.php — Run-Ticket submit (offline-aware, Textract + Images)

  • JSON/no-redirect when Accept: application/json or X-OGP-No-Redirect: 1 or ogp_json=1
  • Accepts S3 key from client (imagefilename) or uploads posted file now
  • Writes sidecars (payload.ocr.json + meta.json) next to image
  • Ensures dailygauges OPEN/CLOSE rows exist; updates or deletes pair
  • Upserts S3 key into images.imagelocation (RecType='R', RecKey=open GaugeID)
  • Redirects back to ogp_Entry.php (or returns JSON redirect for offline queue)

  Debug:
    - Add ogp_debug=1 (or header X-OGP-Debug: 1) to get rich, labeled error JSON.
────────────────────────────────────────────────────────────────────*/

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors',   '1');
ini_set('error_log',     __DIR__ . '/error_log');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/* ─── includes ─────────────────────────────────────────────────── */
require_once __DIR__ . '/functions/ogp_connect.php';
require_once __DIR__ . '/functions/ogp_action.php';   // GetSQLValueString()
require_once __DIR__ . '/functions/ogp_required.php'; // FileManager, ogLog()

/* ─── session ─────────────────────────────────────────────────── */
if (session_status() === PHP_SESSION_NONE) session_start();
$userId = (string)($_SESSION['uid'] ?? $_SESSION['ogp_user'] ?? 'system');

/* ─── util: debug toggles & error channel ─────────────────────── */
function is_debug(): bool {
  if (!empty($_POST['ogp_debug']) && $_POST['ogp_debug'] === '1') return true;
  $hdr = $_SERVER['HTTP_X_OGP_DEBUG'] ?? '';
  return ($hdr === '1' || strcasecmp($hdr,'true') === 0);
}
function want_json(): bool {
  if (!empty($_POST['ogp_json']) && $_POST['ogp_json'] == '1') return true;
  if (!empty($_SERVER['HTTP_X_OGP_NO_REDIRECT']) && $_SERVER['HTTP_X_OGP_NO_REDIRECT'] == '1') return true;
  $acc = $_SERVER['HTTP_ACCEPT'] ?? '';
  if (stripos($acc, 'application/json') !== false) return true;
  return !empty($_SERVER['HTTP_X_REQUESTED_WITH']);
}
function json_out(array $obj, int $code = 200): never {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
  header('Pragma: no-cache');
  echo json_encode($obj, JSON_UNESCAPED_SLASHES);
  exit;
}
function diag_mysqli(?mysqli $lnk): array {
  if ($lnk instanceof mysqli) {
    $arr = [
      'mysqli_errno' => $lnk->errno ?? null,
      'mysqli_error' => $lnk->error ?? null,
    ];
    // Safe SQLSTATE retrieval via function; avoids protected props on exceptions
    if (function_exists('mysqli_sqlstate')) {
      $arr['sqlstate'] = @mysqli_sqlstate($lnk) ?: null;
    }
    return $arr;
  }
  return ['mysqli_errno'=>null, 'mysqli_error'=>null, 'sqlstate'=>null];
}
function diag_exception(\Throwable $e): array {
  $trace = explode("\n", $e->getTraceAsString());
  $trace = array_slice($trace, 0, 6);
  return [
    'exception' => get_class($e).': '.$e->getMessage(),
    'code'      => (int)$e->getCode(),
    'trace'     => $trace,
  ];
}
function redact_post(array $p): array {
  $hide = ['imagefile','imagefilename','_FILES','password','pass','token','auth','tenant_api_token'];
  foreach ($hide as $k) if (isset($p[$k])) $p[$k] = '[redacted]';
  return $p;
}
function fail_json(string $where, string $reason, ?mysqli $lnk=null, ?\Throwable $e=null, array $extra=[]): never {
  $payload = [
    'ok'      => false,
    'success' => 'no',
    'error'   => 'server-failure',
  ];
  if (is_debug() || (isset($_POST['ogp_json']) && $_POST['ogp_json']=='1')) {
    $payload['where']  = $where;
    $payload['reason'] = $reason;
    $payload['post']   = redact_post($_POST);
    if ($lnk) $payload += diag_mysqli($lnk);
    if ($e)   $payload += diag_exception($e);
    if ($extra) $payload['extra'] = $extra;
  }
  error_log(date('c')." [ogp_submit_rt] FAIL where=$where reason=$reason extra=".json_encode($extra));
  json_out($payload, 500);
}
/** Guard wrapper to label phases and capture exceptions consistently */
function guard(string $where, callable $fn) {
  try { return $fn(); }
  catch (\Throwable $e) { fail_json($where, 'exception', $GLOBALS['__DB'] ?? null, $e); }
}

/** Canonical tenant slug (mirrors FileManager::company()) */
function ogp_tenant_slug(): string {
  $raw = (string)($_SESSION['companyName'] ?? '');
  if ($raw === '') {
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    $raw  = preg_replace(['/^www\./','/\..*$/'], '', $host);
  }
  $slug = strtolower(preg_replace('/[^A-Za-z0-9_\-]/', '', $raw));
  return $slug !== '' ? $slug : 'default';
}
/** If incoming value is a presigned URL or bare filename, normalize to S3 key */
function normalize_to_s3_key(string $val, string $leaseId): string {
  $v = trim($val);
  if ($v === '') return '';
  if (preg_match('#^https?://[^/]+/(.+)$#i', $v, $m)) {
    $key = $m[1];
    error_log(date('c')." [RT Image] normalized URL to S3 key: $key");
    return $key;
  }
  if (strpos($v,'/') !== false) return $v; // already namespaced key
  $prefix = ogp_tenant_slug().'/RunTicket/'.$leaseId.'/';
  try {
    $items = FileManager::listSigned($prefix, '+2 minutes'); // [['key'=>..., 'ts'=>...], ...]
    $bestKey=''; $bestTs='';
    foreach ($items as $it) {
      $key = (string)($it['key'] ?? '');
      if ($key === '') continue;
      $base = basename($key);
      if (strcasecmp($base, $v) === 0 || substr($base, -strlen('_'.$v)) === '_'.$v) {
        $ts = (string)($it['ts'] ?? '');
        if ($bestTs === '' || $ts > $bestTs) { $bestKey=$key; $bestTs=$ts; }
      }
    }
    if ($bestKey !== '') {
      error_log(date('c')." [RT Image] resolved filename '$v' → $bestKey");
      return $bestKey;
    }
  } catch (\Throwable $e) {
    error_log(date('c')." [RT Image] listSigned error: ".$e->getMessage());
  }
  return $v; // last resort
}
/** Textract via FileManager */
function run_ocr(string $imageKey, ?string $localPath): string {
  try {
    if ($localPath && file_exists($localPath)) {
      error_log(date('c')." [RT OCR] from local file");
      return FileManager::ocrFromLocal($localPath);
    }
    error_log(date('c')." [RT OCR] from S3 key: $imageKey");
    return FileManager::ocrFromKey($imageKey);
  } catch (\Throwable $e) {
    error_log(date('c')." [RT OCR] ERROR ".$e->getMessage());
    return '';
  }
}
/** Write payload.ocr.json + meta.json next to image */
function write_sidecars(string $imageKey,string $ocrText,string $leaseId,string $userId,?string $localPath=null): void {
  $dir     = preg_replace('#[^/]+$#','', $imageKey); // keep trailing slash
  $ocrKey  = $dir.'payload.ocr.json';
  $metaKey = $dir.'meta.json';
  $hash    = ($localPath && file_exists($localPath)) ? sha1_file($localPath) : '';

  $ocrTmp  = tempnam(sys_get_temp_dir(),'ocr_json_');
  file_put_contents($ocrTmp, json_encode(['text'=>$ocrText], JSON_UNESCAPED_UNICODE));

  $metaTmp = tempnam(sys_get_temp_dir(),'meta_json_');
  file_put_contents($metaTmp, json_encode([
    'leaseid'  => $leaseId,
    'uploaded' => date('c'),
    'user'     => $userId,
    'imageKey' => $imageKey,
    'sha1'     => $hash,
  ], JSON_UNESCAPED_UNICODE));

  try {
    FileManager::put($ocrTmp ,'payload.ocr.json','RunTicket',$leaseId,$userId,$ocrKey);
    FileManager::put($metaTmp,'meta.json',       'RunTicket',$leaseId,$userId,$metaKey);
    error_log(date('c')." [RT Sidecar] uploaded $ocrKey & $metaKey");
  } catch (\Throwable $e) {
    error_log(date('c')." [RT Sidecar] upload ERROR: ".$e->getMessage());
  }
  @unlink($ocrTmp); @unlink($metaTmp);
}

/* ─── Allow harmless ping (used by some clients for bg-ocr keepalive) ─── */
if (isset($_GET['bg_ocr'])) {
  json_out(['success'=>'yes']);
}

/* ─── Merge JSON body into $_POST if Content-Type: application/json ─── */
guard('merge-json', function() {
  $raw = file_get_contents('php://input');
  if (!empty($_SERVER['CONTENT_TYPE'])
      && stripos($_SERVER['CONTENT_TYPE'], 'application/json') !== false
      && $raw !== '') {
    $decoded = json_decode($raw, true);
    if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
      $_POST = array_merge($_POST, $decoded);
    }
  }
});

/* ─── Inputs & validation ─────────────────────────────────────── */
$LeaseID   = (string)($_POST['lid'] ?? '');
$GaugeDate = (string)($_POST['gdate'] ?? $_POST['gaugedate'] ?? '');
$GaugeTime = (string)($_POST['gaugetime'] ?? '');
$TankID    = (string)($_POST['tankid'] ?? '');
$Src       = (string)($_POST['src'] ?? ''); // e.g. 'O'

$GaugeID1  = (string)($_POST['gaugeid1'] ?? '-1');
$GaugeID2  = (string)($_POST['gaugeid2'] ?? '-1');

$UseLACT      = (string)($_POST['lact'] ?? 'N');
$override     = (string)($_POST['override'] ?? 'N');
$overridebbls = (float)($_POST['overridebbls'] ?? 0.0);

$ticket = trim((string)($_POST['comments'] ?? ''));
if ($ticket === '') {
  if (want_json()) json_out(['ok'=>false,'success'=>'no','error'=>'ticket-required','where'=>'validate','post'=>redact_post($_POST)], 400);
  echo 'Ticket # Required.'; exit;
}

$opengaugeft = (int)($_POST['opengaugeft'] ?? 0);
$opengaugein = (float)($_POST['opengaugein'] ?? 0.0);
$closegaugeft= (int)($_POST['closegaugeft'] ?? 0);
$closegaugein= (float)($_POST['closegaugein'] ?? 0.0);
$openlmeter  = (float)($_POST['openlact'] ?? 0);
$closelmeter = (float)($_POST['closelact'] ?? 0);

if ($override === 'Y' && !is_numeric($_POST['overridebbls'] ?? null)) {
  if (want_json()) json_out(['ok'=>false,'success'=>'no','error'=>'invalid-override','where'=>'validate'], 400);
  echo 'Invalid Override Bbls'; exit;
}
if ($UseLACT === 'Y' && $override !== 'Y') {
  if (!is_numeric($_POST['openlact'] ?? null) || !is_numeric($_POST['closelact'] ?? null)) {
    if (want_json()) json_out(['ok'=>false,'success'=>'no','error'=>'invalid-lact','where'=>'validate'], 400);
    echo 'Invalid LACT meter values'; exit;
  }
}
if ($UseLACT !== 'Y' && $override !== 'Y') {
  foreach (['opengaugeft','opengaugein','closegaugeft','closegaugein'] as $k) {
    if (!is_numeric($_POST[$k] ?? null)) {
      if (want_json()) json_out(['ok'=>false,'success'=>'no','error'=>'invalid-gauges','field'=>$k,'where'=>'validate'], 400);
      echo 'Invalid gauge values'; exit;
    }
  }
}
if (($_POST['tickettype'] ?? '') !== 'B') {
  if (!is_numeric($_POST['gravity'] ?? null) ||
      !is_numeric($_POST['temp'] ?? null) ||
      !is_numeric($_POST['bsw'] ?? null)) {
    if (want_json()) json_out(['ok'=>false,'success'=>'no','error'=>'invalid-oil-params','where'=>'validate'], 400);
    echo 'Invalid oil parameters'; exit;
  }
}

/* ─── Resolve/Upload image ────────────────────────────────────── */
$ImageKey     = trim((string)($_POST['imagefilename'] ?? '')); // client may set this
$localTmpPath = '';

guard('image-resolve', function() use (&$ImageKey, $LeaseID) {
  if ($ImageKey !== '') $ImageKey = normalize_to_s3_key($ImageKey, (string)$LeaseID);
});
guard('image-upload', function() use (&$ImageKey, &$localTmpPath, $LeaseID, $userId) {
  if ($ImageKey === '' && !empty($_FILES['imagefile']['tmp_name']) && is_uploaded_file($_FILES['imagefile']['tmp_name'])) {
    $localTmpPath = $_FILES['imagefile']['tmp_name'];
    $put = FileManager::put($localTmpPath,(string)$_FILES['imagefile']['name'],'RunTicket',$LeaseID,$userId);
    $ImageKey = (string)($put['key'] ?? '');
    error_log(date('c')." [RT Image] fresh upload key=$ImageKey");
  }
});
if ($ImageKey !== '' && strpos($ImageKey,'/') === false) {
  error_log(date('c')." [RT Image] rejecting non-namespaced value: $ImageKey");
  $ImageKey = '';
}
guard('image-sidecars', function() use ($ImageKey, $localTmpPath, $LeaseID, $userId) {
  if ($ImageKey !== '') {
    $ocrText = run_ocr($ImageKey, $localTmpPath ?: null);
    write_sidecars($ImageKey, $ocrText, (string)$LeaseID, $userId, $localTmpPath ?: null);
  }
});

/* ─── DB helpers (named functions) ───────────────────────────── */
function ogp_norm_time(string $t): string {
  $t = trim($t);
  if ($t === '') return '00:00:00';
  if (preg_match('/^\d{2}:\d{2}$/', $t)) return $t.':00';
  if (preg_match('/^\d{2}:\d{2}:\d{2}$/', $t)) return $t;
  $ts = strtotime($t);
  return $ts ? date('H:i:s', $ts) : '00:00:00';
}
/** Return current DB time for an existing GaugeID (or '' if missing) */
function ogp_get_gauge_time(mysqli $lnk, int $gID): string {
  $sql = sprintf('SELECT GaugeTime FROM dailygauges WHERE GaugeID=%s LIMIT 1',
    GetSQLValueString($lnk,$gID,'int'));
  if ($row = mysqli_fetch_assoc(mysqli_query($lnk,$sql))) {
    $t = (string)($row['GaugeTime'] ?? '');
    // Normalize to HH:MM:SS
    if ($t !== '' && preg_match('/^\d{2}:\d{2}$/', $t)) return $t.':00';
    if ($t !== '' && preg_match('/^\d{2}:\d{2}:\d{2}$/', $t)) return $t;
    if ($t !== '') {
      $ts = strtotime($t);
      return $ts ? date('H:i:s', $ts) : '00:00:00';
    }
  }
  return '';
}
function ogp_find_free_time(mysqli $lnk, string $leaseID, string $gDate, string $tankID, string $gType, string $startTime): string {
  $base = strtotime($gDate.' '.$startTime) ?: strtotime($gDate.' 00:00:00');
  for ($i=0; $i<3600; $i++) {
    $try = date('H:i:s', $base + $i);
    $sql = sprintf(
      'SELECT GaugeID FROM dailygauges
        WHERE LeaseID=%s AND GaugeDate=%s AND GaugeTime=%s
          AND TankID=%s AND GaugeType=%s LIMIT 1',
      GetSQLValueString($lnk,$leaseID,'text'),
      GetSQLValueString($lnk,$gDate  ,'date'),
      GetSQLValueString($lnk,$try    ,'text'),
      GetSQLValueString($lnk,$tankID ,'text'),
      GetSQLValueString($lnk,$gType  ,'text')
    );
    $rs = mysqli_query($lnk,$sql);
    if (!mysqli_fetch_assoc($rs)) return $try;
  }
  return date('H:i:s');
}
/** Ensure a row exists; reuse only if Comment matches this ticket. Returns ['id'=>int,'time'=>HH:MM:SS] */
function ogp_ensure_gauge(
  mysqli $lnk,
  string $gType,
  string $leaseID,
  string $gDate,
  string $gTime,
  string $tankID,
  string $ticket,
  string $logUser
): array {
  // 1) Reuse exact ticket (idempotent retries)
  $sql = sprintf(
    'SELECT GaugeID, GaugeTime FROM dailygauges
      WHERE LeaseID=%s AND GaugeDate=%s AND TankID=%s AND GaugeType=%s
        AND `Comment`=%s
      ORDER BY GaugeTime ASC LIMIT 1',
    GetSQLValueString($lnk,$leaseID,'text'),
    GetSQLValueString($lnk,$gDate  ,'date'),
    GetSQLValueString($lnk,$tankID ,'text'),
    GetSQLValueString($lnk,$gType  ,'text'),
    GetSQLValueString($lnk,$ticket ,'text')
  );
  if ($row = mysqli_fetch_assoc(mysqli_query($lnk,$sql))) {
    $t = (string)($row['GaugeTime'] ?? '');
    $t = ($t && strlen($t)===5) ? $t.':00' : $t;
    return ['id'=>(int)$row['GaugeID'], 'time'=>($t ?: $gTime)];
  }

  // 2) Exact time taken by different ticket? nudge to next free second
  $sql = sprintf(
    'SELECT GaugeID, `Comment` FROM dailygauges
      WHERE LeaseID=%s AND GaugeDate=%s AND GaugeTime=%s
        AND TankID=%s AND GaugeType=%s
      LIMIT 1',
    GetSQLValueString($lnk,$leaseID,'text'),
    GetSQLValueString($lnk,$gDate  ,'date'),
    GetSQLValueString($lnk,$gTime  ,'text'),
    GetSQLValueString($lnk,$tankID ,'text'),
    GetSQLValueString($lnk,$gType  ,'text')
  );
  $rs = mysqli_query($lnk,$sql);
  if ($row = mysqli_fetch_assoc($rs)) {
    if ((string)$row['Comment'] !== (string)$ticket) {
      $newTime = ogp_find_free_time($lnk,$leaseID,$gDate,$tankID,$gType,$gTime);
      error_log(date('c')." [RT ensureGauge] time collision @ $gTime (ticket mismatch); nudged to $newTime");
      $gTime = $newTime;
    } else {
      $t = ogp_get_gauge_time($lnk, (int)$row['GaugeID']) ?: $gTime;
      return ['id'=>(int)$row['GaugeID'], 'time'=>$t];
    }
  }

  // 3) Insert skeleton; include Comment for stable idempotence
  $sql = sprintf(
    'INSERT INTO dailygauges (GaugeDate,GaugeTime,GaugeType,LeaseID,TankID,`Comment`,LogUserID,LogDateTime)
     VALUES (%s,%s,%s,%s,%s,%s,%s,NOW())',
    GetSQLValueString($lnk,$gDate  ,'date'),
    GetSQLValueString($lnk,$gTime  ,'text'),
    GetSQLValueString($lnk,$gType  ,'text'),
    GetSQLValueString($lnk,$leaseID,'text'),
    GetSQLValueString($lnk,$tankID ,'text'),
    GetSQLValueString($lnk,$ticket ,'text'),
    GetSQLValueString($lnk,$logUser,'text')
  );
  mysqli_query($lnk,$sql);
  return ['id'=>(int)mysqli_insert_id($lnk), 'time'=>$gTime];
}
function ogp_update_gauge(
  mysqli $lnk,
  int $gID,
  string $gDate,
  string $gTime,   // <- MUST be the row's actual time (may be nudged)
  string $tankID,
  string $gType,
  int $gFt,
  float $gIn,
  float $lMeter,
  string $comment,
  float $grav,
  float $temp,
  float $bsw,
  string $ovr,
  float $ovrBbls = 0
): void {
  $sql = sprintf(
    'UPDATE dailygauges SET
       GaugeDate=%s,GaugeTime=%s,TankID=%s,GaugeType=%s,
       GaugeFt=%s,GaugeIn=%s,LMeter=%s,`Override`=%s,`OverrideBbls`=%s,
       `Comment`=%s,Gravity=%s,Temp=%s,BSWPct=%s,LogUserID=%s,LogDateTime=NOW()
     WHERE GaugeID=%s',
    GetSQLValueString($lnk,$gDate ,'date'),
    GetSQLValueString($lnk,$gTime ,'text'),
    GetSQLValueString($lnk,$tankID,'text'),
    GetSQLValueString($lnk,$gType ,'text'),
    GetSQLValueString($lnk,$gFt   ,'double'),
    GetSQLValueString($lnk,$gIn   ,'double'),
    GetSQLValueString($lnk,$lMeter,'double'),
    GetSQLValueString($lnk,$ovr   ,'text'),
    GetSQLValueString($lnk,$ovrBbls,'double'),
    GetSQLValueString($lnk,$comment,'text'),
    GetSQLValueString($lnk,$grav   ,'double'),
    GetSQLValueString($lnk,$temp   ,'double'),
    GetSQLValueString($lnk,$bsw    ,'double'),
    GetSQLValueString($lnk,(string)($_SESSION['ogp_user'] ?? 'system'),'text'),
    GetSQLValueString($lnk,$gID    ,'int')
  );
  mysqli_query($lnk,$sql);
}

/* ─── DB work ─────────────────────────────────────────────────── */
$__DB = null;
guard('db-connect', function() use (&$__DB) {
  $GLOBALS['__DB'] = connectDB();
  return $GLOBALS['__DB'];
});
$link = $__DB;

list($OpenType,$CloseType) = guard('derive-types', function() {
  $OpenType  = 'R';   // after-gauge sell-oil default
  $CloseType = 'T';
  if (($_POST['gaugetype'] ?? '') === 'B') {               // before-gauge
    if (($_POST['tickettype'] ?? '') === 'B') {            // BS&W
      $OpenType = 'E'; $CloseType = 'F';
    } else {                                               // sell-oil
      $OpenType = 'B'; $CloseType = 'D';
    }
  } elseif (($_POST['tickettype'] ?? '') === 'B') {        // after BS&W
    $OpenType = 'W'; $CloseType = 'Y';
  }
  return [$OpenType,$CloseType];
});

$GaugeTime = ogp_norm_time($GaugeTime);

guard('tx-begin', function() use ($link) { mysqli_begin_transaction($link); });

/* Ensure or load OPEN row */
$open = guard('ensure-open', function() use ($link,$OpenType,$LeaseID,$GaugeDate,$GaugeTime,$TankID,$ticket,$GaugeID1) {
  if ($GaugeID1 !== '-1') {
    $t = ogp_get_gauge_time($link, (int)$GaugeID1) ?: $GaugeTime;
    return ['id'=>(int)$GaugeID1, 'time'=>$t];
  }
  return ogp_ensure_gauge($link,$OpenType ,$LeaseID,$GaugeDate,$GaugeTime,$TankID,$ticket,(string)($_SESSION['ogp_user'] ?? 'system'));
});

/* Ensure or load CLOSE row */
$close = guard('ensure-close', function() use ($link,$CloseType,$LeaseID,$GaugeDate,$GaugeTime,$TankID,$ticket,$GaugeID2) {
  if ($GaugeID2 !== '-1') {
    $t = ogp_get_gauge_time($link, (int)$GaugeID2) ?: $GaugeTime;
    return ['id'=>(int)$GaugeID2, 'time'=>$t];
  }
  return ogp_ensure_gauge($link,$CloseType,$LeaseID,$GaugeDate,$GaugeTime,$TankID,$ticket,(string)($_SESSION['ogp_user'] ?? 'system'));
});

$GaugeID1 = (string)$open['id'];
$GaugeID2 = (string)$close['id'];

$DeletePair = (isset($_POST['optradio']) && $_POST['optradio'] === 'D');

guard('apply-updates', function() use ($DeletePair,$link,$open,$close,$GaugeDate,$TankID,$OpenType,$CloseType,$opengaugeft,$opengaugein,$openlmeter,$closegaugeft,$closegaugein,$closelmeter,$ticket) {
  if ($DeletePair) {
    mysqli_query($link, sprintf('DELETE FROM dailygauges WHERE GaugeID IN (%d,%d)', (int)$open['id'],(int)$close['id']));
  } else {
    // IMPORTANT: use the row's actual times (may be nudged) to avoid uniqueness conflicts
    ogp_update_gauge($link,(int)$open['id'],$GaugeDate,$open['time'],$TankID,$OpenType,
      (int)$opengaugeft,(float)$opengaugein,(float)$openlmeter,$ticket,
      (float)($_POST['gravity'] ?? 0),(float)($_POST['temp'] ?? 0),(float)($_POST['bsw'] ?? 0),(string)($_POST['override'] ?? 'N'));
    ogp_update_gauge($link,(int)$close['id'],$GaugeDate,$close['time'],$TankID,$CloseType,
      (int)$closegaugeft,(float)$closegaugein,(float)$closelmeter,$ticket,
      (float)($_POST['gravity'] ?? 0),(float)($_POST['temp'] ?? 0),(float)($_POST['bsw'] ?? 0),(string)($_POST['override'] ?? 'N'),(float)($_POST['overridebbls'] ?? 0.0));
  }
});

guard('images-table', function() use ($DeletePair,$link,$open,$ImageKey,$LeaseID,$GaugeDate) {
  if ($DeletePair) {
    $sql = sprintf('DELETE FROM images WHERE RecKey=%s AND RecType="R"', GetSQLValueString($link,(string)$open['id'],'int'));
    mysqli_query($link,$sql);
  } elseif ($ImageKey !== '') {
    $sql = sprintf(
      'REPLACE INTO images (imagelocation,leaseid,gaugedate,RecType,RecKey)
       VALUES (%s,%s,%s,"R",%s)',
      GetSQLValueString($link,$ImageKey,'text'),
      GetSQLValueString($link,$LeaseID ,'text'),
      GetSQLValueString($link,$GaugeDate,'date'),
      GetSQLValueString($link,(string)$open['id'],'int')
    );
    mysqli_query($link,$sql);
    error_log(date('c')." [RT Image] upsert images key=$ImageKey RecKey=".$open['id']);
  }
});

guard('forward-adjust', function() use ($link,$DeletePair,$override,$OpenType,$GaugeDate,$LeaseID,$TankID,$opengaugeft,$opengaugein,$openlmeter,$closegaugeft,$closegaugein,$closelmeter,$UseLACT) {
  if ($override === 'N' && !$DeletePair) {
    $cmp = ($OpenType === 'B') ? '>=' : '>';
    $sql = sprintf(
      'SELECT GaugeID, GaugeFt, GaugeIn, LMeter
         FROM dailygauges
        WHERE GaugeType="G"
          AND GaugeDate %s %s
          AND LeaseID=%s
          AND TankID=%s',
      $cmp,
      GetSQLValueString($link,$GaugeDate,'date'),
      GetSQLValueString($link,$LeaseID ,'text'),
      GetSQLValueString($link,$TankID  ,'text')
    );
    $rs = mysqli_query($link,$sql);
    while ($row = mysqli_fetch_assoc($rs)) {
      if ($UseLACT !== 'Y') {
        if ((int)$row['GaugeFt'] === $opengaugeft && (float)$row['GaugeIn'] === (float)$opengaugein) {
          mysqli_query($link, sprintf(
            'UPDATE dailygauges SET GaugeFt=%s,GaugeIn=%s WHERE GaugeID=%s',
            GetSQLValueString($link,(int)$closegaugeft,'double'),
            GetSQLValueString($link,(float)$closegaugein,'double'),
            GetSQLValueString($link,(int)$row['GaugeID'],'int')
          ));
        }
      } else {
        if ((float)$row['LMeter'] === (float)$openlmeter) {
          mysqli_query($link, sprintf(
            'UPDATE dailygauges SET LMeter=%s WHERE GaugeID=%s',
            GetSQLValueString($link,(float)$closelmeter,'double'),
            GetSQLValueString($link,(int)$row['GaugeID'],'int')
          ));
        }
      }
    }
  }
});

guard('tx-commit', function() use ($link) { mysqli_commit($link); mysqli_close($link); });

/* ─── Redirect / JSON success ─────────────────────────────────── */
$gd = $GaugeDate;
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $gd)) {
  $ts = strtotime($gd);
  if ($ts !== false) $gd = date('Y-m-d', $ts);
}
$srcParam = '';
if ($Src !== '') {
  $c = strtoupper(substr($Src, 0, 1));
  if (preg_match('/^[A-Z]$/', $c)) $srcParam = '&Src='.$c;
}
$redirect = 'ogp_Entry.php?LeaseID='.rawurlencode($LeaseID).'&GaugeDate='.$gd.'&StartLease='.rawurlencode($LeaseID).$srcParam;

if (want_json()) {
  json_out([
    'ok'        => true,
    'success'   => 'yes',
    'redirect'  => $redirect,
    'lease'     => $LeaseID,
    'date'      => $gd,
    'gaugeid1'  => (int)$open['id'],
    'gaugeid2'  => (int)$close['id'],
    'ticket'    => $ticket
  ]);
}

header('Location: '.$redirect, true, 303);
exit;

/* ─── global safety net (should never hit) ───────────────────── */
fail_json('unknown-bottom', 'fell-through');
