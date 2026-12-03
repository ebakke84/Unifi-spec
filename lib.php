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
        ['UCG-Ultra', 'Cloud Gateway Ultra', 'Ruter', 'Liten ruter/brannmur for små kontorer (opptil ca. 30 brukere).', 10],
        ['UCG-Max', 'Cloud Gateway Max', 'Ruter', 'Ruter/brannmur for små og mellomstore kontorer.', 11],
        ['UDM-Pro-Max', 'Dream Machine Pro Max', 'Ruter', 'Rackmontert ruter/brannmur for større kontorer med mye trafikk.', 12],
        ['USW-Lite-8-PoE', 'Switch Lite 8 PoE', 'Switch', '8-ports switch, 4 porter gir strøm (PoE) til f.eks. tilgangspunkt.', 20],
        ['USW-Lite-16-PoE', 'Switch Lite 16 PoE', 'Switch', '16-ports switch, 8 porter med strøm (PoE).', 21],
        ['USW-Pro-Max-24-PoE', 'Switch Pro Max 24 PoE', 'Switch', '24-ports rackswitch med strøm (PoE) til tilgangspunkt, telefoner og kameraer.', 22],
        ['USW-Pro-Max-48-PoE', 'Switch Pro Max 48 PoE', 'Switch', '48-ports rackswitch med strøm (PoE).', 23],
        ['U6-Pro', 'U6 Pro', 'Trådløst', 'WiFi 6 tilgangspunkt for tak. Dekker ca. 100–150 m².', 30],
        ['U6-Mesh', 'U6 Mesh', 'Trådløst', 'WiFi 6 tilgangspunkt for utendørs bruk.', 31],
        ['U7-Pro', 'U7 Pro', 'Trådløst', 'WiFi 7 tilgangspunkt for tak. Nyeste standard, best ytelse.', 32],
        ['U7-Outdoor', 'U7 Outdoor', 'Trådløst', 'WiFi 7 tilgangspunkt for utendørs bruk.', 33],
    ];
    $pid = [];
    foreach ($products as $r) { $p->execute($r); $pid[$r[0]] = (int)$db->lastInsertId(); }

    $c = $db->prepare('INSERT INTO criteria(title,help,type,unit,sort) VALUES(?,?,?,?,?)');
    $o = $db->prepare('INSERT INTO options(criterion_id,label,sort) VALUES(?,?,?)');
    $r = $db->prepare('INSERT INTO rules(criterion_id,option_id,min_val,max_val,per_val,cond_option_id,product_id,qty) VALUES(?,?,?,?,?,?,?,?)');

    // 1. Ruter
    $c->execute(['Hvor stor er bedriften?', 'Velg ut fra antall ansatte/brukere på stedet.', 'choice', '', 10]);
    $c1 = (int)$db->lastInsertId();
    $o->execute([$c1, 'Liten (opptil ca. 30 brukere)', 1]); $o1a = (int)$db->lastInsertId();
    $o->execute([$c1, 'Mellomstor (30–150 brukere)', 2]); $o1b = (int)$db->lastInsertId();
    $o->execute([$c1, 'Stor (over 150 brukere)', 3]); $o1c = (int)$db->lastInsertId();
    $o->execute([$c1, 'Kunden har allerede brannmur (f.eks. FortiGate)', 4]);
    $r->execute([$c1, $o1a, null, null, null, null, $pid['UCG-Ultra'], 1]);
    $r->execute([$c1, $o1b, null, null, null, null, $pid['UCG-Max'], 1]);
    $r->execute([$c1, $o1c, null, null, null, null, $pid['UDM-Pro-Max'], 1]);

    // 2. WiFi-standard
    $c->execute(['Hvilken WiFi-standard ønsker kunden?', 'WiFi 6 holder for de fleste. WiFi 7 er nyest og raskest, men dyrere.', 'choice', '', 20]);
    $c2 = (int)$db->lastInsertId();
    $o->execute([$c2, 'WiFi 6 (rimeligst)', 1]); $w6 = (int)$db->lastInsertId();
    $o->execute([$c2, 'WiFi 7 (nyest, best ytelse)', 2]); $w7 = (int)$db->lastInsertId();
    $o->execute([$c2, 'Ikke behov for WiFi', 3]);

    // 3. Areal → antall AP
    $c->execute(['Hvor stort areal innendørs skal ha WiFi?', 'Omtrentlig areal. Ett tilgangspunkt per ca. 120 m².', 'number', 'm²', 30]);
    $c3 = (int)$db->lastInsertId();
    $r->execute([$c3, null, 1, null, 120, $w6, $pid['U6-Pro'], 1]);
    $r->execute([$c3, null, 1, null, 120, $w7, $pid['U7-Pro'], 1]);

    // 4. Utendørs
    $c->execute(['Trenger kunden WiFi utendørs?', 'F.eks. uteområde, lager-gård eller parkering.', 'choice', '', 40]);
    $c4 = (int)$db->lastInsertId();
    $o->execute([$c4, 'Ja', 1]); $ja = (int)$db->lastInsertId();
    $o->execute([$c4, 'Nei', 2]);
    $r->execute([$c4, $ja, null, null, null, $w6, $pid['U6-Mesh'], 1]);
    $r->execute([$c4, $ja, null, null, null, $w7, $pid['U7-Outdoor'], 1]);

    // 5. Kablede enheter → switch
    $c->execute(['Hvor mange enheter skal kobles til med kabel?', 'Tell PC-er, skrivere, IP-telefoner, kameraer OG tilgangspunkter.', 'number', 'enheter', 50]);
    $c5 = (int)$db->lastInsertId();
    $r->execute([$c5, null, 1, 6, null, null, $pid['USW-Lite-8-PoE'], 1]);
    $r->execute([$c5, null, 7, 14, null, null, $pid['USW-Lite-16-PoE'], 1]);
    $r->execute([$c5, null, 15, 22, null, null, $pid['USW-Pro-Max-24-PoE'], 1]);
    $r->execute([$c5, null, 23, null, 44, null, $pid['USW-Pro-Max-48-PoE'], 1]);

    $db->commit();
    set_setting('site_title', 'UniFi Spec');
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
    $rules = $db->query('SELECT r.*, c.type, c.title, c.unit, o.label AS opt_label, co.label AS cond_label
        FROM rules r JOIN criteria c ON c.id=r.criterion_id AND c.active=1
        LEFT JOIN options o ON o.id=r.option_id LEFT JOIN options co ON co.id=r.cond_option_id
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
        if ($r['cond_label']) $why .= ' (' . $r['cond_label'] . ')';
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
function page_head(string $title, string $active = ''): void {
    $site = setting('site_title', 'UniFi Spec'); ?>
<!DOCTYPE html>
<html lang="no">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($title) ?> – <?= h($site) ?></title>
<link rel="stylesheet" href="style.css">
</head>
<body>
<header class="top">
  <a class="brand" href="index.php"><span class="dot"></span><?= h($site) ?></a>
  <nav>
    <a href="index.php" class="<?= $active === 'spec' ? 'on' : '' ?>">Spesifiser</a>
    <a href="admin.php" class="<?= $active === 'admin' ? 'on' : '' ?>">Admin</a>
  </nav>
</header>
<main>
<?php foreach (flash() as [$t, $m]): ?><div class="flash <?= h($t) ?>"><?= h($m) ?></div><?php endforeach;
}
function page_foot(): void { ?>
</main>
<script src="app.js"></script>
</body>
</html>
<?php }
