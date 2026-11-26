<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';

// JSON API used by the app (assets/shim.js). Every call needs a logged-in user;
// every POST also needs the session's CSRF token in the X-CSRF header.

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function out($x, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(string $code, string $msg, int $http = 400): void
{
    out(['code' => $code, 'message' => $msg], $http);
}

if (!installed()) {
    fail('unavailable', 'Aplikacija nije instalirana.', 503);
}
$user = current_user();
if (!$user) {
    fail('revoked', 'Nisi prijavljena.', 401);
}

$op     = $_GET['op'] ?? '';
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($isPost && !check_csrf($_SERVER['HTTP_X_CSRF'] ?? '')) {
    fail('revoked', 'Sesija je istekla. Osveži stranicu.', 403);
}

function body(): stdClass
{
    $in = json_decode((string)file_get_contents('php://input'));
    if (!($in instanceof stdClass)) {
        fail('invalid_argument', 'Neispravan zahtev.');
    }
    return $in;
}

function doc_path(): string
{
    $p = (string)($_GET['path'] ?? '');
    if (!valid_path($p, true)) {
        fail('invalid_argument', 'Neispravna putanja dokumenta.');
    }
    return $p;
}

try {
    switch ($op) {
        case 'get':
            out(['doc' => load_doc(doc_path())]);

        case 'list':
            $p = (string)($_GET['path'] ?? '');
            if (!valid_path($p, false)) {
                fail('invalid_argument', 'Neispravna putanja kolekcije.');
            }
            $s = pdo()->prepare('SELECT id, data FROM docs WHERE parent = ? ORDER BY id');
            $s->execute([$p]);
            $docs = [];
            foreach ($s as $r) {
                $docs[] = ['id' => $r['id'], 'data' => json_decode($r['data'])];
            }
            out(['docs' => $docs]);

        case 'set':
            if (!$isPost) fail('invalid_argument', 'Potreban je POST.');
            $p = doc_path();
            $data = body()->data ?? null;
            if (!($data instanceof stdClass)) fail('invalid_argument', 'Dokument mora biti objekat.');
            save_doc($p, $data);
            out(['ok' => true]);

        case 'update':
            if (!$isPost) fail('invalid_argument', 'Potreban je POST.');
            $p = doc_path();
            $data = body()->data ?? null;
            if (!($data instanceof stdClass)) fail('invalid_argument', 'Dokument mora biti objekat.');
            $cur = load_doc($p);
            if (!($cur instanceof stdClass)) fail('invalid_argument', 'Dokument ne postoji.');
            save_doc($p, merge_obj($cur, $data));
            out(['ok' => true]);

        case 'delete':
            if (!$isPost) fail('invalid_argument', 'Potreban je POST.');
            pdo()->prepare('DELETE FROM docs WHERE path = ?')->execute([doc_path()]);
            out(['ok' => true]);

        case 'upload':
            if (!$isPost) fail('invalid_argument', 'Potreban je POST.');
            $f = $_FILES['file'] ?? null;
            if (!$f || $f['error'] !== UPLOAD_ERR_OK) fail('invalid_argument', 'Fajl nije stigao. Proveri veličinu (najviše 20 MB).');
            if ($f['size'] > 20 * 1024 * 1024) fail('invalid_argument', 'Fajl je veći od 20 MB.');
            $allowed = [
                'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp',
                'image/svg+xml' => 'svg', 'application/pdf' => 'pdf', 'text/plain' => 'txt', 'text/csv' => 'csv',
            ];
            $mime = function_exists('finfo_open')
                ? (string)(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name'])
                : (string)$f['type'];
            if ($mime === 'text/plain' && preg_match('/\.csv$/i', $f['name'])) $mime = 'text/csv';
            $ext = strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'pdf', 'txt', 'csv'], true)) $mime = '';
            if (!isset($allowed[$mime])) fail('invalid_argument', 'Ova vrsta fajla nije dozvoljena (dozvoljeno: slike, PDF, CSV, TXT).');
            $id = bin2hex(random_bytes(12));
            $stored = $id . '.' . $allowed[$mime];
            if (!is_dir(__DIR__ . '/uploads')) mkdir(__DIR__ . '/uploads', 0750, true);
            if (!move_uploaded_file($f['tmp_name'], __DIR__ . '/uploads/' . $stored)) fail('unavailable', 'Fajl nije sačuvan na serveru.', 500);
            pdo()->prepare('INSERT INTO files (id, name, mime, size, stored, created_at) VALUES (?, ?, ?, ?, ?, ?)')
                 ->execute([$id, mb_substr(basename((string)$f['name']), 0, 255), $mime, (int)$f['size'], $stored, (int)(microtime(true) * 1000)]);
            out(['id' => $id, 'url' => 'api.php?op=file&id=' . $id, 'sizeBytes' => (int)$f['size'], 'contentType' => $mime]);

        case 'file':
            $id = preg_replace('/[^a-f0-9]/', '', (string)($_GET['id'] ?? ''));
            $s = pdo()->prepare('SELECT * FROM files WHERE id = ?');
            $s->execute([$id]);
            $r = $s->fetch();
            $fn = $r ? __DIR__ . '/uploads/' . $r['stored'] : '';
            if (!$r || !is_file($fn)) {
                http_response_code(404);
                header('Content-Type: text/plain; charset=utf-8');
                echo 'Fajl ne postoji.';
                exit;
            }
            header('Content-Type: ' . $r['mime']);
            header('Content-Length: ' . filesize($fn));
            header('Content-Disposition: inline; filename="' . str_replace('"', '', $r['name']) . '"');
            header('Cache-Control: private, max-age=86400');
            if ($r['mime'] === 'image/svg+xml') {
                header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:");
            }
            readfile($fn);
            exit;

        case 'delfile':
            if (!$isPost) fail('invalid_argument', 'Potreban je POST.');
            $id = preg_replace('/[^a-f0-9]/', '', (string)(body()->id ?? ''));
            $s = pdo()->prepare('SELECT stored FROM files WHERE id = ?');
            $s->execute([$id]);
            $stored = $s->fetchColumn();
            if ($stored) {
                @unlink(__DIR__ . '/uploads/' . $stored);
                pdo()->prepare('DELETE FROM files WHERE id = ?')->execute([$id]);
            }
            out(['ok' => true]);

        default:
            fail('invalid_argument', 'Nepoznata operacija.');
    }
} catch (InvalidArgumentException $e) {
    fail('invalid_argument', $e->getMessage());
} catch (Throwable $e) {
    error_log('pausal api: ' . $e->getMessage());
    fail('unavailable', 'Greška na serveru. Pokušaj ponovo.', 500);
}
