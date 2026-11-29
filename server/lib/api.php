<?php
/*
 * The records API, used only by signed-in devices (see gate.php).
 *   GET  api/state                who is signed in, and the pupils' "cleared at" times
 *   GET  api/answers?p=<pupil>    every saved answer for one pupil
 *   POST api/answers              save answers: { "records": [ {id,p,t,q,lv,c,ok}, ... ] }
 *   GET  api/best                 every best score
 *   POST api/best                 save a best score: { p, topic, difficulty, score }
 *   POST api/clear                parent only: back up and empty one pupil's record: { p }
 * Each answer has its own id, so sending the same answer twice never saves it twice.
 */

function psl_body(): array {
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'psl') psl_json(['error' => 'bad request'], 400); // blocks forms on other websites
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
// keep only well-formed answers, with every field checked
function psl_clean_record($r, string $pupil): ?array {
    if (!is_array($r)) return null;
    $id = $r['id'] ?? null; $q = $r['q'] ?? null; $lv = $r['lv'] ?? null; $t = $r['t'] ?? null; $c = $r['c'] ?? null; $ok = $r['ok'] ?? null;
    if (($r['p'] ?? null) !== $pupil) return null;
    if (!is_string($id) || !preg_match('/^[a-z]+\|[0-9]{10,16}\|[0-9]{1,12}$/', $id) || strpos($id, $pupil . '|') !== 0) return null;
    if (!is_string($q) || !preg_match('/^[a-z]{3,20}-[emhp][0-9]{2}$/', $q)) return null;
    if (!in_array($lv, ['easy', 'medium', 'hard'], true)) return null;
    if (!(is_int($t) || is_float($t)) || $t < 1600000000000 || $t > (time() + 86400) * 1000) return null;
    if (!is_string($c) || strlen($c) > 400) return null;
    if (!is_bool($ok)) return null;
    return ['id' => $id, 'p' => $pupil, 't' => (int) $t, 'q' => $q, 'lv' => $lv, 'c' => $c, 'ok' => $ok];
}
function psl_read_answers(string $file): array {
    $out = [];
    if (!is_file($file)) return $out;
    $h = fopen($file, 'r');
    if (!$h) return $out;
    flock($h, LOCK_SH);
    while (($line = fgets($h)) !== false) {
        $r = json_decode($line, true);
        if (is_array($r) && isset($r['id'])) $out[] = $r;
    }
    flock($h, LOCK_UN); fclose($h);
    return $out;
}

function psl_api(string $route, string $method, string $DATA, string $PRIVATE, bool $parent): void {
    $clearedFile = $DATA . '/cleared.json';
    $bestFile = $DATA . '/best.json';

    if ($route === 'state' && $method === 'GET') {
        psl_json(['family' => true, 'parent' => $parent, 'pupils' => PSL_PUPILS, 'cleared' => psl_with_file($clearedFile, function ($d) { return null; }), 'now' => time() * 1000]);
    }

    if ($route === 'answers' && $method === 'GET') {
        $p = psl_pupil($_GET['p'] ?? null);
        psl_json(['records' => psl_read_answers($DATA . '/' . $p . '.jsonl')]);
    }

    if ($route === 'answers' && $method === 'POST') {
        $body = psl_body();
        $list = $body['records'] ?? null;
        if (!is_array($list) || count($list) > 500) psl_json(['error' => 'bad request'], 400);
        $cleared = psl_with_file($clearedFile, function ($d) { return null; });
        $saved = []; $byPupil = [];
        foreach ($list as $r) {
            $p = is_array($r) ? ($r['p'] ?? null) : null;
            if (!is_string($p) || !in_array($p, PSL_PUPILS, true)) continue;
            $clean = psl_clean_record($r, $p);
            if ($clean === null) continue;
            // an answer from before the record was last cleared is accepted but not kept
            if ($clean['t'] <= ($cleared[$p] ?? 0)) { $saved[] = $clean['id']; continue; }
            $byPupil[$p][] = $clean;
        }
        foreach ($byPupil as $p => $records) {
            $h = fopen($DATA . '/' . $p . '.jsonl', 'c+');
            if (!$h) psl_json(['error' => 'cannot save'], 500);
            flock($h, LOCK_EX);
            $have = [];
            while (($line = fgets($h)) !== false) { $old = json_decode($line, true); if (is_array($old) && isset($old['id'])) $have[$old['id']] = true; }
            fseek($h, 0, SEEK_END);
            foreach ($records as $r) {
                if (empty($have[$r['id']])) { fwrite($h, json_encode($r) . "\n"); $have[$r['id']] = true; }
                $saved[] = $r['id'];
            }
            fflush($h); flock($h, LOCK_UN); fclose($h);
        }
        psl_json(['saved' => $saved]);
    }

    if ($route === 'best' && $method === 'GET') {
        psl_json(['best' => psl_with_file($bestFile, function ($d) { return null; })]);
    }

    if ($route === 'best' && $method === 'POST') {
        $body = psl_body();
        $p = psl_pupil($body['p'] ?? null);
        $topic = $body['topic'] ?? null; $difficulty = $body['difficulty'] ?? null; $score = $body['score'] ?? null;
        if (!is_string($topic) || !preg_match('/^[a-z]{3,20}$/', $topic) || !in_array($difficulty, ['easy', 'medium', 'hard', 'mixed'], true) || !is_int($score) || $score < 0 || $score > 10) psl_json(['error' => 'bad request'], 400);
        $key = $p . '|' . $topic . '|' . $difficulty;
        $all = psl_with_file($bestFile, function ($d) use ($key, $score) {
            if (!isset($d[$key]) || $d[$key] < $score) { $d[$key] = $score; return $d; }
            return null;
        });
        psl_json(['best' => $all]);
    }

    if ($route === 'clear' && $method === 'POST') {
        if (!$parent) psl_json(['error' => 'parent passcode needed'], 403);
        $body = psl_body();
        $p = psl_pupil($body['p'] ?? null);
        $file = $DATA . '/' . $p . '.jsonl';
        if (is_file($file) && filesize($file) > 0) {
            // keep a dated copy before emptying the record
            if (!@copy($file, $PRIVATE . '/backups/' . $p . '-' . date('Y-m-d-His') . '.jsonl')) psl_json(['error' => 'could not make a backup, so nothing was cleared'], 500);
        }
        $h = fopen($file, 'c+');
        if ($h) { flock($h, LOCK_EX); ftruncate($h, 0); flock($h, LOCK_UN); fclose($h); }
        $now = time() * 1000;
        psl_with_file($clearedFile, function ($d) use ($p, $now) { $d[$p] = $now; return $d; });
        psl_with_file($bestFile, function ($d) use ($p) {
            foreach (array_keys($d) as $k) if (strpos($k, $p . '|') === 0) unset($d[$k]);
            return $d;
        });
        psl_json(['cleared' => $now]);
    }

    psl_json(['error' => 'not found'], 404);
}
