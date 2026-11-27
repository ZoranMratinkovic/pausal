<?php
declare(strict_types=1);

// Shared helpers: database, session, login, CSRF and the document store.

session_name('pausal');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'httponly' => true,
    'samesite' => 'Lax',
    'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);
session_start();

function cfg(): array
{
    static $c = null;
    if ($c === null) {
        // On a fresh server there is no config.php yet: install.php asks for the database and writes it.
        $c = is_file(__DIR__ . '/config.php') ? require __DIR__ . '/config.php' : ['dsn' => '', 'user' => '', 'pass' => ''];
    }
    return $c;
}

function pdo(): PDO
{
    static $p = null;
    if ($p === null) {
        $c = cfg();
        $p = new PDO($c['dsn'], $c['user'] ?? null, $c['pass'] ?? null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        if (is_sqlite()) {
            $p->exec('PRAGMA journal_mode=WAL');
        }
    }
    return $p;
}

function is_sqlite(): bool
{
    return strpos(cfg()['dsn'], 'sqlite:') === 0;
}

function installed(): bool
{
    return is_file(__DIR__ . '/data/installed.lock');
}

function h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function csrf(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function check_csrf(string $t): bool
{
    return $t !== '' && hash_equals(csrf(), $t);
}

function current_user(): ?array
{
    if (empty($_SESSION['uid'])) {
        return null;
    }
    $s = pdo()->prepare('SELECT id, email, name FROM users WHERE id = ?');
    $s->execute([$_SESSION['uid']]);
    $u = $s->fetch();
    return $u ?: null;
}

function require_login(): array
{
    if (!installed()) {
        header('Location: install.php');
        exit;
    }
    $u = current_user();
    if (!$u) {
        header('Location: login.php');
        exit;
    }
    return $u;
}

/* ---------- document store ----------
   The app keeps JSON documents at slash-separated paths, e.g. "biz/main" (a document)
   and "biz/main/invoices/kpo-001" (a document in the collection "biz/main/invoices"). */

const SEG = '[A-Za-z0-9_\-.~:@+]{1,200}';

function valid_path(string $p, bool $doc): bool
{
    if (strlen($p) > 1000 || !preg_match('#^' . SEG . '(/' . SEG . ')*$#', $p)) {
        return false;
    }
    foreach (explode('/', $p) as $s) {
        if ($s === '.' || $s === '..') {
            return false;
        }
    }
    $n = count(explode('/', $p));
    return $doc ? $n % 2 === 0 : $n % 2 === 1;
}

function parent_of(string $p): string
{
    return substr($p, 0, (int)strrpos($p, '/'));
}

function load_doc(string $p)
{
    $s = pdo()->prepare('SELECT data FROM docs WHERE path = ?');
    $s->execute([$p]);
    $r = $s->fetchColumn();
    return $r === false ? null : json_decode($r);
}

function save_doc(string $p, $data): void
{
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false || strlen($json) > 1024 * 1024) {
        throw new InvalidArgumentException('Dokument je prevelik ili neispravan.');
    }
    $db = pdo();
    $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM docs WHERE path = ?')->execute([$p]);
        $db->prepare('INSERT INTO docs (path, parent, id, data, updated_at) VALUES (?, ?, ?, ?, ?)')
           ->execute([$p, parent_of($p), substr($p, (int)strrpos($p, '/') + 1), $json, (int)(microtime(true) * 1000)]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

// Merge like the app expects: nested objects merge, anything else (arrays included) is replaced.
function merge_obj(stdClass $a, stdClass $b): stdClass
{
    foreach (get_object_vars($b) as $k => $v) {
        if ($v instanceof stdClass && isset($a->$k) && $a->$k instanceof stdClass) {
            $a->$k = merge_obj($a->$k, $v);
        } else {
            $a->$k = $v;
        }
    }
    return $a;
}

function create_tables(): void
{
    $db = pdo();
    if (is_sqlite()) {
        $db->exec('CREATE TABLE IF NOT EXISTS docs (path VARCHAR(400) NOT NULL PRIMARY KEY, parent VARCHAR(400) NOT NULL, id VARCHAR(200) NOT NULL, data TEXT NOT NULL, updated_at BIGINT NOT NULL)');
        $db->exec('CREATE INDEX IF NOT EXISTS docs_parent ON docs(parent)');
        $db->exec('CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY AUTOINCREMENT, email VARCHAR(190) NOT NULL UNIQUE, name VARCHAR(190) NOT NULL DEFAULT \'\', pass VARCHAR(255) NOT NULL, created_at BIGINT NOT NULL)');
        $db->exec('CREATE TABLE IF NOT EXISTS files (id VARCHAR(40) NOT NULL PRIMARY KEY, name VARCHAR(255) NOT NULL, mime VARCHAR(100) NOT NULL, size INTEGER NOT NULL, stored VARCHAR(255) NOT NULL, created_at BIGINT NOT NULL)');
    } else {
        $t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $db->exec('CREATE TABLE IF NOT EXISTS docs (path VARCHAR(400) NOT NULL PRIMARY KEY, parent VARCHAR(400) NOT NULL, id VARCHAR(200) NOT NULL, data MEDIUMTEXT NOT NULL, updated_at BIGINT NOT NULL, KEY docs_parent (parent))' . $t);
        $db->exec('CREATE TABLE IF NOT EXISTS users (id INT AUTO_INCREMENT PRIMARY KEY, email VARCHAR(190) NOT NULL UNIQUE, name VARCHAR(190) NOT NULL DEFAULT \'\', pass VARCHAR(255) NOT NULL, created_at BIGINT NOT NULL)' . $t);
        $db->exec('CREATE TABLE IF NOT EXISTS files (id VARCHAR(40) NOT NULL PRIMARY KEY, name VARCHAR(255) NOT NULL, mime VARCHAR(100) NOT NULL, size INT NOT NULL, stored VARCHAR(255) NOT NULL, created_at BIGINT NOT NULL)' . $t);
    }
}

/* ---------- simple pages (login, install, users) ---------- */

function page_head(string $title): void
{
    echo '<!doctype html><html lang="sr"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<title>' . h($title) . ' · Moj paušal</title>'
       . '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Onest:wght@400;500;600;700&display=swap">'
       . '<style>
:root{--bg:#f3f5f8;--surface:#fff;--line:#d9dee7;--fg:#18202e;--muted:#5c6779;--accent:#2346a0;--accent-fg:#fff;--bad:#b3261e;--bad-soft:#f9dedb;--ok:#1d7a4c;--ok-soft:#dcf1e5}
@media (prefers-color-scheme:dark){:root{--bg:#10141c;--surface:#171d28;--line:#2c3545;--fg:#e6eaf1;--muted:#97a2b5;--accent:#7f9bf0;--accent-fg:#0d1530;--bad:#f08a80;--bad-soft:#3d1c1a;--ok:#5fc892;--ok-soft:#173528;color-scheme:dark}}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--fg);font:15px/1.5 "Onest",system-ui,sans-serif;padding:40px 16px}
.box{max-width:440px;margin:0 auto;background:var(--surface);border:1px solid var(--line);border-radius:12px;padding:24px}
.box.wide{max-width:720px}
h1{font-size:1.4rem;margin:0 0 6px}p.sub{color:var(--muted);margin:0 0 18px}
label{display:flex;flex-direction:column;gap:5px;font-size:13px;color:var(--muted);font-weight:500;margin-bottom:12px}
input{font:inherit;color:var(--fg);background:var(--surface);border:1px solid var(--line);border-radius:8px;padding:9px 11px}
button{font:inherit;font-weight:600;border-radius:8px;padding:9px 16px;border:1px solid var(--accent);background:var(--accent);color:var(--accent-fg);cursor:pointer}
button.ghost{background:transparent;color:var(--bad);border-color:var(--line);padding:5px 10px;font-size:13px}
.err{background:var(--bad-soft);color:var(--bad);padding:10px 12px;border-radius:8px;margin-bottom:14px}
.ok{background:var(--ok-soft);color:var(--ok);padding:10px 12px;border-radius:8px;margin-bottom:14px}
table{width:100%;border-collapse:collapse;margin:8px 0 22px}td,th{padding:8px 6px;border-bottom:1px solid var(--line);text-align:left}
a{color:var(--accent)}.brand{text-align:center;font-weight:700;margin-bottom:18px;color:var(--accent)}
</style></head><body>';
}

function page_foot(): void
{
    // "Eye" button on every password field: click to show / hide what you typed.
    echo '<style>
.pw{position:relative;display:block}.pw input{width:100%;padding-right:44px}
.pw-eye{position:absolute;right:4px;top:50%;transform:translateY(-50%);background:transparent;border:0;padding:6px 8px;color:var(--muted);cursor:pointer;line-height:0;border-radius:6px}
.pw-eye:hover{color:var(--fg)}.pw-eye:focus-visible{outline:2px solid var(--accent)}
</style>
<script>
(function(){
  var open=\'<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/><circle cx="12" cy="12" r="3"/></svg>\';
  var shut=\'<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 19c-7 0-11-7-11-7a18.45 18.45 0 0 1 5.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 7 11 7a18.5 18.5 0 0 1-2.16 3.19"/><path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>\';
  document.querySelectorAll(\'input[type="password"]\').forEach(function(inp){
    var wrap=document.createElement("span");wrap.className="pw";
    inp.parentNode.insertBefore(wrap,inp);wrap.appendChild(inp);
    var b=document.createElement("button");b.type="button";b.className="pw-eye";
    b.innerHTML=open;b.title="Prikaži lozinku";b.setAttribute("aria-label","Prikaži lozinku");
    b.addEventListener("click",function(){
      var show=inp.type==="password";inp.type=show?"text":"password";
      b.innerHTML=show?shut:open;var t=show?"Sakrij lozinku":"Prikaži lozinku";b.title=t;b.setAttribute("aria-label",t);
      inp.focus();
    });
    wrap.appendChild(b);
  });
})();
</script>';
    echo '</body></html>';
}
