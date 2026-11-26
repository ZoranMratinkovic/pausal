<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';

if (!installed()) {
    header('Location: install.php');
    exit;
}
if (current_user()) {
    header('Location: index.php');
    exit;
}

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!check_csrf((string)($_POST['csrf'] ?? ''))) {
        $err = 'Sesija je istekla. Pokušaj ponovo.';
    } else {
        $s = pdo()->prepare('SELECT * FROM users WHERE email = ?');
        $s->execute([strtolower(trim((string)($_POST['email'] ?? '')))]);
        $u = $s->fetch();
        if ($u && password_verify((string)($_POST['password'] ?? ''), $u['pass'])) {
            session_regenerate_id(true);
            $_SESSION['uid'] = (int)$u['id'];
            $_SESSION['csrf'] = bin2hex(random_bytes(16));
            header('Location: index.php');
            exit;
        }
        usleep(800000); // slow down password guessing
        $err = 'Pogrešan email ili lozinka.';
    }
}

page_head('Prijava');
?>
<div class="box">
  <div class="brand">Moj paušal</div>
  <h1>Prijava</h1>
  <p class="sub">Uloguj se svojim emailom i lozinkom.</p>
  <?php if ($err): ?><div class="err"><?= h($err) ?></div><?php endif; ?>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
    <label>Email<input name="email" type="email" required autofocus value="<?= h($_POST['email'] ?? '') ?>"></label>
    <label>Lozinka<input name="password" type="password" required></label>
    <button type="submit">Prijavi se</button>
  </form>
</div>
<?php page_foot();
