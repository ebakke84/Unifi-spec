<?php
// UniFi Spec – felles funksjoner, database og layout
declare(strict_types=1);

$cfg = require __DIR__ . '/config.php';

const ADMIN_IDLE_SECONDS = 7200; // admin logges ut etter 2 t inaktivitet

if (PHP_SAPI !== 'cli') {
// Sikkerhetsheadere (settes også gjerne i nginx – dobbelt er ufarlig)
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'");
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header_remove('X-Powered-By');

// HTTPS settes av nginx (også bak proxy – nginx avgjør om X-Forwarded-Proto kan stoles på)
$https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
session_name($https ? '__Host-unifispec' : 'unifispec');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_start();

// Logg ut admin etter inaktivitet
if (!empty($_SESSION['admin']) && time() - ($_SESSION['last'] ?? 0) > ADMIN_IDLE_SECONDS) unset($_SESSION['admin']);
$_SESSION['last'] = time();
}

function cfg(string $k, $default = null) { global $cfg; return $cfg[$k] ?? $default; }

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $path = cfg('db_path', __DIR__ . '/data/unifispec.sqlite');
    $dir = dirname($path);
    if (!is_dir($dir)) mkdir($dir, 0770, true);
    $new = !file_exists($path);
    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');
    migrate($pdo);
    if ($new) seed($pdo);
    return $pdo;
}

function migrate(PDO $db): void {
    $db->exec(<<<SQL
CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT);
CREATE TABLE IF NOT EXISTS products (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  sku TEXT NOT NULL,
  name TEXT NOT NULL,
  category TEXT NOT NULL DEFAULT 'Annet',
  description TEXT NOT NULL DEFAULT '',
  price REAL,
  active INTEGER NOT NULL DEFAULT 1,
  sort INTEGER NOT NULL DEFAULT 100
);
CREATE TABLE IF NOT EXISTS criteria (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  title TEXT NOT NULL,
  help TEXT NOT NULL DEFAULT '',
  type TEXT NOT NULL CHECK (type IN ('choice','number')),
  unit TEXT NOT NULL DEFAULT '',
  active INTEGER NOT NULL DEFAULT 1,
  sort INTEGER NOT NULL DEFAULT 100
);
CREATE TABLE IF NOT EXISTS options (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  criterion_id INTEGER NOT NULL REFERENCES criteria(id) ON DELETE CASCADE,
  label TEXT NOT NULL,
  sort INTEGER NOT NULL DEFAULT 100
);
CREATE TABLE IF NOT EXISTS rules (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  criterion_id INTEGER NOT NULL REFERENCES criteria(id) ON DELETE CASCADE,
  option_id INTEGER REFERENCES options(id) ON DELETE CASCADE,
  min_val REAL,
  max_val REAL,
  per_val REAL,
  cond_option_id INTEGER REFERENCES options(id) ON DELETE CASCADE,
  product_id INTEGER NOT NULL REFERENCES products(id) ON DELETE CASCADE,
  qty INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE IF NOT EXISTS login_attempts (ip TEXT NOT NULL, ts INTEGER NOT NULL);
SQL);
}

function setting(string $k, ?string $default = null): ?string {
    $st = db()->prepare('SELECT v FROM settings WHERE k = ?');
    $st->execute([$k]);
    $v = $st->fetchColumn();
    return $v === false ? $default : $v;
}
function set_setting(string $k, string $v): void {
    db()->prepare('INSERT INTO settings(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v')->execute([$k, $v]);
}

// ---------- Eksempeldata (kun ved første oppstart) ----------
function seed(PDO $db): void {
    $db->beginTransaction();
    $p = $db->prepare('INSERT INTO products(sku,name,category,description,sort) VALUES(?,?,?,?,?)');
    $products = [
        // Brannmur / gateway
        ['UCG-Fiber', 'Cloud Gateway Fiber', 'Brannmur', 'Brannmur med innebygd UniFi-kontroller. 10G WAN, 4 × 2,5G-porter. For kunder som styres lokalt.', 10],
        ['UXG-Fiber', 'Gateway Fiber', 'Brannmur', 'Brannmur uten egen kontroller – styres fra vår sentrale/hostede UniFi-kontroller. 10G WAN, 4 × 2,5G-porter.', 11],
        // Trådløst
        ['U6-Pro', 'U6 Pro', 'Trådløst', 'WiFi 6 tilgangspunkt for tak, innendørs.', 20],
        ['U6-Mesh-Pro', 'U6 Mesh Pro', 'Trådløst', 'WiFi 6 tilgangspunkt for utendørs bruk (vegg/stolpe, værbestandig).', 21],
        ['U7-Pro-XG', 'U7 Pro XG', 'Trådløst', 'WiFi 7 tilgangspunkt for tak, innendørs (2x2). Passer de fleste kontorer.', 22],
        ['U7-Pro-XGS', 'U7 Pro XGS', 'Trådløst', 'WiFi 7 tilgangspunkt for tak, innendørs (4x4). For mange brukere på samme sted, f.eks. kantine og møterom. Krever PoE++.', 23],
        // Switcher
        ['USW-Pro-24-PoE', 'Switch Pro 24 PoE (400W)', 'Switch', '24-ports switch med strøm (PoE) til tilgangspunkt, telefoner og kameraer.', 30],
        ['USW-Pro-48-PoE', 'Switch Pro 48 PoE (600W)', 'Switch', '48-ports switch med strøm (PoE).', 31],
        ['USW-Pro-Max-24-PoE', 'Switch Pro Max 24 PoE (400W)', 'Switch', '24-ports switch med strøm (PoE), 2,5G-porter og Etherlighting.', 32],
        ['USW-Pro-Max-48-PoE', 'Switch Pro Max 48 PoE (720W)', 'Switch', '48-ports switch med strøm (PoE), 2,5G-porter og Etherlighting.', 33],
        ['USW-Aggregation', 'Switch Aggregation', 'Switch', 'Kjerneswitch med 8 × 10G fiberporter. Kobler sammen flere switcher/tekniske rom med fiber.', 34],
        ['UACC-OM-SM-10G-D-2', '10G Single-Mode fibermodul (2-pakning)', 'Tilbehør', 'To SFP+-moduler for én fiberlink (én i hver ende). Single-mode, LC-kontakt, opptil 10 km.', 40],
        ['USW-WAN-RJ45', 'WAN Switch RJ45', 'Switch', 'ISP-switch: kobler to brannmurer i HA (Shadow Mode) til én internettlinje. Krever gatewayer som støtter Shadow Mode.', 35],
    ];
    $pid = [];
    foreach ($products as $r) { $p->execute($r); $pid[$r[0]] = (int)$db->lastInsertId(); }

    $c = $db->prepare('INSERT INTO criteria(title,help,type,unit,sort) VALUES(?,?,?,?,?)');
    $o = $db->prepare('INSERT INTO options(criterion_id,label,sort) VALUES(?,?,?)');
    $r = $db->prepare('INSERT INTO rules(criterion_id,option_id,min_val,max_val,per_val,cond_option_id,product_id,qty) VALUES(?,?,?,?,?,?,?,?)');
    $crit = function (string $title, string $help, string $type, string $unit, int $sort) use ($db, $c): int {
        $c->execute([$title, $help, $type, $unit, $sort]); return (int)$db->lastInsertId();
    };
    $opt = function (int $cid, string $label, int $sort) use ($db, $o): int {
        $o->execute([$cid, $label, $sort]); return (int)$db->lastInsertId();
    };
    $rule = function (int $cid, ?int $optId, ?float $min, ?float $max, ?float $per, ?int $cond, string $sku, int $qty = 1) use ($r, $pid): void {
        $r->execute([$cid, $optId, $min, $max, $per, $cond, $pid[$sku], $qty]);
    };

    // 1. Brannmur – styres fra sentral kontroller eller lokalt?
    $c1 = $crit('Hvordan skal kundens nettverk styres?', 'Er du usikker, velg «Fra vår sentrale UniFi-kontroller».', 'choice', '', 10);
    $central = $opt($c1, 'Fra vår sentrale UniFi-kontroller (anbefalt)', 1);
    $local   = $opt($c1, 'Lokalt – kontrolleren ligger i brannmuren', 2);
    $opt($c1, 'Kunden har allerede brannmur', 3);
    $rule($c1, $central, null, null, null, null, 'UXG-Fiber');
    $rule($c1, $local,   null, null, null, null, 'UCG-Fiber');

    // 2. WiFi-standard
    $c2 = $crit('Hvilken WiFi ønsker kunden?', 'WiFi 7 anbefales for nye installasjoner. Velg «mange brukere» for kantiner, møterom og åpne landskap med mange samtidig.', 'choice', '', 20);
    $w6  = $opt($c2, 'WiFi 6 (rimeligst)', 1);
    $w7  = $opt($c2, 'WiFi 7 (anbefalt)', 2);
    $w7s = $opt($c2, 'WiFi 7 – mange brukere', 3);
    $opt($c2, 'Ikke behov for WiFi', 4);

    // 3. Areal → antall AP innendørs
    $c3 = $crit('Hvor stort areal innendørs skal ha WiFi?', 'Omtrentlig areal i kvadratmeter. Ett tilgangspunkt per ca. 120 m².', 'number', 'm²', 30);
    $rule($c3, null, 1, null, 120, $w6,  'U6-Pro');
    $rule($c3, null, 1, null, 120, $w7,  'U7-Pro-XG');
    $rule($c3, null, 1, null, 120, $w7s, 'U7-Pro-XGS');

    // 4. Utendørs
    $c4 = $crit('Trenger kunden WiFi utendørs?', 'F.eks. uteområde, lager-gård eller parkering.', 'choice', '', 40);
    $ja = $opt($c4, 'Ja', 1);
    $opt($c4, 'Nei', 2);
    $rule($c4, $ja, null, null, null, null, 'U6-Mesh-Pro');

    // 5. Switch-serie
    $c5 = $crit('Hvilken switch-serie?', 'Pro Max er nyere, har raskere porter (2,5G) og lysende porter som gjør feilsøking enklere. Pro er rimeligere.', 'choice', '', 50);
    $pro    = $opt($c5, 'Pro Max (anbefalt)', 1);
    $proStd = $opt($c5, 'Pro (rimeligst)', 2);

    // 7. Fiber mellom rom/etasjer → kjerneswitch
    $c7 = $crit('Skal flere tekniske rom eller etasjer kobles sammen med fiber?', 'Velg ja hvis det blir switcher på mer enn ett sted i bygget. Fibermoduler legges til automatisk (én 2-pakning per switch).', 'choice', '', 70);
    $fja = $opt($c7, 'Ja', 1);
    $opt($c7, 'Nei', 2);
    $rule($c7, $fja, null, null, null, null, 'USW-Aggregation');


    // 6. Antall kablede enheter → 24/48-port
    $c6 = $crit('Hvor mange enheter skal kobles til med kabel?', 'Tell PC-er, skrivere, IP-telefoner, kameraer OG tilgangspunkter.', 'number', 'enheter', 60);
    $rule($c6, null, 1,  22,   null, $pro,    'USW-Pro-Max-24-PoE');
    $rule($c6, null, 23, null, 44,   $pro,    'USW-Pro-Max-48-PoE');
    $rule($c6, null, 1,  22,   null, $proStd, 'USW-Pro-24-PoE');
    $rule($c6, null, 23, null, 44,   $proStd, 'USW-Pro-48-PoE');
    // Fibermoduler: én 2-pakning per switch (samme utregning som switchene) når fiber er valgt
    $rule($c6, null, 1,  null, 44,   $fja,    'UACC-OM-SM-10G-D-2');

    $db->commit();
    if (setting('site_title') === null) set_setting('site_title', 'UniFi Spec');
}

/** Sletter alle produkter, kriterier og regler og legger inn standardoppsettet på nytt. */
function reset_to_defaults(): void {
    $db = db();
    $db->beginTransaction();
    foreach (['rules', 'options', 'criteria', 'products'] as $t) $db->exec("DELETE FROM $t");
    $db->exec("DELETE FROM sqlite_sequence WHERE name IN ('rules','options','criteria','products')");
    $db->commit();
    seed($db);
}

// ---------- Hjelpere ----------
function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'; }
function csrf_check(): void {
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) { http_response_code(400); exit('Ugyldig skjema (CSRF). Last siden på nytt.'); }
}
function flash(?string $msg = null, string $type = 'ok') {
    if ($msg !== null) { $_SESSION['flash'][] = [$type, $msg]; return null; }
    $f = $_SESSION['flash'] ?? []; unset($_SESSION['flash']); return $f;
}
// Enkel brute force-sperre: maks 5 feilede innlogginger per IP per 15 min
const LOGIN_MAX_FAILS = 5;
const LOGIN_WINDOW = 900;
function client_ip(): string { return (string)($_SERVER['REMOTE_ADDR'] ?? '0'); }
function login_blocked(): bool {
    db()->prepare('DELETE FROM login_attempts WHERE ts < ?')->execute([time() - LOGIN_WINDOW]);
    $st = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ?');
    $st->execute([client_ip()]);
    return (int)$st->fetchColumn() >= LOGIN_MAX_FAILS;
}
function login_failed(): void { db()->prepare('INSERT INTO login_attempts(ip, ts) VALUES(?, ?)')->execute([client_ip(), time()]); }
function login_reset(): void { db()->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([client_ip()]); }

function redirect(string $url): never { header('Location: ' . $url); exit; }

function num_or_null($v): ?float { $v = trim(str_replace(',', '.', (string)$v)); return $v === '' ? null : (float)$v; }
function fmt_num($v): string { return $v === null ? '' : rtrim(rtrim(number_format((float)$v, 2, ',', ''), '0'), ','); }
function fmt_price(float $v): string { return number_format($v, 0, ',', ' ') . ' ' . h(setting('currency', 'kr')); }

/** Beregn produktliste ut fra svar. $answers: criterion_id => option_id | tall */
function calculate(array $answers): array {
    $db = db();
    $chosen = []; // valgte option_id-er (for betingelser)
    foreach (db()->query("SELECT id FROM criteria WHERE type='choice' AND active=1") as $c) {
        if (!empty($answers[$c['id']])) $chosen[(int)$answers[$c['id']]] = true;
    }
    $rules = $db->query('SELECT r.*, c.type, c.title, c.unit, o.label AS opt_label, co.label AS cond_label, cc.title AS cond_title
        FROM rules r JOIN criteria c ON c.id=r.criterion_id AND c.active=1
        LEFT JOIN options o ON o.id=r.option_id LEFT JOIN options co ON co.id=r.cond_option_id
        LEFT JOIN criteria cc ON cc.id=co.criterion_id
        ORDER BY c.sort, c.id, r.id')->fetchAll();
    $lines = [];
    foreach ($rules as $r) {
        $cid = (int)$r['criterion_id'];
        if (!isset($answers[$cid]) || $answers[$cid] === '') continue;
        if ($r['cond_option_id'] && empty($chosen[(int)$r['cond_option_id']])) continue;
        $qty = 0; $why = '';
        if ($r['type'] === 'choice') {
            if ((int)$answers[$cid] !== (int)$r['option_id']) continue;
            $qty = (int)$r['qty'];
            $why = $r['title'] . ' → ' . $r['opt_label'];
        } else {
            $n = (float)$answers[$cid];
            if ($n <= 0) continue;
            if ($r['min_val'] !== null && $n < (float)$r['min_val']) continue;
            if ($r['max_val'] !== null && $n > (float)$r['max_val']) continue;
            $qty = (int)$r['qty'];
            if ($r['per_val'] !== null && (float)$r['per_val'] > 0) $qty *= (int)ceil($n / (float)$r['per_val']);
            $why = $r['title'] . ' → ' . fmt_num($n) . ' ' . $r['unit'];
        }
        if ($r['cond_label']) $why .= ' · ' . rtrim($r['cond_title'], '?') . ': ' . $r['cond_label'];
        if ($qty <= 0) continue;
        $pid = (int)$r['product_id'];
        $lines[$pid]['qty'] = ($lines[$pid]['qty'] ?? 0) + $qty;
        $lines[$pid]['why'][] = $why;
    }
    if (!$lines) return [];
    $in = implode(',', array_map('intval', array_keys($lines)));
    $out = [];
    foreach ($db->query("SELECT * FROM products WHERE id IN ($in) AND active=1 ORDER BY sort, name") as $p) {
        $out[] = $p + ['qty' => $lines[$p['id']]['qty'], 'why' => array_unique($lines[$p['id']]['why'])];
    }
    return $out;
}

// ---------- Layout ----------
function page_head(string $title, string $active = '', string $sub = ''): void {
    $site = setting('site_title', 'UniFi Spec'); ?>
<!DOCTYPE html>
<html lang="no">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($title) ?> – <?= h($site) ?></title>
<link rel="stylesheet" href="style.css">
<script src="theme.js"></script>
</head>
<body>
<main>
<div class="top">
  <a class="mark" href="index.php" title="<?= h($site) ?>"><svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round"><path d="M2 9a15 15 0 0 1 20 0"/><path d="M5.5 12.5a10 10 0 0 1 13 0"/><path d="M9 16a5 5 0 0 1 6 0"/><circle cx="12" cy="19.5" r="1.2" fill="#fff" stroke="none"/></svg></a>
  <div class="grow"><h1><?= h($site) ?></h1><?php if ($sub !== ''): ?><div class="sub"><?= h($sub) ?></div><?php endif; ?></div>
  <nav class="seg noprint">
    <a href="index.php" class="<?= $active === 'spec' ? 'on' : '' ?>">Spesifiser</a>
    <a href="admin.php" class="<?= $active === 'admin' ? 'on' : '' ?>">Admin</a>
  </nav>
  <button type="button" id="theme" class="icon noprint" title="Bytt lys/mørk"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/><path d="M12 3a9 9 0 0 1 0 18z" fill="currentColor"/></svg></button>
</div>
<?php foreach (flash() as [$t, $m]): ?><div class="flash <?= h($t) ?>"><?= h($m) ?></div><?php endforeach;
}
function page_foot(): void { ?>
</main>
<script src="app.js"></script>
</body>
</html>
<?php }
