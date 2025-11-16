<?php
    include('functions/ogp_connect.php');
    include('functions/ogp_action.php');

    /* ===== OFFLINE ADD: tiny helper + JSON/No-Redirect detection ===== */
    function ogp_json_exit(array $payload, int $code = 200) : void {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        echo json_encode($payload, JSON_UNESCAPED_SLASHES);
        exit;
    }

    // Accept JSON bodies (if helper posts application/json)
    if (isset($_SERVER['CONTENT_TYPE']) && stripos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {
        $raw = file_get_contents('php://input');
        if ($raw) {
            $j = json_decode($raw, true);
            if (is_array($j)) { $_POST = $j + $_POST; }
        }
    }

    // Detect "no redirect" in several variants (headers are case-insensitive)
    $wantJson = false;
    $hdrs = array_change_key_case($_SERVER, CASE_LOWER);
    // explicit flags from body
    if (!empty($_POST['ogp_json']) && $_POST['ogp_json'] === '1') { $wantJson = true; }
    if (!empty($_POST['json']) && $_POST['json'] === '1') { $wantJson = true; }
    // custom headers
    if (!empty($hdrs['http_x_ogp_no_redirect']) && $hdrs['http_x_ogp_no_redirect'] === '1') { $wantJson = true; }
    if (!empty($hdrs['http_x_ogp_noredirect']) && $hdrs['http_x_ogp_noredirect'] === '1') { $wantJson = true; } // fallback variant
    // standard Accept header
    if (isset($hdrs['http_accept']) && stripos($hdrs['http_accept'], 'application/json') !== false) { $wantJson = true; }

    /* ================================================================ */

    //validate
    if (isset($_SESSION['ogp_user'])) {
        $logUserID = $_SESSION['ogp_user'];
    } else {
        $logUserID = 'na-SP';
    }

    if (isset($_POST['gaugedate'])) {
        $mydate = strtotime(filter_var($_POST['gaugedate'], FILTER_SANITIZE_STRING));
    } else {
        ogLog('ogp_submit_pumper - gaugedate not defined. UserID: '.$logUserID);
        $redir = "ogp_Pumper.php?result=4";
        if ($wantJson) { ogp_json_exit(['success'=>'no','message'=>'gaugedate-missing','redirect'=>$redir], 400); }
        header("Location: ".$redir);
        exit;
    }

    //if ($_POST)
    if (isset($_POST['lease'])) {
        $leaseid = filter_var($_POST['lease'], FILTER_SANITIZE_STRING);
    } else {
        ogLog('ogp_submit_pumper - lease not defined. UserID: '.$logUserID);
        $redir = "ogp_Pumper.php?GaugeDate=".date('Y-m-d',$mydate)."&result=3";
        if ($wantJson) { ogp_json_exit(['success'=>'no','message'=>'lease-missing','redirect'=>$redir], 400); }
        header("Location: ".$redir);
        exit;
    }
    if (isset($_POST['optradio'])) {
        $action = filter_var($_POST['optradio'], FILTER_SANITIZE_STRING);
    } else {
        $action='';
        ogLog('ogp_submit_pumper - action not defined. UserID: '.$logUserID);
    }

    $maxdate = strtotime("now");
    if ($mydate > $maxdate) {
        $redir = "ogp_Pumper.php?GaugeDate=".date('Y-m-d',$mydate)."&LeaseID=".$leaseid."&result=1";
        if ($wantJson) { ogp_json_exit(['success'=>'no','message'=>'date-in-future','redirect'=>$redir], 400); }
        header("Location: ".$redir);
        // echo "Invalid Gauge Date.  ".date('m/d/Y', $mydate).' is outside the reasonable date range of '.date('m/d/Y', $maxdate);
        exit;
    }

    try
    {
        $link = connectDB();

        //$GoToFile = "ogp_Entry.php";
        $insertGoTo = '';

        if ($action == 'D') {
            // (original gauge-carry-forward logic remains commented out)
            $insertGoTo = sprintf("ogp_Entry.php?LeaseID=%s&GaugeDate=%s",
                                  $leaseid,
                                  date('Y-m-d',$mydate));
        } else if ($action == 'M') {
            $GpsSQL = sprintf("SELECT * FROM leases WHERE LeaseID=%s",
                                  GetSQLValueString($link, $leaseid, "text"));
            $GpsRslt = mysqli_query($link, $GpsSQL) or die(mysqli_error($link));
            $Gps = mysqli_fetch_assoc($GpsRslt);

            $insertGoTo = sprintf("http://<REDACTED_HOST>"
                                 , GetSQLValueString($link, $Gps['lat'],"float")
                                 , GetSQLValueString($link, $Gps['long'],"float"));
        } else if ($action == 'R') {
            // Add Src=E so RT page can return to Entry consistently (helps offline flush UX)
            $insertGoTo = sprintf("ogp_RT.php?LeaseID=%s&GaugeDate=%s&Src=E",
                                $leaseid,
                                date('Y-m-d',$mydate));
        } else if ($action == 'W') {
            $insertGoTo = sprintf("ogp_WT.php?LeaseID=%s&GaugeDate=%s&Src=E",
                                $leaseid,
                                date('Y-m-d',$mydate));
        } else if ($action == 'T') {        //transfer ticket
            $insertGoTo = sprintf("ogp_TT.php?LeaseID=%s&GaugeDate=%s&Src=E",
                                $leaseid,
                                date('Y-m-d',$mydate));
        }

        /* ===== OFFLINE ADD: if JSON requested, return redirect target instead of header() ===== */
        if ($wantJson) {
            if (!empty($insertGoTo)) {
                ogp_json_exit(['success'=>'yes','redirect'=>$insertGoTo]);
            } else {
                ogp_json_exit(['success'=>'no','message'=>'no-redirect'], 500);
            }
        }
        /* ===================================================================================== */

        if ($insertGoTo != '') {
            header("Location: ".$insertGoTo);
        } else {
            $message = 'Enter Failed';
            header("Location: ogp_Pumper.php?GaugeDate=".date('Y-m-d',$mydate)."&LeaseID=".$leaseid);
        }

        mysqli_close($link);
    }
    catch(Exception $e)
    {
        $message = 'Unable to process request';
        if ($wantJson) { ogp_json_exit(['success'=>'no','message'=>$message], 500); }
        header("Location: ogp_Login.php?result=1");
    }
?>
