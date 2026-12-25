<?php
// UniFi Spec – kommandolinje for brukere og innstillinger.
// Brukes av install.sh. Kjør som samme bruker som PHP-FPM-poolen, slik at databasen får riktig eier:
//   sudo -u unifispec php /var/www/unifispec/bin/cli.php <kommando> [argumenter]
//
//   user:list                    Vis administratorer
//   user:add NAVN                Ny administrator (passord fra stdin)
//   user:passwd NAVN             Nytt passord (passord fra stdin)
//   user:del NAVN                Slett administrator (ikke den siste)
//   user:count                   Antall administratorer
//   user:exists NAVN             Avslutt med 0 hvis brukeren finnes, ellers 1
//   setting:get NØKKEL           Vis innstilling (site_title, currency)
//   setting:set NØKKEL VERDI     Endre innstilling
//   catalog:reset                Tilbakestill produkter, spørsmål og regler til standard
//
// Passord: fra terminal spørres det to ganger (skjult); ellers leses én linje fra stdin.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../lib.php';

const SETTINGS = ['site_title' => 'Sidetittel', 'currency' => 'Valuta'];

function out(string $s): void { fwrite(STDOUT, $s . "\n"); }
function fail(string $s, int $code = 1): never { fwrite(STDERR, "Feil: $s\n"); exit($code); }

function read_password(): string {
    $tty = stream_isatty(STDIN);
    $ask = function (string $prompt) use ($tty): string {
        if ($tty) { fwrite(STDOUT, $prompt); shell_exec('stty -echo'); }
        $v = fgets(STDIN);
        if ($tty) { shell_exec('stty echo'); fwrite(STDOUT, "\n"); }
        if ($v === false) fail('fikk ikke passord på stdin');
        return rtrim($v, "\r\n");
    };
    $pw = $ask('Passord (minst ' . PASSWORD_MIN . ' tegn): ');
    if ($tty && $ask('Gjenta passord: ') !== $pw) fail('passordene er ikke like');
    if (strlen($pw) < PASSWORD_MIN) fail('passordet må være minst ' . PASSWORD_MIN . ' tegn');
    return $pw;
}

function need_user_arg(array $argv): string {
    $u = $argv[2] ?? '';
    if (!preg_match(USERNAME_RE, $u)) fail('ugyldig brukernavn (bokstaver, tall, punktum, bindestrek, understrek – maks 32 tegn)');
    return $u;
}

$cmd = $argv[1] ?? '';
switch ($cmd) {
    case 'user:list':
        $rows = db()->query('SELECT username, created, last_login FROM users ORDER BY username')->fetchAll();
        if (!$rows) { out('(ingen administratorer)'); break; }
        foreach ($rows as $r) {
            out(sprintf('%-24s opprettet %s, sist innlogget %s', $r['username'], date('Y-m-d', (int)$r['created']),
                $r['last_login'] ? date('Y-m-d H:i', (int)$r['last_login']) : 'aldri'));
        }
        break;

    case 'user:exists':
        exit(user_find(need_user_arg($argv)) ? 0 : 1);

    case 'user:count':
        out((string)user_count());
        break;

    case 'user:add':
        $u = need_user_arg($argv);
        if (user_find($u)) fail("brukeren «{$u}» finnes allerede (bruk user:passwd for nytt passord)");
        $pw = read_password();
        db()->prepare('INSERT INTO users(username,hash,created) VALUES(?,?,?)')->execute([$u, password_hash($pw, PASSWORD_DEFAULT), time()]);
        out("Administrator «{$u}» opprettet.");
        break;

    case 'user:passwd':
        $u = need_user_arg($argv);
        $row = user_find($u) ?? fail("finner ikke brukeren «{$u}»");
        $pw = read_password();
        user_set_password($row['username'], $pw);
        db()->prepare('DELETE FROM login_attempts WHERE who = ? COLLATE NOCASE')->execute([$row['username']]);
        out("Nytt passord satt for «{$row['username']}». Eventuell innloggingssperre er nullstilt.");
        break;

    case 'user:del':
        $u = need_user_arg($argv);
        $row = user_find($u) ?? fail("finner ikke brukeren «{$u}»");
        if (user_count() <= 1) fail('kan ikke slette den siste administratoren');
        db()->prepare('DELETE FROM users WHERE id = ?')->execute([$row['id']]);
        out("Administrator «{$row['username']}» slettet.");
        break;

    case 'setting:get':
        $k = $argv[2] ?? '';
        if (!isset(SETTINGS[$k])) fail('ukjent innstilling – gyldige: ' . implode(', ', array_keys(SETTINGS)));
        out((string)setting($k, $k === 'site_title' ? 'UniFi Spec' : 'kr'));
        break;

    case 'setting:set':
        $k = $argv[2] ?? ''; $v = trim($argv[3] ?? '');
        if (!isset(SETTINGS[$k])) fail('ukjent innstilling – gyldige: ' . implode(', ', array_keys(SETTINGS)));
        if ($v === '' || mb_strlen($v) > 80) fail('verdien må være 1–80 tegn');
        set_setting($k, $v);
        out(SETTINGS[$k] . " satt til «{$v}».");
        break;

    case 'catalog:reset':
        reset_to_defaults();
        out('Produkter, spørsmål og regler er tilbakestilt til standardoppsettet.');
        break;

    default:
        fail("ukjent kommando «{$cmd}». Se toppen av " . basename(__FILE__) . ' for bruk.', 2);
}
