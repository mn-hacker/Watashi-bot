<?php

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../botapi.php';

header('Content-Type: application/json; charset=UTF-8');
date_default_timezone_set('Asia/Tehran');
ini_set('default_charset', 'UTF-8');

function manageJson($status, $message, $data = [], $httpCode = 200)
{
    http_response_code($httpCode);
    echo json_encode(array(
        'status' => $status,
        'msg' => $message,
        'obj' => $data
    ), JSON_UNESCAPED_UNICODE);
    exit;
}

function manageMaskKey($value)
{
    $value = (string)$value;
    if (strlen($value) <= 8) {
        return $value === '' ? '' : '••••';
    }
    return substr($value, 0, 4) . '…' . substr($value, -4);
}

function managePdo()
{
    global $pdo;
    if (!$pdo instanceof PDO) {
        manageJson(false, 'Database is not connected', array(), 500);
    }
    return $pdo;
}

function manageRows($sql, $params = array())
{
    $stmt = managePdo()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function manageExec($sql, $params = array())
{
    $stmt = managePdo()->prepare($sql);
    $stmt->execute($params);
    return $stmt->rowCount();
}

function manageColumns($table)
{
    static $cache = array();
    if (!isset($cache[$table])) {
        $out = array();
        foreach (manageRows("SHOW COLUMNS FROM `$table`") as $col) {
            $out[] = $col['Field'];
        }
        $cache[$table] = $out;
    }
    return $cache[$table];
}

function manageTableExists($table)
{
    if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
        return false;
    }
    $rows = manageRows("SHOW TABLES LIKE '" . $table . "'");
    return count($rows) > 0;
}

function manageInstallDir()
{
    return dirname(__DIR__);
}

function manageBackupDir()
{
    $dir = manageInstallDir() . '/backups';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    return $dir;
}

function manageShell($cmd)
{
    if (!function_exists('proc_open')) {
        return array(127, 'proc_open is disabled');
    }
    $desc = array(1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
    $proc = @proc_open($cmd, $desc, $pipes);
    if (!is_resource($proc)) {
        return array(127, 'Could not start command');
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    return array($code, trim($stdout . ($stderr !== '' ? "\n" . $stderr : '')));
}

function manageRootShell($cmd)
{
    if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
        $test = manageShell('sudo -n true 2>&1');
        if ($test[0] === 0) {
            return manageShell('sudo -n sh -c ' . escapeshellarg($cmd));
        }
        return array(126, 'This action needs root on the bot server (or passwordless sudo for the web user).');
    }
    return manageShell($cmd);
}

function manageHttpGet($url, $timeout = 25)
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT => $timeout + 30,
            CURLOPT_USERAGENT => 'Watashi-Panel'
        ));
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        return array($code, is_string($body) ? $body : '', $err);
    }
    $ctx = stream_context_create(array('http' => array('timeout' => $timeout, 'user_agent' => 'Watashi-Panel')));
    $body = @file_get_contents($url, false, $ctx);
    return array($body === false ? 0 : 200, is_string($body) ? $body : '', $body === false ? 'Download failed' : '');
}

function manageDownloadFile($url, $dest, $timeout = 60)
{
    if (function_exists('curl_init')) {
        $fp = @fopen($dest, 'wb');
        if (!$fp) {
            return array(0, 'Cannot write ' . $dest);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_FILE => $fp,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT => $timeout * 4,
            CURLOPT_USERAGENT => 'Watashi-Panel'
        ));
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        fclose($fp);
        return array($code, $err);
    }
    $res = manageHttpGet($url, $timeout);
    if ($res[0] >= 200 && $res[0] < 300) {
        file_put_contents($dest, $res[1]);
    }
    return array($res[0], $res[2]);
}

function manageUnzip($zip, $dest)
{
    if (!is_dir($dest)) {
        @mkdir($dest, 0755, true);
    }
    if (class_exists('ZipArchive')) {
        $za = new ZipArchive();
        if ($za->open($zip) === true) {
            $za->extractTo($dest);
            $za->close();
            return array(true, '');
        }
    }
    $res = manageShell('unzip -q ' . escapeshellarg($zip) . ' -d ' . escapeshellarg($dest) . ' 2>&1');
    if ($res[0] === 0) {
        return array(true, '');
    }
    return array(false, $res[1]);
}

function manageCopyTree($src, $dst, $skip = array())
{
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $item) {
        $rel = str_replace('\\', '/', substr($item->getPathname(), strlen($src) + 1));
        if (in_array($rel, $skip, true)) {
            continue;
        }
        $target = $dst . '/' . $rel;
        if ($item->isDir()) {
            if (!is_dir($target)) {
                @mkdir($target, 0755, true);
            }
        } else {
            $dir = dirname($target);
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            @copy($item->getPathname(), $target);
        }
    }
}

function manageRemoveTree($dir, $skip = array(), $root = '')
{
    if ($root === '') {
        $root = $dir;
    }
    $removed = 0;
    $items = @scandir($dir);
    if (!is_array($items)) {
        return 0;
    }
    foreach ($items as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        $path = $dir . '/' . $name;
        $rel = ltrim(substr($path, strlen($root)), '/');
        if (in_array($rel, $skip, true)) {
            continue;
        }
        if (is_dir($path) && !is_link($path)) {
            $removed += manageRemoveTree($path, $skip, $root);
            @rmdir($path);
        } else {
            if (@unlink($path)) {
                $removed++;
            }
        }
    }
    return $removed;
}

function manageConfigValue($name)
{
    $file = manageInstallDir() . '/config.php';
    if (!is_file($file)) {
        return '';
    }
    $src = (string)file_get_contents($file);
    if (preg_match('/\$' . preg_quote($name, '/') . '\s*=\s*([\'"])(.*?)\1\s*;/s', $src, $m)) {
        return $m[2];
    }
    return '';
}

function manageConfigSet($name, $value)
{
    $file = manageInstallDir() . '/config.php';
    if (!is_file($file)) {
        return false;
    }
    $src = (string)file_get_contents($file);
    $line = '$' . $name . " = '" . addcslashes($value, "'\\") . "';";
    $pattern = '/\$' . preg_quote($name, '/') . '\s*=\s*([\'"]).*?\1\s*;/s';
    if (preg_match($pattern, $src)) {
        $src = preg_replace_callback($pattern, function () use ($line) {
            return $line;
        }, $src, 1);
    } else {
        $src = rtrim($src) . "\n" . $line . "\n";
    }
    return @file_put_contents($file, $src) !== false;
}

function manageSqlDump()
{
    $pdo = managePdo();
    $out = "-- Watashi Bot database backup\n-- " . date('c') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n";
    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        $create = $pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM);
        $out .= "DROP TABLE IF EXISTS `$table`;\n" . $create[1] . ";\n\n";
        $rows = $pdo->query("SELECT * FROM `$table`")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $vals = array();
            foreach ($row as $v) {
                $vals[] = $v === null ? 'NULL' : $pdo->quote((string)$v);
            }
            $out .= "INSERT INTO `$table` (`" . implode('`,`', array_keys($row)) . "`) VALUES (" . implode(',', $vals) . ");\n";
        }
        $out .= "\n";
    }
    $out .= "SET FOREIGN_KEY_CHECKS=1;\n";
    return $out;
}

function manageSqlSplit($sql)
{
    $stmts = array();
    $buf = '';
    $inStr = false;
    $quote = '';
    $len = strlen($sql);
    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        if ($inStr) {
            $buf .= $ch;
            if ($ch === '\\' && $i + 1 < $len) {
                $buf .= $sql[++$i];
                continue;
            }
            if ($ch === $quote) {
                $inStr = false;
            }
            continue;
        }
        if ($ch === "'" || $ch === '"') {
            $inStr = true;
            $quote = $ch;
            $buf .= $ch;
            continue;
        }
        if ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-') {
            while ($i < $len && $sql[$i] !== "\n") {
                $i++;
            }
            continue;
        }
        if ($ch === ';') {
            $t = trim($buf);
            if ($t !== '') {
                $stmts[] = $t;
            }
            $buf = '';
            continue;
        }
        $buf .= $ch;
    }
    $t = trim($buf);
    if ($t !== '') {
        $stmts[] = $t;
    }
    return $stmts;
}

function manageSendDocument($chatId, $path, $caption = '')
{
    global $APIKEY;
    if (!function_exists('curl_init') || empty($APIKEY) || !is_file($path)) {
        return false;
    }
    $ch = curl_init('https://api.telegram.org/bot' . $APIKEY . '/sendDocument');
    curl_setopt_array($ch, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_POSTFIELDS => array(
            'chat_id' => $chatId,
            'caption' => $caption,
            'document' => new CURLFile($path)
        )
    ));
    $res = curl_exec($ch);
    curl_close($ch);
    $data = is_string($res) ? json_decode($res, true) : null;
    return is_array($data) && !empty($data['ok']);
}

function manageCronRead()
{
    $res = manageShell('crontab -l 2>&1');
    if ($res[0] !== 0) {
        return array();
    }
    $lines = preg_split('/\r?\n/', trim($res[1]));
    $out = array();
    foreach ($lines as $line) {
        if (trim($line) !== '' && stripos($line, 'no crontab for') === false) {
            $out[] = $line;
        }
    }
    return $out;
}

function manageCronWrite($lines)
{
    $tmp = tempnam(sys_get_temp_dir(), 'wscron');
    if ($tmp === false) {
        return array(1, 'Cannot create a temporary file');
    }
    file_put_contents($tmp, count($lines) ? implode("\n", $lines) . "\n" : '');
    $res = manageShell('crontab ' . escapeshellarg($tmp) . ' 2>&1');
    @unlink($tmp);
    return $res;
}

function manageScheduleGet()
{
    $file = manageBackupDir() . '/schedule.json';
    $def = array('freq' => 'off', 'keep' => 10);
    if (!is_file($file)) {
        return $def;
    }
    $data = json_decode((string)file_get_contents($file), true);
    if (!is_array($data)) {
        return $def;
    }
    return array_merge($def, $data);
}

function manageEnsureBackupTask()
{
    $file = manageInstallDir() . '/backup_task.php';
    $code = <<<'PHP'
<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$dir = __DIR__;
require_once $dir . '/config.php';
$bdir = $dir . '/backups';
if (!is_dir($bdir)) { @mkdir($bdir, 0755, true); }
$keep = 10;
if (is_file($bdir . '/schedule.json')) {
    $s = json_decode((string)file_get_contents($bdir . '/schedule.json'), true);
    if (is_array($s) && isset($s['keep'])) { $keep = max(1, (int)$s['keep']); }
}
if (!isset($pdo) || !$pdo instanceof PDO) { exit(1); }
$out = "-- Watashi Bot automatic backup\n-- " . date('c') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n";
$tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
foreach ($tables as $table) {
    $create = $pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM);
    $out .= "DROP TABLE IF EXISTS `$table`;\n" . $create[1] . ";\n\n";
    $rows = $pdo->query("SELECT * FROM `$table`")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $vals = array();
        foreach ($row as $v) { $vals[] = $v === null ? 'NULL' : $pdo->quote((string)$v); }
        $out .= "INSERT INTO `$table` (`" . implode('`,`', array_keys($row)) . "`) VALUES (" . implode(',', $vals) . ");\n";
    }
    $out .= "\n";
}
$out .= "SET FOREIGN_KEY_CHECKS=1;\n";
file_put_contents($bdir . '/backup-' . date('Ymd-His') . '.sql', $out);
$files = glob($bdir . '/backup-*.sql');
if (is_array($files)) {
    sort($files);
    while (count($files) > $keep) { @unlink(array_shift($files)); }
}
PHP;
    @file_put_contents($file, $code);
    return $file;
}

function manageTelegramWebhook($url, $secret)
{
    global $APIKEY;
    if (!function_exists('curl_init') || empty($APIKEY)) {
        return false;
    }
    $ch = curl_init('https://api.telegram.org/bot' . $APIKEY . '/setWebhook');
    curl_setopt_array($ch, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_POSTFIELDS => array('url' => $url, 'secret_token' => $secret)
    ));
    $res = curl_exec($ch);
    curl_close($ch);
    $data = is_string($res) ? json_decode($res, true) : null;
    return is_array($data) && !empty($data['ok']);
}

function manageApacheSites()
{
    $out = array();
    $dir = '/etc/apache2/sites-available';
    if (!is_dir($dir)) {
        return $out;
    }
    foreach (glob($dir . '/*.conf') ?: array() as $file) {
        $name = basename($file);
        $out[] = array(
            'file' => $name,
            'enabled' => file_exists('/etc/apache2/sites-enabled/' . $name)
        );
    }
    return $out;
}

$headers = function_exists('getallheaders') ? getallheaders() : array();
$token = '';
if (isset($headers['Token'])) {
    $token = trim((string)$headers['Token']);
} elseif (isset($headers['token'])) {
    $token = trim((string)$headers['token']);
} elseif (!empty($_SERVER['HTTP_TOKEN'])) {
    $token = trim((string)$_SERVER['HTTP_TOKEN']);
}
$hashFile = __DIR__ . '/hash.txt';
$expected = is_file($hashFile) ? trim((string)file_get_contents($hashFile)) : '';
if ($expected === '' || $token === '' || !hash_equals($expected, $token)) {
    manageJson(false, 'Unauthorized', array(), 401);
}

$rawBody = file_get_contents('php://input');
$body = array();
if (is_string($rawBody) && trim($rawBody) !== '') {
    $decoded = json_decode($rawBody, true);
    if (is_array($decoded)) {
        $body = $decoded;
    }
}
$in = array_merge($_GET, $body);
$action = isset($in['action']) ? (string)$in['action'] : 'status';

function manageVal($in, $key, $default = '')
{
    if (isset($in[$key]) && !is_array($in[$key])) {
        return trim((string)$in[$key]);
    }
    return $default;
}

function manageInt($in, $key, $default = 0)
{
    $v = manageVal($in, $key, (string)$default);
    return (int)$v;
}

switch ($action) {
    case 'status':
        $counts = array(
            'users' => 0,
            'panels' => 0,
            'products' => 0,
            'services' => 0,
            'payments_pending' => 0,
            'discounts' => 0,
            'admins' => 0
        );
        foreach (array(
            'users' => array('user', ''),
            'panels' => array('marzban_panel', ''),
            'products' => array('product', ''),
            'services' => array('invoice', ''),
            'discounts' => array('Discount', ''),
            'admins' => array('admin', '')
        ) as $key => $spec) {
            if (manageTableExists($spec[0])) {
                $rows = manageRows("SELECT COUNT(*) AS c FROM `{$spec[0]}`");
                $counts[$key] = (int)$rows[0]['c'];
            }
        }
        if (manageTableExists('Payment_report')) {
            $rows = manageRows("SELECT COUNT(*) AS c FROM Payment_report WHERE payment_Status IN ('0','unpaid','pending','awaiting')");
            $counts['payments_pending'] = (int)$rows[0]['c'];
        }
        $botInfo = array();
        $me = telegram('getMe', array());
        if (is_array($me) && !empty($me['ok']) && isset($me['result'])) {
            $botInfo = array(
                'id' => $me['result']['id'] ?? null,
                'username' => $me['result']['username'] ?? null,
                'first_name' => $me['result']['first_name'] ?? null
            );
        }
        $version = is_file(__DIR__ . '/../version') ? trim((string)file_get_contents(__DIR__ . '/../version')) : '3.8';
        manageJson(true, 'ok', array(
            'version' => $version !== '' ? $version : '3.8',
            'bot' => $botInfo,
            'counts' => $counts,
            'time' => date('c')
        ));
        break;

    case 'panels':
        $rows = manageTableExists('marzban_panel') ? manageRows("SELECT * FROM marzban_panel ORDER BY id ASC") : array();
        $out = array();
        foreach ($rows as $row) {
            $out[] = array(
                'id' => $row['id'] ?? null,
                'name_panel' => $row['name_panel'] ?? '',
                'type' => $row['type'] ?? '',
                'url_panel' => $row['url_panel'] ?? '',
                'status' => $row['status'] ?? '',
                'api_key_hint' => manageMaskKey($row['username_panel'] ?? ''),
                'agent' => $row['agent'] ?? '',
                'has_code_panel' => !empty($row['code_panel'])
            );
        }
        manageJson(true, 'ok', array('panels' => $out));
        break;

    case 'panel_save':
        $id = manageInt($in, 'id', 0);
        $name = manageVal($in, 'name_panel');
        $type = manageVal($in, 'type');
        $url = manageVal($in, 'url_panel');
        if ($name === '' || $type === '' || $url === '') {
            manageJson(false, 'name_panel, type and url_panel are required', array(), 422);
        }
        $cols = manageColumns('marzban_panel');
        $fields = array(
            'name_panel' => $name,
            'type' => $type,
            'url_panel' => $url,
            'username_panel' => manageVal($in, 'username_panel'),
            'password_panel' => manageVal($in, 'password_panel'),
            'agent' => manageVal($in, 'agent', 'f')
        );
        $fields = array_intersect_key($fields, array_flip($cols));
        if ($id > 0) {
            $set = array();
            $params = array();
            foreach ($fields as $k => $v) {
                if (($k === 'username_panel' || $k === 'password_panel') && $v === '') {
                    continue;
                }
                $set[] = "`$k` = ?";
                $params[] = $v;
            }
            $params[] = $id;
            manageExec("UPDATE marzban_panel SET " . implode(', ', $set) . " WHERE id = ?", $params);
        } else {
            if (empty($fields['username_panel'])) {
                manageJson(false, 'username_panel is required', array(), 422);
            }
            if (in_array('on_hold_test', $cols, true)) {
                $fields['on_hold_test'] = '0';
            }
            if (in_array('hide_user', $cols, true)) {
                $fields['hide_user'] = '0';
            }
            $keys = array_keys($fields);
            $sql = "INSERT INTO marzban_panel (`" . implode('`,`', $keys) . "`) VALUES (" . implode(',', array_fill(0, count($keys), '?')) . ")";
            manageExec($sql, array_values($fields));
            $id = (int)managePdo()->lastInsertId();
        }
        manageJson(true, 'Saved', array('id' => $id));
        break;

    case 'panel_delete':
        $id = manageInt($in, 'id', 0);
        if ($id < 1) {
            manageJson(false, 'id is required', array(), 422);
        }
        manageExec("DELETE FROM marzban_panel WHERE id = ?", array($id));
        manageJson(true, 'Deleted', array());
        break;

    case 'users':
        $search = manageVal($in, 'search');
        $limit = manageInt($in, 'limit', 25);
        $offset = manageInt($in, 'offset', 0);
        if ($limit < 1) {
            $limit = 25;
        }
        if ($limit > 100) {
            $limit = 100;
        }
        if ($offset < 0) {
            $offset = 0;
        }
        $where = '';
        $params = array();
        if ($search !== '') {
            $where = 'WHERE id LIKE :s OR username LIKE :s OR number LIKE :s';
            $params[':s'] = '%' . $search . '%';
        }
        $totalRows = manageRows("SELECT COUNT(*) AS c FROM user $where", $params);
        $total = (int)$totalRows[0]['c'];
        $stmt = managePdo()->prepare("SELECT id, username, number, Balance, User_Status, agent, register, affiliatescount, verify, expire, limit_usertest, pricediscount, status_cron, cardpayment FROM user $where ORDER BY register DESC LIMIT $limit OFFSET $offset");
        $stmt->execute($params);
        $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
        manageJson(true, 'ok', array(
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'users' => $users
        ));
        break;

    case 'user':
        $id = manageVal($in, 'id');
        if ($id === '') {
            manageJson(false, 'id is required', array(), 422);
        }
        $rows = manageRows("SELECT id, username, number, Balance, User_Status, agent, register, affiliatescount, affiliates, verify, cardpayment, step, score, namecustom, expire, maxbuyagent FROM user WHERE id = ?", array($id));
        if (!count($rows)) {
            manageJson(false, 'User not found', array(), 404);
        }
        $user = $rows[0];
        $orders = manageTableExists('invoice') ? manageRows("SELECT COUNT(*) AS c FROM invoice WHERE id_user = ?", array($id)) : array(array('c' => 0));
        $user['orders'] = (int)$orders[0]['c'];
        manageJson(true, 'ok', array('user' => $user));
        break;

    case 'user_action':
        $id = manageVal($in, 'id');
        $do = manageVal($in, 'do');
        if ($id === '' || $do === '') {
            manageJson(false, 'id and do are required', array(), 422);
        }
        $rows = manageRows("SELECT * FROM user WHERE id = ?", array($id));
        if (!count($rows)) {
            manageJson(false, 'User not found', array(), 404);
        }
        $user = $rows[0];
        $note = manageVal($in, 'text');
        if ($do === 'block') {
            manageExec("UPDATE user SET User_Status = 'block' WHERE id = ?", array($id));
            sendmessage($id, "⛔ حساب کاربری شما توسط مدیریت مسدود شد", null, 'HTML');
        } elseif ($do === 'active') {
            manageExec("UPDATE user SET User_Status = 'active' WHERE id = ?", array($id));
            sendmessage($id, "✅ حساب کاربری شما فعال شد", null, 'HTML');
        } elseif ($do === 'agent' || $do === 'noagent') {
            $val = $do === 'agent' ? 't' : 'f';
            manageExec("UPDATE user SET agent = ? WHERE id = ?", array($val, $id));
        } elseif ($do === 'balance_add' || $do === 'balance_sub' || $do === 'balance_set') {
            $amount = manageInt($in, 'amount', 0);
            if ($amount <= 0) {
                manageJson(false, 'amount must be positive', array(), 422);
            }
            $current = (int)$user['Balance'];
            if ($do === 'balance_add') {
                $new = $current + $amount;
                sendmessage($id, "💎 مبلغ " . number_format($amount) . " تومان به موجودی کیف پول شما اضافه شد.", null, 'HTML');
            } elseif ($do === 'balance_sub') {
                $new = $current - $amount;
                sendmessage($id, "⚠️ مبلغ " . number_format($amount) . " تومان از موجودی کیف پول شما کسر شد.", null, 'HTML');
            } else {
                $new = $amount;
                sendmessage($id, "💎 موجودی کیف پول شما به " . number_format($amount) . " تومان تغییر یافت.", null, 'HTML');
            }
            manageExec("UPDATE user SET Balance = ? WHERE id = ?", array($new, $id));
        } elseif ($do === 'message') {
            if ($note === '') {
                manageJson(false, 'text is required', array(), 422);
            }
            $res = sendmessage($id, "📥 پیام از مدیریت:\n\n" . $note, null, 'HTML');
            if (!is_array($res) || empty($res['ok'])) {
                manageJson(false, 'Telegram could not send the message', array(), 502);
            }
        } elseif ($do === 'verify' || $do === 'unverify') {
            manageExec("UPDATE user SET verify = ? WHERE id = ?", array($do === 'verify' ? '1' : '0', $id));
            if ($do === 'verify') {
                sendmessage($id, "💎 کاربر گرامی حساب کاربری شما با موفقیت احراز هویت گردید و هم اکنون می توانید خرید خود را انجام دهید", null, 'HTML');
            }
        } elseif ($do === 'zero_balance') {
            manageExec("UPDATE user SET Balance = 0 WHERE id = ?", array($id));
        } elseif ($do === 'set_expire_agent') {
            $days = manageInt($in, 'days', 0);
            $expire = $days > 0 ? time() + $days * 86400 : null;
            manageExec("UPDATE user SET expire = ? WHERE id = ?", array($expire, $id));
        } elseif ($do === 'set_maxbuyagent') {
            $amount = manageInt($in, 'amount', 0);
            manageExec("UPDATE user SET maxbuyagent = ? WHERE id = ?", array($amount, $id));
        } elseif ($do === 'set_pricediscount') {
            $pct = manageInt($in, 'percentage', 0);
            if ($pct < 0 || $pct > 100) {
                manageJson(false, 'percentage must be between 0 and 100', array(), 422);
            }
            manageExec("UPDATE user SET pricediscount = ? WHERE id = ?", array($pct, $id));
        } elseif ($do === 'set_limit_test') {
            $limitTest = manageInt($in, 'limit_test', 0);
            manageExec("UPDATE user SET limit_usertest = ? WHERE id = ?", array($limitTest, $id));
        } elseif ($do === 'toggle_cron_notif') {
            $cur = (string)($user['status_cron'] ?? '0');
            manageExec("UPDATE user SET status_cron = ? WHERE id = ?", array($cur === '1' ? '0' : '1', $id));
        } elseif ($do === 'toggle_cardpayment') {
            $cur = (string)($user['cardpayment'] ?? '0');
            manageExec("UPDATE user SET cardpayment = ? WHERE id = ?", array($cur === '1' ? '0' : '1', $id));
        } elseif ($do === 'reset_affiliates') {
            manageExec("UPDATE user SET affiliates = '0', affiliatescount = '0' WHERE id = ?", array($id));
        } else {
            manageJson(false, 'Unknown action do', array(), 422);
        }
        manageJson(true, 'Done', array());
        break;

    case 'products':
        $rows = manageRows("SELECT * FROM product ORDER BY id ASC");
        $out = array();
        foreach ($rows as $row) {
            $out[] = array(
                'id' => $row['id'] ?? null,
                'code_product' => $row['code_product'] ?? '',
                'name_product' => $row['name_product'] ?? '',
                'price_product' => $row['price_product'] ?? '',
                'Volume_constraint' => $row['Volume_constraint'] ?? '',
                'Location' => $row['Location'] ?? '',
                'Service_time' => $row['Service_time'] ?? '',
                'category' => $row['category'] ?? '',
                'agent' => $row['agent'] ?? '',
                'note' => $row['note'] ?? '',
                'inbounds' => $row['inbounds'] ?? '',
                'proxies' => $row['proxies'] ?? '',
                'status' => $row['status'] ?? ''
            );
        }
        manageJson(true, 'ok', array('products' => $out));
        break;

    case 'product_save':
        $id = manageInt($in, 'id', 0);
        $name = manageVal($in, 'name_product');
        if ($name === '') {
            manageJson(false, 'name_product is required', array(), 422);
        }
        $cols = manageColumns('product');
        $fields = array(
            'name_product' => $name,
            'price_product' => manageVal($in, 'price_product', '0'),
            'Volume_constraint' => manageVal($in, 'Volume_constraint', '0'),
            'Location' => manageVal($in, 'Location', ''),
            'Service_time' => manageVal($in, 'Service_time', '30'),
            'category' => manageVal($in, 'category', ''),
            'agent' => manageVal($in, 'agent', 'f'),
            'note' => manageVal($in, 'note', ''),
            'inbounds' => manageVal($in, 'inbounds', ''),
            'proxies' => manageVal($in, 'proxies', ''),
            'status' => manageVal($in, 'status', 'active')
        );
        if (!array_key_exists('proxies', $in)) {
            unset($fields['proxies']);
        }
        if (!array_key_exists('inbounds', $in)) {
            unset($fields['inbounds']);
        }
        $fields = array_intersect_key($fields, array_flip($cols));
        if ($id > 0) {
            $set = array();
            $params = array();
            foreach ($fields as $k => $v) {
                $set[] = "`$k` = ?";
                $params[] = $v;
            }
            $params[] = $id;
            manageExec("UPDATE product SET " . implode(', ', $set) . " WHERE id = ?", $params);
        } else {
            if (in_array('one_buy_status', $cols, true)) {
                $fields['one_buy_status'] = '0';
            }
            if (in_array('hide_panel', $cols, true)) {
                $fields['hide_panel'] = '{}';
            }
            if (in_array('on_hold_test', $cols, true)) {
                $fields['on_hold_test'] = '0';
            }
            $keys = array_keys($fields);
            $sql = "INSERT INTO product (`" . implode('`,`', $keys) . "`) VALUES (" . implode(',', array_fill(0, count($keys), '?')) . ")";
            manageExec($sql, array_values($fields));
            $id = (int)managePdo()->lastInsertId();
        }
        manageJson(true, 'Saved', array('id' => $id));
        break;

    case 'product_delete':
        $id = manageInt($in, 'id', 0);
        if ($id < 1) {
            manageJson(false, 'id is required', array(), 422);
        }
        manageExec("DELETE FROM product WHERE id = ?", array($id));
        manageJson(true, 'Deleted', array());
        break;

    case 'invoices':
        $search = manageVal($in, 'search');
        $limit = manageInt($in, 'limit', 25);
        $offset = manageInt($in, 'offset', 0);
        if ($limit < 1) {
            $limit = 25;
        }
        if ($limit > 100) {
            $limit = 100;
        }
        if ($offset < 0) {
            $offset = 0;
        }
        $where = '';
        $params = array();
        if ($search !== '') {
            $where = 'WHERE id_invoice LIKE :s OR username LIKE :s OR id_user LIKE :s OR name_product LIKE :s';
            $params[':s'] = '%' . $search . '%';
        }
        $totalRows = manageRows("SELECT COUNT(*) AS c FROM invoice $where", $params);
        $total = (int)$totalRows[0]['c'];
        $stmt = managePdo()->prepare("SELECT id_invoice, id_user, username, name_product, price_product, Volume, Service_time, Service_location, time_sell FROM invoice $where ORDER BY time_sell DESC LIMIT $limit OFFSET $offset");
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        manageJson(true, 'ok', array(
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'invoices' => $rows
        ));
        break;

    case 'invoice_delete':
        $id = manageVal($in, 'id_invoice');
        if ($id === '') {
            manageJson(false, 'id_invoice is required', array(), 422);
        }
        manageExec("DELETE FROM invoice WHERE id_invoice = ?", array($id));
        manageJson(true, 'Deleted', array());
        break;

    case 'payments':
        $status = manageVal($in, 'status');
        $limit = manageInt($in, 'limit', 25);
        $offset = max(0, manageInt($in, 'offset', 0));
        if ($limit < 1) {
            $limit = 25;
        }
        if ($limit > 100) {
            $limit = 100;
        }
        if (!manageTableExists('Payment_report')) {
            manageJson(true, 'ok', array('payments' => array(), 'total' => 0));
        }
        $where = '';
        $params = array();
        if ($status !== '') {
            $where = 'WHERE payment_Status = :s';
            $params[':s'] = $status;
        }
        $totalRows = manageRows("SELECT COUNT(*) AS c FROM Payment_report $where", $params);
        $stmt = managePdo()->prepare("SELECT id, id_user, id_order, time, price, Payment_Method, payment_Status, id_invoice FROM Payment_report $where ORDER BY time DESC LIMIT $limit OFFSET $offset");
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        manageJson(true, 'ok', array(
            'total' => (int)$totalRows[0]['c'],
            'payments' => $rows
        ));
        break;

    case 'discounts':
        $rows = manageTableExists('Discount') ? manageRows("SELECT * FROM Discount ORDER BY id DESC") : array();
        manageJson(true, 'ok', array('discounts' => $rows));
        break;

    case 'discount_save':
        $id = manageInt($in, 'id', 0);
        $code = manageVal($in, 'code');
        $price = manageVal($in, 'price');
        $limituse = manageInt($in, 'limituse', 0);
        if ($code === '' || $price === '') {
            manageJson(false, 'code and price are required', array(), 422);
        }
        if ($id > 0) {
            manageExec("UPDATE Discount SET code = ?, price = ?, limituse = ? WHERE id = ?", array($code, $price, $limituse, $id));
        } else {
            manageExec("INSERT INTO Discount (code, price, limituse, limitused) VALUES (?, ?, ?, '0')", array($code, $price, $limituse));
            $id = (int)managePdo()->lastInsertId();
        }
        manageJson(true, 'Saved', array('id' => $id));
        break;

    case 'discount_delete':
        $id = manageInt($in, 'id', 0);
        if ($id < 1) {
            manageJson(false, 'id is required', array(), 422);
        }
        manageExec("DELETE FROM Discount WHERE id = ?", array($id));
        manageJson(true, 'Deleted', array());
        break;

    case 'settings':
        if (!manageTableExists('setting')) {
            manageJson(true, 'ok', array('settings' => array()));
        }
        $rows = manageRows("SELECT * FROM setting LIMIT 1");
        manageJson(true, 'ok', array('settings' => isset($rows[0]) ? $rows[0] : array()));
        break;

    case 'settings_save':
        $values = isset($in['values']) && is_array($in['values']) ? $in['values'] : array();
        if (!count($values)) {
            manageJson(false, 'values is required', array(), 422);
        }
        $cols = manageColumns('setting');
        $set = array();
        $params = array();
        foreach ($values as $k => $v) {
            if (!in_array($k, $cols, true) || is_array($v)) {
                continue;
            }
            $set[] = "`$k` = ?";
            $params[] = substr((string)$v, 0, 2000);
        }
        if (!count($set)) {
            manageJson(false, 'No valid setting key', array(), 422);
        }
        $exists = manageRows("SELECT COUNT(*) AS c FROM setting");
        if ((int)$exists[0]['c'] < 1) {
            manageExec("INSERT INTO setting () VALUES ()");
        }
        manageExec("UPDATE setting SET " . implode(', ', $set), $params);
        manageJson(true, 'Saved', array());
        break;

    case 'send':
        $chatId = manageVal($in, 'chat_id');
        $text = isset($in['text']) ? (string)$in['text'] : '';
        if ($chatId === '' || $text === '') {
            manageJson(false, 'chat_id and text are required', array(), 422);
        }
        $result = telegram('sendMessage', array(
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => 'HTML'
        ));
        if (is_array($result) && !empty($result['ok'])) {
            manageJson(true, 'Message sent', array('message_id' => $result['result']['message_id'] ?? null));
        }
        $desc = is_array($result) && isset($result['description']) ? $result['description'] : 'Telegram request failed';
        manageJson(false, $desc, array(), 502);
        break;

    case 'server_info':
        $dir = manageInstallDir();
        $schedule = manageScheduleGet();
        $backupFiles = glob(manageBackupDir() . '/*.sql') ?: array();
        $crons = manageCronRead();
        $free = @disk_free_space($dir);
        manageJson(true, 'ok', array(
            'install_path' => $dir,
            'domain' => manageConfigValue('domainhosts'),
            'db_name' => manageConfigValue('dbname'),
            'php_version' => PHP_VERSION,
            'disk_free' => $free ? (int)$free : 0,
            'backup_count' => count($backupFiles),
            'schedule' => $schedule,
            'cron_count' => count($crons),
            'backup_task' => is_file($dir . '/backup_task.php'),
            'writable' => is_writable($dir),
            'config_writable' => is_writable($dir . '/config.php'),
            'root' => function_exists('posix_geteuid') ? posix_geteuid() === 0 : false,
            'zip' => class_exists('ZipArchive'),
            'shell' => function_exists('proc_open')
        ));
        break;

    case 'server_update':
        $channel = manageVal($in, 'channel', 'main');
        $url = 'https://github.com/mn-hacker/Watashi-bot/archive/refs/heads/main.zip';
        if ($channel === 'release') {
            $rel = manageHttpGet('https://api.github.com/repos/mn-hacker/Watashi-bot/releases/latest', 20);
            $relData = json_decode($rel[1], true);
            if (!empty($relData['zipball_url'])) {
                $url = $relData['zipball_url'];
            }
        }
        $tmp = sys_get_temp_dir() . '/watashi_update_' . bin2hex(random_bytes(4));
        @mkdir($tmp, 0755, true);
        $zip = $tmp . '/bot.zip';
        list($code, $err) = manageDownloadFile($url, $zip, 60);
        if ($code < 200 || $code >= 300 || !is_file($zip) || filesize($zip) < 1000) {
            manageRemoveTree($tmp);
            manageJson(false, 'Download failed (HTTP ' . $code . ')' . ($err !== '' ? ': ' . $err : ''), array(), 502);
        }
        list($ok, $uerr) = manageUnzip($zip, $tmp . '/x');
        if (!$ok) {
            manageRemoveTree($tmp);
            manageJson(false, 'Could not extract the update: ' . $uerr, array(), 500);
        }
        $dirs = glob($tmp . '/x/*', GLOB_ONLYDIR) ?: array();
        if (!count($dirs)) {
            manageRemoveTree($tmp);
            manageJson(false, 'The update package has no folder', array(), 500);
        }
        $src = $dirs[0];
        $dir = manageInstallDir();
        $configBackup = is_file($dir . '/config.php') ? file_get_contents($dir . '/config.php') : null;
        $hashBackup = is_file($dir . '/api/hash.txt') ? file_get_contents($dir . '/api/hash.txt') : null;
        $driverBackup = is_file($dir . '/api/manage.php') ? file_get_contents($dir . '/api/manage.php') : null;
        if ($configBackup !== null) {
            @file_put_contents(manageBackupDir() . '/config-' . date('Ymd-His') . '.php', $configBackup);
        }
        manageCopyTree($src, $dir, array('config.php', 'api/hash.txt', 'api/manage.php', 'backups', 'backup_task.php'));
        if ($driverBackup !== null) {
            $newDriver = is_file($src . '/api/manage.php') ? (string)file_get_contents($src . '/api/manage.php') : '';
            if ($newDriver === '' || strpos($newDriver, "'server_update'") === false) {
                $newDriver = $driverBackup;
            }
            @file_put_contents($dir . '/api/manage.php', $newDriver);
        }
        if ($configBackup !== null && !is_file($dir . '/config.php')) {
            file_put_contents($dir . '/config.php', $configBackup);
        }
        if ($hashBackup !== null && !is_file($dir . '/api/hash.txt')) {
            file_put_contents($dir . '/api/hash.txt', $hashBackup);
        }
        manageRemoveTree($tmp);
        $domain = manageConfigValue('domainhosts');
        $tableResult = 'skipped';
        if ($domain !== '') {
            $base = preg_match('#^https?://#', $domain) ? $domain : 'https://' . $domain;
            $res = manageHttpGet(rtrim($base, '/') . '/table.php', 15);
            $tableResult = 'HTTP ' . $res[0];
        }
        manageJson(true, 'Updated', array('channel' => $channel, 'table' => $tableResult));
        break;

    case 'server_remove':
        $scope = manageVal($in, 'scope', 'files');
        $dir = manageInstallDir();
        $skip = $scope === 'all' ? array() : array('backups');
        $removed = manageRemoveTree($dir, $skip);
        if ($scope === 'all') {
            try {
                $pdo = managePdo();
                $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
                foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
                    $pdo->exec("DROP TABLE IF EXISTS `$t`");
                }
            } catch (Exception $e) {
                manageJson(false, 'Files removed but the database could not be dropped: ' . $e->getMessage(), array('removed' => $removed), 500);
            }
        }
        manageJson(true, 'Removed', array('removed' => $removed, 'scope' => $scope));
        break;

    case 'backups':
        $files = array();
        foreach (glob(manageBackupDir() . '/*.sql') ?: array() as $f) {
            $files[] = array('name' => basename($f), 'size' => filesize($f), 'time' => date('c', filemtime($f)));
        }
        usort($files, function ($a, $b) {
            return strcmp($b['name'], $a['name']);
        });
        manageJson(true, 'ok', array('backups' => $files, 'schedule' => manageScheduleGet()));
        break;

    case 'backup_create':
        $name = 'backup-' . date('Ymd-His') . '.sql';
        $sql = manageSqlDump();
        $path = manageBackupDir() . '/' . $name;
        if (@file_put_contents($path, $sql) === false) {
            manageJson(false, 'Could not write the backup file', array(), 500);
        }
        $sent = false;
        if (manageInt($in, 'send', 0) === 1) {
            $admin = manageConfigValue('adminnumber');
            if ($admin !== '') {
                $sent = manageSendDocument($admin, $path, 'Watashi Bot backup ' . $name);
            }
        }
        manageJson(true, 'Backup created', array('name' => $name, 'size' => strlen($sql), 'sent' => $sent));
        break;

    case 'backup_download':
        $name = basename(manageVal($in, 'name'));
        $path = manageBackupDir() . '/' . $name;
        if ($name === '' || !preg_match('/^[A-Za-z0-9._-]+\.sql$/', $name) || !is_file($path)) {
            manageJson(false, 'Backup not found', array(), 404);
        }
        manageJson(true, 'ok', array('name' => $name, 'content' => (string)file_get_contents($path), 'size' => filesize($path)));
        break;

    case 'backup_delete':
        $name = basename(manageVal($in, 'name'));
        $path = manageBackupDir() . '/' . $name;
        if ($name === '' || !preg_match('/^[A-Za-z0-9._-]+\.sql$/', $name) || !is_file($path)) {
            manageJson(false, 'Backup not found', array(), 404);
        }
        @unlink($path);
        manageJson(true, 'Deleted', array());
        break;

    case 'backup_import':
        $sql = isset($in['sql']) ? (string)$in['sql'] : '';
        if ($sql === '') {
            $name = basename(manageVal($in, 'name'));
            $path = manageBackupDir() . '/' . $name;
            if ($name !== '' && preg_match('/^[A-Za-z0-9._-]+\.sql$/', $name) && is_file($path)) {
                $sql = (string)file_get_contents($path);
            }
        }
        if ($sql === '') {
            manageJson(false, 'sql or name is required', array(), 422);
        }
        $stmts = manageSqlSplit($sql);
        $done = 0;
        $failed = null;
        $pdo = managePdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach ($stmts as $stmt) {
            try {
                $pdo->exec($stmt);
                $done++;
            } catch (Exception $e) {
                $failed = $e->getMessage();
                break;
            }
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        if ($failed !== null) {
            manageJson(false, 'Import stopped: ' . $failed, array('done' => $done), 422);
        }
        manageJson(true, 'Imported', array('statements' => $done));
        break;

    case 'backup_schedule':
        $freq = manageVal($in, 'freq', '');
        if ($freq === '') {
            manageJson(true, 'ok', array('schedule' => manageScheduleGet(), 'crons' => manageCronRead()));
        }
        $allowed = array('off', 'minute', 'hour', 'day', 'week');
        if (!in_array($freq, $allowed, true)) {
            manageJson(false, 'freq is invalid', array(), 422);
        }
        $keep = manageInt($in, 'keep', 10);
        $keep = max(1, min(100, $keep));
        $task = manageEnsureBackupTask();
        $expr = array('minute' => '* * * * *', 'hour' => '0 * * * *', 'day' => '0 3 * * *', 'week' => '0 3 * * 0');
        $lines = manageCronRead();
        $filtered = array_values(array_filter($lines, function ($l) {
            return strpos($l, '# watashi-auto-backup') === false;
        }));
        if ($freq !== 'off') {
            $filtered[] = $expr[$freq] . ' php ' . escapeshellarg($task) . ' >/dev/null 2>&1 # watashi-auto-backup';
        }
        $res = manageCronWrite($filtered);
        if ($res[0] !== 0) {
            manageJson(false, 'Could not update crontab: ' . $res[1], array(), 500);
        }
        file_put_contents(manageBackupDir() . '/schedule.json', json_encode(array('freq' => $freq, 'keep' => $keep)));
        manageJson(true, 'Saved', array('schedule' => array('freq' => $freq, 'keep' => $keep)));
        break;

    case 'ssl_renew':
        $which = manageShell('command -v certbot 2>/dev/null');
        if ($which[0] !== 0 || trim($which[1]) === '') {
            manageJson(false, 'certbot is not installed on the bot server', array(), 404);
        }
        $res = manageRootShell('certbot renew --non-interactive');
        if ($res[0] !== 0) {
            manageJson(false, trim($res[1]) !== '' ? $res[1] : 'certbot renew failed', array(), 500);
        }
        manageJson(true, 'Renewed', array('output' => $res[1]));
        break;

    case 'domains':
        manageJson(true, 'ok', array('domain' => manageConfigValue('domainhosts'), 'sites' => manageApacheSites()));
        break;

    case 'domain_change':
        $domain = trim(manageVal($in, 'domain'));
        if (!preg_match('/^[a-zA-Z0-9.-]+$/', $domain) || strpos($domain, '.') === false) {
            manageJson(false, 'Enter a valid domain name', array(), 422);
        }
        $which = manageShell('command -v certbot 2>/dev/null');
        if ($which[0] !== 0 || trim($which[1]) === '') {
            manageJson(false, 'certbot is not installed on the bot server', array(), 404);
        }
        $current = manageConfigValue('domainhosts');
        $clean = preg_replace('#^https?://#', '', $current);
        $clean = ltrim($clean, '/');
        $segment = '';
        if (strpos($clean, '/') !== false) {
            $segment = trim(substr($clean, strpos($clean, '/')), '/');
        } elseif (manageInstallDir() === '/var/www/html/watashibotconfig') {
            $segment = 'watashibotconfig';
        }
        $res = manageRootShell('certbot --apache --redirect --agree-tos --preferred-challenges http --non-interactive --force-renewal --cert-name ' . escapeshellarg($domain) . ' -d ' . escapeshellarg($domain));
        if ($res[0] !== 0) {
            manageJson(false, trim($res[1]) !== '' ? $res[1] : 'SSL configuration failed', array(), 500);
        }
        $full = $segment !== '' ? $domain . '/' . $segment : $domain;
        manageConfigSet('domainhosts', $full);
        $secret = substr(str_replace(array('+', '/', '='), '', base64_encode(random_bytes(12))), 0, 16);
        manageConfigSet('secrettoken', $secret);
        $webhook = manageTelegramWebhook('https://' . rtrim($full, '/') . '/index.php', $secret);
        manageJson(true, 'Domain changed', array('domain' => $full, 'webhook' => $webhook));
        break;

    case 'domain_remove':
        $file = basename(manageVal($in, 'file'));
        if ($file === '' || !preg_match('/^[A-Za-z0-9._-]+\.conf$/', $file) || strpos($file, 'default') === 0) {
            manageJson(false, 'Invalid site file', array(), 422);
        }
        $site = '/etc/apache2/sites-available/' . $file;
        if (!is_file($site)) {
            manageJson(false, 'Site not found', array(), 404);
        }
        $name = preg_replace('/\.conf$/', '', $file);
        $res = manageRootShell('a2dissite ' . escapeshellarg($name) . ' >/dev/null 2>&1; rm -f ' . escapeshellarg($site) . '; apache2ctl configtest 2>&1');
        if ($res[0] !== 0) {
            manageJson(false, trim($res[1]) !== '' ? $res[1] : 'Could not remove the site', array(), 500);
        }
        manageJson(true, 'Removed', array('output' => $res[1]));
        break;

    case 'crons':
        manageJson(true, 'ok', array(
            'crons' => manageCronRead(),
            'available' => manageShell('command -v crontab 2>/dev/null')[0] === 0
        ));
        break;

    case 'cron_delete':
        $idx = manageInt($in, 'index', -1);
        $lines = manageCronRead();
        if ($idx < 0 || !isset($lines[$idx])) {
            manageJson(false, 'Cron line not found', array(), 404);
        }
        array_splice($lines, $idx, 1);
        $res = manageCronWrite($lines);
        if ($res[0] !== 0) {
            manageJson(false, 'Could not update crontab: ' . $res[1], array(), 500);
        }
        manageJson(true, 'Deleted', array('crons' => $lines));
        break;

    case 'services':
        $limit = max(1, min(100, manageInt($in, 'limit', 25)));
        $page = max(1, manageInt($in, 'page', 1));
        $offset = ($page - 1) * $limit;
        $q = trim(manageVal($in, 'q', ''));
        $table = 'service_other';
        if (!manageTableExists($table)) {
            manageJson(true, 'ok', array('services' => array(), 'total' => 0));
        }
        $cols = manageColumns($table);
        $searchCols = array_values(array_intersect(array('username', 'id_user', 'service_name', 'remark', 'name_product'), $cols));
        $where = '';
        $params = array();
        if ($q !== '' && count($searchCols)) {
            $parts = array();
            foreach ($searchCols as $c) {
                $parts[] = "`$c` LIKE ?";
                $params[] = '%' . $q . '%';
            }
            $where = ' WHERE ' . implode(' OR ', $parts);
        }
        $total = (int)(manageRows("SELECT COUNT(*) AS c FROM `$table`$where", $params)[0]['c'] ?? 0);
        $rows = manageRows("SELECT * FROM `$table`$where ORDER BY id DESC LIMIT $limit OFFSET $offset", $params);
        manageJson(true, 'ok', array('services' => $rows, 'total' => $total, 'columns' => $cols));
        break;

    case 'service_delete':
        $id = manageInt($in, 'id', 0);
        if ($id < 1) {
            manageJson(false, 'id is required', array(), 422);
        }
        manageExec("DELETE FROM service_other WHERE id = ?", array($id));
        manageJson(true, 'Deleted', array());
        break;

    case 'cancel_services':
        $limit = max(1, min(100, manageInt($in, 'limit', 25)));
        $page = max(1, manageInt($in, 'page', 1));
        $offset = ($page - 1) * $limit;
        $q = trim(manageVal($in, 'q', ''));
        if (!manageTableExists('cancel_service')) {
            manageJson(true, 'ok', array('items' => array(), 'total' => 0));
        }
        $where = '';
        $params = array();
        if ($q !== '') {
            $where = ' WHERE username LIKE ? OR id_user LIKE ?';
            $params = array('%' . $q . '%', '%' . $q . '%');
        }
        $total = (int)(manageRows("SELECT COUNT(*) AS c FROM cancel_service$where", $params)[0]['c'] ?? 0);
        $rows = manageRows("SELECT * FROM cancel_service$where ORDER BY id DESC LIMIT $limit OFFSET $offset", $params);
        manageJson(true, 'ok', array('items' => $rows, 'total' => $total));
        break;

    case 'cancel_service_delete':
        $id = manageInt($in, 'id', 0);
        if ($id < 1) {
            manageJson(false, 'id is required', array(), 422);
        }
        manageExec("DELETE FROM cancel_service WHERE id = ?", array($id));
        manageJson(true, 'Deleted', array());
        break;

    case 'inbounds':
        if (!manageTableExists('Inbound')) {
            manageJson(true, 'ok', array('inbounds' => array()));
        }
        $rows = manageRows("SELECT * FROM Inbound ORDER BY location, protocol, NameInbound");
        manageJson(true, 'ok', array('inbounds' => $rows));
        break;

    case 'texts':
        $file = manageInstallDir() . '/panel/text.json';
        $raw = is_file($file) ? (string)file_get_contents($file) : '{}';
        manageJson(true, 'ok', array('texts' => $raw, 'exists' => is_file($file)));
        break;

    case 'texts_save':
        $file = manageInstallDir() . '/panel/text.json';
        $raw = isset($in['texts']) ? (string)$in['texts'] : '';
        json_decode($raw);
        if (json_last_error() !== JSON_ERROR_NONE) {
            manageJson(false, 'texts must be valid JSON', array(), 422);
        }
        if (!is_dir(dirname($file))) {
            manageJson(false, 'The bot panel folder is missing', array(), 500);
        }
        if (@file_put_contents($file, $raw) === false) {
            manageJson(false, 'Could not write text.json', array(), 500);
        }
        manageJson(true, 'Saved', array());
        break;

    case 'keyboard_get':
        $rows = manageRows("SELECT keyboardmain FROM setting LIMIT 1");
        $raw = isset($rows[0]['keyboardmain']) ? (string)$rows[0]['keyboardmain'] : '';
        $decoded = json_decode($raw, true);
        $kb = is_array($decoded) && isset($decoded['keyboard']) && is_array($decoded['keyboard']) ? $decoded['keyboard'] : array();
        manageJson(true, 'ok', array('keyboard' => $kb, 'raw' => $raw));
        break;

    case 'keyboard_save':
        $kb = isset($in['keyboard']) ? $in['keyboard'] : null;
        if (is_string($kb)) {
            $kb = json_decode($kb, true);
        }
        if (!is_array($kb)) {
            manageJson(false, 'keyboard is required', array(), 422);
        }
        $clean = array();
        foreach ($kb as $row) {
            if (!is_array($row)) {
                continue;
            }
            $line = array();
            foreach ($row as $btn) {
                if (is_array($btn) && isset($btn['text']) && (string)$btn['text'] !== '') {
                    $line[] = array('text' => substr((string)$btn['text'], 0, 64));
                }
            }
            if (count($line)) {
                $clean[] = $line;
            }
        }
        $exists = manageRows("SELECT COUNT(*) AS c FROM setting");
        if ((int)$exists[0]['c'] < 1) {
            manageExec("INSERT INTO setting () VALUES ()");
        }
        manageExec("UPDATE setting SET keyboardmain = ?", array(json_encode(array('keyboard' => $clean), JSON_UNESCAPED_UNICODE)));
        manageJson(true, 'Saved', array('keyboard' => $clean));
        break;

    case 'keyboard_reset':
        $default = '{"keyboard":[[{"text":"text_sell"},{"text":"text_extend"}],[{"text":"text_usertest"},{"text":"text_wheel_luck"}],[{"text":"text_Purchased_services"},{"text":"accountwallet"}],[{"text":"text_affiliates"},{"text":"text_Tariff_list"}],[{"text":"text_support"},{"text":"text_help"}]]}';
        $exists = manageRows("SELECT COUNT(*) AS c FROM setting");
        if ((int)$exists[0]['c'] < 1) {
            manageExec("INSERT INTO setting () VALUES ()");
        }
        manageExec("UPDATE setting SET keyboardmain = ?", array($default));
        manageJson(true, 'Reset', array());
        break;

    case 'categories':
        $rows = manageTableExists('category') ? manageRows("SELECT * FROM category ORDER BY id DESC") : array();
        manageJson(true, 'ok', array('categories' => $rows));
        break;

    case 'category_save':
        $remark = trim(manageVal($in, 'remark', ''));
        if ($remark === '') {
            manageJson(false, 'remark is required', array(), 422);
        }
        $id = manageInt($in, 'id', 0);
        if ($id > 0) {
            manageExec("UPDATE category SET remark = ? WHERE id = ?", array($remark, $id));
        } else {
            manageExec("INSERT INTO category (remark) VALUES (?)", array($remark));
            $id = (int)managePdo()->lastInsertId();
        }
        manageJson(true, 'Saved', array('id' => $id));
        break;

    case 'category_delete':
        $id = manageInt($in, 'id', 0);
        if ($id < 1) {
            manageJson(false, 'id is required', array(), 422);
        }
        manageExec("DELETE FROM category WHERE id = ?", array($id));
        manageJson(true, 'Deleted', array());
        break;

    case 'xui_list':
        $rows = manageTableExists('x_ui') ? manageRows("SELECT * FROM x_ui ORDER BY codepanel") : array();
        manageJson(true, 'ok', array('rows' => $rows));
        break;

    case 'xui_save':
        $code = trim(manageVal($in, 'codepanel', ''));
        $setting = isset($in['setting']) ? $in['setting'] : '';
        if ($code === '' || $setting === '') {
            manageJson(false, 'codepanel and setting are required', array(), 422);
        }
        if (is_array($setting)) {
            $setting = json_encode($setting, JSON_UNESCAPED_UNICODE);
        }
        if (!manageTableExists('x_ui')) {
            manageJson(false, 'x_ui table is missing', array(), 404);
        }
        $cols = manageColumns('x_ui');
        $rows = manageRows("SELECT * FROM x_ui WHERE codepanel = ?", array($code));
        if (count($rows)) {
            manageExec("UPDATE x_ui SET setting = ? WHERE codepanel = ?", array((string)$setting, $code));
        } elseif (in_array('protocol', $cols, true)) {
            manageExec("INSERT INTO x_ui (codepanel, protocol, setting) VALUES (?, ?, ?)", array($code, manageVal($in, 'protocol', 'x-ui_single'), (string)$setting));
        } else {
            manageExec("INSERT INTO x_ui (codepanel, setting) VALUES (?, ?)", array($code, (string)$setting));
        }
        manageJson(true, 'Saved', array());
        break;

    default:
        manageJson(false, 'Unknown action', array(), 404);
}
