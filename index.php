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

page_head('Spesifiser', 'spec');
?>
<section class="intro">
  <h1>Hva trenger kunden?</h1>
  <p>Svar på spørsmålene under, så får du en ferdig liste over UniFi-produkter som skal bestilles.</p>
</section>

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
<section class="summary card" id="oppsummering">
  <div class="sumhead">
    <div>
      <h2>Bestillingsliste</h2>
      <?php if ($customer): ?><p class="muted"><?= h($customer) ?> · <?= date('d.m.Y') ?></p><?php endif; ?>
    </div>
    <?php if ($result): ?>
    <div class="tools noprint">
      <button type="button" class="btn" data-copy="plain">Kopier liste</button>
      <a class="btn" href="?<?= h(http_build_query(['kunde' => $customer, 'c' => $answers, 'beregn' => 1, 'format' => 'csv'])) ?>">Last ned CSV</a>
      <button type="button" class="btn" data-print>Skriv ut</button>
    </div>
    <?php endif; ?>
  </div>

  <?php
    $missing = [];
    foreach ($criteria as $i => $c) if (($answers[(int)$c['id']] ?? '') === '') $missing[] = ($i + 1) . '. ' . $c['title'];
    if ($missing): ?>
    <div class="flash err noprint">Ikke besvart – listen kan mangle produkter:<br><?= implode('<br>', array_map('h', $missing)) ?></div>
  <?php endif; ?>
  <?php if (!$result): ?>
    <p class="empty">Ingen produkter ut fra svarene. Sjekk at du har svart på spørsmålene over.</p>
  <?php else: ?>
  <table class="list">
    <thead><tr><th class="r">Antall</th><th>SKU</th><th>Produkt</th><?php if ($hasPrice): ?><th class="r">Sum</th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($result as $p): ?>
      <tr>
        <td class="r qty"><?= (int)$p['qty'] ?></td>
        <td class="sku"><?= h($p['sku']) ?></td>
        <td>
          <strong><?= h($p['name']) ?></strong> <span class="tag"><?= h($p['category']) ?></span>
          <?php if ($p['description']): ?><div class="desc"><?= h($p['description']) ?></div><?php endif; ?>
          <div class="why">Fordi: <?= h(implode(' · ', $p['why'])) ?></div>
        </td>
        <?php if ($hasPrice): ?><td class="r"><?= $p['price'] !== null ? fmt_price($p['price'] * $p['qty']) : '–' ?></td><?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <?php if ($hasPrice): ?>
    <tfoot><tr><td colspan="3" class="r">Veiledende sum</td><td class="r"><strong><?= fmt_price($total) ?></strong></td></tr></tfoot>
    <?php endif; ?>
  </table>
  <p class="muted small">Listen er et forslag basert på enkle tommelfingerregler. Ta kontakt med teknisk ved større eller spesielle installasjoner.</p>
  <textarea id="plain" hidden><?php
    echo h(($customer ? $customer . "\n" : '') . "UniFi bestillingsliste " . date('d.m.Y') . "\n\n");
    foreach ($result as $p) echo h($p['qty'] . " x " . $p['sku'] . "  (" . $p['name'] . ")\n");
  ?></textarea>
  <?php endif; ?>
</section>
<?php endif;
page_foot();
