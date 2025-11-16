<?php
// Stub endpoint for /server/ogp_submit_wt.php
// Returns a success shape compatible with the Service Worker logic (no secrets here).
header('Content-Type: application/json');
echo json_encode([
  "ok" => true,
  "GaugeID1" => 11111,
  "GaugeID2" => 22222,
  "time" => date('H:i:s')
]);
