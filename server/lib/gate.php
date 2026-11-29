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
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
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
}
// the address of this script as the browser sees it, e.g. "/index.php"
function psl_script(): string { return rtrim($_SERVER['SCRIPT_NAME'] ?? '/index.php', '/'); }
// the part of the address after the script, e.g. "quiz/index.html"
function psl_path(): string {
    $path = $_SERVER['PATH_INFO'] ?? '';
    if ($path === '') {
        $uri = strtok($_SERVER['REQUEST_URI'] ?? '', '?');
        $script = psl_script();
        if (strpos($uri, $script) === 0) $path = substr($uri, strlen($script));
    }
    return ltrim(rawurldecode($path), '/');
}
// read and change a small JSON file safely, even if two requests arrive together
function psl_with_file(string $file, callable $change) {
    $h = fopen($file, 'c+');
    if (!$h) return null;
    flock($h, LOCK_EX);
    $text = stream_get_contents($h);
    $data = json_decode($text === false || $text === '' ? '{}' : $text, true);
    if (!is_array($data)) $data = [];
    $result = $change($data);
    if ($result !== null) {
        ftruncate($h, 0); rewind($h); fwrite($h, json_encode($result)); fflush($h);
    }
    flock($h, LOCK_UN); fclose($h);
    return $result ?? $data;
}

/* ---------- first-time checks ---------- */
psl_headers();
// only addresses that go through index.php are answered; anything else does not exist
if (basename(psl_script()) !== 'index.php') {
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
ini_set('session.save_path', $PRIVATE . '/sessions');
ini_set('session.gc_maxlifetime', (string) (PSL_FAMILY_DAYS * 86400));
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_name('psl');
session_set_cookie_params(['lifetime' => PSL_FAMILY_DAYS * 86400, 'path' => '/', 'secure' => psl_secure(), 'httponly' => true, 'samesite' => 'Lax']);
session_start();
$family = !empty($_SESSION['family']) && $_SESSION['family'] > time() - PSL_FAMILY_DAYS * 86400;
$parent = $family && !empty($_SESSION['parent']) && $_SESSION['parent'] > time() - PSL_PARENT_MINUTES * 60;
if (empty($_SESSION['token'])) $_SESSION['token'] = bin2hex(random_bytes(16));

/* ---------- lock-out after too many wrong passcodes ---------- */
$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$attemptsFile = $PRIVATE . '/attempts.json';
function psl_locked(string $file, string $ip): int {
    $all = psl_with_file($file, function ($d) { return null; });
    $mine = $all[$ip] ?? null;
    return ($mine && ($mine['until'] ?? 0) > time()) ? $mine['until'] - time() : 0;
}
function psl_wrong(string $file, string $ip): void {
    psl_with_file($file, function ($d) use ($ip) {
        $now = time();
        foreach ($d as $k => $v) if (($v['last'] ?? 0) < $now - 86400) unset($d[$k]); // forget old entries
        $mine = $d[$ip] ?? ['count' => 0, 'until' => 0, 'last' => 0];
        if ($mine['last'] < $now - PSL_LOCK_MINUTES * 60) $mine['count'] = 0;
        $mine['count'] += 1; $mine['last'] = $now;
        if ($mine['count'] >= PSL_MAX_TRIES) { $mine['until'] = $now + PSL_LOCK_MINUTES * 60; $mine['count'] = 0; }
        $d[$ip] = $mine;
        return $d;
    });
}
function psl_right(string $file, string $ip): void {
    psl_with_file($file, function ($d) use ($ip) { unset($d[$ip]); return $d; });
}

/* ---------- the passcode page ---------- */
function psl_login_page(string $which, string $message, string $next): void {
    $title = $which === 'parent' ? 'Parent passcode' : 'Family passcode';
    $intro = $which === 'parent' ? 'This page is for parents. Please type the parent passcode.' : 'Please type the family passcode to open Primary Science Lab.';
    $action = htmlspecialchars(psl_script() . '/' . ($which === 'parent' ? 'parent-login' : 'login'));
    $token = htmlspecialchars($_SESSION['token']);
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
    <input type="hidden" name="token" value="$token"><input type="hidden" name="next" value="$nextSafe">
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
    if ($next === '' || !preg_match('#^[A-Za-z0-9_./?=&-]+$#', $next) || strpos($next, '..') !== false || strpos($next, '//') !== false) $next = 'index.html';
    return psl_script() . '/' . $next;
}

$path = psl_path();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

/* ---------- signing in and out ---------- */
if ($path === 'login' || $path === 'parent-login') {
    $which = $path === 'parent-login' ? 'parent' : 'family';
    $next = (string) ($_POST['next'] ?? $_GET['next'] ?? '');
    if ($which === 'parent' && !$family) { header('Location: ' . psl_script() . '/login'); exit; }
    if ($method !== 'POST') psl_login_page($which, '', $next);
    $wait = psl_locked($attemptsFile, $ip);
    if ($wait > 0) { http_response_code(429); psl_login_page($which, 'Too many wrong tries. Please wait ' . ceil($wait / 60) . ' minutes and try again.', $next); }
    if (!hash_equals($_SESSION['token'], (string) ($_POST['token'] ?? ''))) psl_login_page($which, 'Please try again.', $next);
    if (password_verify((string) ($_POST['passcode'] ?? ''), $passcodes[$which])) {
        psl_right($attemptsFile, $ip);
        session_regenerate_id(true);
        if ($which === 'family') $_SESSION['family'] = time(); else $_SESSION['parent'] = time();
        header('Location: ' . psl_next($next), true, 303);
        exit;
    }
    psl_wrong($attemptsFile, $ip);
    $wait = psl_locked($attemptsFile, $ip);
    http_response_code(401);
    psl_login_page($which, $wait > 0 ? 'Too many wrong tries. Please wait ' . ceil($wait / 60) . ' minutes and try again.' : 'That passcode is not right. Please try again.', $next);
}
if ($path === 'logout') {
    $_SESSION = [];
    session_destroy();
    header('Location: ' . psl_script() . '/login', true, 303);
    exit;
}
if ($path === 'parent-logout') {
    unset($_SESSION['parent']);
    header('Location: ' . psl_script() . '/quiz/index.html', true, 303);
    exit;
}

/* ---------- the records (used by js/store.js) ---------- */
if (strpos($path, 'api/') === 0) {
    if (!$family) psl_json(['error' => 'sign-in needed'], 401);
    require __DIR__ . '/api.php';
    psl_api(substr($path, 4), $method, $DATA, $PRIVATE, $parent);
}

/* ---------- the site's own files ---------- */
if ($path === '') { header('Location: ' . psl_script() . '/index.html', true, 302); exit; }
if (substr($path, -1) === '/') $path .= 'index.html';
if (!$family) {
    $wantsPage = substr($path, -5) === '.html';
    if (!$wantsPage) { http_response_code(401); header('Content-Type: text/plain; charset=utf-8'); exit('Please sign in.'); }
    $query = $_SERVER['QUERY_STRING'] ?? '';
    http_response_code(401);
    psl_login_page('family', '', $path . ($query !== '' ? '?' . $query : ''));
}
if (in_array($path, PSL_PARENT_PAGES, true) && !$parent) {
    if (substr($path, -5) !== '.html') { http_response_code(403); header('Content-Type: text/plain; charset=utf-8'); exit('For parents only.'); }
    $query = $_SERVER['QUERY_STRING'] ?? '';
    http_response_code(403);
    psl_login_page('parent', '', $path . ($query !== '' ? '?' . $query : ''));
}
$real = realpath($SITE . '/' . $path);
$root = realpath($SITE);
$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
if ($real === false || $root === false || strpos($real, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($real) || !isset(PSL_TYPES[$ext]) || basename($real)[0] === '.') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Page not found.');
}
header('Content-Type: ' . PSL_TYPES[$ext]);
header('Content-Length: ' . filesize($real));
// pages are always fetched fresh; styles and scripts carry ?v=N, so they can be kept
header('Cache-Control: ' . ($ext === 'html' ? 'no-cache, private' : 'private, max-age=604800'));
if ($method !== 'HEAD') readfile($real);
exit;
