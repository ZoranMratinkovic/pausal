<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';

// Users: add another person, change your own password, remove someone else.

$me  = require_login();
$err = '';
$ok  = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!check_csrf((string)($_POST['csrf'] ?? ''))) {
        $err = 'Sesija je istekla. Pokušaj ponovo.';
    } else {
        $act = $_POST['act'] ?? '';
        if ($act === 'add') {
            $email = strtolower(trim((string)($_POST['email'] ?? '')));
            $pass  = (string)($_POST['password'] ?? '');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $err = 'Upiši ispravan email.';
            } elseif (strlen($pass) < 8) {
                $err = 'Lozinka mora da ima najmanje 8 znakova.';
            } else {
                try {
                    pdo()->prepare('INSERT INTO users (email, name, pass, created_at) VALUES (?, ?, ?, ?)')
                         ->execute([$email, trim((string)($_POST['name'] ?? '')), password_hash($pass, PASSWORD_DEFAULT), time()]);
                    $ok = 'Korisnik ' . $email . ' je dodat. Pošalji mu email i lozinku.';
                } catch (PDOException $e) {
                    $err = 'Korisnik sa tim emailom već postoji.';
                }
            }
        } elseif ($act === 'pass') {
            $s = pdo()->prepare('SELECT pass FROM users WHERE id = ?');
            $s->execute([$me['id']]);
            if (!password_verify((string)($_POST['old'] ?? ''), (string)$s->fetchColumn())) {
                $err = 'Trenutna lozinka nije tačna.';
            } elseif (strlen((string)($_POST['new'] ?? '')) < 8) {
                $err = 'Nova lozinka mora da ima najmanje 8 znakova.';
            } else {
                pdo()->prepare('UPDATE users SET pass = ? WHERE id = ?')->execute([password_hash((string)$_POST['new'], PASSWORD_DEFAULT), $me['id']]);
                $ok = 'Lozinka je promenjena.';
            }
        } elseif ($act === 'del') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id === (int)$me['id']) {
                $err = 'Ne možeš da obrišeš sebe.';
            } else {
                pdo()->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
                $ok = 'Korisnik je uklonjen.';
            }
        }
    }
}

$users = pdo()->query('SELECT id, email, name FROM users ORDER BY id')->fetchAll();
page_head('Korisnici');
?>
<div class="box wide">
  <p><a href="index.php">← Nazad u aplikaciju</a></p>
  <h1>Korisnici</h1>
  <p class="sub">Svi korisnici vide i menjaju iste podatke firme.</p>
  <?php if ($err): ?><div class="err"><?= h($err) ?></div><?php endif; ?>
  <?php if ($ok): ?><div class="ok"><?= h($ok) ?></div><?php endif; ?>
  <table>
    <tr><th>Ime</th><th>Email</th><th></th></tr>
    <?php foreach ($users as $u): ?>
      <tr>
        <td><?= h($u['name']) ?></td>
        <td><?= h($u['email']) ?></td>
        <td style="text-align:right">
          <?php if ((int)$u['id'] === (int)$me['id']): ?>ti<?php else: ?>
          <form method="post" style="margin:0" onsubmit="return confirm('Ukloniti korisnika <?= h($u['email']) ?>?')">
            <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="act" value="del"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
            <button class="ghost" type="submit">Ukloni</button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
  </table>

  <h1 style="font-size:1.1rem">Dodaj korisnika</h1>
  <form method="post" style="margin-bottom:26px">
    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="act" value="add">
    <label>Ime i prezime<input name="name"></label>
    <label>Email<input name="email" type="email" required></label>
    <label>Lozinka (najmanje 8 znakova)<input name="password" type="password" required minlength="8"></label>
    <button type="submit">Dodaj</button>
  </form>

  <h1 style="font-size:1.1rem">Promeni svoju lozinku</h1>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="act" value="pass">
    <label>Trenutna lozinka<input name="old" type="password" required></label>
    <label>Nova lozinka<input name="new" type="password" required minlength="8"></label>
    <button type="submit">Promeni lozinku</button>
  </form>
</div>
<?php page_foot();
