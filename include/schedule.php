<?php
# Расписание запросов базы (#5850, docs/api-queue-tz.md §3.2, docs/kb/schedule.md).
# Служебная таблица «Расписание запросов» в базе: какой запрос, от чьего имени, раз во сколько
# минут. Администратор базы заполняет её и подтверждает (POST _schedule ставит строкам подпись);
# одна строка крона на хост (schedule-worker.php) раз в 5 минут будит базы с меткой
# logs/_schedule/<база> подписанным POST /<db>/_schedule/run, и ядро базы выполняет созревшие строки.
if(!defined("SCHEDULE_TABLE_NAME")){
    define("SCHEDULE_TABLE_NAME", "Расписание запросов");
    define("SCHEDULE_ACT_RUN", "Выполнить");		# запрос с confirmed=1: SET-запрос применяет изменения
    define("SCHEDULE_ACT_QUEUE", "В очередь");		# строки запроса — задания очереди (§4.3)
    define("SCHEDULE_MIN_PERIOD", 5);				# минут: крон диспетчера раз в 5 минут
    define("SCHEDULE_RUN_BUDGET", 200);				# секунд на один вызов _schedule/run
    define("SCHEDULE_REPORT_TIMEOUT", 120);			# секунд на один запрос
}
# Реквизиты таблицы «Расписание запросов» (главное значение — название строки): имя => описание поля Schema_apply.
function Schedule_fields(){
    return array(
        "Запрос" => array("ref" => "Запрос"),
        "Пользователь" => array("ref" => "Пользователь"),
        "Режим запуска" => array("type" => "SHORT"),
        "Период, мин" => array("type" => "NUMBER"),
        "Следующий запуск" => array("type" => "DATETIME"),
        "Активно" => array("type" => "BOOLEAN"),
        "Последний запуск" => array("type" => "DATETIME"),
        "Длительность, с" => array("type" => "NUMBER"),
        "Результат" => array("type" => "MEMO"),
        "Подпись администратора" => array("type" => "SHORT"));
}
# Реквизиты-ссылки: их значение в ядре хранится строкой с t = id записи-цели и val = id реквизита.
function Schedule_ref_fields(){
    $out = array();
    foreach(Schedule_fields() as $name => $f)
        if(isset($f["ref"]))
            $out[] = $name;
    return $out;
}
# --- чистые правила ------------------------------------------------------------------
# BOOLEAN ядра: «да» хранится как "1", «нет» — "-1" или пусто (Boolean_Store_Val).
function Schedule_active($v){
    return !in_array(mb_strtolower(trim((string)$v)), array("", "-1", "0", "false", "нет", "no"), TRUE);
}
# Подпись администратора строки: запуск от имени пользователя строки разрешил администратор
# базы. Подпись связывает строку, запрос, пользователя и режим: поменял кто-то из них не
# администратор — подпись не сходится и строка не выполняется, пока администратор не подтвердит её снова.
function Schedule_stamp($db, $row, $secret){
    return hash_hmac("sha256", "schedule-row:".$db.":".(int)$row["id"].":".(int)$row["f"]["Запрос"].":".(int)$row["f"]["Пользователь"]
        .":".Schedule_mode($row["f"]["Режим запуска"]), (string)$secret);
}
function Schedule_stamp_ok($db, $row, $secret){
    return (string)$secret !== "" && hash_equals(Schedule_stamp($db, $row, $secret), (string)$row["f"]["Подпись администратора"]);
}
function Schedule_mode($v){
    $v = trim((string)$v);
    return $v === "" ? SCHEDULE_ACT_RUN : $v;
}
function Schedule_period($v){
    return max(SCHEDULE_MIN_PERIOD, (int)$v);
}
# Следующий запуск после запуска в момент $now: от прежнего срока шагами периода, первый срок
# позже $now. График не сползает от опозданий крона, а пропущенные периоды (сервер лежал)
# не догоняются пачкой — запуск один. Пустой срок — отсчёт от $now.
function Schedule_next_run($next, $periodMin, $now){
    $p = Schedule_period($periodMin) * 60;
    $next = (int)$next;
    if($next <= 0)
        return $now + $p;
    if($next > $now)
        return $next;
    return $next + (intdiv($now - $next, $p) + 1) * $p;
}
# Строка созрела: активна, заполнены запрос и пользователь, срок наступил (пустой — сразу),
# подпись администратора сходится. Отвечает "" — созрела, иначе причина пропуска
# (для неактивных и не созревших — "-").
function Schedule_due_reason($row, $now, $stampOk = TRUE){
    $f = $row["f"];
    if(!Schedule_active($f["Активно"]))
        return "-";
    if((int)$f["Следующий запуск"] > $now)
        return "-";
    if((int)$f["Запрос"] <= 0)
        return "не указан запрос";
    if((int)$f["Пользователь"] <= 0)
        return "не указан пользователь";
    $act = Schedule_mode($f["Режим запуска"]);
    if(!in_array($act, array(SCHEDULE_ACT_RUN, SCHEDULE_ACT_QUEUE), TRUE))
        return "неизвестный режим «".$act."» (".SCHEDULE_ACT_RUN." / ".SCHEDULE_ACT_QUEUE.")";
    if(!$stampOk)
        return "строка не подтверждена администратором: после правки запроса, пользователя или режима её подтверждает администратор (POST _schedule)";
    return "";
}
# --- ядро диспетчера над портом -----------------------------------------------------
# Порт — массив замыканий (как Queue_sql_port): боевой — Schedule_sql_port(), в тестах — память.
#   now() | rows() → [row] | cas($id, $field, $old, $new) → bool | set($id, $field, $val)
#   stamp_ok($row) → bool | run($row) → ["ok" => bool, "text" => …] | log($rec)
# row = ["id" => …, "name" => …, "f" => [имя реквизита => значение]]
#
# Захват строки — сравнение-с-обменом «Следующего запуска» со старого срока на новый: из двух
# диспетчеров запрос выполняет один, второй видит уже сдвинутый срок.
function Schedule_tick($port, $deadline){
    $n = array("ran" => 0, "failed" => 0, "skipped" => 0);
    foreach($port["rows"]() as $row){
        $now = $port["now"]();
        if($now >= $deadline)
            break;
        $why = Schedule_due_reason($row, $now, $port["stamp_ok"]($row));
        if($why === "-")
            continue;
        $old = (string)$row["f"]["Следующий запуск"];
        $new = Schedule_next_run($old, $row["f"]["Период, мин"], $now);
        if(!$port["cas"]($row["id"], "Следующий запуск", $old, (string)$new)){
            $n["skipped"]++;
            $port["log"](array("row" => $row["id"], "name" => $row["name"], "skipped" => "next changed by another run", "next" => $old));
            continue;
        }
        if($why !== "")
            $r = array("ok" => FALSE, "text" => $why);
        else
            try{
                $r = $port["run"]($row);
            }
            catch(Throwable $e){
                $r = array("ok" => FALSE, "text" => strip_tags(html_entity_decode($e->getMessage())));
            }
        $took = max(0, $port["now"]() - $now);
        $text = mb_substr(($r["ok"] ? "" : "Ошибка: ").(string)$r["text"], 0, 2000);
        $port["set"]($row["id"], "Последний запуск", (string)$now);
        $port["set"]($row["id"], "Длительность, с", (string)$took);
        $port["set"]($row["id"], "Результат", $text);
        $port["log"](array("row" => $row["id"], "name" => $row["name"], "report" => (int)$row["f"]["Запрос"],
            "ok" => (bool)$r["ok"], "sec" => $took, "text" => mb_substr($text, 0, 500)));
        $n[$r["ok"] ? "ran" : "failed"]++;
    }
    return $n;
}
# Ближайший срок среди активных строк (0 — активных нет).
function Schedule_nearest($rows){
    $min = 0;
    foreach($rows as $row)
        if(Schedule_active($row["f"]["Активно"])){
            $t = max(1, (int)$row["f"]["Следующий запуск"]);
            $min = $min ? min($min, $t) : $t;
        }
    return $min;
}
# --- подпись вызова диспетчера: тот же секрет, что у очереди, своя приставка ----------
function Schedule_sign($db, $ts, $secret){
    return hash_hmac("sha256", "schedule-run:".$db.":".(int)$ts, (string)$secret);
}
function Schedule_sign_ok($db, $ts, $sig, $secret, $now){
    if((string)$secret === "" || !ctype_digit((string)$ts) || abs($now - (int)$ts) > QUEUE_SIGN_WINDOW)
        return FALSE;
    return hash_equals(Schedule_sign($db, $ts, $secret), (string)$sig);
}
function Schedule_marker_dir(){
    return LOGS_DIR."_schedule/";
}
function Schedule_mark($db){
    if(!is_dir(Schedule_marker_dir()))
        @mkdir(Schedule_marker_dir(), 0770, TRUE);
    if(!is_dir(Queue_marker_dir()))
        @mkdir(Queue_marker_dir(), 0770, TRUE);
    Queue_secret_ensure();
    @touch(Schedule_marker_dir().$db);
}
# --- таблица «Расписание запросов» в базе ------------------------------------------------------
function Schedule_table_id(){
    if(!isset($GLOBALS["SCHEDULE_TABLE_ID"])){
        $t = Sj_find_table(SCHEDULE_TABLE_NAME);
        $GLOBALS["SCHEDULE_TABLE_ID"] = $t ? (int)$t["id"] : 0;
    }
    return $GLOBALS["SCHEDULE_TABLE_ID"];
}
function Schedule_reqs(){
    if(!isset($GLOBALS["SCHEDULE_REQS"])){
        $GLOBALS["SCHEDULE_REQS"] = array();
        foreach(Sj_type_reqs(Schedule_table_id()) as $r)
            $GLOBALS["SCHEDULE_REQS"][$r["name"]] = (int)$r["id"];
    }
    return $GLOBALS["SCHEDULE_REQS"];
}
function Schedule_ready(){
    if(!Schedule_table_id())
        return FALSE;
    $r = Schedule_reqs();
    foreach(array_keys(Schedule_fields()) as $name)
        if(!isset($r[$name]))
            return FALSE;
    return TRUE;
}
function Schedule_spec(){
    $fields = array();
    foreach(Schedule_fields() as $name => $f)
        $fields[] = array_merge(array("name" => $name), $f);
    return array("tables" => array(array("name" => SCHEDULE_TABLE_NAME, "fields" => $fields)),
        "roles" => array(array("name" => "Администратор", "grants" => array(array("table" => SCHEDULE_TABLE_NAME, "level" => "WRITE")))));
}
function Schedule_ensure_schema(){
    if(Schedule_ready())
        return;
    Schema_apply(Schedule_spec());
    unset($GLOBALS["SCHEDULE_TABLE_ID"], $GLOBALS["SCHEDULE_REQS"]);
}
# --- боевой порт ------------------------------------------------------------------------
function Schedule_sql_rows(){
    global $z;
    $tid = Schedule_table_id();
    $names = array_flip(Schedule_reqs());
    $rows = array();
    $res = Exec_sql("SELECT id, val FROM $z WHERE up=1 AND t=$tid ORDER BY id LIMIT 1000", "Schedule: rows");
    while($r = mysqli_fetch_array($res))
        $rows[(int)$r[0]] = array("id" => (int)$r[0], "name" => (string)$r[1], "f" => array_fill_keys(array_keys(Schedule_fields()), ""));
    if(!count($rows))
        return array();
    $refs = array();	# id реквизита-ссылки => имя
    foreach(Schedule_ref_fields() as $name)
        $refs[(int)Schedule_reqs()[$name]] = $name;
    $res = Exec_sql("SELECT up, t, val FROM $z WHERE up IN (".implode(",", array_keys($rows)).")", "Schedule: values");
    while($v = mysqli_fetch_array($res)){
        if(isset($names[(int)$v[1]]) && !isset($refs[(int)$v[1]]))
            $rows[(int)$v[0]]["f"][$names[(int)$v[1]]] = (string)$v[2];
        elseif(ctype_digit((string)$v[2]) && isset($refs[(int)$v[2]]))	# ссылка: t — запись-цель, val — реквизит
            $rows[(int)$v[0]]["f"][$refs[(int)$v[2]]] = (string)(int)$v[1];
    }
    return array_values($rows);
}
function Schedule_sql_value_id($id, $field){
    global $z;
    $r = Schedule_reqs();
    $row = mysqli_fetch_array(Exec_sql("SELECT id FROM $z WHERE up=".(int)$id." AND t=".(int)$r[$field]." LIMIT 1", "Schedule: find value"));
    return $row ? (int)$row[0] : 0;
}
function Schedule_sql_set($id, $field, $val){
    global $z;
    if($vid = Schedule_sql_value_id($id, $field))
        Exec_sql("UPDATE $z SET val='".Sql_escape($val)."' WHERE id=$vid", "Schedule: set $field");
    elseif((string)$val !== "")
        Insert((int)$id, 1, (int)Schedule_reqs()[$field], (string)$val, "Schedule: set $field");
}
# Сравнение-с-обменом. Пустой срок — значения нет или оно пустое: тогда значение вставляется,
# если его всё ещё нет. Задвоенные строки значения меняются все разом (иначе строка заклинила бы).
function Schedule_sql_cas($id, $field, $old, $new){
    global $z;
    if((string)$old === "" && !Schedule_sql_value_id($id, $field)){
        Insert((int)$id, 1, (int)Schedule_reqs()[$field], (string)$new, "Schedule: claim $field");
        return TRUE;
    }
    Exec_sql("UPDATE $z SET val='".Sql_escape($new)."' WHERE up=".(int)$id." AND t=".(int)Schedule_reqs()[$field]
        ." AND val='".Sql_escape($old)."'", "Schedule: claim $field");
    return (int)$GLOBALS["affected_rows"] >= 1;
}
function Schedule_log($rec){
    logWrite("cron", array_merge(logHead(), $rec));
}
function Schedule_report_name($id){
    global $z;
    $row = mysqli_fetch_array(Exec_sql("SELECT val FROM $z WHERE id=".(int)$id." AND t=".REPORT, "Schedule: report name"));
    if(!$row)
        throw new Exception("запрос ".(int)$id." не найден");
    return (string)$row[0];
}
# Запрос отдельным HTTP-запросом к себе с токеном исполнителя (как BtQueryLoopback): отчёт
# работает в своём процессе со своими глобалами. $post — тело POST (с _xsrf исполнителя) или NULL.
function Schedule_report_http($name, $user, $post){
    global $z;
    $base = BtLoopbackBase();
    if($base === "")
        throw new Exception("не задан адрес сервера (BUTTON_TRIGGER_BASE_URL)");
    $ch = curl_init("$base/$z/report/".BtEncodeUriComponent($name)."?JSON_KV");
    curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => TRUE, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => SCHEDULE_REPORT_TIMEOUT,
        CURLOPT_HTTPHEADER => array("X-Authorization: ".$user["token"], "Accept: application/json", "User-Agent: Integram schedule")));
    if($post !== NULL){
        curl_setopt($ch, CURLOPT_POST, TRUE);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query(array_merge($post, array("_xsrf" => $user["xsrf"]))));
    }
    $raw = curl_exec($ch);
    $errno = curl_errno($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if($errno)
        throw new Exception("запрос «".$name."»: ".$err);
    $data = json_decode((string)$raw, TRUE);
    $e = Schedule_report_error($code, $data, (string)$raw);
    if($e !== "")
        throw new Exception("запрос «".$name."»: ".$e);
    return array("data" => $data, "raw" => (string)$raw);
}
# Ответ запроса → текст ошибки ("" — успех).
function Schedule_report_error($code, $data, $raw){
    if(!is_array($data))
        return "ответ не JSON (HTTP $code): ".mb_substr($raw, 0, 300);
    if(isset($data["error"]))
        return is_scalar($data["error"]) ? (string)$data["error"] : json_encode($data["error"], JSON_UNESCAPED_UNICODE);
    if(count($data) === 1 && isset($data[0]["error"]))
        return (string)$data[0]["error"];
    if($code !== 200)
        return "HTTP $code";
    return "";
}
# Выполнить строку расписания от имени её пользователя.
function Schedule_run_row($row){
    $name = Schedule_report_name((int)$row["f"]["Запрос"]);
    $user = BtLoadUser((int)$row["f"]["Пользователь"]);
    if(Schedule_mode($row["f"]["Режим запуска"]) === SCHEDULE_ACT_QUEUE){
        $r = Schedule_report_http($name, $user, NULL);
        $jobs = array();
        foreach($r["data"] as $line)
            if($j = Queue_row_to_job($line))
                $jobs[] = $j;
        if(!count($jobs))
            return array("ok" => TRUE, "text" => "строк ".count($r["data"]).", заданий 0");
        $out = Queue_as_author($user["user_id"], function() use ($jobs){ return Queue_accept($jobs, TRUE, FALSE); });
        $n = array("queued" => 0, "exists" => 0);
        foreach($out as $o)
            $n[$o["status"] === "queued" ? "queued" : "exists"]++;
        return array("ok" => TRUE, "text" => "строк ".count($r["data"]).", в очередь ".$n["queued"].", уже были ".$n["exists"]);
    }
    $r = Schedule_report_http($name, $user, array("confirmed" => "1"));
    return array("ok" => TRUE, "text" => mb_substr($r["raw"], 0, 300));
}
function Schedule_sql_port(){
    return array(
        "now" => function(){ return time(); },
        "rows" => "Schedule_sql_rows", "cas" => "Schedule_sql_cas", "set" => "Schedule_sql_set",
        "stamp_ok" => function($row){ return Schedule_stamp_ok((string)$GLOBALS["z"], $row, Queue_secret()); },
        "run" => "Schedule_run_row", "log" => "Schedule_log");
}
# --- эндпоинты ----------------------------------------------------------------------------
function Schedule_json($data, $code = ""){
    if($code !== "" && !headers_sent())
        header("HTTP/1.0 $code");
    api_dump(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "schedule.json");
}
function Schedule_list(){
    $out = array();
    foreach(Schedule_sql_rows() as $row){
        $f = $row["f"];
        $out[] = array("id" => $row["id"], "name" => $row["name"], "report" => (int)$f["Запрос"], "user" => (int)$f["Пользователь"],
            "mode" => Schedule_mode($f["Режим запуска"]), "approved" => Schedule_stamp_ok((string)$GLOBALS["z"], $row, Queue_secret()),
            "period" => Schedule_period($f["Период, мин"]),
            "active" => Schedule_active($f["Активно"]), "next" => (int)$f["Следующий запуск"], "last" => (int)$f["Последний запуск"],
            "sec" => (int)$f["Длительность, с"], "result" => $f["Результат"]);
    }
    return $out;
}
# /<db>/_schedule: GET — строки расписания; POST — включить и подтвердить (администратор: таблица,
# метка базы, подпись всем строкам — запуск каждой от имени её пользователя разрешён).
function Schedule_endpoint($com){
    global $z;
    if(isset($com[3]) && (string)$com[3] !== "")
        my_die(t9n("[RU]Неизвестное действие расписания[EN]unknown schedule action"), "404 Not Found");
    if($_SERVER["REQUEST_METHOD"] === "POST"){
        check();
        if(!Mail_is_admin())
            my_die(t9n("[RU]Расписание включает администратор базы[EN]the schedule is set up by the database admin"), "403 Forbidden");
        Schedule_ensure_schema();
        Schedule_mark($z);
        foreach(Schedule_sql_rows() as $row)
            if(!Schedule_stamp_ok($z, $row, Queue_secret()))
                Schedule_sql_set($row["id"], "Подпись администратора", Schedule_stamp($z, $row, Queue_secret()));
        Schedule_json(array("table" => Schedule_table_id(), "rows" => Schedule_list()));
    }
    if(!Schedule_ready())
        Schedule_json(array("table" => 0, "rows" => array()));
    if(!Mail_is_admin() && Check_Grant(1, Schedule_table_id(), "READ", FALSE) !== TRUE)
        my_die(t9n("[RU]Нет доступа к расписанию[EN]no access to the schedule"), "403 Forbidden");
    if(Schedule_table_id())
        Schedule_mark($z);	# таблицу завели не через POST _schedule — база попадает в обход при первом просмотре
    Schedule_json(array("table" => Schedule_table_id(), "rows" => Schedule_list()));
}
# POST /<db>/_schedule/run — вызывает только schedule-worker.php: подпись HMAC (X-Queue-Ts,
# X-Schedule-Sign), токена нет. Выполняет созревшие строки и отвечает счётчиками и ближайшим
# сроком; gone=1 — таблицы нет, метку можно снять.
function Schedule_run_endpoint(){
    global $z;
    $GLOBALS["dumpAPI"] = 1;
    $ts = isset($_SERVER["HTTP_X_QUEUE_TS"]) ? (string)$_SERVER["HTTP_X_QUEUE_TS"] : "";
    $sig = isset($_SERVER["HTTP_X_SCHEDULE_SIGN"]) ? (string)$_SERVER["HTTP_X_SCHEDULE_SIGN"] : "";
    if($_SERVER["REQUEST_METHOD"] !== "POST" || !Schedule_sign_ok($z, $ts, $sig, Queue_secret(), time()))
        Schedule_json(array("error" => "bad signature"), "403 Forbidden");
    if(!Schedule_ready())
        Schedule_json(array("gone" => 1));
    ignore_user_abort(TRUE);
    set_time_limit(SCHEDULE_RUN_BUDGET + SCHEDULE_REPORT_TIMEOUT + 60);
    $lock = @fopen(LOGS_DIR.$z."_schedule.lock", "c");
    if(!$lock || !flock($lock, LOCK_EX | LOCK_NB))
        Schedule_json(array("busy" => 1));
    $n = Schedule_tick(Schedule_sql_port(), time() + SCHEDULE_RUN_BUDGET);
    flock($lock, LOCK_UN);
    fclose($lock);
    $n["next"] = Schedule_nearest(Schedule_sql_rows());
    Schedule_json($n);
}
