<?php
/*
 * The records API, used only by signed-in devices (see gate.php).
 *   GET  api/state                who is signed in, the server's clock, and the pupils' "cleared at" times
 *   GET  api/answers?p=<pupil>    every saved answer for one pupil
 *   POST api/answers              save answers: { "records": [ {id,p,t,q,lv,c,ok}, ... ] }
 *   GET  api/best                 every best score
 *   POST api/best                 save a best score: { p, topic, difficulty, score }
 *   POST api/clear                parent only: back up and empty one pupil's record: { p }
 * Each answer has its own id, so sending the same answer twice never saves it twice.
 * Nothing is reported as saved unless it was really written to the disk.
 */

const PSL_MAX_LINES = 30000;        // answers kept for one pupil (about 8 years at 10 a day)
const PSL_MAX_PER_DAY = 1500;       // new answers accepted for one pupil in 24 hours

function psl_body(): array {
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'psl' || !psl_same_site()) psl_json(['error' => 'bad request'], 400); // blocks other websites
    $raw = file_get_contents('php://input', false, null, 0, 300001);
    if ($raw === false || strlen($raw) > 300000) psl_json(['error' => 'too big'], 413);
    $body = json_decode($raw, true);
    if (!is_array($body)) psl_json(['error' => 'bad request'], 400);
    return $body;
}
function psl_pupil($p): string {
    if (!is_string($p) || !in_array($p, PSL_PUPILS, true)) psl_json(['error' => 'unknown pupil'], 400);
    return $p;
}
// is this a real quiz topic? (it must have a question file in the site)
function psl_topic(string $SITE, string $topic): bool {
    return (bool) preg_match('/\A[a-z]{3,20}\z/', $topic) && is_file($SITE . '/js/questions/' . $topic . '.js') && $topic !== 'index';
}
// keep only well-formed answers, with every field checked
function psl_clean_record($r, string $pupil, string $SITE): ?array {
    if (!is_array($r)) return null;
    $id = $r['id'] ?? null; $q = $r['q'] ?? null; $lv = $r['lv'] ?? null; $t = $r['t'] ?? null; $c = $r['c'] ?? null; $ok = $r['ok'] ?? null;
    if (($r['p'] ?? null) !== $pupil) return null;
    if (!is_string($id) || !preg_match('/\A[a-z]+\|[0-9]{10,16}\|[0-9]{1,12}\z/', $id) || strpos($id, $pupil . '|') !== 0) return null;
    if (!is_string($q) || !preg_match('/\A([a-z]{3,20})-[emhp](0[1-9]|[1-9][0-9])\z/', $q, $m) || !psl_topic($SITE, $m[1])) return null;
    if (!in_array($lv, ['easy', 'medium', 'hard'], true)) return null;
    if (!(is_int($t) || is_float($t))) return null;
    if (!is_string($c) || strlen($c) > 400 || preg_match('/[\x00-\x1f]/', $c)) return null;
    if (!is_bool($ok)) return null;
    // a device whose clock is badly wrong: use the server's time, so the answer is neither lost nor misdated
    $now = time() * 1000;
    if ($t > $now + 10 * 60 * 1000 || $t < $now - 120 * 86400 * 1000) $t = $now;
    return ['id' => $id, 'p' => $pupil, 't' => (int) $t, 'q' => $q, 'lv' => $lv, 'c' => $c, 'ok' => $ok, 'st' => $now];
}

function psl_api(string $route, string $method, string $DATA, string $PRIVATE, string $SITE, bool $parent, string $token): void {
    $clearedFile = $DATA . '/cleared.json';
    $bestFile = $DATA . '/best.json';

    if ($route === 'state' && $method === 'GET') {
        $cleared = psl_with_file($clearedFile, function ($d) { return null; });
        psl_json(['family' => true, 'parent' => $parent, 'pupils' => PSL_PUPILS, 'cleared' => is_array($cleared) ? $cleared : [], 'now' => (int) round(microtime(true) * 1000), 'token' => $token]);
    }

    if ($route === 'answers' && $method === 'GET') {
        $p = psl_pupil($_GET['p'] ?? null);
        $file = $DATA . '/' . $p . '.jsonl';
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        if (!is_file($file)) { echo '{"records":[]}'; exit; }
        $h = fopen($file, 'r');
        if (!$h) psl_json(['error' => 'cannot read the record'], 500);
        flock($h, LOCK_SH);
        // sent line by line, so a long record never has to fit in memory
        echo '{"records":[';
        $first = true;
        while (($line = fgets($h)) !== false) {
            $line = trim($line);
            if ($line === '' || $line[0] !== '{' || substr($line, -1) !== '}' || json_decode($line) === null) continue; // skip a damaged line
            echo ($first ? '' : ','), $line;
            $first = false;
        }
        echo ']}';
        flock($h, LOCK_UN); fclose($h);
        exit;
    }

    if ($route === 'answers' && $method === 'POST') {
        $body = psl_body();
        $list = $body['records'] ?? null;
        if (!is_array($list) || count($list) > 500) psl_json(['error' => 'bad request'], 400);
        $cleared = psl_with_file($clearedFile, function ($d) { return null; });
        $saved = []; $refused = []; $byPupil = [];
        foreach ($list as $r) {
            $p = is_array($r) ? ($r['p'] ?? null) : null;
            $clean = is_string($p) && in_array($p, PSL_PUPILS, true) ? psl_clean_record($r, $p, $SITE) : null;
            if ($clean === null) { if (is_array($r) && is_string($r['id'] ?? null)) $refused[] = substr($r['id'], 0, 60); continue; }
            // an answer from before the record was last cleared is accepted but not kept
            if ($clean['t'] <= ($cleared[$p] ?? 0)) { $saved[] = $clean['id']; continue; }
            $byPupil[$p][] = $clean;
        }
        $full = false;
        foreach ($byPupil as $p => $records) {
            $h = fopen($DATA . '/' . $p . '.jsonl', 'c+');
            if (!$h) psl_json(['error' => 'cannot save'], 500);
            flock($h, LOCK_EX);
            $have = []; $lines = 0; $today = 0; $dayAgo = (time() - 86400) * 1000; $lastChar = "\n";
            while (($line = fgets($h)) !== false) {
                $lines += 1; $lastChar = substr($line, -1);
                if (preg_match('/"id":"([a-z]+\|[0-9]+\|[0-9]+)"/', $line, $m)) $have[$m[1]] = true;
                if (preg_match('/"st":([0-9]+)/', $line, $m2) && (int) $m2[1] > $dayAgo) $today += 1;
            }
            fseek($h, 0, SEEK_END);
            $text = ''; $ids = [];
            foreach ($records as $r) {
                if (!empty($have[$r['id']])) { $saved[] = $r['id']; continue; }         // already there
                if ($lines + count($ids) >= PSL_MAX_LINES || $today + count($ids) >= PSL_MAX_PER_DAY) { $full = true; break; }
                $text .= json_encode($r) . "\n"; $ids[] = $r['id']; $have[$r['id']] = true;
            }
            if ($text !== '') {
                if ($lastChar !== "\n") $text = "\n" . $text;                           // never join on to a half-written line
                $start = ftell($h);
                $written = fwrite($h, $text);
                if ($written !== strlen($text) || !fflush($h)) {
                    ftruncate($h, $start);                                              // undo a partial write (for example a full disk)
                    flock($h, LOCK_UN); fclose($h);
                    psl_json(['error' => 'the server could not save (is the disk full?)', 'saved' => $saved], 507);
                }
                foreach ($ids as $id) $saved[] = $id;
            }
            flock($h, LOCK_UN); fclose($h);
        }
        psl_json(['saved' => $saved, 'refused' => $refused, 'full' => $full]);
    }

    if ($route === 'best' && $method === 'GET') {
        $best = psl_with_file($bestFile, function ($d) { return null; });
        psl_json(['best' => is_array($best) ? $best : new stdClass()]);
    }

    if ($route === 'best' && $method === 'POST') {
        $body = psl_body();
        $p = psl_pupil($body['p'] ?? null);
        $topic = $body['topic'] ?? null; $difficulty = $body['difficulty'] ?? null; $score = $body['score'] ?? null;
        if (!is_string($topic) || !psl_topic($SITE, $topic) || !in_array($difficulty, ['easy', 'medium', 'hard', 'mixed'], true) || !is_int($score) || $score < 0 || $score > 10) psl_json(['error' => 'bad request'], 400);
        $key = $p . '|' . $topic . '|' . $difficulty;
        $all = psl_with_file($bestFile, function ($d) use ($key, $score) {
            if (!isset($d[$key]) || $d[$key] < $score) { $d[$key] = $score; return $d; }
            return null;
        });
        if ($all === false || $all === null) psl_json(['error' => 'the server could not save'], 507);
        psl_json(['best' => $all]);
    }

    if ($route === 'clear' && $method === 'POST') {
        if (!$parent) psl_json(['error' => 'parent passcode needed'], 403);
        $body = psl_body();
        $p = psl_pupil($body['p'] ?? null);
        $file = $DATA . '/' . $p . '.jsonl';
        $h = fopen($file, 'c+');
        if (!$h) psl_json(['error' => 'cannot open the record'], 500);
        // everything happens while the record is locked, so no answer can arrive in between
        flock($h, LOCK_EX);
        $size = fstat($h)['size'];
        if ($size > 0) {
            $backup = $PRIVATE . '/backups/' . $p . '-' . date('Y-m-d-His') . '-' . bin2hex(random_bytes(3)) . '.jsonl';
            $out = fopen($backup, 'x');
            $copied = $out ? stream_copy_to_stream($h, $out) : false;
            if ($out) fclose($out);
            if ($copied !== $size) { if ($out) @unlink($backup); flock($h, LOCK_UN); fclose($h); psl_json(['error' => 'could not make a backup, so nothing was cleared'], 500); }
        }
        $now = (int) round(microtime(true) * 1000);
        $marked = psl_with_file($clearedFile, function ($d) use ($p, $now) { $d[$p] = $now; return $d; });
        if ($marked === false || $marked === null) { flock($h, LOCK_UN); fclose($h); psl_json(['error' => 'the server could not save, so nothing was cleared'], 507); }
        ftruncate($h, 0);
        flock($h, LOCK_UN); fclose($h);
        psl_with_file($bestFile, function ($d) use ($p) {
            foreach (array_keys($d) as $k) if (strpos($k, $p . '|') === 0) unset($d[$k]);
            return $d;
        });
        psl_json(['cleared' => $now]);
    }

    psl_json(['error' => 'not found'], 404);
}
