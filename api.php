<?php
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, private');
header('Pragma: no-cache');

$cfgFile = __DIR__ . '/config.local.php';
$cfg = is_file($cfgFile) ? (require $cfgFile) : [];
$lifetime = max(3600, intval($cfg['session_lifetime'] ?? 2592000));
ini_set('session.gc_maxlifetime', (string)$lifetime);
ini_set('session.use_strict_mode', '1');
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https')
    || (intval($_SERVER['SERVER_PORT'] ?? 80) === 443);

session_name('JJSESSID');
session_set_cookie_params([
    'lifetime' => $lifetime,
    'path' => '/investment/',
    'httponly' => true,
    'secure' => $isHttps,
    'samesite' => 'Lax',
]);
session_start();

if (!empty($_SESSION['jj_authed'])) {
    $loginAt = intval($_SESSION['jj_login_at'] ?? 0);
    if ($loginAt > 0 && (time() - $loginAt) > $lifetime) {
        unset($_SESSION['jj_authed'], $_SESSION['jj_login_at']);
    }
}

function jjOut(array $payload, int $code = 200): void {
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function jjSameOrigin(): bool {
    $host = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
    if ($host === '') return false;
    $origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
    $cand = ($origin !== '' && strtolower($origin) !== 'null') ? $origin : trim((string)($_SERVER['HTTP_REFERER'] ?? ''));
    if ($cand === '' || strtolower($cand) === 'null') return false;
    $parts = parse_url($cand);
    if (!is_array($parts) || empty($parts['host'])) return false;
    $hp = strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
    $normHp = preg_replace('/:80$|:443$/', '', $hp);
    $normHost = preg_replace('/:80$|:443$/', '', $host);
    $port = trim((string)($_SERVER['SERVER_PORT'] ?? ''));
    $allowed = [$normHost => true];
    if (strpos($normHost, ':') === false && $port !== '' && $port !== '80' && $port !== '443') {
        $allowed[$normHost . ':' . $port] = true;
    }
    return isset($allowed[$normHp]);
}

function jjRlPath(): string {
    $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    return rtrim(sys_get_temp_dir(), '/\\') . '/jj_rl_' . hash('sha256', 'jj_pin|' . $ip) . '.json';
}

function jjCheckRl(int $maxFails = 5, int $win = 600): int {
    $p = jjRlPath();
    if (!is_file($p)) return 0;
    $rec = json_decode((string)@file_get_contents($p), true);
    if (!is_array($rec)) return 0;
    $now = time();
    $fails = array_values(array_filter($rec['fails'] ?? [], fn($ts) => is_int($ts) && ($now - $ts) < $win));
    return count($fails) >= $maxFails ? max(1, (min($fails) + $win) - $now) : 0;
}

function jjRecordFail(int $win = 600): void {
    $fp = @fopen(jjRlPath(), 'c+');
    if (!$fp) return;
    if (flock($fp, LOCK_EX)) {
        $rec = json_decode((string)stream_get_contents($fp), true) ?: [];
        $now = time();
        $fails = array_values(array_filter($rec['fails'] ?? [], fn($ts) => is_int($ts) && ($now - $ts) < $win));
        $fails[] = $now;
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode(['fails' => array_slice($fails, -20)]));
        fflush($fp);
        flock($fp, LOCK_UN);
    }
    fclose($fp);
}

$action = (string)($_GET['action'] ?? '');
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($action === 'status') {
    jjOut(['status' => 'success', 'authed' => !empty($_SESSION['jj_authed'])]);
}

if ($action === 'login') {
    if ($method !== 'POST') jjOut(['status' => 'error', 'message' => 'Method Not Allowed'], 405);
    if (!jjSameOrigin()) jjOut(['status' => 'error', 'message' => '跨站请求已拦截'], 403);
    $wait = jjCheckRl(5, 600);
    if ($wait > 0) {
        header('Retry-After: ' . $wait);
        jjOut(['status' => 'error', 'message' => '尝试次数过多，请稍后再试'], 429);
    }
    $body = json_decode((string)file_get_contents('php://input'), true);
    $pin = is_array($body) ? trim((string)($body['pin'] ?? '')) : '';
    $hash = (string)($cfg['pin_hash'] ?? '');
    if ($pin !== '' && $hash !== '' && password_verify($pin, $hash)) {
        @unlink(jjRlPath());
        session_regenerate_id(true);
        $_SESSION['jj_authed'] = true;
        $_SESSION['jj_login_at'] = time();
        jjOut(['status' => 'success', 'authed' => true]);
    }
    jjRecordFail(600);
    jjOut(['status' => 'error', 'message' => '密码错误，请重试'], 401);
}

if ($action === 'logout') {
    if ($method !== 'POST' || !jjSameOrigin()) jjOut(['status' => 'error'], 403);
    $_SESSION = [];
    session_destroy();
    jjOut(['status' => 'success']);
}

if (empty($_SESSION['jj_authed'])) {
    jjOut(['status' => 'unauthed', 'message' => '请先输入访问密码解锁'], 401);
}
session_write_close();

if ($action === 'fx') {
    $url = 'https://open.er-api.com/v6/latest/USD';
    $ctx = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 3]]);
    $result = @file_get_contents($url, false, $ctx);
    $rates = ['US' => 1.0, 'CN' => 7.20, 'HK' => 7.80];
    if ($result) {
        $data = json_decode($result, true);
        if (isset($data['rates']['CNY'])) $rates['CN'] = floatval($data['rates']['CNY']);
        if (isset($data['rates']['HKD'])) $rates['HK'] = floatval($data['rates']['HKD']);
    }
    jjOut(['status' => 'success', 'rates' => $rates]);
}

if ($action === 'quote') {
    $symbols = trim((string)($_GET['symbols'] ?? ''));
    if ($symbols === '' || !preg_match('/^[A-Za-z0-9_.,]{1,400}$/', $symbols)) {
        jjOut(['status' => 'error', 'prices' => []], 400);
    }
    $url = 'http://qt.gtimg.cn/q=' . $symbols;
    $ctx = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 4, 'header' => "User-Agent: Mozilla/5.0\r\n"]]);
    $result = @file_get_contents($url, false, $ctx);
    $prices = [];
    if ($result) {
        $result = mb_convert_encoding($result, 'UTF-8', 'GBK');
        foreach (explode(';', $result) as $line) {
            if (trim($line) === '') continue;
            if (preg_match('/v_([A-Za-z0-9_.]+)="([^"]+)"/', $line, $m)) {
                $d = explode('~', $m[2]);
                if (isset($d[3], $d[4])) {
                    $prices[$m[1]] = ['price' => floatval($d[3]), 'prev' => floatval($d[4])];
                }
            }
        }
    }
    jjOut(['status' => 'success', 'prices' => $prices]);
}

if ($action === 'push') {
    if ($method !== 'POST' || !jjSameOrigin()) jjOut(['status' => 'error'], 403);
    $tok = trim((string)($cfg['pushplus_token'] ?? ''));
    if ($tok === '') jjOut(['status' => 'skipped']);
    $body = json_decode((string)file_get_contents('php://input'), true);
    $title = is_array($body) ? mb_substr(trim((string)($body['title'] ?? '')), 0, 120) : '';
    $content = is_array($body) ? mb_substr(trim((string)($body['content'] ?? '')), 0, 4000) : '';
    if ($title === '' || $content === '') jjOut(['status' => 'error'], 400);
    $payload = json_encode(['token' => $tok, 'title' => $title, 'content' => $content, 'template' => 'html'], JSON_UNESCAPED_UNICODE);
    $ctx = stream_context_create(['http' => [
        'method' => 'POST',
        'timeout' => 5,
        'header' => "Content-Type: application/json; charset=utf-8\r\n",
        'content' => $payload,
    ]]);
    @file_get_contents('https://www.pushplus.plus/send', false, $ctx);
    jjOut(['status' => 'success']);
}

$dbFile = __DIR__ . '/database.json';
$lockFile = __DIR__ . '/database.json.lock';

function jjMutateDb(string $dbFile, string $lockFile, callable $mutator): array {
    $lfp = @fopen($lockFile, 'c+');
    if (!$lfp || !flock($lfp, LOCK_EX)) {
        if ($lfp) fclose($lfp);
        jjOut(['status' => 'error', 'message' => '账本写入繁忙'], 503);
    }
    try {
        $cur = is_file($dbFile) ? json_decode((string)@file_get_contents($dbFile), true) : null;
        if (!is_array($cur)) {
            $cur = ['accounts' => []];
        }
        if (!isset($cur['accounts']) || !is_array($cur['accounts'])) {
            $cur['accounts'] = [];
        }
        $next = $mutator($cur);
        if (!is_array($next) || empty($next['accounts']) || !is_array($next['accounts'])) {
            jjOut(['status' => 'error', 'message' => '账本数据结构校验失败'], 400);
        }
        $cleanJson = json_encode($next, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $tmp = $dbFile . '.tmp.' . getmypid();
        if ($cleanJson === false || @file_put_contents($tmp, $cleanJson, LOCK_EX) === false || !@rename($tmp, $dbFile)) {
            @unlink($tmp);
            jjOut(['status' => 'error', 'message' => '账本落盘失败'], 500);
        }
        @chmod($dbFile, 0640);
        return $next;
    } finally {
        flock($lfp, LOCK_UN);
        fclose($lfp);
    }
}

if ($action === 'save_account') {
    if ($method !== 'POST') jjOut(['status' => 'error', 'message' => 'Method Not Allowed'], 405);
    if (!jjSameOrigin()) jjOut(['status' => 'error', 'message' => '跨站请求已拦截'], 403);
    $raw = (string)file_get_contents('php://input');
    if ($raw === '' || strlen($raw) > 524288) jjOut(['status' => 'error', 'message' => '非法请求负载'], 400);
    $body = json_decode($raw, true);
    $user = is_array($body) ? trim((string)($body['user'] ?? '')) : '';
    $acc = (is_array($body) && isset($body['account']) && is_array($body['account'])) ? $body['account'] : null;
    if ($user === '' || $acc === null || !isset($acc['principal'], $acc['cash']) || !isset($acc['portfolio']) || !is_array($acc['portfolio'])) {
        jjOut(['status' => 'error', 'message' => '单账户数据结构校验失败'], 400);
    }
    $savedDb = jjMutateDb($dbFile, $lockFile, function (array $cur) use ($user, $acc, $body) {
        $cur['accounts'][$user] = $acc;
        if (isset($body['fxRates']) && is_array($body['fxRates'])) {
            $cur['fxRates'] = $body['fxRates'];
            $cur['fxLastUpdate'] = intval($body['fxLastUpdate'] ?? (time() * 1000));
        }
        return $cur;
    });
    jjOut(['status' => 'success', 'db' => $savedDb]);
}

if ($action === 'save_fx') {
    if ($method !== 'POST') jjOut(['status' => 'error', 'message' => 'Method Not Allowed'], 405);
    if (!jjSameOrigin()) jjOut(['status' => 'error', 'message' => '跨站请求已拦截'], 403);
    $body = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($body) || !isset($body['fxRates']) || !is_array($body['fxRates'])) {
        jjOut(['status' => 'error', 'message' => '汇率参数错误'], 400);
    }
    jjMutateDb($dbFile, $lockFile, function (array $cur) use ($body) {
        $cur['fxRates'] = [
            'CN' => floatval($body['fxRates']['CN'] ?? 7.20),
            'HK' => floatval($body['fxRates']['HK'] ?? 7.80),
        ];
        $cur['fxLastUpdate'] = intval($body['fxLastUpdate'] ?? (time() * 1000));
        return $cur;
    });
    jjOut(['status' => 'success']);
}

if ($method === 'POST') {
    if (!jjSameOrigin()) jjOut(['status' => 'error', 'message' => '跨站请求已拦截'], 403);
    $raw = (string)file_get_contents('php://input');
    if ($raw === '' || strlen($raw) > 2097152) {
        jjOut(['status' => 'error', 'message' => '非法请求负载'], 400);
    }
    $parsed = json_decode($raw, true);
    if (!is_array($parsed) || !isset($parsed['accounts']) || !is_array($parsed['accounts']) || empty($parsed['accounts'])) {
        jjOut(['status' => 'error', 'message' => '账本数据结构校验失败，已拒绝覆盖'], 400);
    }
    jjMutateDb($dbFile, $lockFile, function (array $cur) use ($parsed) {
        foreach ($parsed['accounts'] as $uKey => $uVal) {
            if (is_string($uKey) && $uKey !== '' && is_array($uVal)) {
                $cur['accounts'][$uKey] = $uVal;
            }
        }
        if (isset($parsed['fxRates']) && is_array($parsed['fxRates'])) {
            $cur['fxRates'] = $parsed['fxRates'];
            $cur['fxLastUpdate'] = intval($parsed['fxLastUpdate'] ?? ($cur['fxLastUpdate'] ?? 0));
        }
        return $cur;
    });
    jjOut(['status' => 'success']);
} else {
    if (is_file($dbFile)) {
        echo (string)file_get_contents($dbFile);
    } else {
        echo json_encode(null);
    }
}
