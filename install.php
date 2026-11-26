<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';

// One-time setup: creates the tables, the first user and imports data/seed.json (existing invoices).

if (installed()) {
    page_head('Instalacija');
    echo '<div class="box"><h1>Već je instalirano</h1><p class="sub">Aplikacija je spremna.</p><a href="login.php">Idi na prijavu →</a></div>';
    page_foot();
    exit;
}

$err = '';
$dbOk = true;
try {
    pdo();
} catch (Throwable $e) {
    $dbOk = false;
    $err = 'Ne mogu da se povežem sa bazom. Proveri podatke u fajlu config.php (naziv baze, korisnik, lozinka). Poruka: ' . $e->getMessage();
}
if ($dbOk && !is_writable(__DIR__ . '/data')) {
    $err = 'Folder "data" mora da bude upisiv (dozvole 755 ili 775).';
}

if ($dbOk && $err === '' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $name  = trim((string)($_POST['name'] ?? ''));
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $pass  = (string)($_POST['password'] ?? '');
    if (!check_csrf((string)($_POST['csrf'] ?? ''))) {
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
            $imported = 0;
            $seed = __DIR__ . '/data/seed.json';
            if (is_file($seed)) {
                $j = json_decode((string)file_get_contents($seed));
                foreach (($j->docs ?? []) as $d) {
                    if (isset($d->path, $d->data) && valid_path((string)$d->path, true) && $d->data instanceof stdClass) {
                        save_doc((string)$d->path, $d->data);
                        $imported++;
                    }
                }
                if ($imported > 0) {
                    @rename($seed, __DIR__ . '/data/seed.imported.json');
                }
            }
            file_put_contents(__DIR__ . '/data/installed.lock', date('c'));
            session_regenerate_id(true);
            $_SESSION['uid'] = (int)pdo()->lastInsertId() ?: (int)pdo()->query("SELECT id FROM users WHERE email = " . pdo()->quote($email))->fetchColumn();
            page_head('Instalacija');
            echo '<div class="box"><h1>Gotovo</h1><div class="ok">Aplikacija je instalirana' . ($imported ? ' i ubačeno je ' . $imported . ' zapisa (računi, kupci, podaci o firmi)' : '') . '.</div>'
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
  <p class="sub">Napravi svoj nalog. Ovo se radi samo jednom.</p>
  <?php if ($err): ?><div class="err"><?= h($err) ?></div><?php endif; ?>
  <?php if ($dbOk): ?>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
    <label>Ime i prezime<input name="name" required value="<?= h($_POST['name'] ?? '') ?>"></label>
    <label>Email (za prijavu)<input name="email" type="email" required value="<?= h($_POST['email'] ?? '') ?>"></label>
    <label>Lozinka (najmanje 8 znakova)<input name="password" type="password" required minlength="8"></label>
    <label>Ponovi lozinku<input name="password2" type="password" required minlength="8"></label>
    <button type="submit">Instaliraj</button>
  </form>
  <?php endif; ?>
</div>
<?php page_foot();
