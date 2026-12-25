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
if (!empty($_SESSION['uid']) && time() - ($_SESSION['last'] ?? 0) > ADMIN_IDLE_SECONDS) unset($_SESSION['uid'], $_SESSION['uname']);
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
CREATE TABLE IF NOT EXISTS users (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  username TEXT NOT NULL UNIQUE COLLATE NOCASE,
  hash TEXT NOT NULL,
  created INTEGER NOT NULL,
  last_login INTEGER
);
SQL);
    // Sperre også per brukernavn (lagt til senere)
    $la = array_column($db->query('PRAGMA table_info(login_attempts)')->fetchAll(), 'name');
    if (!in_array('who', $la, true)) $db->exec("ALTER TABLE login_attempts ADD COLUMN who TEXT NOT NULL DEFAULT ''");
    // Tidligere versjoner hadde ett felles admin-passord – flytt det til brukeren «admin»
    $old = $db->query("SELECT v FROM settings WHERE k='admin_hash'")->fetchColumn();
    if ($old !== false && !(int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn()) {
        $db->prepare('INSERT INTO users(username,hash,created) VALUES(?,?,?)')->execute(['admin', $old, time()]);
        $db->exec("DELETE FROM settings WHERE k='admin_hash'");
    }
    // PoE-data (lagt til senere – legges på eksisterende databaser)
    $have = array_column($db->query('PRAGMA table_info(products)')->fetchAll(), 'name');
    foreach ([
        'poe_budget'   => 'REAL',     // switch: totalt PoE-budsjett i W
        'poe_ports'    => 'INTEGER',  // switch: antall PoE-porter totalt
        'poe_pp_ports' => 'INTEGER',  // switch: hvorav PoE++ (802.3bt)
        'poe_draw'     => 'REAL',     // enhet: maks forbruk i W
        'poe_pp'       => 'INTEGER',  // enhet: krever PoE++ (1/0)
    ] as $col => $type) {
        if (!in_array($col, $have, true)) $db->exec("ALTER TABLE products ADD COLUMN $col $type");
    }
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
    $p = $db->prepare('INSERT INTO products(sku,name,category,description,sort,poe_budget,poe_ports,poe_pp_ports,poe_draw,poe_pp) VALUES(?,?,?,?,?,?,?,?,?,?)');
    // sku, navn, kategori, beskrivelse, rekkefølge, PoE-budsjett W, PoE-porter, herav PoE++, forbruk W, krever PoE++
    $products = [
        // Brannmur / gateway
        ['UCG-Fiber', 'Cloud Gateway Fiber', 'Brannmur', 'Brannmur med innebygd UniFi-kontroller. 10G WAN, 4 × 2,5G-porter. For kunder som styres lokalt.', 10, null, null, null, null, 0],
        ['UXG-Fiber', 'Gateway Fiber', 'Brannmur', 'Brannmur uten egen kontroller – styres fra vår sentrale/hostede UniFi-kontroller. 10G WAN, 4 × 2,5G-porter.', 11, null, null, null, null, 0],
        // Trådløst
        ['U6-Pro', 'U6 Pro', 'Trådløst', 'WiFi 6 tilgangspunkt for tak, innendørs. Maks 13W (PoE).', 20, null, null, null, 13, 0],
        ['U6-Mesh-Pro', 'U6 Mesh Pro', 'Trådløst', 'WiFi 6 tilgangspunkt for utendørs bruk (vegg/stolpe, værbestandig). Maks 9W (PoE).', 21, null, null, null, 9, 0],
        ['U7-Pro-XG', 'U7 Pro XG', 'Trådløst', 'WiFi 7 tilgangspunkt for tak, innendørs (2x2). Passer de fleste kontorer. Maks 22W (PoE+).', 22, null, null, null, 22, 0],
        ['U7-Pro-XGS', 'U7 Pro XGS', 'Trådløst', 'WiFi 7 tilgangspunkt for tak, innendørs (4x4). For mange brukere på samme sted. Maks 29W – krever PoE++-port.', 23, null, null, null, 29, 1],
        // Switcher
        ['USW-Lite-8-PoE', 'Switch Lite 8 PoE (52W)', 'Switch', '8-ports switch, 4 porter med PoE+ (52W totalt). Ingen fiberport.', 29, 52, 4, 0, null, 0],
        ['USW-Pro-24-PoE', 'Switch Pro 24 PoE (400W)', 'Switch', '24 PoE-porter (16 PoE+, 8 PoE++), 2 × 10G SFP+.', 30, 400, 24, 8, null, 0],
        ['USW-Pro-48-PoE', 'Switch Pro 48 PoE (600W)', 'Switch', '48 PoE-porter (40 PoE+, 8 PoE++), 4 × 10G SFP+.', 31, 600, 48, 8, null, 0],
        ['USW-Pro-Max-24-PoE', 'Switch Pro Max 24 PoE (400W)', 'Switch', '24 PoE-porter (8 PoE+, 16 PoE++), 8 × 2,5G, Etherlighting, 2 × 10G SFP+.', 32, 400, 24, 16, null, 0],
        ['USW-Pro-Max-48-PoE', 'Switch Pro Max 48 PoE (720W)', 'Switch', '48 PoE-porter (32 PoE+, 16 PoE++), 16 × 2,5G, Etherlighting, 4 × 10G SFP+.', 33, 720, 48, 16, null, 0],
        ['USW-Aggregation', 'Switch Aggregation', 'Switch', 'Kjerneswitch med 8 × 10G fiberporter. Kobler sammen flere switcher/tekniske rom med fiber.', 34, null, null, null, null, 0],
        ['USW-WAN-RJ45', 'WAN Switch RJ45', 'Switch', 'ISP-switch: kobler to brannmurer i HA (Shadow Mode) til én internettlinje. Krever gatewayer som støtter Shadow Mode.', 35, null, null, null, null, 0],
        ['UACC-OM-SM-10G-D-2', '10G Single-Mode fibermodul (2-pakning)', 'Tilbehør', 'To SFP+-moduler for én fiberlink (én i hver ende). Single-mode, LC-kontakt, opptil 10 km.', 40, null, null, null, null, 0],
    ];
    $pid = [];
    foreach ($products as $row) { $p->execute($row); $pid[$row[0]] = (int)$db->lastInsertId(); }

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
    // «Én per stk» for tallspørsmål: fra 1, per 1
    $each = function (int $cid, ?int $cond, string $sku) use ($rule): void { $rule($cid, null, 1, null, 1, $cond, $sku); };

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

    // 3. WiFi-punkter innendørs
    $c3 = $crit('Hvor mange WiFi-punkter innendørs?', 'Antall tilgangspunkter i tak. Modellen velges ut fra WiFi-valget over.', 'number', 'stk', 30);
    $each($c3, $w6,  'U6-Pro');
    $each($c3, $w7,  'U7-Pro-XG');
    $each($c3, $w7s, 'U7-Pro-XGS');

    // 4. WiFi-punkter utendørs
    $c4 = $crit('Hvor mange WiFi-punkter utendørs?', 'F.eks. uteområde, lager-gård eller parkering. 0 hvis ingen.', 'number', 'stk', 40);
    $each($c4, null, 'U6-Mesh-Pro');

    // 5. Switch-serie (gjelder 24- og 48-portere)
    $c5 = $crit('Hvilken switch-serie for 24- og 48-portere?', 'Pro Max har flere PoE++-porter (16), 2,5G-porter og lysende porter. Pro 48 har mindre PoE (600W mot 720W).', 'choice', '', 50);
    $pro    = $opt($c5, 'Pro Max (anbefalt)', 1);
    $proStd = $opt($c5, 'Pro (rimeligst)', 2);

    // 9. Fiber (opprettes før switchreglene fordi de bruker svaret)
    $c9 = $crit('Skal flere tekniske rom eller etasjer kobles sammen med fiber?', 'Velg ja hvis det blir switcher på mer enn ett sted i bygget. Fibermoduler legges til automatisk (én 2-pakning per 24/48-porter).', 'choice', '', 90);
    $fja = $opt($c9, 'Ja', 1);
    $opt($c9, 'Nei', 2);
    $rule($c9, $fja, null, null, null, null, 'USW-Aggregation');

    // 6–8. Antall switcher – selger taster antall av hver størrelse
    $c6 = $crit('Hvor mange 8-ports switcher?', 'Små switcher, f.eks. på et kontor eller møterom. 4 porter med PoE+ (52W totalt).', 'number', 'stk', 60);
    $each($c6, null, 'USW-Lite-8-PoE');

    $c7 = $crit('Hvor mange 24-ports switcher?', '', 'number', 'stk', 70);
    $each($c7, $pro,    'USW-Pro-Max-24-PoE');
    $each($c7, $proStd, 'USW-Pro-24-PoE');
    $each($c7, $fja,    'UACC-OM-SM-10G-D-2');

    $c8 = $crit('Hvor mange 48-ports switcher?', '', 'number', 'stk', 80);
    $each($c8, $pro,    'USW-Pro-Max-48-PoE');
    $each($c8, $proStd, 'USW-Pro-48-PoE');
    $each($c8, $fja,    'UACC-OM-SM-10G-D-2');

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
// Brute force-sperre: maks 5 feilede innlogginger per IP, og per brukernavn, per 15 min
const LOGIN_MAX_FAILS = 5;
const LOGIN_WINDOW = 900;
function client_ip(): string { return (string)($_SERVER['REMOTE_ADDR'] ?? '0'); }
function login_blocked(string $user = ''): bool {
    db()->prepare('DELETE FROM login_attempts WHERE ts < ?')->execute([time() - LOGIN_WINDOW]);
    $st = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ?');
    $st->execute([client_ip()]);
    if ((int)$st->fetchColumn() >= LOGIN_MAX_FAILS) return true;
    if ($user === '') return false;
    $st = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE who = ? COLLATE NOCASE');
    $st->execute([$user]);
    return (int)$st->fetchColumn() >= LOGIN_MAX_FAILS;
}
function login_failed(string $user = ''): void { db()->prepare('INSERT INTO login_attempts(ip, ts, who) VALUES(?, ?, ?)')->execute([client_ip(), time(), $user]); }
function login_reset(string $user = ''): void {
    db()->prepare('DELETE FROM login_attempts WHERE ip = ? OR (who <> \'\' AND who = ? COLLATE NOCASE)')->execute([client_ip(), $user]);
}

// ---------- Brukere ----------
const USERNAME_RE = '/^[A-Za-z0-9._-]{1,32}$/';
const PASSWORD_MIN = 12;
function user_find(string $username): ?array {
    $st = db()->prepare('SELECT * FROM users WHERE username = ?');
    $st->execute([$username]);
    return $st->fetch() ?: null;
}
function user_count(): int { return (int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn(); }
function user_set_password(string $username, string $pw): void {
    db()->prepare('UPDATE users SET hash = ? WHERE username = ?')->execute([password_hash($pw, PASSWORD_DEFAULT), $username]);
}
/** Innlogget bruker – null hvis ikke innlogget eller brukeren er slettet. */
function current_user(): ?array {
    static $u = false;
    if ($u !== false) return $u;
    if (empty($_SESSION['uid'])) return $u = null;
    $st = db()->prepare('SELECT * FROM users WHERE id = ?');
    $st->execute([(int)$_SESSION['uid']]);
    $u = $st->fetch() ?: null;
    if (!$u) unset($_SESSION['uid'], $_SESSION['uname']);
    return $u;
}

function redirect(string $url): never { header('Location: ' . $url); exit; }

function num_or_null($v): ?float { $v = trim(str_replace(',', '.', (string)$v)); return $v === '' ? null : (float)$v; }
function fmt_num($v): string { return $v === null ? '' : rtrim(rtrim(number_format((float)$v, 2, ',', ''), '0'), ','); }
function fmt_price(float $v): string { return number_format($v, 0, ',', ' ') . ' ' . h(setting('currency', 'kr')); }

/** Beregn produktliste ut fra svar. $answers: criterion_id => option_id | tall */
/**
 * PoE-kontroll for en beregnet liste: sammenligner forbruk og behov for porter/PoE++
 * hos enhetene (WiFi-punkter) med budsjett og porter på switchene.
 */
function poe_check(array $lines): ?array {
    $budget = $ports = $ppPorts = $draw = $devices = $ppDevices = 0;
    foreach ($lines as $p) {
        $q = (int)$p['qty'];
        $budget  += $q * (float)($p['poe_budget'] ?? 0);
        $ports   += $q * (int)($p['poe_ports'] ?? 0);
        $ppPorts += $q * (int)($p['poe_pp_ports'] ?? 0);
        if ((float)($p['poe_draw'] ?? 0) > 0) {
            $draw += $q * (float)$p['poe_draw'];
            $devices += $q;
            if (!empty($p['poe_pp'])) $ppDevices += $q;
        }
    }
    if ($devices === 0 && $budget == 0) return null;
    $issues = [];
    if ($devices > 0 && $budget == 0) {
        $issues[] = "Ingen PoE-switch er valgt, men $devices WiFi-punkt trenger strøm. Legg til switcher.";
    } else {
        if ($draw > $budget) $issues[] = sprintf('For lite PoE-effekt: WiFi-punktene trenger opptil %s W, switchene gir %s W. Legg til en switch til, eller bytt til en med større PoE-budsjett (Pro Max 48: 720 W).', fmt_num($draw), fmt_num($budget));
        if ($devices > $ports) $issues[] = "For få PoE-porter: $devices WiFi-punkt, men bare $ports PoE-porter på switchene.";
        if ($ppDevices > $ppPorts) $issues[] = "U7-Pro-XGS krever PoE++-port: $ppDevices stk, men bare $ppPorts PoE++-porter. Pro Max-switchene har 16 PoE++-porter hver, Pro har 8 – legg til en switch eller velg Pro Max.";
    }
    return [
        'budget' => $budget, 'draw' => $draw, 'pct' => $budget > 0 ? (int)round($draw / $budget * 100) : null,
        'ports' => $ports, 'devices' => $devices, 'pp_ports' => $ppPorts, 'pp_devices' => $ppDevices,
        'issues' => $issues,
    ];
}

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
