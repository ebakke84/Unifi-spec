<?php
require __DIR__ . '/lib.php';

$db = db();
$me = current_user();
$a = $_POST['a'] ?? '';

// ---------- Innlogging ----------
if ($a === 'login') {
    csrf_check();
    $user = trim((string)($_POST['user'] ?? ''));
    $pw = (string)($_POST['pw'] ?? '');
    if (login_blocked($user)) { flash('For mange feilede forsøk. Prøv igjen om 15 minutter.', 'err'); redirect('admin.php'); }
    $u = preg_match(USERNAME_RE, $user) ? user_find($user) : null;
    // Samme tidsbruk om brukeren finnes eller ikke
    $hash = $u['hash'] ?? password_hash('ingen-bruker', PASSWORD_DEFAULT);
    if (password_verify($pw, $hash) && $u) {
        login_reset($user);
        if (password_needs_rehash($u['hash'], PASSWORD_DEFAULT)) user_set_password($u['username'], $pw);
        db()->prepare('UPDATE users SET last_login = ? WHERE id = ?')->execute([time(), $u['id']]);
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)$u['id']; $_SESSION['uname'] = $u['username'];
        redirect('admin.php');
    }
    login_failed($user); usleep(800000);
    flash('Feil brukernavn eller passord.', 'err'); redirect('admin.php');
}
if ($a === 'logout') { csrf_check(); $_SESSION = []; session_destroy(); session_start(); redirect('admin.php'); }

if (!$me) {
    page_head('Admin', 'admin', 'Innlogging'); ?>
    <div class="card narrow">
      <?php if (!user_count()): ?>
        <h1>Admin er ikke satt opp</h1>
        <p>Lag en administrator fra kommandolinjen på serveren:</p>
        <pre><code>sudo ./install.sh --add-admin admin</code></pre>
      <?php else: ?>
        <h1>Logg inn</h1>
        <form method="post" class="login"><?= csrf_field() ?><input type="hidden" name="a" value="login">
          <label>Brukernavn<input name="user" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus></label>
          <label>Passord<input type="password" name="pw" autocomplete="current-password" required></label>
          <button class="btn primary">Logg inn</button>
        </form>
      <?php endif; ?>
    </div>
    <?php page_foot(); exit;
}

// ---------- Handlinger (krever innlogging) ----------
if ($a !== '') {
    csrf_check();
    $back = $_POST['back'] ?? 'admin.php';
    if (!preg_match('/^admin\.php(\?[\w=&%-]*)?$/', $back)) $back = 'admin.php';
    $id = (int)($_POST['id'] ?? 0);
    try {
        switch ($a) {
            case 'product_save':
                $int_or_null = fn($v) => ($v = num_or_null($v)) === null ? null : max(0, (int)$v);
                $f = [trim($_POST['sku'] ?? ''), trim($_POST['name'] ?? ''), trim($_POST['category'] ?? '') ?: 'Annet',
                      trim($_POST['description'] ?? ''), num_or_null($_POST['price'] ?? ''), isset($_POST['active']) ? 1 : 0, (int)($_POST['sort'] ?? 100),
                      num_or_null($_POST['poe_budget'] ?? ''), $int_or_null($_POST['poe_ports'] ?? ''), $int_or_null($_POST['poe_pp_ports'] ?? ''),
                      num_or_null($_POST['poe_draw'] ?? ''), isset($_POST['poe_pp']) ? 1 : 0];
                if ($f[0] === '' || $f[1] === '') throw new RuntimeException('SKU og navn må fylles ut.');
                if ($id) { $db->prepare('UPDATE products SET sku=?,name=?,category=?,description=?,price=?,active=?,sort=?,poe_budget=?,poe_ports=?,poe_pp_ports=?,poe_draw=?,poe_pp=? WHERE id=?')->execute([...$f, $id]); flash('Produkt oppdatert.'); }
                else { $db->prepare('INSERT INTO products(sku,name,category,description,price,active,sort,poe_budget,poe_ports,poe_pp_ports,poe_draw,poe_pp) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)')->execute($f); flash('Produkt lagt til.'); }
                $back = 'admin.php?p=products';
                break;
            case 'product_delete':
                $db->prepare('DELETE FROM products WHERE id=?')->execute([$id]); flash('Produkt slettet (og regler som brukte det).');
                break;
            case 'criterion_save':
                $type = ($_POST['type'] ?? '') === 'number' ? 'number' : 'choice';
                $f = [trim($_POST['title'] ?? ''), trim($_POST['help'] ?? ''), trim($_POST['unit'] ?? ''), isset($_POST['active']) ? 1 : 0, (int)($_POST['sort'] ?? 100)];
                if ($f[0] === '') throw new RuntimeException('Spørsmålet må ha en tekst.');
                if ($id) {
                    $db->prepare('UPDATE criteria SET title=?,help=?,unit=?,active=?,sort=? WHERE id=?')->execute([...$f, $id]);
                    flash('Kriterium oppdatert.');
                } else {
                    $db->prepare('INSERT INTO criteria(title,help,unit,active,sort,type) VALUES(?,?,?,?,?,?)')->execute([...$f, $type]);
                    $id = (int)$db->lastInsertId();
                    if ($type === 'choice' && ($_POST['preset'] ?? '') === 'yesno') {
                        $db->prepare('INSERT INTO options(criterion_id,label,sort) VALUES(?,?,1),(?,?,2)')->execute([$id, 'Ja', $id, 'Nei']);
                    }
                    flash('Kriterium opprettet. Legg til svaralternativ og regler under.');
                }
                $back = 'admin.php?p=criterion&id=' . $id;
                break;
            case 'criterion_delete':
                $db->prepare('DELETE FROM criteria WHERE id=?')->execute([$id]); flash('Kriterium slettet.'); $back = 'admin.php?p=criteria';
                break;
            case 'option_add':
                $label = trim($_POST['label'] ?? '');
                if ($label === '') throw new RuntimeException('Svaralternativet må ha en tekst.');
                $db->prepare('INSERT INTO options(criterion_id,label,sort) VALUES(?,?,?)')->execute([(int)$_POST['criterion_id'], $label, (int)($_POST['sort'] ?? 100)]);
                flash('Svaralternativ lagt til.');
                break;
            case 'option_save':
                $db->prepare('UPDATE options SET label=?, sort=? WHERE id=?')->execute([trim($_POST['label'] ?? ''), (int)($_POST['sort'] ?? 100), $id]);
                flash('Svaralternativ oppdatert.');
                break;
            case 'option_delete':
                $db->prepare('DELETE FROM options WHERE id=?')->execute([$id]); flash('Svaralternativ slettet.');
                break;
            case 'rule_add':
                $cid = (int)$_POST['criterion_id'];
                $pid = (int)($_POST['product_id'] ?? 0);
                if (!$pid) throw new RuntimeException('Velg et produkt.');
                $opt = (int)($_POST['option_id'] ?? 0) ?: null;
                $type = $db->query('SELECT type FROM criteria WHERE id=' . $cid)->fetchColumn();
                if ($type === 'choice' && !$opt) throw new RuntimeException('Velg hvilket svar regelen gjelder for.');
                $db->prepare('INSERT INTO rules(criterion_id,option_id,min_val,max_val,per_val,cond_option_id,product_id,qty) VALUES(?,?,?,?,?,?,?,?)')
                   ->execute([$cid, $opt, num_or_null($_POST['min_val'] ?? ''), num_or_null($_POST['max_val'] ?? ''), num_or_null($_POST['per_val'] ?? ''),
                              (int)($_POST['cond_option_id'] ?? 0) ?: null, $pid, max(1, (int)($_POST['qty'] ?? 1))]);
                flash('Regel lagt til.');
                break;
            case 'rule_delete':
                $db->prepare('DELETE FROM rules WHERE id=?')->execute([$id]); flash('Regel slettet.');
                break;
            case 'settings_save':
                set_setting('site_title', trim($_POST['site_title'] ?? '') ?: 'UniFi Spec');
                set_setting('currency', trim($_POST['currency'] ?? '') ?: 'kr');
                flash('Innstillinger lagret.'); $back = 'admin.php?p=settings';
                break;
            case 'password_change':
                $pw = (string)($_POST['pw'] ?? '');
                if (!password_verify((string)($_POST['old'] ?? ''), $me['hash'])) throw new RuntimeException('Nåværende passord er feil.');
                if (strlen($pw) < PASSWORD_MIN || $pw !== ($_POST['pw2'] ?? '')) throw new RuntimeException('Nytt passord må være minst ' . PASSWORD_MIN . ' tegn og like i begge feltene.');
                user_set_password($me['username'], $pw);
                session_regenerate_id(true);
                flash('Passord endret.'); $back = 'admin.php?p=settings';
                break;
            case 'reset_defaults':
                if (($_POST['confirm_text'] ?? '') !== 'TILBAKESTILL') throw new RuntimeException('Skriv TILBAKESTILL for å bekrefte.');
                reset_to_defaults();
                flash('Produkter, kriterier og regler er tilbakestilt til standardoppsettet.'); $back = 'admin.php?p=products';
                break;
            case 'export':
                header('Content-Type: application/json');
                header('Content-Disposition: attachment; filename="unifispec-backup-' . date('Ymd') . '.json"');
                $out = [];
                foreach (['products', 'criteria', 'options', 'rules'] as $t) $out[$t] = $db->query("SELECT * FROM $t")->fetchAll();
                echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE); exit;
        }
    } catch (Throwable $e) {
        flash($e instanceof RuntimeException ? $e->getMessage() : 'Feil: ' . $e->getMessage(), 'err');
    }
    redirect($back);
}

// ---------- Visning ----------
$p = $_GET['p'] ?? 'products';
$products = $db->query('SELECT * FROM products ORDER BY sort, category, name')->fetchAll();
$categories = array_values(array_unique(array_merge(['Ruter', 'Switch', 'Trådløst', 'Tilbehør', 'Lisens'], array_column($products, 'category'))));

page_head('Admin', 'admin', 'Produkter, kriterier og regler'); ?>
<div class="adminbar">
  <nav class="seg">
    <a href="?p=products" class="<?= $p === 'products' ? 'on' : '' ?>">Produkter</a>
    <a href="?p=criteria" class="<?= in_array($p, ['criteria', 'criterion']) ? 'on' : '' ?>">Kriterier &amp; regler</a>
    <a href="?p=settings" class="<?= $p === 'settings' ? 'on' : '' ?>">Innstillinger</a>
  </nav>
  <form method="post" class="who"><span class="muted small">Innlogget som <strong><?= h($me['username']) ?></strong></span><?= csrf_field() ?><input type="hidden" name="a" value="logout"><button class="btn small">Logg ut</button></form>
</div>

<?php if ($p === 'products'):
    $edit = null;
    if (!empty($_GET['edit'])) foreach ($products as $x) if ((int)$x['id'] === (int)$_GET['edit']) $edit = $x;
?>
<div class="card">
  <h2><?= $edit ? 'Rediger produkt' : 'Legg til produkt' ?></h2>
  <form method="post" class="grid">
    <?= csrf_field() ?><input type="hidden" name="a" value="product_save"><input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
    <label>SKU / varenummer<input name="sku" required value="<?= h($edit['sku'] ?? '') ?>" placeholder="USW-Pro-Max-24-PoE"></label>
    <label>Navn<input name="name" required value="<?= h($edit['name'] ?? '') ?>" placeholder="Switch Pro Max 24 PoE"></label>
    <label>Kategori<input name="category" list="cats" value="<?= h($edit['category'] ?? '') ?>" placeholder="Switch">
      <datalist id="cats"><?php foreach ($categories as $c): ?><option value="<?= h($c) ?>"><?php endforeach; ?></datalist></label>
    <label>Veil. pris <span class="muted">(valgfri)</span><input name="price" inputmode="decimal" value="<?= h(fmt_num($edit['price'] ?? null)) ?>"></label>
    <div class="wide sectlabel">PoE <span class="muted">– brukes til PoE-kontrollen. Fyll ut for switcher (budsjett og porter) eller enheter (forbruk). La stå tomt ellers.</span></div>
    <label>Switch: PoE-budsjett (W)<input name="poe_budget" inputmode="decimal" value="<?= h(fmt_num($edit['poe_budget'] ?? null)) ?>" placeholder="f.eks. 400"></label>
    <label>Switch: PoE-porter totalt<input name="poe_ports" inputmode="numeric" value="<?= h($edit['poe_ports'] ?? '') ?>" placeholder="f.eks. 24"></label>
    <label>Switch: herav PoE++<input name="poe_pp_ports" inputmode="numeric" value="<?= h($edit['poe_pp_ports'] ?? '') ?>" placeholder="f.eks. 8"></label>
    <label>Enhet: maks forbruk (W)<input name="poe_draw" inputmode="decimal" value="<?= h(fmt_num($edit['poe_draw'] ?? null)) ?>" placeholder="f.eks. 22"></label>
    <label class="check"><input type="checkbox" name="poe_pp" <?= !empty($edit['poe_pp']) ? 'checked' : '' ?>> Enhet krever PoE++-port</label>
    <label class="wide">Enkel beskrivelse <span class="muted">(vises for selger)</span><textarea name="description" rows="2"><?= h($edit['description'] ?? '') ?></textarea></label>
    <label>Rekkefølge<input type="number" name="sort" value="<?= (int)($edit['sort'] ?? 100) ?>"></label>
    <label class="check"><input type="checkbox" name="active" <?= ($edit['active'] ?? 1) ? 'checked' : '' ?>> Aktiv</label>
    <div class="wide"><button class="btn primary"><?= $edit ? 'Lagre endringer' : 'Legg til' ?></button>
      <?php if ($edit): ?><a class="btn" href="?p=products">Avbryt</a><?php endif; ?></div>
  </form>
</div>

<div class="card">
  <h2>Produkter <span class="muted">(<?= count($products) ?>)</span></h2>
  <table class="list admin">
    <thead><tr><th>SKU</th><th>Navn / beskrivelse</th><th>Kategori</th><th>PoE</th><th class="r">Pris</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($products as $x): ?>
      <tr class="<?= $x['active'] ? '' : 'inactive' ?>">
        <td class="sku"><?= h($x['sku']) ?></td>
        <td><strong><?= h($x['name']) ?></strong><?= $x['active'] ? '' : ' <span class="tag">inaktiv</span>' ?><div class="desc"><?= h($x['description']) ?></div></td>
        <td><?= h($x['category']) ?></td>
        <td class="nowrap small"><?php
          if ($x['poe_budget'] !== null) echo h(fmt_num($x['poe_budget']) . ' W · ' . (int)$x['poe_ports'] . ' porter' . ((int)$x['poe_pp_ports'] ? ' (' . (int)$x['poe_pp_ports'] . ' PoE++)' : ''));
          elseif ($x['poe_draw'] !== null) echo h(fmt_num($x['poe_draw']) . ' W' . ($x['poe_pp'] ? ' · PoE++' : ''));
          else echo '<span class="muted">–</span>'; ?></td>
        <td class="r"><?= $x['price'] !== null ? fmt_price((float)$x['price']) : '–' ?></td>
        <td class="r nowrap">
          <a class="btn small" href="?p=products&edit=<?= (int)$x['id'] ?>">Rediger</a>
          <form method="post" class="inline" data-confirm="Slette <?= h($x['sku']) ?>? Regler som bruker produktet slettes også.">
            <?= csrf_field() ?><input type="hidden" name="a" value="product_delete"><input type="hidden" name="id" value="<?= (int)$x['id'] ?>"><input type="hidden" name="back" value="admin.php?p=products">
            <button class="btn small danger">Slett</button></form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php elseif ($p === 'criteria'):
    $crit = $db->query('SELECT c.*, (SELECT COUNT(*) FROM rules r WHERE r.criterion_id=c.id) AS nrules, (SELECT COUNT(*) FROM options o WHERE o.criterion_id=c.id) AS nopts FROM criteria c ORDER BY sort, id')->fetchAll();
?>
<div class="card">
  <h2>Kriterier <span class="muted">(spørsmålene selger svarer på)</span></h2>
  <table class="list admin">
    <thead><tr><th class="r">#</th><th>Spørsmål</th><th>Type</th><th class="r">Regler</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($crit as $c): ?>
      <tr class="<?= $c['active'] ? '' : 'inactive' ?>">
        <td class="r muted"><?= (int)$c['sort'] ?></td>
        <td><a href="?p=criterion&id=<?= (int)$c['id'] ?>"><strong><?= h($c['title']) ?></strong></a><?= $c['active'] ? '' : ' <span class="tag">inaktiv</span>' ?>
          <?php if ($c['help']): ?><div class="desc"><?= h($c['help']) ?></div><?php endif; ?></td>
        <td><?= $c['type'] === 'choice' ? 'Valg (' . (int)$c['nopts'] . ' svar)' : 'Tall' . ($c['unit'] ? ' (' . h($c['unit']) . ')' : '') ?></td>
        <td class="r"><?= (int)$c['nrules'] ?></td>
        <td class="r nowrap"><a class="btn small" href="?p=criterion&id=<?= (int)$c['id'] ?>">Åpne</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<div class="card">
  <h2>Nytt kriterium</h2>
  <form method="post" class="grid">
    <?= csrf_field() ?><input type="hidden" name="a" value="criterion_save">
    <label class="wide">Spørsmål<input name="title" required placeholder="F.eks. Trenger kunden IP-telefoner?"></label>
    <label class="wide">Hjelpetekst <span class="muted">(valgfri)</span><input name="help" placeholder="Kort forklaring til selger"></label>
    <label>Type
      <select name="type" id="newtype">
        <option value="choice">Valg (avkrysning)</option>
        <option value="number">Tall (antall, m² o.l.)</option>
      </select></label>
    <label id="presetrow">Svaralternativ
      <select name="preset"><option value="yesno">Start med Ja / Nei</option><option value="">Lag egne</option></select></label>
    <label id="unitrow" hidden>Enhet<input name="unit" placeholder="m², enheter, brukere"></label>
    <label>Rekkefølge<input type="number" name="sort" value="<?= (count($crit) + 1) * 10 ?>"></label>
    <input type="hidden" name="active" value="1">
    <div class="wide"><button class="btn primary">Opprett</button></div>
  </form>
</div>

<?php elseif ($p === 'criterion'):
    $id = (int)($_GET['id'] ?? 0);
    $st = $db->prepare('SELECT * FROM criteria WHERE id=?'); $st->execute([$id]); $c = $st->fetch();
    if (!$c) { echo '<div class="card">Fant ikke kriteriet. <a href="?p=criteria">Tilbake</a></div>'; page_foot(); exit; }
    $st = $db->prepare('SELECT * FROM options WHERE criterion_id=? ORDER BY sort, id'); $st->execute([$id]); $copts = $st->fetchAll();
    $st = $db->prepare('SELECT r.*, p.sku, p.name, o.label AS opt_label, co.label AS cond_label, cc.title AS cond_title
        FROM rules r JOIN products p ON p.id=r.product_id LEFT JOIN options o ON o.id=r.option_id
        LEFT JOIN options co ON co.id=r.cond_option_id LEFT JOIN criteria cc ON cc.id=co.criterion_id
        WHERE r.criterion_id=? ORDER BY o.sort, r.min_val, r.id');
    $st->execute([$id]); $crules = $st->fetchAll();
    $condOpts = $db->query("SELECT o.id, o.label, c.title FROM options o JOIN criteria c ON c.id=o.criterion_id WHERE c.id<>$id ORDER BY c.sort, c.id, o.sort, o.id")->fetchAll();
    $back = 'admin.php?p=criterion&id=' . $id;
?>
<p><a href="?p=criteria">← Alle kriterier</a></p>
<div class="card">
  <h2>Spørsmål <span class="tag"><?= $c['type'] === 'choice' ? 'Valg' : 'Tall' ?></span></h2>
  <form method="post" class="grid">
    <?= csrf_field() ?><input type="hidden" name="a" value="criterion_save"><input type="hidden" name="id" value="<?= $id ?>">
    <label class="wide">Spørsmål<input name="title" required value="<?= h($c['title']) ?>"></label>
    <label class="wide">Hjelpetekst<input name="help" value="<?= h($c['help']) ?>"></label>
    <?php if ($c['type'] === 'number'): ?><label>Enhet<input name="unit" value="<?= h($c['unit']) ?>"></label><?php endif; ?>
    <label>Rekkefølge<input type="number" name="sort" value="<?= (int)$c['sort'] ?>"></label>
    <label class="check"><input type="checkbox" name="active" <?= $c['active'] ? 'checked' : '' ?>> Aktiv (vises for selger)</label>
    <div class="wide"><button class="btn primary">Lagre</button></div>
  </form>
</div>

<?php if ($c['type'] === 'choice'): ?>
<div class="card">
  <h2>Svaralternativ</h2>
  <table class="list admin">
    <tbody>
    <?php foreach ($copts as $o): ?>
      <tr><td>
        <form method="post" class="row">
          <?= csrf_field() ?><input type="hidden" name="a" value="option_save"><input type="hidden" name="id" value="<?= (int)$o['id'] ?>"><input type="hidden" name="back" value="<?= h($back) ?>">
          <input type="number" name="sort" value="<?= (int)$o['sort'] ?>" class="tiny" title="Rekkefølge">
          <input name="label" value="<?= h($o['label']) ?>" required>
          <button class="btn small">Lagre</button>
        </form></td>
        <td class="r"><form method="post" class="inline" data-confirm="Slette svaralternativet og reglene som hører til?">
          <?= csrf_field() ?><input type="hidden" name="a" value="option_delete"><input type="hidden" name="id" value="<?= (int)$o['id'] ?>"><input type="hidden" name="back" value="<?= h($back) ?>">
          <button class="btn small danger">Slett</button></form></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <form method="post" class="row">
    <?= csrf_field() ?><input type="hidden" name="a" value="option_add"><input type="hidden" name="criterion_id" value="<?= $id ?>"><input type="hidden" name="back" value="<?= h($back) ?>">
    <input type="number" name="sort" value="<?= count($copts) + 1 ?>" class="tiny" title="Rekkefølge">
    <input name="label" required placeholder="Nytt svaralternativ">
    <button class="btn small primary">Legg til</button>
  </form>
</div>
<?php endif; ?>

<div class="card">
  <h2>Regler <span class="muted">– hvilke produkter svaret gir</span></h2>
  <?php if (!$crules): ?><p class="muted">Ingen regler ennå.</p><?php else: ?>
  <table class="list admin">
    <thead><tr><th>Når</th><th>Gi</th><th>Kun hvis</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($crules as $r): ?>
      <tr>
        <td><?php if ($c['type'] === 'choice'): ?>Svar = <strong><?= h($r['opt_label']) ?></strong>
          <?php else:
            $range = $r['min_val'] !== null && $r['max_val'] !== null ? fmt_num($r['min_val']) . '–' . fmt_num($r['max_val'])
                   : ($r['min_val'] !== null ? fmt_num($r['min_val']) . ' eller mer' : ($r['max_val'] !== null ? 'opptil ' . fmt_num($r['max_val']) : 'alle verdier'));
            echo 'Tall ' . h($range) . ' ' . h($c['unit']);
          endif; ?></td>
        <td><strong><?= (int)$r['qty'] ?> ×</strong> <span class="sku"><?= h($r['sku']) ?></span>
          <?php if ($r['per_val']): ?><span class="muted">per påbegynte <?= h(fmt_num($r['per_val']) . ' ' . $c['unit']) ?></span><?php endif; ?></td>
        <td><?= $r['cond_label'] ? h($r['cond_title'] . ' = ' . $r['cond_label']) : '<span class="muted">–</span>' ?></td>
        <td class="r"><form method="post" class="inline">
          <?= csrf_field() ?><input type="hidden" name="a" value="rule_delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="back" value="<?= h($back) ?>">
          <button class="btn small danger">Slett</button></form></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>

  <h3>Ny regel</h3>
  <form method="post" class="grid">
    <?= csrf_field() ?><input type="hidden" name="a" value="rule_add"><input type="hidden" name="criterion_id" value="<?= $id ?>"><input type="hidden" name="back" value="<?= h($back) ?>">
    <?php if ($c['type'] === 'choice'): ?>
      <label>Når svaret er
        <select name="option_id" required><option value="">– velg –</option>
          <?php foreach ($copts as $o): ?><option value="<?= (int)$o['id'] ?>"><?= h($o['label']) ?></option><?php endforeach; ?></select></label>
    <?php else: ?>
      <label>Fra og med <span class="muted">(tom = 0)</span><input name="min_val" inputmode="decimal"></label>
      <label>Til og med <span class="muted">(tom = ubegrenset)</span><input name="max_val" inputmode="decimal"></label>
      <label>Per <span class="muted">(valgfri – f.eks. 120 = én per påbegynte 120 <?= h($c['unit']) ?>)</span><input name="per_val" inputmode="decimal"></label>
    <?php endif; ?>
    <label>Produkt
      <select name="product_id" required><option value="">– velg –</option>
        <?php foreach ($products as $x): ?><option value="<?= (int)$x['id'] ?>"><?= h($x['sku'] . ' – ' . $x['name']) ?></option><?php endforeach; ?></select></label>
    <label>Antall<input type="number" name="qty" min="1" value="1"></label>
    <label>Kun hvis annet svar er <span class="muted">(valgfri)</span>
      <select name="cond_option_id"><option value="">– alltid –</option>
        <?php foreach ($condOpts as $o): ?><option value="<?= (int)$o['id'] ?>"><?= h($o['title'] . ' = ' . $o['label']) ?></option><?php endforeach; ?></select></label>
    <div class="wide"><button class="btn primary">Legg til regel</button></div>
  </form>
</div>

<div class="card danger-zone">
  <form method="post" data-confirm="Slette hele kriteriet med svar og regler?">
    <?= csrf_field() ?><input type="hidden" name="a" value="criterion_delete"><input type="hidden" name="id" value="<?= $id ?>">
    <button class="btn danger">Slett kriterium</button>
  </form>
</div>

<?php elseif ($p === 'settings'): ?>
<div class="card">
  <h2>Generelt</h2>
  <form method="post" class="grid">
    <?= csrf_field() ?><input type="hidden" name="a" value="settings_save">
    <label>Sidetittel<input name="site_title" value="<?= h(setting('site_title', 'UniFi Spec')) ?>"></label>
    <label>Valuta<input name="currency" value="<?= h(setting('currency', 'kr')) ?>"></label>
    <div class="wide"><button class="btn primary">Lagre</button></div>
  </form>
</div>
<div class="card">
  <h2>Administratorer</h2>
  <table class="list admin">
    <thead><tr><th>Brukernavn</th><th>Opprettet</th><th>Sist innlogget</th></tr></thead>
    <tbody>
    <?php foreach (db()->query('SELECT * FROM users ORDER BY username') as $u): ?>
      <tr><td><strong><?= h($u['username']) ?></strong><?= (int)$u['id'] === (int)$me['id'] ? ' <span class="tag chg">deg</span>' : '' ?></td>
        <td><?= date('d.m.Y', (int)$u['created']) ?></td>
        <td><?= $u['last_login'] ? date('d.m.Y H:i', (int)$u['last_login']) : '<span class="muted">aldri</span>' ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="muted small">Administratorer legges til, fjernes og får nytt passord fra serveren:
    <code>sudo ./install.sh --add-admin NAVN</code> · <code>--admin-password NAVN</code> · <code>--remove-admin NAVN</code></p>
</div>
<div class="card">
  <h2>Bytt ditt passord <span class="muted">(<?= h($me['username']) ?>)</span></h2>
  <form method="post" class="grid">
    <?= csrf_field() ?><input type="hidden" name="a" value="password_change">
    <label>Nåværende<input type="password" name="old" required></label>
    <label>Nytt<input type="password" name="pw" minlength="12" required></label>
    <label>Gjenta nytt<input type="password" name="pw2" minlength="12" required></label>
    <div class="wide"><button class="btn primary">Bytt passord</button></div>
  </form>
</div>
<div class="card">
  <h2>Sikkerhetskopi</h2>
  <p class="muted">Last ned alle produkter, kriterier og regler som JSON. Selve databasen ligger i <code><?= h(cfg('db_path')) ?></code>.</p>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="export"><button class="btn">Last ned JSON</button></form>
</div>
<div class="card danger-zone">
  <h2>Tilbakestill til standardoppsett</h2>
  <p class="muted">Sletter <strong>alle</strong> produkter, kriterier og regler og legger inn standardlisten på nytt
    (UCG-/UXG-Fiber, U6-Pro, U6-Mesh-Pro, U7-Pro-XG/XGS, USW-Pro/Pro Max 24/48 PoE, USW-Aggregation, USW-WAN-RJ45, fibermoduler UACC-OM-SM-10G-D-2).
    Passord og innstillinger beholdes. Last gjerne ned JSON-kopi først.</p>
  <form method="post" class="row" data-confirm="Slette alle produkter, kriterier og regler og laste inn standardoppsettet?">
    <?= csrf_field() ?><input type="hidden" name="a" value="reset_defaults">
    <input name="confirm_text" placeholder="Skriv TILBAKESTILL" autocomplete="off" required>
    <button class="btn danger">Tilbakestill</button>
  </form>
</div>
<?php endif;
page_foot();
