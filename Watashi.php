<?php
require_once __DIR__ . '/request.php';

if (!defined('WATASHI_UNLIMITED_GB')) {
    define('WATASHI_UNLIMITED_GB', 1000000);
}
if (!defined('WATASHI_UNLIMITED_DAYS')) {
    define('WATASHI_UNLIMITED_DAYS', 10000);
}

function watashi_uuid4()
{
    $d = random_bytes(16);
    $d[6] = chr((ord($d[6]) & 0x0f) | 0x40);
    $d[8] = chr((ord($d[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
}

function watashi_panel($location)
{
    $panel = select("marzban_panel", "*", "name_panel", $location, "select");
    if (!is_array($panel) || empty($panel)) {
        return null;
    }
    return $panel;
}

function watashi_base_url($panel)
{
    $url = trim((string)($panel['url_panel'] ?? ''));
    if ($url === '') {
        return '';
    }
    $url = preg_replace('~(?i)/admin(/.*)?$~', '', rtrim($url, '/'));
    return rtrim($url, '/');
}

function watashi_sub_base($panel)
{
    $custom = trim((string)($panel['linksubx'] ?? ''));
    if ($custom !== '' && strtolower($custom) !== 'null') {
        return rtrim($custom, '/');
    }
    return watashi_base_url($panel);
}

function watashi_http($url, $method = 'GET', $panel = null, $payload = null, $timeout = 20)
{
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 8);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    if (defined('CURL_IPRESOLVE_V4')) {
        curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    }
    $headers = array(
        'Accept: application/json',
        'User-Agent: WatashiClient/1.0'
    );
    if ($panel !== null) {
        $key = trim((string)($panel['username_panel'] ?? ''));
        $headers[] = 'Watashi-API-Key: ' . $key;
    }
    if ($payload !== null) {
        $body = is_string($payload) ? $payload : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $headers[] = 'Content-Type: application/json';
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $raw = curl_exec($ch);
    if ($raw === false) {
        $err = curl_error($ch);
        curl_close($ch);
        return array('error' => $err ? $err : 'Panel connection failed');
    }
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return array('status' => $code, 'body' => $raw);
}

function watashi_api($panel, $method, $path, $payload = null)
{
    $base = watashi_base_url($panel);
    if ($base === '') {
        return array('error' => 'Panel URL is empty');
    }
    $path = ltrim($path, '/');
    $query = '';
    $qpos = strpos($path, '?');
    if ($qpos !== false) {
        $query = substr($path, $qpos);
        $path = substr($path, 0, $qpos);
    }
    if ($path !== '' && substr($path, -1) !== '/') {
        $path .= '/';
    }
    return watashi_http($base . '/api/v2/admin/' . $path . $query, $method, $panel, $payload);
}

function watashi_api_error($res)
{
    if (isset($res['error'])) {
        return (string)$res['error'];
    }
    $body = json_decode($res['body'] ?? '', true);
    if (is_array($body)) {
        $detail = $body['detail'] ?? $body['message'] ?? $body['msg'] ?? null;
        if (is_array($detail)) {
            $detail = json_encode($detail, JSON_UNESCAPED_UNICODE);
        }
        if ($detail) {
            return (string)$detail;
        }
    }
    return 'HTTP ' . ($res['status'] ?? '?');
}

function watashi_invalidate($panel)
{
    $key = ($panel['name_panel'] ?? '') . '|' . watashi_base_url($panel);
    unset($GLOBALS['watashi_user_cache'][$key]);
}

function watashi_list_users($panel, $refresh = false)
{
    $key = ($panel['name_panel'] ?? '') . '|' . watashi_base_url($panel);
    if (!$refresh && isset($GLOBALS['watashi_user_cache'][$key])) {
        return $GLOBALS['watashi_user_cache'][$key];
    }
    $res = watashi_api($panel, 'GET', 'user/');
    if (isset($res['error'])) {
        return array('__error' => $res['error']);
    }
    $code = (int)($res['status'] ?? 0);
    if ($code === 404) {
        $GLOBALS['watashi_user_cache'][$key] = array();
        return array();
    }
    if ($code !== 200) {
        return array('__error' => watashi_api_error($res));
    }
    $body = json_decode($res['body'], true);
    if (!is_array($body)) {
        return array('__error' => 'Invalid response from panel');
    }
    if (isset($body['uuid'])) {
        $body = array($body);
    }
    $GLOBALS['watashi_user_cache'][$key] = $body;
    return $body;
}

function watashi_find_user($panel, $username, $refresh = false)
{
    $users = watashi_list_users($panel, $refresh);
    if (isset($users['__error'])) {
        return $users;
    }
    foreach ($users as $u) {
        if (!is_array($u)) {
            continue;
        }
        if ((isset($u['uuid']) && $u['uuid'] === $username)
            || (isset($u['username']) && $u['username'] === $username)
            || (isset($u['name']) && $u['name'] === $username)) {
            return $u;
        }
    }
    return null;
}

function watashi_sub_url($panel, $uuid)
{
    return watashi_sub_base($panel) . '/' . rawurlencode($uuid) . '/client/sub64';
}

function watashi_sub_links($panel, $uuid)
{
    $url = watashi_sub_url($panel, $uuid);
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPGET, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 8);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    curl_setopt($ch, CURLOPT_HTTPHEADER, array(
        'Accept: */*',
        'User-Agent: WatashiClient/1.0'
    ));
    $raw = curl_exec($ch);
    curl_close($ch);
    if (!is_string($raw) || trim($raw) === '') {
        return array();
    }
    $decoded = base64_decode(preg_replace('/\s+/', '', $raw), false);
    if ($decoded === false || trim($decoded) === '') {
        $decoded = $raw;
    }
    $links = array();
    foreach (preg_split('/\r\n|\r|\n/', $decoded) as $line) {
        $line = trim($line);
        if ($line !== '') {
            $links[] = $line;
        }
    }
    return $links;
}

function watashi_mode_to_panel($strategy)
{
    switch (strtolower((string)$strategy)) {
        case 'daily':
        case 'day':
            return 'daily';
        case 'weekly':
        case 'week':
            return 'weekly';
        case 'monthly':
        case 'month':
            return 'monthly';
        case 'no_reset':
        case 'noreset':
        default:
            return 'no_reset';
    }
}

function watashi_mode_to_marzban($mode)
{
    switch (strtolower((string)$mode)) {
        case 'daily':
            return 'day';
        case 'weekly':
            return 'week';
        case 'monthly':
            return 'month';
        case 'no_reset':
        default:
            return 'no_reset';
    }
}

function watashi_to_marzban($panel, $u)
{
    $uuid = (string)($u['uuid'] ?? '');
    $limitGB = isset($u['usage_limit_GB']) && $u['usage_limit_GB'] !== null ? (float)$u['usage_limit_GB'] : 0;
    $unlimited = ($limitGB <= 0 || $limitGB >= WATASHI_UNLIMITED_GB - 0.0001);
    $data_limit = $unlimited ? 0 : (int)round($limitGB * 1073741824);
    $used = isset($u['current_usage_GB']) ? (float)$u['current_usage_GB'] : 0;
    $used_bytes = (int)round($used * 1073741824);
    $days = isset($u['package_days']) && $u['package_days'] !== null ? (int)$u['package_days'] : 0;
    $start = !empty($u['start_date']) ? (string)$u['start_date'] : null;
    $enable = array_key_exists('enable', $u) ? ($u['enable'] !== false) : true;
    $expire = null;
    $remaining = null;
    $unlimitedDays = ($days <= 0 || $days >= WATASHI_UNLIMITED_DAYS);
    if ($start !== null) {
        $startTs = strtotime(substr($start, 0, 10) . ' 00:00:00');
        $todayTs = strtotime(date('Y-m-d') . ' 00:00:00');
        if (!$unlimitedDays) {
            $expire = date('c', $startTs + $days * 86400);
        }
        $remaining = $days - (int)round(($todayTs - $startTs) / 86400);
    } else {
        $remaining = $days;
    }
    if (!$enable) {
        $status = 'disabled';
    } elseif ($start === null) {
        $status = 'on_hold';
    } elseif (!$unlimited && $used >= $limitGB) {
        $status = 'limited';
    } elseif ($remaining !== null && $remaining < 0) {
        $status = 'expired';
    } else {
        $status = 'active';
    }
    $username = !empty($u['username']) ? $u['username'] : ($u['name'] ?? '');
    return array(
        'username' => $username,
        'status' => $status,
        'used_traffic' => $used_bytes,
        'data_limit' => $data_limit,
        'expire' => $expire,
        'online_at' => !empty($u['last_online']) ? date('c', strtotime($u['last_online'])) : null,
        'subscription_url' => $uuid !== '' ? watashi_sub_url($panel, $uuid) : '',
        'data_limit_reset_strategy' => watashi_mode_to_marzban($u['mode'] ?? 'no_reset'),
        'proxy_settings' => array('vless' => array('id' => $uuid)),
        'sub_updated_at' => null,
        'sub_last_user_agent' => null,
        'uuid' => $uuid,
        'name' => $u['name'] ?? $username,
        'comment' => $u['comment'] ?? null,
        'telegram_id' => $u['telegram_id'] ?? null,
        'lang' => $u['lang'] ?? null,
        'usage_limit_GB' => $limitGB,
        'package_days' => $days,
        'start_date' => $start,
        'current_usage_GB' => $used,
        'mode' => $u['mode'] ?? 'no_reset',
        'enable' => $enable
    );
}

function watashi_token_panel_check($panel, $verify = true)
{
    $key = trim((string)($panel['username_panel'] ?? ''));
    if ($key === '' || strtolower($key) === 'null') {
        return array('error' => 'Watashi API key is empty');
    }
    if ($verify) {
        $res = watashi_api($panel, 'GET', 'me/');
        if (isset($res['error'])) {
            return array('error' => $res['error']);
        }
        if ((int)($res['status'] ?? 0) !== 200) {
            return array('error' => 'Panel authentication failed: ' . watashi_api_error($res));
        }
    }
    return array('access_token' => $key, 'token_type' => 'bearer');
}

function watashi_getuser($username_account, $location)
{
    $panel = watashi_panel($location);
    if ($panel === null) {
        return array("error" => "Panel configuration not found for the requested location.");
    }
    $u = watashi_find_user($panel, $username_account);
    if (isset($u['__error'])) {
        return array("error" => $u['__error']);
    }
    if ($u === null) {
        return array("status" => 404, "body" => json_encode(array("detail" => "User not found")));
    }
    $m = watashi_to_marzban($panel, $u);
    return array(
        "status" => 200,
        "body" => json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
}

function watashi_getusers($location, $status)
{
    $panel = watashi_panel($location);
    if ($panel === null) {
        return array("error" => "Panel configuration not found for the requested location.");
    }
    $users = watashi_list_users($panel);
    if (isset($users['__error'])) {
        return array("error" => $users['__error']);
    }
    $status = strtolower(trim((string)$status));
    $out = array();
    foreach ($users as $u) {
        if (!is_array($u)) {
            continue;
        }
        $m = watashi_to_marzban($panel, $u);
        if ($status !== '' && $status !== 'all' && $status !== 'users' && $m['status'] !== $status) {
            continue;
        }
        $out[] = $m;
    }
    return $out;
}

function watashi_ResetUserDataUsage($username_account, $location)
{
    $panel = watashi_panel($location);
    if ($panel === null) {
        return array("error" => "Panel configuration not found for the requested location.");
    }
    $u = watashi_find_user($panel, $username_account);
    if (isset($u['__error'])) {
        return array("error" => $u['__error']);
    }
    if ($u === null) {
        return array("status" => 404, "body" => json_encode(array("detail" => "User not found")));
    }
    $res = watashi_api($panel, 'PATCH', 'user/' . rawurlencode($u['uuid']) . '/', array('current_usage_GB' => 0));
    watashi_invalidate($panel);
    if (isset($res['error'])) {
        return array("error" => $res['error']);
    }
    if ((int)($res['status'] ?? 0) !== 200) {
        return array("status" => (int)$res['status'], "body" => json_encode(array("detail" => watashi_api_error($res))));
    }
    $fresh = watashi_find_user($panel, $username_account, true);
    if (!isset($fresh['__error']) && $fresh !== null) {
        $m = watashi_to_marzban($panel, $fresh);
        return array("status" => 200, "body" => json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    return $res;
}

function watashi_revoke_sub($username_account, $location)
{
    $panel = watashi_panel($location);
    if ($panel === null) {
        return array("error" => "Panel configuration not found for the requested location.");
    }
    $u = watashi_find_user($panel, $username_account, true);
    if (isset($u['__error'])) {
        return array("error" => $u['__error']);
    }
    if ($u === null) {
        return array("status" => 404, "body" => json_encode(array("detail" => "User not found")));
    }
    $newUuid = watashi_uuid4();
    $res = watashi_api($panel, 'PATCH', 'user/' . rawurlencode($u['uuid']) . '/', array('uuid' => $newUuid));
    watashi_invalidate($panel);
    if (isset($res['error'])) {
        return array("error" => $res['error']);
    }
    if ((int)($res['status'] ?? 0) !== 200) {
        return array("status" => (int)$res['status'], "body" => json_encode(array("detail" => watashi_api_error($res))));
    }
    $fresh = watashi_find_user($panel, $username_account, true);
    if (!isset($fresh['__error']) && $fresh !== null) {
        $m = watashi_to_marzban($panel, $fresh);
        return array("status" => 200, "body" => json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    return array("status" => 200, "body" => json_encode(array("detail" => "Subscription revoked")));
}

function watashi_adduser($location, $data_limit, $username_ac, $timestamp, $note = '', $data_limit_reset = 'no_reset', $name_product = false)
{
    $panel = watashi_panel($location);
    if ($panel === null) {
        return array("error" => "Panel configuration not found for the requested location.");
    }
    $existing = watashi_find_user($panel, $username_ac, true);
    if (isset($existing['__error'])) {
        return array("error" => $existing['__error']);
    }
    if ($existing !== null) {
        return array("status" => 409, "body" => json_encode(array("detail" => "User already exists")));
    }
    $limitGB = ((int)$data_limit <= 0) ? WATASHI_UNLIMITED_GB : round(((int)$data_limit) / 1073741824, 3);
    if ($name_product === 'usertest') {
        $useOnHold = ($panel['on_hold_test'] ?? '0') !== '0' && $panel['on_hold_test'] !== 0;
    } else {
        $useOnHold = (($panel['conecton'] ?? '') !== 'offconecton');
    }
    $onHold = $useOnHold && (int)$timestamp > 0;
    $payload = array(
        'uuid' => watashi_uuid4(),
        'name' => $username_ac,
        'username' => $username_ac,
        'comment' => (string)$note,
        'usage_limit_GB' => $limitGB,
        'current_usage_GB' => 0,
        'mode' => watashi_mode_to_panel($data_limit_reset),
        'enable' => true
    );
    if ($onHold) {
        $remaining = max(1, (int)$timestamp - time());
        $payload['package_days'] = max(1, (int)ceil($remaining / 86400));
        $payload['start_date'] = null;
    } elseif ((int)$timestamp > 0) {
        $payload['package_days'] = max(1, (int)ceil(((int)$timestamp - time()) / 86400));
        $payload['start_date'] = date('Y-m-d');
    } else {
        $payload['package_days'] = WATASHI_UNLIMITED_DAYS;
        $payload['start_date'] = date('Y-m-d');
    }
    $res = watashi_api($panel, 'POST', 'user/', $payload);
    watashi_invalidate($panel);
    if (isset($res['error'])) {
        return array("error" => $res['error']);
    }
    if ((int)($res['status'] ?? 0) < 200 || (int)($res['status'] ?? 0) >= 300) {
        return array("status" => (int)$res['status'], "body" => json_encode(array("detail" => watashi_api_error($res))));
    }
    $fresh = watashi_find_user($panel, $username_ac, true);
    if (isset($fresh['__error']) || !is_array($fresh)) {
        return array("status" => 500, "body" => json_encode(array("detail" => "User created but could not be read back")));
    }
    $m = watashi_to_marzban($panel, $fresh);
    return array("status" => 200, "body" => json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

function watashi_Modifyuser($location, $username, array $data)
{
    $panel = watashi_panel($location);
    if ($panel === null) {
        return array("error" => "Panel configuration not found for the requested location.");
    }
    $u = watashi_find_user($panel, $username, true);
    if (isset($u['__error'])) {
        return array("error" => $u['__error']);
    }
    if ($u === null) {
        return array("status" => 404, "body" => json_encode(array("detail" => "User not found")));
    }
    $existingStart = !empty($u['start_date']) ? substr((string)$u['start_date'], 0, 10) : null;
    $existingDays = isset($u['package_days']) && $u['package_days'] !== null ? (int)$u['package_days'] : 0;
    $patch = array();
    $setStart = false;
    $newStart = null;
    $setDays = null;

    if (array_key_exists('data_limit', $data) && $data['data_limit'] !== null) {
        $dl = (int)$data['data_limit'];
        $patch['usage_limit_GB'] = ($dl <= 0) ? WATASHI_UNLIMITED_GB : round($dl / 1073741824, 3);
    }
    if (array_key_exists('note', $data) && $data['note'] !== null) {
        $patch['comment'] = (string)$data['note'];
    }
    if (!empty($data['data_limit_reset_strategy'])) {
        $patch['mode'] = watashi_mode_to_panel($data['data_limit_reset_strategy']);
    }
    if (!empty($data['on_hold_expire_duration'])) {
        $setDays = max(1, (int)ceil(((int)$data['on_hold_expire_duration']) / 86400));
        $setStart = true;
        $newStart = null;
        $patch['enable'] = true;
    }
    if (!empty($data['status'])) {
        $st = strtolower((string)$data['status']);
        if ($st === 'disabled') {
            $patch['enable'] = false;
        } elseif ($st === 'on_hold') {
            $patch['enable'] = true;
            $setStart = true;
            $newStart = null;
        } elseif ($st === 'active') {
            $patch['enable'] = true;
            if ($existingStart === null && $setDays === null && empty($data['expire'])) {
                $setStart = true;
                $newStart = date('Y-m-d');
            }
        }
    }
    if (array_key_exists('expire', $data) && $data['expire'] !== null && $data['expire'] !== '' && $data['expire'] !== 0 && $data['expire'] !== '0') {
        $expTs = is_numeric($data['expire']) ? (int)$data['expire'] : strtotime((string)$data['expire']);
        if ($expTs > 0) {
            if ($setStart) {
                $baseStart = $newStart;
            } elseif ($existingStart !== null) {
                $baseStart = $existingStart;
            } else {
                $baseStart = date('Y-m-d');
            }
            if ($baseStart === null) {
                $baseStart = date('Y-m-d');
            }
            $startDay = strtotime($baseStart . ' 00:00:00');
            $expDay = strtotime(date('Y-m-d', $expTs) . ' 00:00:00');
            $days = (int)round(($expDay - $startDay) / 86400);
            if ($expTs < time() && $days <= 0) {
                $newStart = date('Y-m-d', $expTs - 86400);
                $setDays = 0;
            } else {
                $setDays = max(1, $days);
                $newStart = $baseStart;
            }
            $setStart = true;
        }
    }
    if ($setDays !== null) {
        $patch['package_days'] = $setDays;
        $patch['start_date'] = $newStart;
    } elseif ($setStart) {
        $patch['package_days'] = $existingDays > 0 ? $existingDays : 1;
        $patch['start_date'] = $newStart;
    }
    if (empty($patch)) {
        $m = watashi_to_marzban($panel, $u);
        return array("status" => 200, "body" => json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    $res = watashi_api($panel, 'PATCH', 'user/' . rawurlencode($u['uuid']) . '/', $patch);
    watashi_invalidate($panel);
    if (isset($res['error'])) {
        return array("error" => $res['error']);
    }
    if ((int)($res['status'] ?? 0) !== 200) {
        return array("status" => (int)$res['status'], "body" => json_encode(array("detail" => watashi_api_error($res))));
    }
    $fresh = watashi_find_user($panel, $username, true);
    if (!isset($fresh['__error']) && is_array($fresh)) {
        $m = watashi_to_marzban($panel, $fresh);
        return array("status" => 200, "body" => json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    return $res;
}

function watashi_removeuser($location, $username)
{
    $panel = watashi_panel($location);
    if ($panel === null) {
        return array("error" => "Panel configuration not found for the requested location.");
    }
    $u = watashi_find_user($panel, $username);
    if (isset($u['__error'])) {
        return array("error" => $u['__error']);
    }
    if ($u === null) {
        return array("status" => 404, "body" => json_encode(array("detail" => "User not found")));
    }
    $res = watashi_api($panel, 'DELETE', 'user/' . rawurlencode($u['uuid']) . '/');
    watashi_invalidate($panel);
    if (isset($res['error'])) {
        return array("error" => $res['error']);
    }
    if ((int)($res['status'] ?? 0) === 200) {
        return array("status" => 200, "body" => json_encode(array("detail" => "User successfully deleted")));
    }
    return array("status" => (int)$res['status'], "body" => json_encode(array("detail" => watashi_api_error($res))));
}

function watashi_Get_System_Stats($location)
{
    $panel = watashi_panel($location);
    if ($panel === null) {
        return array("error" => "Panel configuration not found for the requested location.");
    }
    $res = watashi_api($panel, 'GET', 'server_status/');
    if (isset($res['error'])) {
        return array('error' => $res['error']);
    }
    if ((int)($res['status'] ?? 0) !== 200) {
        return array('error' => watashi_api_error($res));
    }
    $body = json_decode($res['body'], true);
    $system = is_array($body) ? ($body['stats']['system'] ?? array()) : array();
    $users = watashi_list_users($panel, true);
    $total = 0;
    $active = 0;
    if (!isset($users['__error']) && is_array($users)) {
        foreach ($users as $u) {
            $m = watashi_to_marzban($panel, $u);
            $total++;
            if ($m['status'] === 'active') {
                $active++;
            }
        }
    }
    $gb = 1073741824;
    return array(
        'total_user' => $total,
        'users_active' => $active,
        'active_users' => $active,
        'online_users' => $active,
        'mem_total' => (int)round(((float)($system['ram_total'] ?? 0)) * $gb),
        'mem_used' => (int)round(((float)($system['ram_used'] ?? 0)) * $gb),
        'incoming_bandwidth' => 0,
        'outgoing_bandwidth' => 0,
        'cpu_cores' => (int)($system['num_cpus'] ?? 0),
        'cpu_usage' => (float)($system['cpu_percent'] ?? 0),
        'version' => 'Watashi Panel'
    );
}

function watashi_get_list_update($location, $username)
{
    return array(
        "status" => 200,
        "body" => json_encode(array("updates" => array()))
    );
}

function watashi_getinbounds($location)
{
    return array();
}

function watashi_hosts($location)
{
    return json_encode(array());
}

function watashi_Get_Nodes($location)
{
    return array();
}

function watashi_Get_usage_Nodes($location)
{
    return array();
}

function watashi_Get_Node($location, $Nodeid)
{
    return array("error" => "Nodes are not supported by Watashi panel");
}

function watashi_removenode($location, $nodeid)
{
    return array("status" => 400, "body" => json_encode(array("detail" => "Nodes are not supported by Watashi panel")));
}

function watashi_Modifyuser_node($location, $id_node, array $data)
{
    return array("status" => 400, "body" => json_encode(array("detail" => "Nodes are not supported by Watashi panel")));
}

function watashi_reconnect_node($location, $id_node)
{
    return array("status" => 400, "body" => json_encode(array("detail" => "Nodes are not supported by Watashi panel")));
}

function watashi_dispatch($fn, $panel, $args)
{
    if (!is_array($panel) || (($panel['type'] ?? '') !== 'watashi')) {
        return null;
    }
    switch ($fn) {
        case 'token_panel':
            return watashi_token_panel_check($panel, $args[1] ?? true);
        case 'getuser':
            return watashi_getuser($args[0], $args[1]);
        case 'Get_Nodes':
            return watashi_Get_Nodes($args[0]);
        case 'Get_usage_Nodes':
            return watashi_Get_usage_Nodes($args[0]);
        case 'Get_Node':
            return watashi_Get_Node($args[0], $args[1]);
        case 'getusers':
            return watashi_getusers($args[0], $args[1]);
        case 'getinbounds':
            return watashi_getinbounds($args[0]);
        case 'ResetUserDataUsage':
            return watashi_ResetUserDataUsage($args[0], $args[1]);
        case 'revoke_sub':
            return watashi_revoke_sub($args[0], $args[1]);
        case 'adduser':
            return watashi_adduser($args[0], $args[1], $args[2], $args[3], $args[4] ?? '', $args[5] ?? 'no_reset', $args[6] ?? false);
        case 'Get_System_Stats':
            return watashi_Get_System_Stats($args[0]);
        case 'removeuser':
            return watashi_removeuser($args[0], $args[1]);
        case 'removenode':
            return watashi_removenode($args[0], $args[1]);
        case 'Modifyuser':
            return watashi_Modifyuser($args[0], $args[1], $args[2]);
        case 'Modifyuser_node':
            return watashi_Modifyuser_node($args[0], $args[1], $args[2]);
        case 'hosts':
            return watashi_hosts($args[0]);
        case 'reconnect_node':
            return watashi_reconnect_node($args[0], $args[1]);
        case 'get_list_update':
            return watashi_get_list_update($args[0], $args[1]);
    }
    return null;
}
