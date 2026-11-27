<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';

// One-time setup on a new server, all in the browser:
//   1) database details  → writes config.php (only while it is missing or does not work)
//   2) first account     → creates the tables and the user
//   3) optional data file (podaci-za-prenos.json, or data/seed.json) → imports invoices, clients, company data

if (installed()) {
    page_head('Instalacija');
    echo '<div class="box"><h1>Već je instalirano</h1><p class="sub">Aplikacija je spremna.</p><a href="login.php">Idi na prijavu →</a></div>';
    page_foot();
    exit;
}

$err = '';
$cfgText = '';   // shown when config.php cannot be written by PHP
$dbOk = true;
try {
    pdo();
} catch (Throwable $e) {
    $dbOk = false;
}

// Step 1: database details
if (!$dbOk && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['step'] ?? '') === 'db') {
    $host = trim((string)($_POST['host'] ?? 'localhost')) ?: 'localhost';
    $name = trim((string)($_POST['dbname'] ?? ''));
    $user = trim((string)($_POST['dbuser'] ?? ''));
    $pass = (string)($_POST['dbpass'] ?? '');
    if (!check_csrf((string)($_POST['csrf'] ?? ''))) {
        $err = 'Sesija je istekla. Pokušaj ponovo.';
    } elseif ($name === '' || $user === '') {
        $err = 'Upiši naziv baze i korisnika baze.';
    } else {
        $dsn = 'mysql:host=' . $host . ';dbname=' . $name . ';charset=utf8mb4';
        try {
            new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $cfg = "<?php\n// Podaci za bazu. Napravila ih je instalacija; ne stavljaj ovaj fajl na GitHub.\nreturn " . var_export(['dsn' => $dsn, 'user' => $user, 'pass' => $pass], true) . ";\n";
            if (@file_put_contents(__DIR__ . '/config.php', $cfg) !== false) {
                header('Location: install.php');
                exit;
            }
            $cfgText = $cfg;
            $err = 'Veza sa bazom radi, ali PHP ne može sam da napravi fajl config.php. Napravi ga ručno (u File Manager-u) sa sadržajem ispod, pa osveži ovu stranicu.';
        } catch (Throwable $e) {
            $err = 'Ne mogu da se povežem sa bazom. Proveri naziv baze, korisnika i lozinku. Poruka: ' . $e->getMessage();
        }
    }
}

if ($dbOk && !is_writable(__DIR__ . '/data')) {
    $err = 'Folder "data" mora da bude upisiv (dozvole 755 ili 775).';
}

// Step 2: account + data
if ($dbOk && $err === '' && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['step'] ?? '') === 'account') {
    $name  = trim((string)($_POST['name'] ?? ''));
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $pass  = (string)($_POST['password'] ?? '');
    $upload = $_FILES['seed'] ?? null;
    $seedJson = null;
    if ($upload && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
        $seedJson = json_decode((string)file_get_contents($upload['tmp_name']));
        if (!($seedJson instanceof stdClass) || !is_array($seedJson->docs ?? null)) {
            $err = 'Fajl sa podacima nije ispravan. Izaberi fajl podaci-za-prenos.json.';
        }
    } elseif ($upload && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $err = 'Fajl sa podacima nije otpremljen (možda je prevelik). Pokušaj ponovo.';
    }
    if ($err !== '') {
        // keep the message
    } elseif (!check_csrf((string)($_POST['csrf'] ?? ''))) {
        $err = 'Sesija je istekla. Pokušaj ponovo.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $err = 'Upiši ispravan email.';
    } elseif (strlen($pass) < 8) {
        $err = 'Lozinka mora da ima najmanje 8 znakova.';
    } elseif ($pass !== (string)($_POST['password2'] ?? '')) {
        $err = 'Lozinke se ne poklapaju.';
    } else {
        try {
            create_tables();
            pdo()->prepare('INSERT INTO users (email, name, pass, created_at) VALUES (?, ?, ?, ?)')
                 ->execute([$email, $name, password_hash($pass, PASSWORD_DEFAULT), time()]);
            $uid = (int)pdo()->lastInsertId() ?: (int)pdo()->query("SELECT id FROM users WHERE email = " . pdo()->quote($email))->fetchColumn();
            $imported = 0;
            $seed = __DIR__ . '/data/seed.json';
            if ($seedJson === null && is_file($seed)) {
                $seedJson = json_decode((string)file_get_contents($seed));
            }
            foreach (($seedJson->docs ?? []) as $d) {
                if (isset($d->path, $d->data) && valid_path((string)$d->path, true) && $d->data instanceof stdClass) {
                    save_doc((string)$d->path, $d->data);
                    $imported++;
                }
            }
            if ($imported > 0 && is_file($seed)) {
                @rename($seed, __DIR__ . '/data/seed.imported.json');
            }
            file_put_contents(__DIR__ . '/data/installed.lock', date('c'));
            session_regenerate_id(true);
            $_SESSION['uid'] = $uid;
            page_head('Instalacija');
            echo '<div class="box"><h1>Gotovo</h1><div class="ok">Aplikacija je instalirana' . ($imported ? ' i ubačeno je ' . $imported . ' zapisa (računi, kupci, dugovanja, podaci o firmi)' : '') . '.</div>'
               . '<p><a href="index.php">Otvori aplikaciju →</a></p></div>';
            page_foot();
            exit;
        } catch (Throwable $e) {
            $err = 'Instalacija nije uspela: ' . $e->getMessage();
        }
    }
}

page_head('Instalacija');
?>
<div class="box">
  <div class="brand">Moj paušal</div>
  <h1>Instalacija</h1>
  <?php if ($err): ?><div class="err"><?= h($err) ?></div><?php endif; ?>
  <?php if ($cfgText !== ''): ?>
    <pre style="white-space:pre-wrap;font-size:12px;background:#f3f5f8;padding:10px;border-radius:8px"><?= h($cfgText) ?></pre>
  <?php elseif (!$dbOk): ?>
  <p class="sub">Korak 1 od 2: podaci o bazi. Bazu i korisnika baze napravi na hostingu (cPanel → MySQL Databases) i dodeli korisniku sva prava na bazu.</p>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
    <input type="hidden" name="step" value="db">
    <label>Server baze<input name="host" value="<?= h($_POST['host'] ?? 'localhost') ?>"></label>
    <label>Naziv baze<input name="dbname" required value="<?= h($_POST['dbname'] ?? '') ?>"></label>
    <label>Korisnik baze<input name="dbuser" required value="<?= h($_POST['dbuser'] ?? '') ?>"></label>
    <label>Lozinka baze<input name="dbpass" type="password"></label>
    <button type="submit">Poveži bazu</button>
  </form>
  <?php else: ?>
  <p class="sub">Korak 2 od 2: tvoj nalog za prijavu. Ovo se radi samo jednom.</p>
  <form method="post" enctype="multipart/form-data">
    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
    <input type="hidden" name="step" value="account">
    <label>Ime i prezime<input name="name" required value="<?= h($_POST['name'] ?? '') ?>"></label>
    <label>Email (za prijavu)<input name="email" type="email" required value="<?= h($_POST['email'] ?? '') ?>"></label>
    <label>Lozinka (najmanje 8 znakova)<input name="password" type="password" required minlength="8"></label>
    <label>Ponovi lozinku<input name="password2" type="password" required minlength="8"></label>
    <label>Tvoji dosadašnji podaci (fajl podaci-za-prenos.json, nije obavezno)<input name="seed" type="file" accept=".json,application/json"></label>
    <button type="submit">Instaliraj</button>
  </form>
  <?php endif; ?>
</div>
<?php page_foot();
