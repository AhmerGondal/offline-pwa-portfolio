<?php
// service_refreshGauges.php — Server-directed warm plan (assigned active leases; absolute Entry URLs only; priorities + baseline; optional GroupID scope when ogpumper.offline=true)
// spec: schemaVersion 2
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

@session_start();
require_once(__DIR__ . '/functions/ogp_connect.php');

/* -------------------------------------------------------
   Helpers
------------------------------------------------------- */
function jexit(array $arr, int $code = 200): void {
  http_response_code($code);
  echo json_encode($arr, JSON_UNESCAPED_SLASHES);
  exit;
}
function connect_or_fail(): mysqli {
  try { $link = connectDB(); } catch (Throwable $e) { $link = null; }
  if (!($link instanceof mysqli)) jexit(['ok'=>false,'error'=>'db-fail'], 500);
  return $link;
}
function safe_limit($n, $def = 1000) { $n = (int)$n; if ($n <= 0) $n = $def; if ($n > 5000) $n = 5000; return $n; }
function bool_get($key, $def=false): bool {
  if (!isset($_GET[$key])) return $def;
  $v = $_GET[$key];
  if ($v === '' || $v === null) return false;
  if (is_string($v)) { $v = strtolower($v); return !in_array($v, ['0','false','no','off'], true); }
  return (bool)$v;
}

/**
 * Return [$userGroupID, $offlineAllowedBool, $rawPermsArray]
 */
function get_user_group_and_offline(mysqli $link, string $userID): array {
  $userGroup = null;
  $offline   = false;
  $permsArr  = null;

  $sql = "SELECT GroupID, perms FROM users WHERE UserID=? LIMIT 1";
  if ($stmt = mysqli_prepare($link, $sql)) {
    mysqli_stmt_bind_param($stmt, 's', $userID);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    if ($res && ($row = mysqli_fetch_assoc($res))) {
      $userGroup = $row['GroupID'] ?? null;
      $permsJson = $row['perms'] ?? null;
      if (is_string($permsJson) && $permsJson !== '') {
        $decoded = json_decode($permsJson, true);
        if (is_array($decoded)) {
          $permsArr = $decoded;
          // Expect: { "ogpumper": { "read": true, "write": true, "offline": true }, ... }
          $offline = (bool)($decoded['ogpumper']['offline'] ?? false);
        }
      }
    }
    mysqli_stmt_close($stmt);
  }
  return [$userGroup, $offline, $permsArr];
}

/* -------------------------------------------------------
   Inputs
------------------------------------------------------- */
$user = '';
if (!empty($_SESSION['ogp_user'])) $user = trim((string)$_SESSION['ogp_user']);
if (isset($_GET['user']) && $_GET['user']!=='') $user = (string)$_GET['user'];
if ($user==='') jexit(['ok'=>false,'error'=>'missing-user'], 400);

$tzName = isset($_GET['tz']) && $_GET['tz'] ? (string)$_GET['tz'] : 'America/Mexico_City';
try { $tz = new DateTimeZone($tzName); } catch (Throwable $e) { $tz = new DateTimeZone('America/Mexico_City'); }

$schemaVersion = (int)($_GET['schemaVersion'] ?? 2);
$days  = (int)($_GET['days'] ?? 2);
$limit = safe_limit($_GET['limit'] ?? 1000);

// Baseline controls
$includeBaseline   = bool_get('baseline', false);
$baselineYesterday = bool_get('baseline_yesterday', false);

$now     = new DateTime('now', $tz);
$end     = clone $now;
$start   = (clone $now)->modify('-'.max(1,$days-1).' day');

$startStr = $start->format('Y-m-d');
$endStr   = $end->format('Y-m-d');
$todayStr = $endStr;
$ydayStr  = (clone $end)->modify('-1 day')->format('Y-m-d');

/* Build absolute base URL */
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
$BASE   = $scheme . '://' . $host;

$link = connect_or_fail();

/* -------------------------------------------------------
   User group + offline perm
------------------------------------------------------- */
list($userGroupID, $offlineAllowed, $perms) = get_user_group_and_offline($link, $user);

/* -------------------------------------------------------
   Output items
------------------------------------------------------- */
$items = [];

/* =======================================================
   0) Assigned active leases list
======================================================= */
$assignedLeases = [];
try {
  $sql = "
    SELECT l.LeaseID, l.GroupID
    FROM leases l
    WHERE l.Active='Y'
      AND (
            (LOWER(l.PumperID)=LOWER(?) OR LOWER(l.ReliefID)=LOWER(?))
            /**GROUP_SCOPE**/
          )
    ORDER BY l.LeaseID ASC
  ";
  $params = [$user, $user];
  $types  = 'ss';

  if ($offlineAllowed && $userGroupID) {
    $sql = str_replace('/**GROUP_SCOPE**/', " OR (l.GroupID=?)", $sql);
    $params[] = (string)$userGroupID;
    $types   .= 's';
  } else {
    $sql = str_replace('/**GROUP_SCOPE**/', "", $sql);
  }

  if ($stmt = mysqli_prepare($link, $sql)) {
    mysqli_stmt_bind_param($stmt, $types, ...$params);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    while ($r = mysqli_fetch_assoc($res)) {
      $assignedLeases[] = [
        'LeaseID' => (string)$r['LeaseID'],
        'GroupID' => isset($r['GroupID']) ? (string)$r['GroupID'] : ''
      ];
    }
    mysqli_stmt_close($stmt);
  }
} catch (Throwable $e) {}

/* =======================================================
   1) ENTRY PAGES ONLY
======================================================= */
try {
  $sql = "
    SELECT g.LeaseID,
           g.GaugeDate,
           MAX(g.LogDateTime) AS last_ts
    FROM dailygauges g
    JOIN leases l ON l.LeaseID = g.LeaseID
    WHERE g.GaugeType = 'G'
      AND g.GaugeDate BETWEEN ? AND ?
      AND l.Active = 'Y'
      AND (
            (LOWER(l.PumperID)=LOWER(?) OR LOWER(l.ReliefID)=LOWER(?))
            /**GROUP_SCOPE**/
          )
    GROUP BY g.LeaseID, g.GaugeDate
    ORDER BY last_ts DESC
    LIMIT ?
  ";

  $types = 'ssss' . 'i';
  $params = [$startStr, $endStr, $user, $user, $limit];

  if ($offlineAllowed && $userGroupID) {
    $sql = str_replace('/**GROUP_SCOPE**/', " OR (l.GroupID=?)", $sql);
    $types = 'sssss' . 'i';
    $params = [$startStr, $endStr, $user, $user, (string)$userGroupID, $limit];
  } else {
    $sql = str_replace('/**GROUP_SCOPE**/', "", $sql);
  }

  if ($stmt = mysqli_prepare($link, $sql)) {
    mysqli_stmt_bind_param($stmt, $types, ...$params);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);

    $lastEditorStmt = mysqli_prepare($link, "
      SELECT LogUserID 
      FROM dailygauges 
      WHERE GaugeType='G' AND LeaseID=? AND GaugeDate=?
      ORDER BY LogDateTime DESC, GaugeID DESC
      LIMIT 1
    ");

    while ($r = mysqli_fetch_assoc($res)) {
      $lease = (string)$r['LeaseID'];
      $date  = (string)$r['GaugeDate'];
      $last  = (string)$r['last_ts'];
      $lastUser = null;

      if ($lastEditorStmt) {
        mysqli_stmt_bind_param($lastEditorStmt, 'ss', $lease, $date);
        mysqli_stmt_execute($lastEditorStmt);
        $re = mysqli_stmt_get_result($lastEditorStmt);
        if ($re && ($row = mysqli_fetch_assoc($re))) $lastUser = (string)$row['LogUserID'];
      }

      $reason   = ($lastUser !== null && $lastUser !== '' && strcasecmp($lastUser, $user) !== 0) ? 'editedByOther' : 'recent';
      $priority = ($reason === 'editedByOther') ? 'high' : 'normal';

      $items[] = [
        'kind'      => 'G',
        'LeaseID'   => $lease,
        'GaugeDate' => $date,
        'last'      => $last,
        'lastUser'  => $lastUser,
        'priority'  => $priority,
        'ttlSec'    => 43200,
        'reason'    => $reason,
        'urls'      => [ "{$BASE}/ogp_Entry.php?LeaseID={$lease}&GaugeDate={$date}" ]
      ];
    }
    if ($lastEditorStmt) mysqli_stmt_close($lastEditorStmt);
    mysqli_stmt_close($stmt);
  }
} catch (Throwable $e) {}

/* =======================================================
   2) BASELINE: today (± yesterday optional)
======================================================= */
if ($includeBaseline && !empty($assignedLeases)) {
  $baselineDates = [$todayStr];
  if ($baselineYesterday) $baselineDates[] = $ydayStr;

  foreach ($assignedLeases as $row) {
    $lease = (string)($row['LeaseID'] ?? '');
    if ($lease === '') continue;

    foreach ($baselineDates as $date) {
      $items[] = [
        'kind'      => 'BASELINE',
        'LeaseID'   => $lease,
        'GaugeDate' => (string)$date,
        'priority'  => 'low',
        'ttlSec'    => 21600,
        'reason'    => 'baseline',
        'urls'      => [ "{$BASE}/ogp_Entry.php?LeaseID={$lease}&GaugeDate={$date}" ]
      ];
    }
  }
}

/* -------------------------------------------------------
   Dedupe + Sort
------------------------------------------------------- */
$uniq = [];
$out  = [];
foreach ($items as $it) {
  $lease = $it['LeaseID'] ?? '';
  $date  = $it['GaugeDate'] ?? '';
  $kind  = strtoupper($it['kind'] ?? '');
  $tn    = $it['TicketNo'] ?? '';
  $g1    = $it['GaugeID1'] ?? '';
  $g2    = $it['GaugeID2'] ?? '';
  $k = implode('|', [$kind, $lease, $date, $tn, $g1, $g2]);

  if (isset($uniq[$k])) {
    $i = $uniq[$k];
    $out[$i]['urls'] = array_values(array_unique(array_merge($out[$i]['urls'] ?? [], $it['urls'] ?? [])));
    if (!empty($it['last']) && (empty($out[$i]['last']) || $it['last'] > $out[$i]['last'])) {
      $out[$i]['last']     = $it['last'];
      if (!empty($it['lastUser'])) $out[$i]['lastUser'] = $it['lastUser'];
    }
    $pMap = ['low'=>1,'normal'=>2,'high'=>3];
    $pa = $pMap[$out[$i]['priority'] ?? 'normal'] ?? 2;
    $pb = $pMap[$it['priority'] ?? 'normal'] ?? 2;
    if ($pb > $pa) $out[$i]['priority'] = $it['priority'];
    if (empty($out[$i]['reason']) && !empty($it['reason'])) $out[$i]['reason'] = $it['reason'];
    continue;
  }
  $uniq[$k] = count($out);
  $it['urls'] = array_values(array_unique($it['urls'] ?? []));
  if (empty($it['priority'])) $it['priority'] = 'normal';
  $out[] = $it;
}

usort($out, function($a,$b){
  $pRank = ['high'=>3,'normal'=>2,'low'=>1];
  $pa = $pRank[$a['priority'] ?? 'normal'] ?? 2;
  $pb = $pRank[$b['priority'] ?? 'normal'] ?? 2;
  if ($pa !== $pb) return $pb - $pa;

  $ka = strtoupper($a['kind'] ?? '');
  $kb = strtoupper($b['kind'] ?? '');
  if ($ka !== $kb) {
    if ($ka==='G') return -1;
    if ($kb==='G') return 1;
    return strcmp($ka, $kb);
  }

  $la = $a['last'] ?? '';
  $lb = $b['last'] ?? '';
  if ($la !== '' || $lb !== '') return strcmp((string)$lb, (string)$la);
  return strcmp((string)($b['GaugeDate'] ?? ''), (string)($a['GaugeDate'] ?? ''));
});

/* -------------------------------------------------------
   Response
------------------------------------------------------- */
jexit([
  'ok'            => true,
  'schemaVersion' => $schemaVersion,
  'tz'            => $tz->getName(),
  'window'        => ['start'=>$startStr, 'end'=>$endStr],
  'user'          => $user,
  'groupScope'    => [
    'enabled' => (bool)$offlineAllowed,
    'groupID' => $offlineAllowed ? (string)$userGroupID : null
  ],
  'items'         => $out
]);
