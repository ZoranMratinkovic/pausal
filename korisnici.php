<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';

// Users: add another person, change your own password, remove someone else.

$me  = require_login();
$err = '';
$ok  = '';
$meErr  = '';                       // error shown inside the "Moj nalog" form
$meForm = ['name' => $me['name'], 'email' => $me['email']]; // values shown in the form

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
        } elseif ($act === 'me') {
            // My account: name, email and (optionally) password.
            $name  = trim((string)($_POST['name'] ?? ''));
            $email = strtolower(trim((string)($_POST['email'] ?? '')));
            $new   = (string)($_POST['new'] ?? '');
            $s = pdo()->prepare('SELECT pass FROM users WHERE id = ?');
            $s->execute([$me['id']]);
            $hash = (string)$s->fetchColumn();
            $old = (string)($_POST['old'] ?? '');
            $meForm = ['name' => $name, 'email' => $email]; // keep what was typed if something fails
            $sensitive = $email !== strtolower((string)$me['email']) || $new !== '';
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $meErr = 'Email nije ispravan (mora da izgleda kao ime@primer.rs).';
            } elseif ($new !== '' && strlen($new) < 8) {
                $meErr = 'Nova lozinka mora da ima najmanje 8 znakova.';
            } elseif ($new !== '' && $new !== (string)($_POST['new2'] ?? '')) {
                $meErr = 'Nova lozinka i ponovljena nova lozinka nisu iste.';
            } elseif ($sensitive && $old === '') {
                $meErr = 'Menjaš email ili lozinku — upiši i TRENUTNU lozinku (onu kojom si se sada prijavila).';
            } elseif ($sensitive && !password_verify($old, $hash)) {
                $meErr = 'Trenutna lozinka nije tačna. To je lozinka kojom si se sada prijavila.';
            } else {
                try {
                    pdo()->prepare('UPDATE users SET name = ?, email = ? WHERE id = ?')->execute([$name, $email, $me['id']]);
                    if ($new !== '') {
                        pdo()->prepare('UPDATE users SET pass = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $me['id']]);
                    }
                    $ok = 'Sačuvano.' . ($new !== '' ? ' Lozinka je promenjena.' : '');
                    $me = current_user() ?? $me;
                    $meForm = ['name' => $me['name'], 'email' => $me['email']];
                } catch (PDOException $e) {
                    $meErr = 'Taj email već koristi drugi korisnik.';
                }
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
  <h1>Moj nalog</h1>
  <p class="sub">Tvoje ime, email za prijavu i lozinka. Podatke firme (naziv, PIB, račun, logo) menjaš u aplikaciji, u kartici <a href="index.php#firma">Firma</a>.</p>
  <?php if ($err): ?><div class="err"><?= h($err) ?></div><?php endif; ?>
  <?php if ($ok): ?><div class="ok"><?= h($ok) ?></div><?php endif; ?>
  <form method="post" style="margin-bottom:30px" autocomplete="off" id="meForm">
    <?php if ($meErr): ?><div class="err" id="meErr"><b>Nije sačuvano:</b> <?= h($meErr) ?></div><?php endif; ?>
    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="act" value="me">
    <label>Ime i prezime<input name="name" value="<?= h($meForm['name']) ?>" autocomplete="off"></label>
    <label>Email (za prijavu)<input name="email" type="email" required value="<?= h($meForm['email']) ?>" autocomplete="off"></label>
    <fieldset style="border:1px solid var(--line);border-radius:10px;padding:14px 14px 4px;margin:4px 0 14px">
      <legend style="font-size:13px;font-weight:600;padding:0 6px">Lozinka</legend>
      <label>Nova lozinka (ostavi prazno ako je ne menjaš)<input name="new" type="password" minlength="8" autocomplete="new-password"></label>
      <label>Ponovi novu lozinku<input name="new2" type="password" minlength="8" autocomplete="new-password"></label>
      <label>Trenutna lozinka — ona kojom si se sada prijavila (treba samo kad menjaš email ili lozinku)<input name="old" type="password" autocomplete="new-password" placeholder="trenutna lozinka"></label>
    </fieldset>
    <button type="submit">Sačuvaj</button>
  </form>
  <?php if ($meErr): ?><script>document.getElementById('meErr').scrollIntoView({block:'center'})</script><?php endif; ?>

  <h1 style="font-size:1.1rem">Korisnici</h1>
  <p class="sub">Svi korisnici vide i menjaju iste podatke firme.</p>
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
  <form method="post" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="act" value="add">
    <label>Ime i prezime<input name="name" autocomplete="off"></label>
    <label>Email<input name="email" type="email" required autocomplete="off"></label>
    <label>Lozinka za tog korisnika (najmanje 8 znakova)<input name="password" type="password" required minlength="8" autocomplete="new-password"></label>
    <button type="submit">Dodaj</button>
  </form>
</div>
<?php page_foot();
