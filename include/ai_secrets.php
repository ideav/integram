<?php
# crm#6080: ключ своей модели ИИ базы. Лежит на сервере CRM вне веб-корня, в «Настройку» (269)
# не пишется: AI_SECRETS_DIR/<база>.json, права 0600, поля {provider, url, model, token}.
# Каталог — константа или переменная окружения AI_SECRETS_DIR, по умолчанию <родитель корня сайта>/data/ai-secrets.
# Читает его CRM (callIntegramAgent) и шлёт агенту полем llm; наружу ключ не отдаётся.
# Тем же файлом пользуется перенос ключей из 269 (scripts/ai-secrets-migrate-6080.php).

if(!function_exists("aiSecretDir")){

function aiSecretDir(){
    $dir = "";
    if(function_exists("aiConfigValue"))
        $dir = aiConfigValue(array("AI_SECRETS_DIR"));
    elseif(defined("AI_SECRETS_DIR"))
        $dir = trim((string)AI_SECRETS_DIR);
    elseif(getenv("AI_SECRETS_DIR") !== false)
        $dir = trim((string)getenv("AI_SECRETS_DIR"));
    if($dir === "")
        $dir = dirname(__DIR__, 2)."/data/ai-secrets";
    return rtrim($dir, "/\\");
}
# Файл секрета базы; "" — имя базы недопустимо.
function aiSecretFile($db){
    $db = (string)$db;
    if(!preg_match('/^[A-Za-z0-9_]{1,64}$/', $db))
        return "";
    return aiSecretDir()."/".$db.".json";
}
# Провайдер: "" | имя в нижнем регистре; null — недопустимое имя.
function aiSecretProvider($v){
    $v = strtolower(trim((string)$v));
    if($v === "")
        return "";
    return preg_match('/^[a-z0-9][a-z0-9_.-]{0,39}$/', $v) ? $v : null;
}
# Ошибка полей секрета (текст) или "" — всё верно. Ключ — печатные ASCII без пробелов.
function aiSecretInvalid($s){
    if(!preg_match('#^https://[^\s/@]+(/\S*)?$#i', (string)$s["url"]) || strlen($s["url"]) > 500)
        return "url";
    if((string)$s["token"] === "" || strlen($s["token"]) > 1024 || !preg_match('/^[\x21-\x7e]+$/', $s["token"]))
        return "token";
    if(aiSecretProvider($s["provider"]) === null)
        return "provider";
    if(strlen((string)$s["model"]) > 200 || preg_match('/[\x00-\x1f]/', (string)$s["model"]))
        return "model";
    return "";
}
# Секрет базы {provider, url, model, token} или null (нет, не читается, неполный).
function aiSecretRead($db){
    $file = aiSecretFile($db);
    if($file === "" || !is_file($file))
        return null;
    $data = json_decode((string)@file_get_contents($file), true);
    if(!is_array($data))
        return null;
    $s = array();
    foreach(array("provider", "url", "model", "token") as $k)
        $s[$k] = isset($data[$k]) && is_scalar($data[$k]) ? trim((string)$data[$k]) : "";
    return aiSecretInvalid($s) === "" ? $s : null;
}
# Записать секрет базы (null — удалить). true — получилось. Запись атомарная: временный файл 0600 + rename.
function aiSecretWrite($db, $s){
    $file = aiSecretFile($db);
    if($file === "")
        return false;
    if($s === null)
        return !file_exists($file) || @unlink($file);
    $dir = dirname($file);
    if(!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir))
        return false;
    $json = json_encode(array("provider" => (string)$s["provider"], "url" => (string)$s["url"],
        "model" => (string)$s["model"], "token" => (string)$s["token"], "updated" => gmdate("c")),
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $tmp = $dir."/.".basename($file).".".bin2hex(random_bytes(4));
    $old = umask(0077);
    $ok = @file_put_contents($tmp, $json) === strlen($json);
    umask($old);
    if($ok)
        @chmod($tmp, 0600);
    if(!$ok || !@rename($tmp, $file)){
        @unlink($tmp);
        return false;
    }
    return true;
}

}
