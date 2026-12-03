<?php
// Setter (eller endrer) admin-passordet fra kommandolinjen.
// Kjør som samme bruker som PHP-FPM-poolen, slik at databasen får riktig eier:
//   sudo -u unifispec php /var/www/unifispec/bin/set-password.php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../lib.php';

function ask(string $prompt): string {
    fwrite(STDOUT, $prompt);
    $tty = stream_isatty(STDIN);
    if ($tty) shell_exec('stty -echo');
    $v = rtrim((string)fgets(STDIN), "\r\n");
    if ($tty) { shell_exec('stty echo'); fwrite(STDOUT, "\n"); }
    return $v;
}

$pw = ask('Nytt admin-passord (minst 12 tegn): ');
if (strlen($pw) < 12) { fwrite(STDERR, "For kort passord.\n"); exit(1); }
if (ask('Gjenta passord: ') !== $pw) { fwrite(STDERR, "Passordene er ikke like.\n"); exit(1); }

set_setting('admin_hash', password_hash($pw, PASSWORD_DEFAULT));
db()->exec('DELETE FROM login_attempts');
fwrite(STDOUT, 'Admin-passord satt. Database: ' . cfg('db_path') . "\n");
