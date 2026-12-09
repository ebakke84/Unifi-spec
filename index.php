<?php
require __DIR__ . '/lib.php';

$criteria = db()->query('SELECT * FROM criteria WHERE active=1 ORDER BY sort, id')->fetchAll();
$opts = [];
foreach (db()->query('SELECT * FROM options ORDER BY sort, id') as $o) $opts[$o['criterion_id']][] = $o;

$answers = [];
foreach ((array)($_GET['c'] ?? []) as $k => $v) {
    if (!is_scalar($v)) continue;
    $answers[(int)$k] = trim(str_replace(',', '.', (string)$v));
}
$customer = trim((string)($_GET['kunde'] ?? ''));
$submitted = isset($_GET['beregn']);
$result = $submitted ? calculate($answers) : [];
$total = 0.0; $hasPrice = false;
foreach ($result as $p) if ($p['price'] !== null) { $hasPrice = true; $total += $p['price'] * $p['qty']; }

// CSV-eksport
if ($submitted && ($_GET['format'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="unifi-spec' . ($customer ? '-' . preg_replace('/[^A-Za-z0-9_-]+/', '-', $customer) : '') . '.csv"');
    $f = fopen('php://output', 'w');
    fwrite($f, "\xEF\xBB\xBF");
    fputcsv($f, ['Antall', 'SKU', 'Produkt', 'Kategori', 'Beskrivelse', 'Enhetspris', 'Sum'], ';');
    foreach ($result as $p) {
        fputcsv($f, [$p['qty'], $p['sku'], $p['name'], $p['category'], $p['description'],
            $p['price'] ?? '', $p['price'] !== null ? $p['price'] * $p['qty'] : ''], ';');
    }
    exit;
}

page_head('Spesifiser', 'spec', 'Svar på spørsmålene, så får du en ferdig bestillingsliste med UniFi-produkter');
?>

<form method="get" class="spec">
  <div class="card">
    <label class="q" for="kunde">Kunde / prosjekt <span class="muted">(valgfritt)</span></label>
    <input type="text" id="kunde" name="kunde" value="<?= h($customer) ?>" placeholder="F.eks. Bakeriet AS – Lillestrøm">
  </div>

  <?php foreach ($criteria as $i => $c): $cid = (int)$c['id']; $val = $answers[$cid] ?? ''; ?>
  <div class="card">
    <div class="q"><span class="num"><?= $i + 1 ?></span><?= h($c['title']) ?></div>
    <?php if ($c['help'] !== ''): ?><p class="help"><?= h($c['help']) ?></p><?php endif; ?>
    <?php if ($c['type'] === 'choice'): ?>
      <div class="choices">
        <?php foreach ($opts[$cid] ?? [] as $o): ?>
        <label class="choice">
          <input type="radio" name="c[<?= $cid ?>]" value="<?= (int)$o['id'] ?>" <?= (string)$val === (string)$o['id'] ? 'checked' : '' ?>>
          <span><?= h($o['label']) ?></span>
        </label>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <div class="numrow">
        <input type="number" min="0" step="any" inputmode="decimal" name="c[<?= $cid ?>]" value="<?= h($val) ?>" placeholder="0">
        <span class="unit"><?= h($c['unit']) ?></span>
      </div>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>

  <div class="actions">
    <button type="submit" name="beregn" value="1" class="btn primary">Lag oppsummering</button>
    <a href="index.php" class="btn">Nullstill</a>
  </div>
</form>

<?php if ($submitted): ?>
<section class="summary" id="oppsummering">
  <h2>Bestillingsliste<?php if ($customer): ?> <span class="sc"><?= h($customer) ?> · <?= date('d.m.Y') ?></span><?php endif; ?></h2>
  <?php
    $missing = [];
    // Tallspørsmål som står tomme betyr 0 – bare valgspørsmål regnes som ubesvart
    foreach ($criteria as $i => $c) if ($c['type'] === 'choice' && ($answers[(int)$c['id']] ?? '') === '') $missing[] = ($i + 1) . '. ' . $c['title'];
    if ($missing): ?>
    <div class="flash warn noprint">Ikke besvart – listen kan mangle produkter:<br><?= implode('<br>', array_map('h', $missing)) ?></div>
  <?php endif; ?>
  <?php if (!$result): ?>
    <div class="card"><p class="empty">Ingen produkter ut fra svarene. Sjekk at du har svart på spørsmålene over.</p></div>
  <?php else:
    $units = array_sum(array_column($result, 'qty')); ?>
  <div class="tiles">
    <div class="tile"><b><?= count($result) ?></b><span>Produktlinjer</span></div>
    <div class="tile"><b><?= $units ?></b><span>Enheter å bestille</span></div>
    <?php if ($hasPrice): ?><div class="tile"><b><?= fmt_price($total) ?></b><span>Veiledende sum</span></div><?php endif; ?>
  </div>
  <?php $poe = poe_check($result); if ($poe): $poeOk = !$poe['issues']; ?>
  <div class="card poe <?= $poeOk ? 'ok' : 'bad' ?>">
    <div class="poehead"><strong>PoE-kontroll</strong><span class="tag <?= $poeOk ? 'new' : 'gone' ?>"><?= $poeOk ? 'OK' : 'Sjekk' ?></span>
      <span class="sc">Kun WiFi-punkter er regnet med – kameraer, telefoner o.l. kommer i tillegg.</span></div>
    <div class="poegrid">
      <div><span>Effekt</span><b><?= fmt_num($poe['draw']) ?> / <?= fmt_num($poe['budget']) ?> W</b>
        <?php if ($poe['pct'] !== null): ?><div class="meter"><i data-w="<?= min(100, (int)$poe['pct']) ?>"></i></div><?php endif; ?></div>
      <div><span>PoE-porter</span><b><?= $poe['devices'] ?> / <?= $poe['ports'] ?></b></div>
      <div><span>PoE++-porter (U7-Pro-XGS)</span><b><?= $poe['pp_devices'] ?> / <?= $poe['pp_ports'] ?></b></div>
    </div>
    <?php foreach ($poe['issues'] as $msg): ?><div class="flash err"><?= h($msg) ?></div><?php endforeach; ?>
  </div>
  <?php endif; ?>
  <div class="bar noprint">
    <button type="button" data-copy="plain">Kopier liste</button>
    <a class="btn" href="?<?= h(http_build_query(['kunde' => $customer, 'c' => $answers, 'beregn' => 1, 'format' => 'csv'])) ?>">Last ned CSV</a>
    <button type="button" data-print>Skriv ut</button>
  </div>
  <div class="card">
  <table class="list">
    <thead><tr><th class="n">Antall</th><th>SKU</th><th>Produkt</th><?php if ($hasPrice): ?><th class="n">Sum</th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($result as $p): ?>
      <tr>
        <td class="n qty"><?= (int)$p['qty'] ?></td>
        <td class="sku"><?= h($p['sku']) ?></td>
        <td>
          <strong><?= h($p['name']) ?></strong><span class="tag chg"><?= h($p['category']) ?></span>
          <?php if ($p['description']): ?><div class="desc"><?= h($p['description']) ?></div><?php endif; ?>
          <div class="why">Fordi: <?= h(implode(' · ', $p['why'])) ?></div>
        </td>
        <?php if ($hasPrice): ?><td class="n"><?= $p['price'] !== null ? fmt_price($p['price'] * $p['qty']) : '–' ?></td><?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <?php if ($hasPrice): ?>
    <tfoot><tr class="tot"><td colspan="3">Veiledende sum</td><td class="n"><?= fmt_price($total) ?></td></tr></tfoot>
    <?php endif; ?>
  </table>
  </div>
  <footer>Listen er et forslag basert på enkle tommelfingerregler. Ta kontakt med teknisk ved større eller spesielle installasjoner.</footer>
  <textarea id="plain" hidden><?php
    echo h(($customer ? $customer . "\n" : '') . "UniFi bestillingsliste " . date('d.m.Y') . "\n\n");
    foreach ($result as $p) echo h($p['qty'] . " x " . $p['sku'] . "  (" . $p['name'] . ")\n");
  ?></textarea>
  <?php endif; ?>
</section>
<?php endif;
page_foot();
