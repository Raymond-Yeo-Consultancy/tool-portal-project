<?php
/*
 * Gatekeeper for Primary Science Lab on a home server.
 *
 * Every request comes here (public/index.php). Without the family passcode a visitor
 * sees only the passcode page. After it, the site's files are handed out from ../site.
 * The Parent Report, the teacher's answer sheet and "clear a record" also need the
 * parent passcode. Answer records are saved under ../data, one file per pupil.
 *
 * Folders, all beside the web-served "public" folder:
 *   site/     the website (HTML, CSS, JS)
 *   data/     <pupil>.jsonl (one answer per line), best.json, cleared.json
 *   private/  passcodes.php (scrambled passcodes), attempts.json, sessions/, backups/
 */

const PSL_PUPILS = ['kenn', 'max'];              // must match js/players.js
const PSL_PARENT_PAGES = ['quiz/report.html', 'quiz/answers.html', 'js/answers.js', 'js/report.js'];
const PSL_FAMILY_DAYS = 30;                      // how long a device stays signed in
const PSL_PARENT_MINUTES = 30;                   // how long the parent passcode lasts
const PSL_MAX_TRIES = 5;                         // wrong passcodes before a lock-out
const PSL_LOCK_MINUTES = 15;
const PSL_PARENT_TRIES_PER_DAY = 20;            // wrong parent passcodes allowed in a day, from everyone together
const PSL_SLOW_AFTER = 30;                      // wrong family passcodes in an hour (from anywhere) before every try is slowed
const PSL_TYPES = [
    'html' => 'text/html; charset=utf-8', 'css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8',
    'json' => 'application/json; charset=utf-8', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg',
    'ico' => 'image/x-icon', 'webp' => 'image/webp', 'txt' => 'text/plain; charset=utf-8',
];

$BASE = dirname(__DIR__);
$SITE = $BASE . '/site';
$DATA = $BASE . '/data';
$PRIVATE = $BASE . '/private';

/* ---------- small helpers ---------- */
function psl_secure(): bool {
    return !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'; // only what the web server itself reports
}
function psl_json($value, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($value);
    exit;
}
function psl_headers(): void {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('X-Robots-Tag: noindex, nofollow');
    header_remove('X-Powered-By');
}
// the address of this script as the browser sees it, e.g. "/index.php"
function psl_script(): string { return rtrim($_SERVER['SCRIPT_NAME'] ?? '/index.php', '/'); }
// the part of the address after the script, e.g. "quiz/index.html"; null if it is not a plain, tidy path
function psl_path(): ?string {
    $path = $_SERVER['PATH_INFO'] ?? null;      // already decoded once by the web server
    if ($path === null || $path === '') {
        $uri = strtok($_SERVER['REQUEST_URI'] ?? '', '?');
        $script = psl_script();
        $path = strpos($uri, $script) === 0 ? rawurldecode(substr($uri, strlen($script))) : '';
    }
    $path = ltrim($path, '/');
    // letters, digits and . _ - in each part; no "%", "\", empty parts, "." or ".." parts, nothing odd
    if ($path !== '' && !preg_match('#\A[A-Za-z0-9_-][A-Za-z0-9_.-]*(/[A-Za-z0-9_-][A-Za-z0-9_.-]*)*/?\z#', $path)) return null;
    return $path;
}
// read and change a small JSON file safely, even if two requests arrive together.
// The new contents are written to a temporary file and swapped in, so a failed write
// (for example a full disk) can never leave the file empty or half-written.
function psl_with_file(string $file, callable $change) {
    $lock = fopen($file . '.lock', 'c');
    if (!$lock) return null;
    flock($lock, LOCK_EX);
    $text = is_file($file) ? file_get_contents($file) : '';
    $data = json_decode($text === false || $text === '' ? '{}' : $text, true);
    if (!is_array($data)) { @copy($file, $file . '.damaged-' . date('Ymd-His')); $data = []; }
    $result = $change($data);
    $ok = true;
    if ($result !== null) {
        $tmp = $file . '.tmp' . bin2hex(random_bytes(4));
        $json = json_encode($result);
        $ok = file_put_contents($tmp, $json) === strlen($json) && rename($tmp, $file);
        if (!$ok) @unlink($tmp);
    }
    flock($lock, LOCK_UN); fclose($lock);
    if (!$ok) return false;
    return $result ?? $data;
}

/* ---------- first-time checks ---------- */
psl_headers();
// only addresses that go through index.php are answered; anything else does not exist
if (!preg_match('#\A(/[A-Za-z0-9_.-]+)*/index\.php\z#', psl_script())) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Page not found.');
}
foreach ([$DATA, $PRIVATE, $PRIVATE . '/sessions', $PRIVATE . '/backups'] as $dir) {
    if (!is_dir($dir)) @mkdir($dir, 0770, true);
}
$passFile = $PRIVATE . '/passcodes.php';
$passcodes = is_file($passFile) ? (include $passFile) : null;
if (!is_array($passcodes) || empty($passcodes['family']) || empty($passcodes['parent'])) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Primary Science Lab is not set up yet: the passcodes have not been set.\nRun set-passcodes.php on the server (see server/README.md).");
}
if (!is_dir($SITE) || !is_writable($DATA) || !is_writable($PRIVATE . '/sessions')) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Primary Science Lab is not set up yet: the site folder is missing, or the web server cannot write to the data or private folder (see server/README.md).");
}

/* ---------- session: a cookie that says "this device has typed the passcode" ---------- */
// A visitor who has never signed in gets no session at all, so strangers cannot fill the
// sessions folder. A session starts only after a correct passcode.
ini_set('session.save_path', $PRIVATE . '/sessions');
ini_set('session.gc_maxlifetime', (string) (PSL_FAMILY_DAYS * 86400));
ini_set('session.gc_probability', '1');
ini_set('session.gc_divisor', '50');           // now and then, remove sessions older than 30 days
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_name('psl');
session_set_cookie_params(['lifetime' => PSL_FAMILY_DAYS * 86400, 'path' => '/', 'secure' => psl_secure(), 'httponly' => true, 'samesite' => 'Lax']);
$family = false; $parent = false;
if (isset($_COOKIE['psl']) && preg_match('/\A[A-Za-z0-9,-]{16,128}\z/', (string) $_COOKIE['psl'])) {
    session_start();
    $family = !empty($_SESSION['family']) && $_SESSION['family'] > time() - PSL_FAMILY_DAYS * 86400;
    $parent = $family && !empty($_SESSION['parent']) && $_SESSION['parent'] > time() - PSL_PARENT_MINUTES * 60;
    if (!$family) { $_SESSION = []; session_destroy(); setcookie('psl', '', ['expires' => 1, 'path' => '/']); } // a stale cookie: forget it
    elseif (empty($_SESSION['token'])) $_SESSION['token'] = bin2hex(random_bytes(16));
}
// a form or link must come from this site itself (stops other websites acting for a signed-in device)
function psl_same_site(): bool {
    $host = $_SERVER['HTTP_HOST'] ?? '';
    foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $h) {
        if (!empty($_SERVER[$h])) return parse_url($_SERVER[$h], PHP_URL_HOST) . (parse_url($_SERVER[$h], PHP_URL_PORT) ? ':' . parse_url($_SERVER[$h], PHP_URL_PORT) : '') === $host;
    }
    return false;
}

/* ---------- lock-out after too many wrong passcodes ---------- */
// The family form and the parent form are counted separately, so a correct family passcode
// never wipes out wrong parent tries. A try is counted BEFORE the passcode is checked, under
// a lock, so many tries sent at once cannot slip through.
$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$attemptsFile = $PRIVATE . '/attempts.json';
// returns seconds still locked (0 = may try). With $count = true, this try is counted.
function psl_try(string $file, string $which, string $ip, bool $count): int {
    $wait = 0;
    psl_with_file($file, function ($d) use ($which, $ip, $count, &$wait) {
        $now = time(); $key = $which . ':' . $ip; $day = $which . ':day:' . date('Y-m-d'); $hour = 'family:hour:' . date('Y-m-d-H');
        foreach ($d as $k => $v) if (($v['last'] ?? 0) < $now - 2 * 86400) unset($d[$k]); // forget old entries
        $mine = $d[$key] ?? ['count' => 0, 'until' => 0, 'last' => 0];
        if (($mine['until'] ?? 0) > $now) { $wait = $mine['until'] - $now; return null; }
        if ($which === 'parent' && ($d[$day]['count'] ?? 0) >= PSL_PARENT_TRIES_PER_DAY) { $wait = strtotime('tomorrow') - $now; return null; }
        if (!$count) return null;
        if ($mine['last'] < $now - PSL_LOCK_MINUTES * 60) $mine['count'] = 0;
        $mine['count'] += 1; $mine['last'] = $now;
        if ($mine['count'] > PSL_MAX_TRIES) { $mine['until'] = $now + PSL_LOCK_MINUTES * 60; $mine['count'] = 0; $wait = PSL_LOCK_MINUTES * 60; }
        $d[$key] = $mine;
        $d[$day] = ['count' => ($d[$day]['count'] ?? 0) + 1, 'last' => $now];
        if ($which === 'family') $d[$hour] = ['count' => ($d[$hour]['count'] ?? 0) + 1, 'last' => $now];
        return $d;
    });
    return $wait;
}
// a correct passcode: take back the try that was counted for it
function psl_right(string $file, string $which, string $ip): void {
    psl_with_file($file, function ($d) use ($which, $ip) {
        unset($d[$which . ':' . $ip]);
        $day = $which . ':day:' . date('Y-m-d');
        if (isset($d[$day])) $d[$day]['count'] = max(0, $d[$day]['count'] - 1);
        return $d;
    });
}
// when wrong family passcodes are arriving from many places, slow every try down
function psl_slow(string $file): void {
    $all = psl_with_file($file, function ($d) { return null; });
    if (is_array($all) && ($all['family:hour:' . date('Y-m-d-H')]['count'] ?? 0) > PSL_SLOW_AFTER) sleep(3);
}

/* ---------- the passcode page ---------- */
function psl_login_page(string $which, string $message, string $next): void {
    $title = $which === 'parent' ? 'Parent passcode' : 'Family passcode';
    $intro = $which === 'parent' ? 'This page is for parents. Please type the parent passcode.' : 'Please type the family passcode to open Primary Science Lab.';
    $action = htmlspecialchars(psl_script() . '/' . ($which === 'parent' ? 'parent-login' : 'login'));
    $nextSafe = htmlspecialchars($next);
    $msg = $message === '' ? '' : '<p class="msg" role="alert">' . htmlspecialchars($message) . '</p>';
    $back = $which === 'parent' ? '<p><a href="' . htmlspecialchars(psl_script() . '/quiz/index.html') . '">← Back to the quiz</a></p>' : '';
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo <<<HTML
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow"><title>$title</title>
<style>
  body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif; background: #f4f6fb; color: #18202f; }
  main { max-width: 420px; margin: 8vh auto; padding: 24px; background: #ffffff; border: 1px solid #c9d0de; border-radius: 14px; }
  @media (max-width: 480px) { main { margin: 0; border: 0; border-radius: 0; min-height: 100vh; } }
  h1 { font-size: 1.4rem; margin: 0 0 8px; }
  label { display: block; font-weight: 700; margin: 16px 0 6px; }
  input { width: 100%; box-sizing: border-box; font: inherit; padding: 12px; border: 2px solid #5b6577; border-radius: 10px; }
  button { margin-top: 16px; width: 100%; font: inherit; font-weight: 700; padding: 14px; border: 0; border-radius: 999px; background: #1a56c4; color: #ffffff; cursor: pointer; }
  input:focus, button:focus, a:focus { outline: 3px solid #b4580b; outline-offset: 2px; }
  .msg { color: #b3261e; font-weight: 700; }
  a { color: #1a56c4; }
</style></head>
<body><main>
  <h1>🔬 Primary Science Lab</h1>
  <p>$intro</p>
  $msg
  <form method="post" action="$action" autocomplete="off">
    <input type="hidden" name="next" value="$nextSafe">
    <label for="passcode">$title</label>
    <input id="passcode" name="passcode" type="password" required autofocus autocomplete="off" autocapitalize="off">
    <button type="submit">Open</button>
  </form>
  $back
</main></body></html>
HTML;
    exit;
}
// only allow going back to a page inside the site after signing in
function psl_next(string $next): string {
    $next = ltrim($next, '/');
    if ($next === '' || !preg_match('#\A[A-Za-z0-9_-][A-Za-z0-9_./-]*(\?[A-Za-z0-9_=&-]*)?\z#', $next) || strpos($next, '..') !== false || strpos($next, '//') !== false) $next = 'index.html';
    return psl_script() . '/' . $next;
}

$path = psl_path();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($path === null || !in_array($method, ['GET', 'HEAD', 'POST'], true)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Page not found.');
}

/* ---------- signing in and out ---------- */
if ($path === 'login' || $path === 'parent-login') {
    $which = $path === 'parent-login' ? 'parent' : 'family';
    $next = (string) ($_POST['next'] ?? $_GET['next'] ?? '');
    if ($which === 'parent' && !$family) { header('Location: ' . psl_script() . '/login'); exit; }
    if ($method !== 'POST') psl_login_page($which, '', $next);
    if (!psl_same_site()) { http_response_code(400); psl_login_page($which, 'Please try again.', $next); }
    $locked = 'Too many wrong tries. Please wait %d minutes and try again.';
    if ($which === 'family') psl_slow($attemptsFile);
    $wait = psl_try($attemptsFile, $which, $ip, true);
    if ($wait > 0) { http_response_code(429); psl_login_page($which, sprintf($locked, ceil($wait / 60)), $next); }
    if (password_verify((string) ($_POST['passcode'] ?? ''), $passcodes[$which])) {
        psl_right($attemptsFile, $which, $ip);
        if (session_status() !== PHP_SESSION_ACTIVE) session_start();
        session_regenerate_id(true);
        if ($which === 'family') { $_SESSION['family'] = time(); unset($_SESSION['parent']); } else $_SESSION['parent'] = time();
        $_SESSION['token'] = bin2hex(random_bytes(16));
        header('Location: ' . psl_next($next), true, 303);
        exit;
    }
    http_response_code(401);
    psl_login_page($which, 'That passcode is not right. Please try again.', $next);
}
// signing out needs this device's own token, so a link on another website cannot do it
if ($path === 'logout' || $path === 'parent-logout') {
    if ($family && hash_equals($_SESSION['token'] ?? '', (string) ($_GET['t'] ?? ''))) {
        if ($path === 'logout') { $_SESSION = []; session_destroy(); setcookie('psl', '', ['expires' => 1, 'path' => '/']); header('Location: ' . psl_script() . '/login', true, 303); exit; }
        unset($_SESSION['parent']);
    }
    header('Location: ' . psl_script() . '/quiz/index.html', true, 303);
    exit;
}

/* ---------- the records (used by js/store.js) ---------- */
if (strpos($path, 'api/') === 0) {
    if (!$family) psl_json(['error' => 'sign-in needed'], 401);
    require __DIR__ . '/api.php';
    psl_api(substr($path, 4), $method, $DATA, $PRIVATE, $SITE, $parent, $_SESSION['token']);
}

/* ---------- the site's own files ---------- */
if ($path === '') { header('Location: ' . psl_script() . '/index.html', true, 302); exit; }
if (substr($path, -1) === '/') $path .= 'index.html';
if (!$family) {
    $wantsPage = substr($path, -5) === '.html';
    if (!$wantsPage) { http_response_code(401); header('Content-Type: text/plain; charset=utf-8'); exit('Please sign in.'); }
    $query = $_SERVER['QUERY_STRING'] ?? '';
    http_response_code(401);
    psl_login_page('family', '', $path . ($query !== '' && preg_match('/\A[A-Za-z0-9_=&-]*\z/', $query) ? '?' . $query : ''));
}
// find the real file first, then decide from its true place inside site/ whether it is parent-only
$real = realpath($SITE . '/' . $path);
$root = realpath($SITE);
$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
if ($real === false || $root === false || strpos($real, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($real) || !isset(PSL_TYPES[$ext]) || basename($real)[0] === '.') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Page not found.');
}
$inside = str_replace(DIRECTORY_SEPARATOR, '/', substr($real, strlen($root) + 1));
$parentOnly = in_array(strtolower($inside), PSL_PARENT_PAGES, true);
if ($parentOnly && !$parent) {
    if ($ext !== 'html') { http_response_code(403); header('Content-Type: text/plain; charset=utf-8'); header('Cache-Control: no-store'); exit('For parents only.'); }
    $query = $_SERVER['QUERY_STRING'] ?? '';
    http_response_code(403);
    psl_login_page('parent', '', $inside . ($query !== '' && preg_match('/\A[A-Za-z0-9_=&-]*\z/', $query) ? '?' . $query : ''));
}
header('Content-Type: ' . PSL_TYPES[$ext]);
header('Content-Length: ' . filesize($real));
// pages and parent-only files are always fetched fresh; styles and scripts carry ?v=N, so they can be kept
header('Cache-Control: ' . ($parentOnly ? 'no-store' : ($ext === 'html' ? 'no-cache, private' : 'private, max-age=604800')));
if ($method !== 'HEAD') readfile($real);
exit;
