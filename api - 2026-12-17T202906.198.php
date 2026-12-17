<?php
/* Well Sites DPR backend: login, admin user management, shared report data.
   Upload this next to the HTML file (same folder). Needs PHP 7+. No database required. */
@ini_set('display_errors', '0');
error_reporting(0);
ob_start();
header('Content-Type: application/json; charset=utf-8');

/* Set to true, upload once, sign in, then set back to false: resets admin "rohitsingh" to the password below. */
$FORCE_RESET_ADMIN = false;
$ADMIN_PASS = '22447695';

/* Optional live source: paste the Google Sheet ID (the long text between /d/ and /edit in its link).
   The sheet must be shared as "Anyone with the link can view". Leave '' to use dpr_data/wellhead.xlsx instead. */
$GSHEET_ID = '';

/* Direct save of new Well DPR reports into the Google Sheet through your Google Apps Script web app.
   The secret must be the same word as SECRET in the script. Keep this file private (do not publish it). */
$GS_URL = 'https://script.google.com/macros/s/AKfycbyE2SBdy87JYJqXQwjYrGURmFoJBTMhZG8DqphvlKHn4JFovLKuWwrl2WN_3hHegJGDWQ/exec';
$GS_SECRET = 'rohit-singh-rajput';
$GS_TAB = 'Form Responses 1';
header('Cache-Control: no-store');

$DIR = __DIR__ . '/dpr_data';
if (!is_dir($DIR)) {
    @mkdir($DIR, 0755, true);
}
@file_put_contents($DIR . '/.htaccess', "Require all denied\nDeny from all\n");
@file_put_contents($DIR . '/index.html', '');

function out($code, $arr) {
    while (ob_get_level()) ob_end_clean();
    http_response_code($code);
    /* JSON_INVALID_UTF8_SUBSTITUTE: a stray bad character anywhere in the data must never blank the whole reply. */
    $j = json_encode($arr, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
    if ($j === false) $j = json_encode(['ok' => false, 'err' => 'encode_error']);
    echo $j;
    exit;
}

/* Read-modify-write a JSON file under an exclusive lock. */
function with_file($name, $fn) {
    global $DIR;
    $p = $DIR . '/' . $name . '.json';
    $fh = fopen($p, 'c+');
    if (!$fh) out(500, ['ok' => false, 'err' => 'Storage not writable']);
    flock($fh, LOCK_EX);
    $raw = stream_get_contents($fh);
    $data = $raw ? json_decode($raw, true) : [];
    if (!is_array($data)) $data = [];
    $res = $fn($data);
    /* Same fix as out(): substitute bad characters instead of failing, and NEVER truncate the file
       unless the encode actually succeeded -- a failed encode must not erase everything on disk. */
    $enc = json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
    if ($enc !== false) {
        ftruncate($fh, 0); rewind($fh);
        fwrite($fh, $enc);
        fflush($fh);
    }
    flock($fh, LOCK_UN); fclose($fh);
    return $res;
}
function read_file_json($name) {
    global $DIR;
    $p = $DIR . '/' . $name . '.json';
    if (!file_exists($p)) return [];
    /* Shared lock: wait while with_file() is truncating/rewriting, so we never read an empty or half-written file
       (that race made valid sessions look missing -> random "Session expired"). */
    $fh = @fopen($p, 'r');
    if (!$fh) return [];
    flock($fh, LOCK_SH);
    $raw = stream_get_contents($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    $d = json_decode($raw, true);
    return is_array($d) ? $d : [];
}

/* Seed (or reset) the admin account. */
with_file('users', function (&$u) use ($FORCE_RESET_ADMIN, $ADMIN_PASS) {
    if (!isset($u['rohitsingh']) || $FORCE_RESET_ADMIN) {
        $u['rohitsingh'] = [
            'name' => 'Rohit Singh',
            'user' => 'rohitsingh',
            'role' => 'admin',
            'hash' => password_hash($ADMIN_PASS, PASSWORD_DEFAULT),
        ];
    }
});

$a = isset($_GET['a']) ? $_GET['a'] : '';
$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) $body = [];
$token = '';
foreach (['HTTP_X_TOKEN', 'REDIRECT_HTTP_X_TOKEN'] as $k) {
    if (!empty($_SERVER[$k])) { $token = $_SERVER[$k]; break; }
}
if (!$token && function_exists('getallheaders')) {
    foreach (getallheaders() as $k => $v) if (strtolower($k) === 'x-token') $token = $v;
}

function current_user($token) {
    if (!$token || !preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $s = read_file_json('sessions');
    if (!isset($s[$token])) return null;
    if ($s[$token]['exp'] < time()) return null;
    $users = read_file_json('users');
    $un = $s[$token]['user'];
    if (!isset($users[$un])) return null;
    return $users[$un];
}
function need_user($token) {
    $me = current_user($token);
    if (!$me) out(401, ['ok' => false, 'err' => 'Not signed in']);
    return $me;
}
function need_admin($token) {
    $me = need_user($token);
    if ($me['role'] !== 'admin') out(403, ['ok' => false, 'err' => 'Admin only']);
    return $me;
}
function valid_username($u) { return is_string($u) && preg_match('/^[A-Za-z0-9_.-]{3,30}$/', $u); }

/* ---------- health check: open api.php?a=ping in the browser ---------- */
if ($a === 'ping') {
    $users = read_file_json('users');
    out(200, ['ok' => true, 'php' => PHP_VERSION, 'storage_writable' => is_writable($DIR), 'users' => array_keys($users), 'random_bytes' => function_exists('random_bytes'), 'password_hash' => function_exists('password_hash')]);
}

/* ---------- build check: page uses this to auto-reload when index.html is re-uploaded ---------- */
if ($a === 'build') {
    clearstatcache();
    $m = 0;
    foreach (['index.html', 'index.htm'] as $f) {
        $fp = __DIR__ . '/' . $f;
        if (is_file($fp)) { $m = max($m, (int)filemtime($fp)); }
    }
    out(200, ['ok' => true, 'm' => $m, 'now' => time()]);
}

/* ---------- login (rate limited) ---------- */
if ($a === 'login') {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0';
    $u = strtolower(trim((string)($body['u'] ?? '')));
    $p = (string)($body['p'] ?? '');
    $blocked = with_file('attempts', function (&$t) use ($ip) {
        $now = time();
        foreach ($t as $k => $v) if ($v['until'] < $now && $v['first'] < $now - 900) unset($t[$k]);
        return isset($t[$ip]) && $t[$ip]['n'] >= 8 && $t[$ip]['first'] > $now - 900;
    });
    if ($blocked) out(429, ['ok' => false, 'err' => 'Too many attempts. Try again in 15 minutes.']);
    $users = read_file_json('users');
    $ok = isset($users[$u]) && password_verify($p, $users[$u]['hash']);
    with_file('attempts', function (&$t) use ($ip, $ok) {
        $now = time();
        if ($ok) { unset($t[$ip]); return; }
        if (!isset($t[$ip]) || $t[$ip]['first'] < $now - 900) $t[$ip] = ['n' => 0, 'first' => $now, 'until' => 0];
        $t[$ip]['n']++;
    });
    if (!$ok) {
        $pend = read_file_json('pending');
        if (isset($pend[$u]) && password_verify($p, $pend[$u]['hash'])) out(403, ['ok' => false, 'pending' => 1, 'err' => 'Your sign-up is waiting for admin approval. Try again after the admin approves it.']);
        out(401, ['ok' => false]);
    }
    $tk = bin2hex(random_bytes(32));
    with_file('sessions', function (&$s) use ($tk, $u) {
        $now = time();
        foreach ($s as $k => $v) if ($v['exp'] < $now) unset($s[$k]);
        $s[$tk] = ['user' => $u, 'exp' => $now + 60 * 60 * 24 * 30];
    });
    out(200, ['ok' => true, 'token' => $tk, 'user' => $users[$u]['user'], 'name' => $users[$u]['name'], 'role' => $users[$u]['role']]);
}

if ($a === 'logout') {
    if ($token) with_file('sessions', function (&$s) use ($token) { unset($s[$token]); });
    out(200, ['ok' => true]);
}

if ($a === 'me') {
    $me = need_user($token);
    out(200, ['ok' => true, 'user' => $me['user'], 'name' => $me['name'], 'role' => $me['role']]);
}

/* ---------- public sign-up: creates a PENDING request, the admin must approve it before the user can sign in ---------- */
if ($a === 'signup') {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0';
    $name = trim((string)($body['name'] ?? ''));
    $un = strtolower(trim((string)($body['username'] ?? '')));
    $pw = (string)($body['password'] ?? '');
    if ($name === '' || mb_strlen($name) > 60) out(400, ['ok' => false, 'err' => 'Enter your full name.']);
    if (!valid_username($un)) out(400, ['ok' => false, 'err' => 'User name: 3-30 letters, numbers, . _ -']);
    if (strlen($pw) < 6) out(400, ['ok' => false, 'err' => 'Password must be at least 6 characters.']);
    $rate = with_file('signrate', function (&$t) use ($ip) {
        $now = time(); $list = [];
        foreach (($t[$ip] ?? []) as $x) if ($x > $now - 3600) $list[] = $x;
        if (count($list) >= 5) { $t[$ip] = $list; return false; }
        $list[] = $now; $t[$ip] = $list;
        return true;
    });
    if (!$rate) out(429, ['ok' => false, 'err' => 'Too many sign-up requests. Try again later.']);
    $users = read_file_json('users');
    if (isset($users[$un])) out(409, ['ok' => false, 'err' => 'That user name is already taken.']);
    $res = with_file('pending', function (&$d) use ($name, $un, $pw) {
        if (isset($d[$un])) return 'dup';
        if (count($d) >= 200) return 'full';
        $d[$un] = ['name' => $name, 'user' => $un, 'hash' => password_hash($pw, PASSWORD_DEFAULT), 'at' => gmdate('c')];
        return 'ok';
    });
    if ($res === 'dup') out(409, ['ok' => false, 'err' => 'That user name is already taken.']);
    if ($res === 'full') out(429, ['ok' => false, 'err' => 'Too many pending requests. Ask the admin to clear them.']);
    out(200, ['ok' => true]);
}
if ($a === 'pending') {
    need_admin($token);
    $list = [];
    foreach (read_file_json('pending') as $x) $list[] = ['name' => $x['name'], 'user' => $x['user'], 'at' => $x['at'] ?? ''];
    out(200, ['ok' => true, 'pending' => $list]);
}
if ($a === 'approve') {
    need_admin($token);
    $un = strtolower(trim((string)($body['username'] ?? '')));
    $req = null;
    with_file('pending', function (&$d) use ($un, &$req) { if (isset($d[$un])) { $req = $d[$un]; unset($d[$un]); } });
    if (!$req) out(404, ['ok' => false, 'err' => 'Request not found.']);
    $res = with_file('users', function (&$u) use ($req, $un) {
        if (isset($u[$un])) return false;
        $u[$un] = ['name' => $req['name'], 'user' => $un, 'role' => 'user', 'hash' => $req['hash']];
        return true;
    });
    if (!$res) out(409, ['ok' => false, 'err' => 'That user name already exists.']);
    out(200, ['ok' => true]);
}
if ($a === 'reject') {
    need_admin($token);
    $un = strtolower(trim((string)($body['username'] ?? '')));
    $res = with_file('pending', function (&$d) use ($un) { if (!isset($d[$un])) return false; unset($d[$un]); return true; });
    if (!$res) out(404, ['ok' => false, 'err' => 'Request not found.']);
    out(200, ['ok' => true]);
}

/* ---------- admin: user management ---------- */
if ($a === 'users') {
    need_admin($token);
    $list = [];
    foreach (read_file_json('users') as $u) $list[] = ['name' => $u['name'], 'user' => $u['user'], 'role' => $u['role']];
    out(200, ['ok' => true, 'users' => $list]);
}

if ($a === 'adduser') {
    need_admin($token);
    $name = trim((string)($body['name'] ?? ''));
    $un = strtolower(trim((string)($body['username'] ?? '')));
    $pw = (string)($body['password'] ?? '');
    $role = (($body['role'] ?? 'user') === 'admin') ? 'admin' : 'user';
    if ($name === '' || mb_strlen($name) > 60) out(400, ['ok' => false, 'err' => 'Enter the full name.']);
    if (!valid_username($un)) out(400, ['ok' => false, 'err' => 'User name: 3-30 letters, numbers, . _ -']);
    if (strlen($pw) < 6) out(400, ['ok' => false, 'err' => 'Password must be at least 6 characters.']);
    $res = with_file('users', function (&$u) use ($name, $un, $pw, $role) {
        if (isset($u[$un])) return false;
        $u[$un] = ['name' => $name, 'user' => $un, 'role' => $role, 'hash' => password_hash($pw, PASSWORD_DEFAULT)];
        return true;
    });
    if (!$res) out(409, ['ok' => false, 'err' => 'That user name already exists.']);
    with_file('pending', function (&$d) use ($un) { unset($d[$un]); });
    out(200, ['ok' => true]);
}

if ($a === 'deluser') {
    $me = need_admin($token);
    $un = strtolower(trim((string)($body['username'] ?? '')));
    if ($un === $me['user']) out(400, ['ok' => false, 'err' => 'You cannot delete your own account.']);
    $res = with_file('users', function (&$u) use ($un) {
        if (!isset($u[$un])) return false;
        unset($u[$un]);
        return true;
    });
    if (!$res) out(404, ['ok' => false, 'err' => 'User not found.']);
    with_file('sessions', function (&$s) use ($un) { foreach ($s as $k => $v) if ($v['user'] === $un) unset($s[$k]); });
    out(200, ['ok' => true]);
}

if ($a === 'passwd') {
    $me = need_user($token);
    $un = strtolower(trim((string)($body['username'] ?? '')));
    $pw = (string)($body['password'] ?? '');
    if ($un !== $me['user'] && $me['role'] !== 'admin') out(403, ['ok' => false, 'err' => 'Not allowed.']);
    if (strlen($pw) < 6) out(400, ['ok' => false, 'err' => 'Password must be at least 6 characters.']);
    $res = with_file('users', function (&$u) use ($un, $pw) {
        if (!isset($u[$un])) return false;
        $u[$un]['hash'] = password_hash($pw, PASSWORD_DEFAULT);
        return true;
    });
    if (!$res) out(404, ['ok' => false, 'err' => 'User not found.']);
    out(200, ['ok' => true]);
}

/* ---------- Well Head DPR + GG Running Hours: auto-fetch from the data workbook ----------
   Source 1 (optional): Google Sheet, set $GSHEET_ID above. Source 2: dpr_data/wellhead.xlsx
   (upload it by FTP or with the Upload button in the Well Head DPR tab, admin only). */
function wh_cell($v) {
    if ($v === null) return '';
    if (is_int($v) || is_float($v)) {
        $v = round($v, 3);
        if ($v == floor($v) && abs($v) < 1e15) return (int)$v;
        return $v;
    }
    return trim(preg_replace('/\s+/u', ' ', (string)$v));
}
function wh_col($ref) {
    preg_match('/^([A-Z]+)/', $ref, $m);
    $n = 0;
    foreach (str_split($m[1]) as $ch) $n = $n * 26 + ord($ch) - 64;
    return $n - 1;
}
function wh_text($node) {
    $t = '';
    if (isset($node->t)) $t .= (string)$node->t;
    foreach ($node->r as $r) $t .= (string)$r->t;
    return $t;
}
function wh_xml($zip, $name) {
    $raw = $zip->getFromName($name);
    if ($raw === false) return null;
    $raw = preg_replace('/\sxmlns(:\w+)?="[^"]*"/', '', $raw);
    $raw = preg_replace('/<(\/?)\w+:(\w+)/', '<$1$2', $raw);
    $raw = preg_replace_callback('/<[^>]+>/', function ($m) { return preg_replace('/\s\w+:(\w+)=/', ' $1=', $m[0]); }, $raw);
    $x = @simplexml_load_string($raw);
    return $x ? $x : null;
}
/* Returns [ sheetName => [ rowNumber => [ colIndex => value ] ] ] or null. */
function wh_read_xlsx($path) {
    if (!class_exists('ZipArchive')) return null;
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) return null;
    $ss = [];
    $x = wh_xml($zip, 'xl/sharedStrings.xml');
    if ($x) foreach ($x->si as $si) $ss[] = wh_text($si);
    $wb = wh_xml($zip, 'xl/workbook.xml');
    $rel = wh_xml($zip, 'xl/_rels/workbook.xml.rels');
    if (!$wb || !$rel) { $zip->close(); return null; }
    $targets = [];
    foreach ($rel->Relationship as $r) $targets[(string)$r['Id']] = (string)$r['Target'];
    $out = [];
    foreach ($wb->sheets->sheet as $sh) {
        $id = (string)$sh['id'];
        if (!isset($targets[$id])) continue;
        $t = $targets[$id];
        $file = ($t[0] === '/') ? ltrim($t, '/') : 'xl/' . $t;
        $sx = wh_xml($zip, $file);
        if (!$sx) continue;
        $rows = [];
        foreach ($sx->sheetData->row as $row) {
            foreach ($row->c as $c) {
                $ref = (string)$c['r'];
                $type = (string)$c['t'];
                $val = null;
                if ($type === 's') { $i = (int)$c->v; $val = isset($ss[$i]) ? $ss[$i] : null; }
                elseif ($type === 'inlineStr') { $val = wh_text($c->is); }
                elseif ($type === 'str' || $type === 'e') { $val = ((string)$c->v) === '' ? null : (string)$c->v; }
                elseif ($type === 'b') { $val = ((string)$c->v) === '1' ? 'TRUE' : 'FALSE'; }
                else { $s = (string)$c->v; if ($s !== '' && is_numeric($s)) $val = $s + 0; }
                if ($val === null || $val === '') continue;
                preg_match('/(\d+)$/', $ref, $m);
                $rows[(int)$m[1]][wh_col($ref)] = $val;
            }
        }
        ksort($rows);
        $out[(string)$sh['name']] = $rows;
    }
    $zip->close();
    return $out;
}
function wh_pick($sheets, $want, $idx) {
    foreach ($sheets as $n => $r) if (strtolower(trim($n)) === strtolower($want)) return $r;
    $keys = array_keys($sheets);
    return isset($keys[$idx]) ? $sheets[$keys[$idx]] : [];
}
function wh_build($path) {
    $sheets = wh_read_xlsx($path);
    if (!$sheets) return null;
    $a = wh_pick($sheets, 'Well Head DPR', 0);
    $b = wh_pick($sheets, 'GG Running Hours', 1);
    $wh = []; $tl = '';
    foreach ($a as $rn => $cells) {
        if ($rn < 2) continue;
        $r = [];
        for ($i = 0; $i < 21; $i++) $r[] = isset($cells[$i]) ? $cells[$i] : null;
        $rest = false;
        for ($i = 1; $i < 21; $i++) if ($r[$i] !== null && trim((string)$r[$i]) !== '') $rest = true;
        $first = ($r[0] !== null && trim((string)$r[0]) !== '');
        if (!$first && !$rest) continue;
        if (!$rest) {
            $t = (string)$r[0];
            $tl = preg_match('/\(([^)]*)\)/u', $t, $m) ? trim($m[1]) : trim($t);
            continue;
        }
        $row = [$tl];
        foreach ($r as $v) $row[] = wh_cell($v);
        $wh[] = $row;
    }
    $gg = []; $loc = '';
    foreach ($b as $rn => $c) {
        if ($rn < 3) continue;
        if (isset($c[1]) && trim((string)$c[1]) !== '') $loc = trim(preg_replace('/\s+/u', ' ', (string)$c[1]));
        $row = [
            wh_cell(isset($c[2]) ? $c[2] : null),
            wh_cell(isset($c[4]) ? $c[4] : null),
            wh_cell(isset($c[6]) ? $c[6] : null),
            wh_cell(isset($c[9]) ? $c[9] : null),
            wh_cell(isset($c[11]) ? $c[11] : null),
        ];
        if ($row[4] === 0) $row[4] = '';
        $any = false;
        foreach ($row as $v) if ($v !== '') $any = true;
        if (!$any) continue;
        array_unshift($row, $loc);
        $gg[] = $row;
    }
    if (!$wh) return null;
    return ['wh' => $wh, 'gg' => $gg];
}
function wh_google($id) {
    global $DIR;
    $cache = $DIR . '/wh_cache.json';
    if (file_exists($cache) && filemtime($cache) > time() - 300) {
        $d = json_decode(file_get_contents($cache), true);
        if (is_array($d) && isset($d['wh'])) return $d;
    }
    $url = 'https://docs.google.com/spreadsheets/d/' . rawurlencode($id) . '/export?format=xlsx';
    $bin = false;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 25, CURLOPT_SSL_VERIFYPEER => true]);
        $bin = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code !== 200) $bin = false;
    } elseif (ini_get('allow_url_fopen')) {
        $bin = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 25]]));
    }
    if (!$bin || substr($bin, 0, 2) !== 'PK') return null;
    $tmp = $DIR . '/wh_google.xlsx';
    file_put_contents($tmp, $bin);
    $d = wh_build($tmp);
    if (!$d) return null;
    $d['src'] = 'google';
    $d['updated'] = time();
    file_put_contents($cache, json_encode($d));
    return $d;
}
if ($a === 'wellhead') {
    need_user($token);
    $d = null;
    if ($GSHEET_ID !== '') $d = wh_google($GSHEET_ID);
    if (!$d) {
        $f = $DIR . '/wellhead.xlsx';
        if (file_exists($f)) {
            $d = wh_build($f);
            if ($d) { $d['src'] = 'file'; $d['updated'] = filemtime($f); }
        }
    }
    if (!$d) out(404, ['ok' => false, 'err' => 'No data source found. Set $GSHEET_ID or upload wellhead.xlsx.']);
    $d['ok'] = true;
    out(200, $d);
}
/* ---------- Well Head DPR: row edits (stored separately; the workbook is never modified) ---------- */
if ($a === 'whedits') {
    need_user($token);
    out(200, ['ok' => true, 'edits' => (object)read_file_json('whedits')]);
}
if ($a === 'whedit') {
    $me = need_user($token);
    $w = trim((string)($body['w'] ?? ''));
    if ($w === '' || mb_strlen($w) > 60) out(400, ['ok' => false, 'err' => 'Missing well number.']);
    if (!empty($body['reset'])) {
        with_file('whedits', function (&$d) use ($w) { unset($d[$w]); });
        out(200, ['ok' => true]);
    }
    $v = $body['v'] ?? null;
    if (!is_array($v) || count($v) !== 22) out(400, ['ok' => false, 'err' => 'Invalid row.']);
    $clean = [];
    foreach ($v as $x) {
        if (is_int($x) || is_float($x)) { $clean[] = $x; continue; }
        $t = is_array($x) ? '' : trim((string)$x);
        if (mb_strlen($t) > 600) $t = mb_substr($t, 0, 600);
        $clean[] = $t;
    }
    $by = $me['name'];
    with_file('whedits', function (&$d) use ($w, $clean, $by) { $d[$w] = ['v' => $clean, 'by' => $by, 'at' => gmdate('c')]; });
    out(200, ['ok' => true]);
}
/* ---------- GG Running Hours: row edits (stored separately; the workbook is never modified) ---------- */
if ($a === 'ggedits') {
    need_user($token);
    out(200, ['ok' => true, 'edits' => (object)read_file_json('ggedits')]);
}
if ($a === 'ggedit') {
    $me = need_user($token);
    $w = trim((string)($body['w'] ?? ''));
    if ($w === '' || mb_strlen($w) > 200) out(400, ['ok' => false, 'err' => 'Missing row key.']);
    if (!empty($body['reset'])) {
        with_file('ggedits', function (&$d) use ($w) { unset($d[$w]); });
        out(200, ['ok' => true]);
    }
    $v = $body['v'] ?? null;
    if (!is_array($v) || count($v) !== 6) out(400, ['ok' => false, 'err' => 'Invalid row.']);
    $clean = [];
    foreach ($v as $x) {
        if (is_int($x) || is_float($x)) { $clean[] = $x; continue; }
        $t = is_array($x) ? '' : trim((string)$x);
        if (mb_strlen($t) > 600) $t = mb_substr($t, 0, 600);
        $clean[] = $t;
    }
    $by = $me['name'];
    with_file('ggedits', function (&$d) use ($w, $clean, $by) { $d[$w] = ['v' => $clean, 'by' => $by, 'at' => gmdate('c')]; });
    out(200, ['ok' => true]);
}
/* ---------- Admin: renamed column headings (shown to every user) ---------- */
if ($a === 'colnames') {
    need_user($token);
    out(200, ['ok' => true, 'map' => (object)read_file_json('colnames')]);
}
if ($a === 'setcolnames') {
    need_admin($token);
    $m = $body['map'] ?? null;
    if (!is_array($m) || count($m) > 600) out(400, ['ok' => false, 'err' => 'Invalid data.']);
    $clean = [];
    foreach ($m as $k => $v) {
        $k = trim((string)$k);
        $v = is_array($v) ? '' : trim((string)$v);
        if ($k === '' || $v === '' || mb_strlen($k) > 160) continue;
        if (mb_strlen($v) > 120) $v = mb_substr($v, 0, 120);
        $clean[$k] = $v;
    }
    with_file('colnames', function (&$d) use ($clean) { $d = $clean; });
    out(200, ['ok' => true]);
}
/* ---------- Admin: custom / arranged columns for Well Head DPR and GG Running Hours ---------- */
if ($a === 'colcfg') {
    need_user($token);
    out(200, ['ok' => true, 'edits' => (object)read_file_json('colcfg')]);
}
if ($a === 'setcolcfg') {
    need_admin($token);
    $c = $body['cfg'] ?? null;
    if (!is_array($c)) out(400, ['ok' => false, 'err' => 'Invalid data.']);
    $clean = [];
    foreach (['wh', 'gg'] as $t) {
        if (!isset($c[$t]) || !is_array($c[$t])) continue;
        $x = $c[$t];
        $o = ['order' => [], 'hidden' => [], 'custom' => []];
        foreach (['order', 'hidden'] as $f) {
            if (isset($x[$f]) && is_array($x[$f])) {
                foreach ($x[$f] as $k) { $k = (string)$k; if (preg_match('/^(\d{1,2}|x\d{1,5}|tl)$/', $k)) $o[$f][] = $k; }
            }
        }
        if (isset($x['custom']) && is_array($x['custom'])) {
            foreach ($x['custom'] as $cu) {
                if (!is_array($cu)) continue;
                $id = (string)($cu['id'] ?? '');
                $nm = trim((string)($cu['name'] ?? ''));
                if (!preg_match('/^x\d{1,5}$/', $id) || $nm === '') continue;
                if (mb_strlen($nm) > 60) $nm = mb_substr($nm, 0, 60);
                $o['custom'][] = ['id' => $id, 'name' => $nm];
                if (count($o['custom']) >= 40) break;
            }
        }
        $clean[$t] = $o;
    }
    $clean['next'] = isset($c['next']) ? max(0, min(99999, (int)$c['next'])) : 0;
    with_file('colcfg', function (&$d) use ($clean) { $d = $clean; });
    out(200, ['ok' => true]);
}
if ($a === 'colvals') {
    need_user($token);
    out(200, ['ok' => true, 'edits' => (object)read_file_json('colvals')]);
}
if ($a === 'colval') {
    need_user($token);
    $t = (string)($body['t'] ?? '');
    $w = trim((string)($body['w'] ?? ''));
    $vals = $body['vals'] ?? null;
    if (!in_array($t, ['wh', 'gg'], true) || $w === '' || mb_strlen($w) > 200 || !is_array($vals) || count($vals) > 60) out(400, ['ok' => false, 'err' => 'Invalid data.']);
    $key = 'k_' . $w;
    with_file('colvals', function (&$d) use ($t, $key, $vals) {
        if (!isset($d[$t]) || !is_array($d[$t])) $d[$t] = [];
        $row = (isset($d[$t][$key]) && is_array($d[$t][$key])) ? $d[$t][$key] : [];
        foreach ($vals as $id => $v) {
            $id = (string)$id;
            if (!preg_match('/^x\d{1,5}$/', $id)) continue;
            $v = is_array($v) ? '' : trim((string)$v);
            if (mb_strlen($v) > 600) $v = mb_substr($v, 0, 600);
            if ($v === '') unset($row[$id]); else $row[$id] = $v;
        }
        if ($row) $d[$t][$key] = $row; else unset($d[$t][$key]);
    });
    out(200, ['ok' => true]);
}
/* ---------- Well Head DPR / GG Running Hours: deleted rows (hidden everywhere, admins can restore) ---------- */
if ($a === 'whdeleted') {
    need_user($token);
    out(200, ['ok' => true, 'edits' => (object)read_file_json('whdel')]);
}
if ($a === 'rowdel') {
    $me = need_user($token);
    $t = (string)($body['t'] ?? '');
    $w = trim((string)($body['w'] ?? ''));
    if (!in_array($t, ['wh', 'gg'], true) || $w === '' || mb_strlen($w) > 200) out(400, ['ok' => false, 'err' => 'Invalid data.']);
    $key = 'k_' . $w;
    if (!empty($body['restore'])) {
        if ($me['role'] !== 'admin') out(403, ['ok' => false, 'err' => 'Admin only']);
        with_file('whdel', function (&$d) use ($t, $key) { if (isset($d[$t][$key])) unset($d[$t][$key]); });
        out(200, ['ok' => true]);
    }
    $label = trim((string)($body['label'] ?? ''));
    if (mb_strlen($label) > 120) $label = mb_substr($label, 0, 120);
    $by = $me['name'];
    with_file('whdel', function (&$d) use ($t, $key, $label, $by) {
        if (!isset($d[$t]) || !is_array($d[$t])) $d[$t] = [];
        $d[$t][$key] = ['by' => $by, 'at' => gmdate('c'), 'label' => $label];
    });
    out(200, ['ok' => true]);
}
/* ---------- Admin: New report form fields (added fields, order, sections) ---------- */
if ($a === 'formcfg') {
    need_user($token);
    out(200, ['ok' => true, 'cfg' => (object)read_file_json('formcfg')]);
}
if ($a === 'setformcfg') {
    need_admin($token);
    $c = $body['cfg'] ?? null;
    if (!is_array($c)) out(400, ['ok' => false, 'err' => 'Invalid data.']);
    $clean = ['custom' => [], 'layout' => [], 'next' => 90];
    if (isset($c['custom']) && is_array($c['custom'])) {
        foreach ($c['custom'] as $x) {
            if (!is_array($x)) continue;
            $i = (int)($x['i'] ?? 0);
            $name = trim((string)($x['name'] ?? ''));
            $type = (string)($x['type'] ?? 't');
            if ($i < 90 || $i > 99999 || $name === '' || !in_array($type, ['t', 'd', 's'], true)) continue;
            if (mb_strlen($name) > 80) $name = mb_substr($name, 0, 80);
            $opts = [];
            if ($type === 's' && isset($x['opts']) && is_array($x['opts'])) {
                foreach ($x['opts'] as $o) { $o = trim(is_array($o) ? '' : (string)$o); if ($o !== '') $opts[] = mb_substr($o, 0, 80); if (count($opts) >= 60) break; }
            }
            $sec = mb_substr(trim((string)($x['sec'] ?? '')), 0, 60);
            $clean['custom'][] = ['i' => $i, 'name' => $name, 'type' => $type, 'opts' => $opts, 'sec' => $sec];
            if (count($clean['custom']) >= 80) break;
        }
    }
    if (isset($c['layout']) && is_array($c['layout'])) {
        $n = 0;
        foreach ($c['layout'] as $title => $keys) {
            if (!is_array($keys) || ++$n > 40) continue;
            $t = mb_substr(trim((string)$title), 0, 60);
            $list = [];
            foreach ($keys as $k) { $k = (string)$k; if (preg_match('/^\d{1,5}$/', $k)) $list[] = $k; if (count($list) >= 200) break; }
            $clean['layout'][$t] = $list;
        }
    }
    $clean['next'] = isset($c['next']) ? max(90, min(99999, (int)$c['next'])) : 90;
    with_file('formcfg', function (&$d) use ($clean) { $d = $clean; });
    out(200, ['ok' => true]);
}
/* ---------- Admin: tab names, tab order and added tabs (shown to every user) ---------- */
if ($a === 'tabcfg') {
    need_user($token);
    out(200, ['ok' => true, 'cfg' => (object)read_file_json('tabcfg')]);
}
if ($a === 'settabcfg') {
    need_admin($token);
    $c = $body['cfg'] ?? null;
    if (!is_array($c)) out(400, ['ok' => false, 'err' => 'Invalid data.']);
    $clean = ['names' => (object)[], 'order' => [], 'custom' => [], 'next' => 1];
    $names = [];
    if (isset($c['names']) && is_array($c['names'])) {
        foreach ($c['names'] as $k => $v) {
            $k = (string)$k; $v = is_array($v) ? '' : trim((string)$v);
            if (!preg_match('/^t\d{1,2}$/', $k) || $v === '') continue;
            $names[$k] = mb_substr($v, 0, 40);
        }
    }
    $clean['names'] = (object)$names;
    if (isset($c['order']) && is_array($c['order'])) {
        foreach ($c['order'] as $id) {
            $id = (string)$id;
            if (preg_match('/^t(c\d{1,4}|\d{1,2})$/', $id) && !in_array($id, $clean['order'], true)) $clean['order'][] = $id;
            if (count($clean['order']) >= 60) break;
        }
    }
    if (isset($c['custom']) && is_array($c['custom'])) {
        foreach ($c['custom'] as $x) {
            if (!is_array($x)) continue;
            $id = (string)($x['id'] ?? '');
            $nm = mb_substr(trim((string)($x['name'] ?? '')), 0, 40);
            if (!preg_match('/^c\d{1,4}$/', $id) || $nm === '') continue;
            $cols = [];
            if (isset($x['cols']) && is_array($x['cols'])) {
                foreach ($x['cols'] as $h) { $cols[] = mb_substr(is_array($h) ? '' : trim((string)$h), 0, 60); if (count($cols) >= 30) break; }
            }
            if (!count($cols)) $cols = ['Column 1'];
            $rows = [];
            if (isset($x['rows']) && is_array($x['rows'])) {
                foreach ($x['rows'] as $r) {
                    if (!is_array($r)) continue;
                    $row = [];
                    for ($i = 0; $i < count($cols); $i++) { $v = $r[$i] ?? ''; $row[] = mb_substr(is_array($v) ? '' : (string)$v, 0, 300); }
                    $rows[] = $row;
                    if (count($rows) >= 500) break;
                }
            }
            $clean['custom'][] = ['id' => $id, 'name' => $nm, 'cols' => $cols, 'rows' => $rows];
            if (count($clean['custom']) >= 20) break;
        }
    }
    $clean['next'] = isset($c['next']) ? max(1, min(9999, (int)$c['next'])) : 1;
    if (!empty($c['vfd'])) $clean['vfd'] = 1;
    if (!empty($c['lt'])) $clean['lt'] = 1;
    if (!empty($c['pw'])) $clean['pw'] = 1;
    if (strlen(json_encode($clean)) > 600000) out(400, ['ok' => false, 'err' => 'Too much data in the new tabs.']);
    with_file('tabcfg', function (&$d) use ($clean) { $d = $clean; });
    out(200, ['ok' => true]);
}
/* ---------- Admin: fields of the VFD section in the New report form (shown to every user) ---------- */
if ($a === 'vfdcfg') {
    need_user($token);
    out(200, ['ok' => true, 'cfg' => (object)read_file_json('vfdcfg')]);
}
if ($a === 'setvfdcfg') {
    need_admin($token);
    $c = $body['cfg'] ?? null;
    if (!is_array($c)) out(400, ['ok' => false, 'err' => 'Invalid data.']);
    $fields = []; $seen = [];
    if (isset($c['fields']) && is_array($c['fields'])) {
        foreach ($c['fields'] as $x) {
            if (!is_array($x)) continue;
            $k = (string)($x['k'] ?? '');
            $nm = mb_substr(trim(is_array($x['name'] ?? '') ? '' : (string)($x['name'] ?? '')), 0, 40);
            $ty = (string)($x['type'] ?? 't');
            if (!preg_match('/^[a-z][a-z0-9]{0,11}$/', $k) || isset($seen[$k]) || $nm === '') continue;
            if (!in_array($ty, ['t', 'd', 's'], true)) $ty = 't';
            $opts = [];
            if ($ty === 's' && isset($x['opts']) && is_array($x['opts'])) {
                foreach ($x['opts'] as $o) { $o = is_array($o) ? '' : trim((string)$o); if ($o !== '') $opts[] = mb_substr($o, 0, 40); if (count($opts) >= 20) break; }
            }
            $seen[$k] = 1;
            $fields[] = ['k' => $k, 'name' => $nm, 'type' => $ty, 'opts' => $opts];
            if (count($fields) >= 20) break;
        }
    }
    $clean = ['fields' => $fields, 'next' => isset($c['next']) ? max(1, min(9999, (int)$c['next'])) : 1];
    with_file('vfdcfg', function (&$d) use ($clean) { $d = $clean; });
    out(200, ['ok' => true]);
}
/* ---------- Admin: fields of the LT Panel section in the New report form (shown to every user) ---------- */
if ($a === 'ltcfg') {
    need_user($token);
    out(200, ['ok' => true, 'cfg' => (object)read_file_json('ltcfg')]);
}
if ($a === 'setltcfg') {
    need_admin($token);
    $c = $body['cfg'] ?? null;
    if (!is_array($c)) out(400, ['ok' => false, 'err' => 'Invalid data.']);
    $fields = []; $seen = [];
    if (isset($c['fields']) && is_array($c['fields'])) {
        foreach ($c['fields'] as $x) {
            if (!is_array($x)) continue;
            $k = (string)($x['k'] ?? '');
            $nm = mb_substr(trim(is_array($x['name'] ?? '') ? '' : (string)($x['name'] ?? '')), 0, 40);
            $ty = (string)($x['type'] ?? 't');
            if (!preg_match('/^[a-z][a-z0-9]{0,11}$/', $k) || isset($seen[$k]) || $nm === '') continue;
            if (!in_array($ty, ['t', 'd', 's'], true)) $ty = 't';
            $opts = [];
            if ($ty === 's' && isset($x['opts']) && is_array($x['opts'])) {
                foreach ($x['opts'] as $o) { $o = is_array($o) ? '' : trim((string)$o); if ($o !== '') $opts[] = mb_substr($o, 0, 40); if (count($opts) >= 20) break; }
            }
            $seen[$k] = 1;
            $fields[] = ['k' => $k, 'name' => $nm, 'type' => $ty, 'opts' => $opts];
            if (count($fields) >= 20) break;
        }
    }
    $clean = ['fields' => $fields, 'next' => isset($c['next']) ? max(1, min(9999, (int)$c['next'])) : 1];
    with_file('ltcfg', function (&$d) use ($clean) { $d = $clean; });
    out(200, ['ok' => true]);
}
/* ---------- Admin: add "BK#" to the Well No of ALL stored reports, directly in the database (one time; safe to repeat) ---------- */
function bk_norm($v) {
    $s = trim((string)$v);
    if ($s === '' || strpos($s, '#') !== false) return $s;
    if (preg_match('/^bk[\s\-_.]*(\d.*)$/i', $s, $m)) return 'BK#' . trim($m[1]);
    if (preg_match('/^\d/', $s)) return 'BK#' . $s;
    return $s;
}
if ($a === 'bkfix') {
    need_admin($token);
    $todo = 0;
    foreach (read_file_json('docs') as $p => $v) {
        if (strpos($p, 'reports/') !== 0 || !empty($v['del']) || !isset($v['j']) || !is_string($v['j'])) continue;
        $o = json_decode($v['j']);
        if (!is_object($o) || !isset($o->{'4'})) continue;
        if (bk_norm($o->{'4'}) !== trim((string)$o->{'4'})) $todo++;
    }
    if ($todo === 0) out(200, ['ok' => true, 'changed' => 0]);
    $res = with_file('docs', function (&$d) {
        $max = 0;
        foreach ($d as $v) if (isset($v['_u']) && $v['_u'] > $max) $max = $v['_u'];
        $n = 0; $bk = [];
        foreach ($d as $p => &$v) {
            if (strpos($p, 'reports/') !== 0 || !empty($v['del']) || !isset($v['j']) || !is_string($v['j'])) continue;
            $o = json_decode($v['j']);
            if (!is_object($o) || !isset($o->{'4'})) continue;
            $old = $o->{'4'}; $new = bk_norm($old);
            if ($new === trim((string)$old)) continue;
            $bk[$p] = $old; $o->{'4'} = $new;
            $v['j'] = json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $v['u'] = (int)round(microtime(true) * 1000);
            $max++; $v['_u'] = $max; $n++;
        }
        unset($v);
        return [$n, $bk];
    });
    if ($res[0] > 0) with_file('bkfix_backup', function (&$b) use ($res) { foreach ($res[1] as $p => $o) if (!isset($b[$p])) $b[$p] = $o; });
    out(200, ['ok' => true, 'changed' => $res[0]]);
}
/* ---------- Admin: fields of the Power section in the New report form (shown to every user) ---------- */
if ($a === 'pwcfg') {
    need_user($token);
    out(200, ['ok' => true, 'cfg' => (object)read_file_json('pwcfg')]);
}
if ($a === 'setpwcfg') {
    need_admin($token);
    $c = $body['cfg'] ?? null;
    if (!is_array($c)) out(400, ['ok' => false, 'err' => 'Invalid data.']);
    $fields = []; $seen = [];
    if (isset($c['fields']) && is_array($c['fields'])) {
        foreach ($c['fields'] as $x) {
            if (!is_array($x)) continue;
            $k = (string)($x['k'] ?? '');
            $nm = mb_substr(trim(is_array($x['name'] ?? '') ? '' : (string)($x['name'] ?? '')), 0, 40);
            $ty = (string)($x['type'] ?? 't');
            if (!preg_match('/^[a-z][a-z0-9]{0,11}$/', $k) || isset($seen[$k]) || $nm === '') continue;
            if (!in_array($ty, ['t', 'd', 's'], true)) $ty = 't';
            $opts = [];
            if ($ty === 's' && isset($x['opts']) && is_array($x['opts'])) {
                foreach ($x['opts'] as $o) { $o = is_array($o) ? '' : trim((string)$o); if ($o !== '') $opts[] = mb_substr($o, 0, 40); if (count($opts) >= 20) break; }
            }
            $seen[$k] = 1;
            $fields[] = ['k' => $k, 'name' => $nm, 'type' => $ty, 'opts' => $opts];
            if (count($fields) >= 40) break;
        }
    }
    $clean = ['fields' => $fields, 'next' => isset($c['next']) ? max(1, min(9999, (int)$c['next'])) : 1];
    with_file('pwcfg', function (&$d) use ($clean) { $d = $clean; });
    out(200, ['ok' => true]);
}
if ($a === 'whupload') {
    need_admin($token);
    $bin = base64_decode((string)($body['data'] ?? ''), true);
    if (!$bin || substr($bin, 0, 2) !== 'PK' || strlen($bin) > 8000000) out(400, ['ok' => false, 'err' => 'Not a valid .xlsx file.']);
    $tmp = $DIR . '/wellhead_new.xlsx';
    file_put_contents($tmp, $bin);
    $d = wh_build($tmp);
    if (!$d) { @unlink($tmp); out(400, ['ok' => false, 'err' => 'Could not find Well Head DPR rows in that file.']); }
    rename($tmp, $DIR . '/wellhead.xlsx');
    @unlink($DIR . '/wh_cache.json');
    out(200, ['ok' => true, 'wells' => count($d['wh']), 'gg' => count($d['gg'])]);
}

/* ---------- private support chat: each user talks only with the admin; the admin sees every conversation ----------
   A conversation ("thread") is named after the non-admin user. Users can only ever read their own thread.
   chatpoll  GET  since=<last id seen>&v=<version seen>  -> new messages (admin: all threads, user: own thread)
   chatsend  POST {t:text, c:client id, to:user name}    -> add a message (user: always to the admin; admin: "to" = whose thread)
   chatdel   POST {i:message id}                         -> delete own message (admin: any message)
   chatclear POST {to:user name}                         -> admin: delete one thread (no "to" = everything) */
if ($a === 'chatpoll') {
    $me = need_user($token);
    $isA = ($me['role'] === 'admin');
    $d = read_file_json('chat');
    $m = isset($d['m']) && is_array($d['m']) ? $d['m'] : [];
    $n = (int)($d['n'] ?? 0); $ver = (int)($d['v'] ?? 0);
    $since = (int)($_GET['since'] ?? 0); $cv = (int)($_GET['v'] ?? 0);
    $full = ($since <= 0 || $cv !== $ver || $since > $n);
    $list = [];
    foreach ($m as $x) {
        if (!isset($x['k'])) continue; /* old group-chat messages are no longer shown */
        if (!$isA && $x['k'] !== $me['user']) continue;
        if ($full || $x['i'] > $since) $list[] = $x;
    }
    $cap = $isA ? 600 : 100;
    if (count($list) > $cap) $list = array_slice($list, -$cap);
    out(200, ['ok' => true, 'm' => $list, 'max' => $n, 'v' => $ver, 'full' => $full ? 1 : 0, 'now' => time()]);
}
if ($a === 'chatsend') {
    $me = need_user($token);
    $isA = ($me['role'] === 'admin');
    $t = trim(str_replace("\r", '', (string)($body['t'] ?? '')));
    $t = preg_replace("/\n{4,}/", "\n\n\n", $t);
    if ($t === '') out(400, ['ok' => false, 'err' => 'Type a message first.']);
    if (mb_strlen($t) > 1000) $t = mb_substr($t, 0, 1000);
    $c = preg_replace('/[^A-Za-z0-9_\-]/', '', substr((string)($body['c'] ?? ''), 0, 40));
    if ($isA) {
        $k = strtolower(trim((string)($body['to'] ?? '')));
        $users = read_file_json('users');
        if ($k === '' || !isset($users[$k]) || $k === $me['user']) out(400, ['ok' => false, 'err' => 'Choose which user to reply to.']);
    } else {
        $k = $me['user'];
    }
    $res = with_file('chat', function (&$d) use ($me, $t, $c, $k) {
        if (!isset($d['m']) || !is_array($d['m'])) $d['m'] = [];
        $now = time();
        /* flood guard: max 15 messages per user per minute */
        $cnt = 0;
        foreach ($d['m'] as $x) if ($x['u'] === $me['user'] && $x['at'] > $now - 60) $cnt++;
        if ($cnt >= 15) return false;
        $d['n'] = (int)($d['n'] ?? 0) + 1;
        $d['v'] = (int)($d['v'] ?? 0);
        $d['m'][] = ['i' => $d['n'], 'k' => $k, 'u' => $me['user'], 'n' => $me['name'], 't' => $t, 'at' => $now, 'c' => $c];
        if (count($d['m']) > 600) $d['m'] = array_slice($d['m'], -600);
        return $d['n'];
    });
    if ($res === false) out(429, ['ok' => false, 'err' => 'Slow down a little.']);
    out(200, ['ok' => true, 'i' => $res]);
}
if ($a === 'chatdel') {
    $me = need_user($token);
    $i = (int)($body['i'] ?? 0);
    $res = with_file('chat', function (&$d) use ($me, $i) {
        if (!isset($d['m']) || !is_array($d['m'])) return false;
        foreach ($d['m'] as $k => $x) {
            if ($x['i'] === $i) {
                if ($x['u'] !== $me['user'] && $me['role'] !== 'admin') return 'deny';
                array_splice($d['m'], $k, 1);
                $d['v'] = (int)($d['v'] ?? 0) + 1;
                return true;
            }
        }
        return false;
    });
    if ($res === 'deny') out(403, ['ok' => false, 'err' => 'Not allowed.']);
    out(200, ['ok' => true]);
}
if ($a === 'chatclear') {
    need_admin($token);
    $to = strtolower(trim((string)($body['to'] ?? '')));
    with_file('chat', function (&$d) use ($to) {
        if (!isset($d['m']) || !is_array($d['m'])) $d['m'] = [];
        if ($to === '') $d['m'] = [];
        else $d['m'] = array_values(array_filter($d['m'], function ($x) use ($to) { return !isset($x['k']) || $x['k'] !== $to; }));
        $d['v'] = (int)($d['v'] ?? 0) + 1;
    });
    out(200, ['ok' => true]);
}

/* ---------- email a CSV / Excel / PDF file as an attachment (uses the host's PHP mail(); max 10 emails per user per hour) ---------- */
if ($a === 'emailcsv') {
    $me = need_user($token);
    $to = trim((string)($body['to'] ?? ''));
    if (strlen($to) > 120 || !filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n,;<>"]/', $to)) out(400, ['ok' => false, 'err' => 'Enter a valid email address.']);
    $fn = substr(preg_replace('/[^A-Za-z0-9._-]/', '_', (string)($body['filename'] ?? 'report.csv')), 0, 80);
    if (!preg_match('/\.(csv|xlsx|pdf)$/i', $fn)) $fn .= '.csv';
    $ext = strtolower(pathinfo($fn, PATHINFO_EXTENSION));
    $kinds = [
        'csv'  => ['CSV',   'text/csv; charset=utf-8'],
        'xlsx' => ['Excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        'pdf'  => ['PDF',   'application/pdf'],
    ];
    $kind = $kinds[$ext][0]; $ctype = $kinds[$ext][1];
    $bin = base64_decode((string)($body['data'] ?? ''), true);
    if ($bin === false || $bin === '') out(400, ['ok' => false, 'err' => 'Nothing to send.']);
    if (strlen($bin) > 6000000) out(400, ['ok' => false, 'err' => 'File is too large to email (max 6 MB).']);
    $allowed = with_file('mailrate', function (&$t) use ($me) {
        $now = time(); $u = $me['user'];
        $list = [];
        foreach (($t[$u] ?? []) as $x) if ($x > $now - 3600) $list[] = $x;
        if (count($list) >= 10) { $t[$u] = $list; return false; }
        $list[] = $now; $t[$u] = $list;
        return true;
    });
    if (!$allowed) out(429, ['ok' => false, 'err' => 'Email limit reached (10 per hour). Try again later.']);
    if (!function_exists('mail')) out(500, ['ok' => false, 'err' => 'This server cannot send email.']);
    $host = strtolower(preg_replace('/[^A-Za-z0-9.-]/', '', explode(':', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'))[0]));
    if ($host === '') $host = 'localhost';
    $bd = bin2hex(random_bytes(12));
    $hdr = "From: Well Sites DPR <noreply@" . $host . ">\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"" . $bd . "\"\r\n";
    $txt = "Please find the attached " . $kind . " file: " . $fn . "\r\nSent by " . preg_replace('/[\r\n]+/', ' ', (string)$me['name']) . " from Well Sites DPR.\r\n";
    $msg = "--" . $bd . "\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n" . $txt
        . "\r\n--" . $bd . "\r\nContent-Type: " . $ctype . "; name=\"" . $fn . "\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"" . $fn . "\"\r\n\r\n"
        . chunk_split(base64_encode($bin)) . "\r\n--" . $bd . "--\r\n";
    $subj = '=?UTF-8?B?' . base64_encode('Well Sites DPR: ' . $fn) . '?=';
    $ok = @mail($to, $subj, $msg, $hdr);
    if (!$ok) out(500, ['ok' => false, 'err' => 'The server could not send the email.']);
    out(200, ['ok' => true]);
}

/* ---------- Dyna Meter Details: well-wise photos shared by every user/device ----------
   dynalist  GET  v=<version seen>   -> {items:[...], v} (or a tiny {same:true} when nothing changed)
   dynaup    POST {w, d, n, img, th} -> save a photo (img/th = base64 JPEG, full size + thumbnail)
   dynadel   POST {i}                -> delete a photo (the uploader or an admin)
   Photos are plain files in the public folder dyna_img/ (hard-to-guess 32-character names), so the web server
   sends them directly: showing a photo costs NO api.php hit and the browser keeps it cached. */
$DYPUB = __DIR__ . '/dyna_img';
function dyna_pub() {
    global $DYPUB;
    if (!is_dir($DYPUB)) @mkdir($DYPUB, 0755, true);
    if (!is_dir($DYPUB) || !is_writable($DYPUB)) return false;
    if (!is_file($DYPUB . '/.htaccess')) @file_put_contents($DYPUB . '/.htaccess', "Options -Indexes\n<IfModule mod_headers.c>\nHeader set Cache-Control \"public, max-age=31536000, immutable\"\n</IfModule>\n<IfModule mod_expires.c>\nExpiresActive On\nExpiresDefault \"access plus 1 year\"\n</IfModule>\n");
    if (!is_file($DYPUB . '/index.html')) @file_put_contents($DYPUB . '/index.html', '');
    return true;
}
if ($a === 'dynalist') {
    need_user($token);
    /* photos saved by the first version live in dpr_data/dyna: move them to the public folder once */
    $old = $DIR . '/dyna';
    if (is_dir($old) && dyna_pub()) { foreach ((array)glob($old . '/*.jpg') as $f) @rename($f, $DYPUB . '/' . basename($f)); }
    $d = read_file_json('dyna');
    $v = (int)($d['v'] ?? 0);
    if (isset($_GET['v']) && (int)$_GET['v'] === $v) out(200, ['ok' => true, 'same' => true, 'v' => $v]);
    $items = [];
    foreach ((isset($d['m']) && is_array($d['m']) ? $d['m'] : []) as $id => $m) {
        $items[] = ['i' => $id, 'w' => $m['w'], 'd' => $m['d'], 'n' => $m['n'] ?? '', 'by' => $m['by'] ?? '', 'at' => $m['at'] ?? ''];
    }
    out(200, ['ok' => true, 'items' => $items, 'v' => $v]);
}
if ($a === 'dynaup') {
    $me = need_user($token);
    $w = trim((string)($body['w'] ?? ''));
    $dd = (string)($body['d'] ?? '');
    $n = trim((string)($body['n'] ?? ''));
    if ($w === '' || mb_strlen($w) > 200 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dd)) out(400, ['ok' => false, 'err' => 'Well and date are required.']);
    if (mb_strlen($n) > 300) $n = mb_substr($n, 0, 300);
    $img = base64_decode((string)($body['img'] ?? ''), true);
    $th = base64_decode((string)($body['th'] ?? ''), true);
    if (!$img || substr($img, 0, 2) !== "\xFF\xD8") out(400, ['ok' => false, 'err' => 'Not a valid photo.']);
    if (strlen($img) > 400000) out(400, ['ok' => false, 'err' => 'Photo is too large.']);
    if ($th && (substr($th, 0, 2) !== "\xFF\xD8" || strlen($th) > 60000)) $th = false;
    if (!dyna_pub()) out(500, ['ok' => false, 'err' => 'Folder dyna_img is not writable. Create it next to api.php with write permission.']);
    $id = function_exists('random_bytes') ? bin2hex(random_bytes(16)) : md5(uniqid('', true));
    if (file_put_contents($DYPUB . '/' . $id . '.jpg', $img) === false) out(500, ['ok' => false, 'err' => 'Could not save the photo.']);
    if ($th) file_put_contents($DYPUB . '/' . $id . '_t.jpg', $th);
    $by = $me['name'] ?? $me['user'];
    $at = gmdate('c');
    $res = with_file('dyna', function (&$d) use ($id, $w, $dd, $n, $by, $me, $at) {
        if (!isset($d['m']) || !is_array($d['m'])) $d['m'] = [];
        if (count($d['m']) >= 5000) return 0;
        $d['m'][$id] = ['w' => $w, 'd' => $dd, 'n' => $n, 'by' => $by, 'u' => $me['user'], 'at' => $at];
        $d['v'] = (int)($d['v'] ?? 0) + 1;
        return $d['v'];
    });
    if (!$res) { @unlink($DYPUB . '/' . $id . '.jpg'); @unlink($DYPUB . '/' . $id . '_t.jpg'); out(400, ['ok' => false, 'err' => 'Photo limit reached.']); }
    out(200, ['ok' => true, 'v' => $res, 'item' => ['i' => $id, 'w' => $w, 'd' => $dd, 'n' => $n, 'by' => $by, 'at' => $at]]);
}
if ($a === 'dynadel') {
    $me = need_user($token);
    $id = (string)($body['i'] ?? '');
    if (!preg_match('/^[a-f0-9]{16,32}$/', $id)) out(400, ['ok' => false, 'err' => 'Invalid photo.']);
    $res = with_file('dyna', function (&$d) use ($id, $me) {
        if (!isset($d['m'][$id])) return 'none';
        if ($me['role'] !== 'admin' && ($d['m'][$id]['u'] ?? '') !== $me['user']) return 'deny';
        unset($d['m'][$id]);
        $d['v'] = (int)($d['v'] ?? 0) + 1;
        return 'ok';
    });
    if ($res === 'deny') out(403, ['ok' => false, 'err' => 'Only the uploader or an admin can delete this photo.']);
    if ($res === 'ok') foreach ([$DYPUB, $DIR . '/dyna'] as $dir) { @unlink($dir . '/' . $id . '.jpg'); @unlink($dir . '/' . $id . '_t.jpg'); }
    $d = read_file_json('dyna');
    out(200, ['ok' => true, 'v' => (int)($d['v'] ?? 0)]);
}

/* ---------- Battery Maintenance form: entries kept on the server (the same data is also sent to the Google Form by the page) ----------
   batlist GET v=<version seen> | batsave POST {f:{...}, g:0/1} | batdel POST {i} | batg POST {i} (mark "sent to Google") */
if ($a === 'batlist') {
    need_user($token);
    $d = read_file_json('bat');
    $v = (int)($d['v'] ?? 0);
    if (isset($_GET['v']) && (int)$_GET['v'] === $v) out(200, ['ok' => true, 'same' => true, 'v' => $v]);
    $items = [];
    foreach ((isset($d['m']) && is_array($d['m']) ? $d['m'] : []) as $id => $m) {
        $items[] = ['i' => $id, 'f' => $m['f'], 'by' => $m['by'] ?? '', 'at' => $m['at'] ?? '', 'g' => (int)($m['g'] ?? 0)];
    }
    out(200, ['ok' => true, 'items' => $items, 'v' => $v]);
}
/* ----- send an entry to the Google Form from the SERVER (so the result is known and the reason is shown when Google refuses) ----- */
function bat_post($url, $data) {
    if (function_exists('curl_init')) {
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $data, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 20, CURLOPT_USERAGENT => 'Mozilla/5.0', CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded']]);
        $r = curl_exec($c);
        $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        curl_close($c);
        return [is_string($r) ? $code : 0, is_string($r) ? $r : ''];
    }
    $r = @file_get_contents($url, false, stream_context_create(['http' => ['method' => 'POST', 'timeout' => 20, 'ignore_errors' => true,
        'header' => "Content-Type: application/x-www-form-urlencoded\r\nUser-Agent: Mozilla/5.0\r\n", 'content' => $data]]));
    $code = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) $code = (int)$m[1];
    return [is_string($r) ? $code : 0, is_string($r) ? $r : ''];
}
function bat_ok($html) {
    foreach (['Your response has been recorded', 'response has been recorded', 'freebirdFormviewerViewResponseConfirmationMessage', 'Submit another response'] as $s) if (stripos($html, $s) !== false) return true;
    return false;
}
function bat_why($code, $html) {
    if ($code === 0) return 'The server could not connect to Google.';
    if ($code === 401 || $code === 403) return 'Google asks for a sign-in for this form, so a website cannot submit to it. In the Google Form open Settings > Responses and set "Collect email addresses" to "Responder input" (not "Verified"), and turn off "Limit to 1 response" and any organisation-only restriction. Then use Resend. (HTTP ' . $code . ')';
    $txt = trim(preg_replace('/\s+/', ' ', strip_tags(preg_replace('/<(script|style)\b.*?<\/\1>/is', ' ', $html))));
    $pos = stripos($txt, 'required question');
    if ($pos === false) $pos = stripos($txt, 'Must be');
    $sn = $pos !== false ? mb_substr($txt, max(0, $pos - 170), 260) : mb_substr($txt, 0, 240);
    return 'Google answered HTTP ' . $code . ': ' . $sn;
}
function bat_gform($f) {
    global $DIR;
    $url = 'https://docs.google.com/forms/d/e/1FAIpQLScyxGTK7oyDFOenur1gDz5hzli64wMHoN6Z9TVcZs3hUGFOkQ/formResponse';
    /* key => [Google entry id, type, options of an "Other" capable question] */
    $map = [
        'date' => ['627715669', 'date'], 'mon' => ['1176376154'], 'team' => ['546365451'], 'well' => ['1229247866'], 'kind' => ['2100319823'],
        'brand' => ['1158854929', 'oth', ['Green Power', 'ASHOK LEYLAND', 'JAKSON']], 'kva' => ['206468789', 'oth', ['62.5', '100', '125']],
        'dgsn' => ['665788926'], 'dgmo' => ['1954270319'], 'bmake' => ['1680227410', 'oth', ['EXIDE', 'SF SONIC', 'DYNEX', 'Not Show']],
        'bsn' => ['1661338252'], 'cap' => ['947613698', 'oth', ['150', '160', '180']], 'volt' => ['1793701627', 'oth', ['12']],
        'c1' => ['61144743'], 'c2' => ['558859495'], 'c3' => ['201247101'], 'c4' => ['1683456069'], 'c5' => ['1706602927'],
        'val' => ['1802580768'], 'cond' => ['149992645'], 'rem' => ['1207978659'], 'ovr' => ['102344617'],
    ];
    $p = [];
    foreach ($map as $k => $m) {
        $v = trim((string)($f[$k] ?? ''));
        if ($v === '') continue;
        $e = 'entry.' . $m[0];
        $t = $m[1] ?? 'txt';
        if ($t === 'date') {
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $x)) { $p[$e . '_year'] = $x[1]; $p[$e . '_month'] = (string)(int)$x[2]; $p[$e . '_day'] = (string)(int)$x[3]; }
            continue;
        }
        if ($t === 'oth' && !in_array($v, $m[2], true)) { $p[$e] = '__other_option__'; $p[$e . '.other_option_response'] = $v; }
        else $p[$e] = $v;
    }
    if (!empty($f['em'])) $p['emailAddress'] = $f['em'];
    $p['fvv'] = '1';
    $p['fbzx'] = (string)mt_rand(100000000, 999999999);
    /* the form has several pages; try the page lists that fit, remember the one Google accepts */
    $pf = $DIR . '/bat_ph.txt';
    $vars = ['0,1,2', '0,1', '0,1,2,3', '0'];
    $last = is_file($pf) ? trim((string)@file_get_contents($pf)) : '';
    if ($last !== '') array_unshift($vars, $last);
    $why = '';
    foreach (array_values(array_unique($vars)) as $ph) {
        $q = $p;
        $q['pageHistory'] = $ph;
        list($code, $html) = bat_post($url, http_build_query($q));
        if ($code === 200 && bat_ok($html)) { @file_put_contents($pf, $ph); return [true, '']; }
        $why = bat_why($code, $html);
        if ($code === 0 || $code === 401 || $code === 403 || stripos($html, 'required question') !== false) break;
    }
    return [false, $why];
}
if ($a === 'batsave') {
    $me = need_user($token);
    $in = isset($body['f']) && is_array($body['f']) ? $body['f'] : [];
    $f = [];
    foreach ($in as $k => $val) {
        if (!preg_match('/^[a-z0-9]{1,8}$/', (string)$k) || count($f) >= 40) continue;
        $f[$k] = mb_substr(trim((string)(is_scalar($val) ? $val : '')), 0, 200);
    }
    if (empty($f['date']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['date']) || empty($f['well'])) out(400, ['ok' => false, 'err' => 'Date and Well No. are required.']);
    $id = function_exists('random_bytes') ? bin2hex(random_bytes(8)) : substr(md5(uniqid('', true)), 0, 16);
    $by = $me['name'] ?? $me['user'];
    $at = gmdate('c');
    $res = with_file('bat', function (&$d) use ($id, $f, $by, $me, $at) {
        if (!isset($d['m']) || !is_array($d['m'])) $d['m'] = [];
        if (count($d['m']) >= 20000) return 0;
        $d['m'][$id] = ['f' => $f, 'by' => $by, 'u' => $me['user'], 'at' => $at, 'g' => 0];
        $d['v'] = (int)($d['v'] ?? 0) + 1;
        return $d['v'];
    });
    if (!$res) out(400, ['ok' => false, 'err' => 'Entry limit reached.']);
    /* now the same data goes to the Google Form */
    list($gok, $gerr) = bat_gform($f);
    $g = 0;
    if ($gok) {
        $v2 = with_file('bat', function (&$d) use ($id) {
            if (!isset($d['m'][$id])) return 0;
            $d['m'][$id]['g'] = 1;
            $d['v'] = (int)($d['v'] ?? 0) + 1;
            return $d['v'];
        });
        if ($v2) { $res = $v2; $g = 1; }
    }
    out(200, ['ok' => true, 'v' => $res, 'gok' => $gok, 'gerr' => $gerr, 'item' => ['i' => $id, 'f' => $f, 'by' => $by, 'at' => $at, 'g' => $g]]);
}
if ($a === 'batdel') {
    $me = need_user($token);
    $id = (string)($body['i'] ?? '');
    if (!preg_match('/^[a-f0-9]{16}$/', $id)) out(400, ['ok' => false, 'err' => 'Invalid entry.']);
    $res = with_file('bat', function (&$d) use ($id, $me) {
        if (!isset($d['m'][$id])) return 'none';
        if ($me['role'] !== 'admin' && ($d['m'][$id]['u'] ?? '') !== $me['user']) return 'deny';
        unset($d['m'][$id]);
        $d['v'] = (int)($d['v'] ?? 0) + 1;
        return 'ok';
    });
    if ($res === 'deny') out(403, ['ok' => false, 'err' => 'Only the person who entered it or an admin can delete this.']);
    $d = read_file_json('bat');
    out(200, ['ok' => true, 'v' => (int)($d['v'] ?? 0)]);
}
if ($a === 'batmark') {   /* the person submitted the pre-filled Google Form by hand: mark the entry as sent */
    need_user($token);
    $id = (string)($body['i'] ?? '');
    if (!preg_match('/^[a-f0-9]{16}$/', $id)) out(400, ['ok' => false, 'err' => 'Invalid entry.']);
    $v = with_file('bat', function (&$d) use ($id) {
        if (isset($d['m'][$id]) && empty($d['m'][$id]['g'])) { $d['m'][$id]['g'] = 1; $d['v'] = (int)($d['v'] ?? 0) + 1; }
        return (int)($d['v'] ?? 0);
    });
    out(200, ['ok' => true, 'v' => $v]);
}
if ($a === 'batg') {   /* send an entry to the Google Form again */
    need_user($token);
    $id = (string)($body['i'] ?? '');
    if (!preg_match('/^[a-f0-9]{16}$/', $id)) out(400, ['ok' => false, 'err' => 'Invalid entry.']);
    $d = read_file_json('bat');
    if (!isset($d['m'][$id])) out(404, ['ok' => false, 'err' => 'Entry not found.']);
    list($gok, $gerr) = bat_gform($d['m'][$id]['f']);
    $v = (int)($d['v'] ?? 0);
    if ($gok) {
        $v = with_file('bat', function (&$d) use ($id) {
            if (isset($d['m'][$id])) { $d['m'][$id]['g'] = 1; $d['v'] = (int)($d['v'] ?? 0) + 1; }
            return (int)($d['v'] ?? 0);
        });
    }
    out(200, ['ok' => true, 'gok' => $gok, 'gerr' => $gerr, 'v' => $v]);
}

/* ---------- Battery Maintenance: bring the OLD data of the Google Sheet into the website (admin only) ----------
   batsheet  GET  -> {csv} the sheet as CSV text, read by this server (the page needs no Google permission)
   batimport POST {rows:[{f:{...}, ts:"YYYY-MM-DDTHH:MM:SS"}]} -> adds rows that are not there yet (safe to run again) */
function bat_http($u) {
    if (function_exists('curl_init')) {
        $c = curl_init($u);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 25, CURLOPT_USERAGENT => 'Mozilla/5.0']);
        $r = curl_exec($c);
        curl_close($c);
        return is_string($r) ? $r : '';
    }
    $r = @file_get_contents($u, false, stream_context_create(['http' => ['timeout' => 25, 'header' => "User-Agent: Mozilla/5.0\r\n"]]));
    return is_string($r) ? $r : '';
}
if ($a === 'batsheet') {
    $me = need_user($token);
    if ($me['role'] !== 'admin') out(403, ['ok' => false, 'err' => 'Admin only.']);
    $sid = '1DkUnm00ntu9TKg7Enx4RpOhqOq0GwWAp0g37UabHyDc';
    foreach (['https://docs.google.com/spreadsheets/d/' . $sid . '/gviz/tq?tqx=out:csv&sheet=Form%20Responses%201',
              'https://docs.google.com/spreadsheets/d/' . $sid . '/export?format=csv&gid=0'] as $u) {
        $t = bat_http($u);
        if ($t !== '' && stripos($t, 'Timestamp') !== false) out(200, ['ok' => true, 'csv' => $t]);
    }
    out(502, ['ok' => false, 'err' => 'Could not read the Google Sheet from the server. Use "Import CSV file" instead.']);
}
if ($a === 'batimport') {
    $me = need_user($token);
    if ($me['role'] !== 'admin') out(403, ['ok' => false, 'err' => 'Admin only.']);
    $rows = isset($body['rows']) && is_array($body['rows']) ? array_slice($body['rows'], 0, 300) : [];
    $clean = [];
    foreach ($rows as $r) {
        $f = [];
        foreach ((isset($r['f']) && is_array($r['f']) ? $r['f'] : []) as $k => $val) {
            if (!preg_match('/^[a-z0-9]{1,8}$/', (string)$k) || count($f) >= 40) continue;
            $f[$k] = mb_substr(trim((string)(is_scalar($val) ? $val : '')), 0, 200);
        }
        if (empty($f['date']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['date']) || empty($f['well'])) continue;
        $ts = preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/', (string)($r['ts'] ?? '')) ? $r['ts'] : $f['date'] . 'T00:00:00';
        $clean[substr(md5($ts . '|' . $f['well'] . '|' . ($f['bsn'] ?? '') . '|' . $f['date']), 0, 16)] = ['f' => $f, 'by' => 'Google Sheet', 'u' => 'import', 'at' => $ts, 'g' => 1];
    }
    $res = with_file('bat', function (&$d) use ($clean) {
        if (!isset($d['m']) || !is_array($d['m'])) $d['m'] = [];
        $add = 0;
        foreach ($clean as $id => $m) {
            if (isset($d['m'][$id]) || count($d['m']) >= 20000) continue;
            $d['m'][$id] = $m;
            $add++;
        }
        if ($add) $d['v'] = (int)($d['v'] ?? 0) + 1;
        return [$add, (int)($d['v'] ?? 0)];
    });
    out(200, ['ok' => true, 'added' => $res[0], 'skipped' => count($clean) - $res[0], 'v' => $res[1]]);
}

/* ---------- Well DPR reports: save straight into the Google Sheet through the Apps Script web app ----------
   gsput POST {rows:[[Timestamp, field1, field2, ...], ...]} -> appends them to the sheet tab, answers {ok, added} or the reason */
if ($a === 'gsput') {
    need_user($token);
    $rows = isset($body['rows']) && is_array($body['rows']) ? array_slice($body['rows'], 0, 100) : [];
    $clean = [];
    foreach ($rows as $r) {
        if (!is_array($r) || !$r) continue;
        $c = [];
        foreach ($r as $v) $c[] = is_scalar($v) ? mb_substr((string)$v, 0, 2000) : '';
        $clean[] = $c;
    }
    if (!$clean) out(400, ['ok' => false, 'err' => 'No rows.']);
    $heads = [];
    if (isset($body['heads']) && is_array($body['heads'])) foreach (array_slice($body['heads'], 0, 400) as $h) $heads[] = is_scalar($h) ? mb_substr((string)$h, 0, 200) : '';
    if ($GS_URL === '' || !function_exists('curl_init')) out(500, ['ok' => false, 'err' => 'The server needs PHP cURL and the script URL in api.php.']);
    $c = curl_init($GS_URL);
    curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['secret' => $GS_SECRET, 'sheet' => $GS_TAB, 'heads' => $heads, 'rows' => $clean]),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 40, CURLOPT_USERAGENT => 'Mozilla/5.0',
        CURLOPT_HTTPHEADER => ['Content-Type: text/plain;charset=utf-8']]);
    $txt = curl_exec($c);
    $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    $cerr = curl_errno($c) ? curl_errno($c) . ': ' . curl_error($c) : '';
    curl_close($c);
    $j = is_string($txt) ? json_decode($txt, true) : null;
    if (is_array($j) && !empty($j['ok'])) out(200, ['ok' => true, 'added' => (int)($j['added'] ?? count($clean))]);
    if (is_array($j) && isset($j['err'])) out(200, ['ok' => false, 'err' => 'Google Sheet script said: ' . $j['err']]);
    if ($code === 0) out(200, ['ok' => false, 'net' => true, 'err' => 'The server could not connect to the Google script (curl ' . ($cerr !== '' ? $cerr : 'no answer') . ').']);
    out(200, ['ok' => false, 'err' => 'No proper answer from the Google script (HTTP ' . $code . '). In Apps Script open Deploy > Manage deployments and set "Who has access" to Anyone.']);
}
if ($a === 'gscfg') {   /* for logged-in users only: lets the browser call the Google script itself when the server cannot reach Google */
    need_user($token);
    out(200, ['ok' => true, 'url' => $GS_URL, 'secret' => $GS_SECRET, 'tab' => $GS_TAB]);
}

/* ---------- shared report data (login required) ---------- */
/* ---------- Team DPR tab: date-wise "Daily Routine Maintenance & Other Activities" notes per team ---------- */
if ($a === 'tdnotes') {
    need_user($token);
    out(200, ['ok' => true, 'notes' => (object)read_file_json('tdnotes')]);
}
if ($a === 'settdnote') {
    $me = need_user($token);
    $team = mb_substr(trim(is_array($body['team'] ?? '') ? '' : (string)($body['team'] ?? '')), 0, 40);
    $date = is_array($body['date'] ?? '') ? '' : (string)($body['date'] ?? '');
    $text = mb_substr(is_array($body['text'] ?? '') ? '' : (string)($body['text'] ?? ''), 0, 5000);
    if ($team === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) out(400, ['ok' => false, 'err' => 'Team and date are required.']);
    $key = mb_strtoupper($team) . '|' . $date;
    $by = (string)($me['name'] ?? $me['user'] ?? '');
    with_file('tdnotes', function (&$d) use ($key, $text, $by) {
        if (trim($text) === '') { unset($d[$key]); }
        else { $d[$key] = ['t' => $text, 'by' => $by, 'at' => time()]; }
    });
    out(200, ['ok' => true]);
}
if ($a === '') {
    need_user($token);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $path = (string)($body['path'] ?? '');
        $data = $body['data'] ?? null;
        if (!preg_match('/^[A-Za-z0-9_\-.]+\/[A-Za-z0-9_\-.: ]+$/', $path) || !is_array($data)) out(400, ['ok' => false]);
        if (strlen(json_encode($data)) > 200000) out(400, ['ok' => false]);
        $u = with_file('docs', function (&$d) use ($path, $data) {
            $max = 0;
            foreach ($d as $v) if (isset($v['_u']) && $v['_u'] > $max) $max = $v['_u'];
            $n = $max + 1;
            $data['_u'] = $n;
            $d[$path] = $data;
            return $n;
        });
        out(200, ['ok' => true, 'u' => $u]);
    }
    $since = (int)($_GET['since'] ?? 0);
    $docs = []; $max = $since;
    foreach (read_file_json('docs') as $p => $d) {
        $u = $d['_u'] ?? 0;
        if ($u > $since) $docs[$p] = $d;
        if ($u > $max) $max = $u;
    }
    out(200, ['ok' => true, 'docs' => (object)$docs, 'max' => $max]);
}

out(404, ['ok' => false, 'err' => 'Unknown action']);
