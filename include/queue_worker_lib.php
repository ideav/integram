<?php
# Функции воркера очереди (queue-worker.php, #5850): метки баз, подписанный вызов _queue/run.
# Ядро index.php сюда не грузится: воркер только будит базы, отправляет само ядро.
if(!defined("LOGS_DIR"))
    define("LOGS_DIR", dirname(__DIR__)."/logs/");
require_once __DIR__."/queue.php";
require_once __DIR__."/schedule.php";

function Qw_secret($dir){
    return Queue_secret();
}
# Базы с меткой; имя метки — имя базы (как его проверяет ядро, DB_MASK).
function Qw_marked($dir){
    $out = array();
    foreach((array)@scandir($dir) as $f)
        if(is_string($f) && preg_match('/^[a-z0-9_]{1,64}$/', $f) && is_file($dir.$f))
            $out[] = $f;
    sort($out);
    return $out;
}
# Метка снимается, только если её не трогали после начала разбора: постановка во время
# вызова обновляет время метки, и база остаётся в обходе.
function Qw_unmark($dir, $db, $started){
    clearstatcache(TRUE, $dir.$db);
    $m = @filemtime($dir.$db);
    if($m !== FALSE && $m < $started)
        @unlink($dir.$db);
}
function Qw_run($base, $db, $secret){
    $started = time();
    $ts = (string)time();
    $ch = curl_init($base."/".$db."/_queue/run");
    curl_setopt_array($ch, array(CURLOPT_POST => TRUE, CURLOPT_POSTFIELDS => "", CURLOPT_RETURNTRANSFER => TRUE,
        CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => QUEUE_RUN_BUDGET + 60,
        CURLOPT_HTTPHEADER => array("X-Queue-Ts: ".$ts, "X-Queue-Sign: ".Queue_sign($db, $ts, $secret))));
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    $j = json_decode((string)$body, TRUE);
    $ok = $code === 200 && is_array($j) && isset($j["open"]);
    $done = 0;
    if($ok && isset($j["n"]) && is_array($j["n"]))
        foreach(array("ok", "retry", "fail", "defer") as $k)
            $done += isset($j["n"][$k]) ? (int)$j["n"][$k] : 0;
    return array("ok" => $ok, "code" => $code, "open" => $ok ? (int)$j["open"] : -1, "done" => $done,
        "next" => ($ok && isset($j["next"])) ? (int)$j["next"] : 0,
        "started" => $started, "error" => $ok ? "" : ($err !== "" ? $err : mb_substr((string)$body, 0, 300)));
}
function Qw_log($db, $r){
    if($r["ok"] && $r["done"] === 0)
        return;	# пустые обходы журнал не засоряют
    echo date("Y-m-d H:i:s")." $db ".($r["ok"] ? "done=".$r["done"]." open=".$r["open"] : "ERROR http=".$r["code"]." ".$r["error"])."\n";
}
# --- диспетчер расписания (schedule-worker.php, docs/kb/schedule.md) ---------------------
# Вызов POST <base>/<db>/_schedule/run с подписью Schedule_sign. Ответ ядра: ran, failed,
# skipped, next — или gone=1 (таблицы «Расписание» в базе нет), busy=1 (база уже занята).
function Sw_run($base, $db, $secret){
    $ts = (string)time();
    $ch = curl_init($base."/".$db."/_schedule/run");
    curl_setopt_array($ch, array(CURLOPT_POST => TRUE, CURLOPT_POSTFIELDS => "", CURLOPT_RETURNTRANSFER => TRUE,
        CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => SCHEDULE_RUN_BUDGET + SCHEDULE_REPORT_TIMEOUT + 30,
        CURLOPT_HTTPHEADER => array("X-Queue-Ts: ".$ts, "X-Schedule-Sign: ".Schedule_sign($db, $ts, $secret))));
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return Sw_result($code, $body === FALSE ? "" : (string)$body, $err);
}
function Sw_result($code, $body, $err){
    $j = json_decode($body, TRUE);
    $ok = $code === 200 && is_array($j) && (isset($j["ran"]) || isset($j["gone"]) || isset($j["busy"]));
    return array("ok" => $ok, "code" => $code, "gone" => $ok && !empty($j["gone"]), "busy" => $ok && !empty($j["busy"]),
        "ran" => ($ok && isset($j["ran"])) ? (int)$j["ran"] : 0, "failed" => ($ok && isset($j["failed"])) ? (int)$j["failed"] : 0,
        "error" => $ok ? "" : ($err !== "" ? $err : mb_substr($body, 0, 300)));
}
function Sw_log($db, $r){
    if($r["ok"] && !$r["gone"] && $r["ran"] + $r["failed"] === 0)
        return;	# пустые обходы журнал не засоряют
    echo date("Y-m-d H:i:s")." $db ".(!$r["ok"] ? "ERROR http=".$r["code"]." ".$r["error"]
        : ($r["gone"] ? "no table, unmarked" : "ran=".$r["ran"]." failed=".$r["failed"]))."\n";
}
