<?php
# Диспетчер расписания (#5850, docs/kb/schedule.md). Одна строка крона на хост, раз в 5 минут:
#   */5 * * * * /usr/bin/flock -n /tmp/integram-schedule.lock php <сайт>/schedule-worker.php --base=https://ideav.ru >> <сайт>/logs/schedule-worker.log 2>&1
# Обходит метки logs/_schedule/<база> (их ставит ядро, когда база включает «Расписание запросов») и по
# каждой базе зовёт POST <base>/<база>/_schedule/run, подписанный секретом очереди. Запросы
# выполняет ядро базы от имени пользователя строки. Базы — по одной, поэтому на хосте
# одновременно работает один вызов диспетчера и один запрос. Метка снимается, когда таблицы нет.
if(PHP_SAPI !== "cli"){
    http_response_code(404);
    exit;
}
require_once __DIR__."/include/queue_worker_lib.php";
$opt = getopt("", array("base:"));
$base = isset($opt["base"]) ? rtrim((string)$opt["base"], "/") : (string)getenv("INTEGRAM_QUEUE_BASE_URL");
if(!preg_match('~^https?://~', $base)){
    fwrite(STDERR, "schedule-worker: --base=https://host is required\n");
    exit(2);
}
$dir = __DIR__."/logs/_schedule/";
$secret = Queue_secret();
foreach(Qw_marked($dir) as $db){
    $r = Sw_run($base, $db, $secret);
    Sw_log($db, $r);
    if($r["gone"])
        @unlink($dir.$db);
}
