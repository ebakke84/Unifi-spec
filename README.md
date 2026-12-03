# UniFi Spec

Et enkelt verktøy som lar selgere sette sammen en UniFi-bestilling uten teknisk kunnskap. Selgeren svarer på noen enkle spørsmål og får en ferdig liste med SKU-er og antall. Svarene kan for eksempel være WiFi 6 eller WiFi 7, areal i m² eller antall kablede enheter. Listen kan kopieres, lastes ned som CSV eller skrives ut.

Produkter, spørsmål (kriterier) og regler vedlikeholdes i et passordbeskyttet admin-panel.

- Laget i ren PHP med SQLite. Ingen Composer, ingen npm, ingen JS-rammeverk og ingen ekstern database.
- Streng Content-Security-Policy. All JavaScript ligger i `app.js`, uten inline-skript.
- Beskyttet mot CSRF på alle skjema. Session-cookie er satt med `HttpOnly`, `Secure` og `SameSite=Strict`.
- Innlogging sperres etter 5 feilede forsøk per IP per 15 minutter. Admin logges ut etter 2 timer uten aktivitet.
- Admin-passordet settes fra kommandolinjen. Ingen kan derfor «ta» admin-panelet før du har satt det opp.

---

## Innhold

| Fil / mappe | Innhold |
|---|---|
| `index.php` | Salgssiden (spørsmål og bestillingsliste) |
| `admin.php` | Admin-panel for produkter, kriterier, regler og innstillinger |
| `lib.php` | Database, beregning, sikkerhet, eksempeldata og layout |
| `config.php` | Stien til databasen (standard: `/var/lib/unifispec/unifispec.sqlite`) |
| `app.js`, `style.css` | Frontend |
| `bin/set-password.php` | CLI-skript som setter eller endrer admin-passordet |
| `deploy/nginx-unifispec.conf` | Ferdig nginx-oppsett |
| `deploy/php-fpm-unifispec.conf` | Egen, låst PHP-FPM-pool |

---

## Avhengigheter

Testet på Ubuntu 22.04/24.04 og Debian 12.

| Pakke | Hvorfor |
|---|---|
| `nginx` | Webserver |
| `php-fpm` (PHP **8.1 eller nyere**) | Kjører PHP-koden |
| `php-sqlite3` | PDO SQLite-driver (database) |
| `certbot` + `python3-certbot-nginx` | TLS-sertifikat fra Let's Encrypt |
| `git` | Henter og oppdaterer koden |
| `sqlite3` *(valgfri)* | Sikkerhetskopi fra kommandolinjen |

Ingen andre PHP-utvidelser er nødvendige. `pdo` og `session` følger med PHP.

---

## Sikker installasjon (nginx + PHP-FPM)

Eksemplene bruker domenet `spec.example.no`. Bytt det ut overalt.

### 1. Installer pakker

```bash
sudo apt update
sudo apt install nginx php-fpm php-sqlite3 certbot python3-certbot-nginx git sqlite3
php -v      # må være 8.1 eller nyere – noter versjonen (f.eks. 8.3)
```

### 2. Egen systembruker for appen

Appen kjører som egen bruker uten innlogging og uten hjemmemappe. Den er isolert fra andre nettsteder på serveren.

```bash
sudo useradd --system --no-create-home --shell /usr/sbin/nologin unifispec
```

### 3. Hent koden

Koden eies av `root` og er **kun lesbar** for appen. Selv om noen skulle få kjørt kode i PHP, kan de ikke endre filene.

```bash
sudo git clone https://github.com/ebakke84/Unifi-spec.git /var/www/unifispec
sudo chown -R root:root /var/www/unifispec
sudo find /var/www/unifispec -type d -exec chmod 755 {} \;
sudo find /var/www/unifispec -type f -exec chmod 644 {} \;
```

> Er repoet privat, bruk en *deploy key* (les-tilgang) eller `gh repo clone`.

### 4. Datamappe utenfor webroot

Dette er den eneste mappen appen kan skrive til.

```bash
sudo install -d -o unifispec -g unifispec -m 750 /var/lib/unifispec /var/lib/unifispec/sessions
sudo install -d -o unifispec -g unifispec -m 750 /var/log/unifispec
```

### 5. PHP-FPM-pool

```bash
PHPV=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
sudo cp /var/www/unifispec/deploy/php-fpm-unifispec.conf /etc/php/$PHPV/fpm/pool.d/unifispec.conf
sudo php-fpm$PHPV -t && sudo systemctl reload php$PHPV-fpm
ls -l /run/php/unifispec.sock     # skal eies av www-data
```

Hva poolen gjør:

- Kjører som `unifispec`, ikke `www-data`.
- `open_basedir` gir PHP tilgang bare til `/var/www/unifispec` og `/var/lib/unifispec`.
- Sessions lagres i appens egen mappe, adskilt fra andre PHP-apper.
- Disse er slått av: `display_errors`, `allow_url_fopen`, `file_uploads` og funksjoner som kjører systemkommandoer (`exec`, `shell_exec` osv.).

### 6. TLS-sertifikat

DNS for domenet må peke på serveren før du kjører dette.

```bash
sudo certbot certonly --nginx -d spec.example.no
```

Certbot setter selv opp automatisk fornying (`systemctl list-timers | grep certbot`).

### 7. nginx

```bash
sudo cp /var/www/unifispec/deploy/nginx-unifispec.conf /etc/nginx/sites-available/unifispec
sudo sed -i 's/spec.example.no/DITT.DOMENE.no/g' /etc/nginx/sites-available/unifispec
sudo ln -s /etc/nginx/sites-available/unifispec /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
```

Hva oppsettet gjør:

- HTTP sendes videre til HTTPS. Oppsettet bruker bare TLS 1.2/1.3 og sender HSTS.
- **Bare** `index.php`, `admin.php`, `style.css` og `app.js` kan nås fra nett. Alt annet gir 404, også `lib.php`, `config.php`, `bin/`, `deploy/`, `.git/` og `README.md`.
- POST mot `admin.php` er begrenset til 20 forespørsler per minutt per IP. Dette kommer i tillegg til sperren i selve appen.
- `server_tokens off`, og forespørsler kan være maks 64 kB.

> **Anbefalt:** begrens `admin.php` til internt nett eller VPN. Fjern `#` foran `allow`/`deny` i `location = /admin.php` og tilpass til dine nett. Salgssiden kan fortsatt være åpen.
>
> Skal også **salgssiden** bare være intern, legg samme `allow`/`deny` inn i `location = /index.php`. Du kan også bruke `auth_basic` på hele `server`-blokken.

### 8. Sett admin-passord

Kjør skriptet som `unifispec`, slik at databasen får riktig eier:

```bash
sudo -u unifispec php /var/www/unifispec/bin/set-password.php
```

Databasen opprettes med eksempeldata første gang. Logg inn på `https://DITT.DOMENE.no/admin.php`.

Har du glemt passordet, kjører du samme kommando på nytt. Kommandoen nullstiller også eventuelle innloggingssperrer.

### 9. Sjekk at alt er låst

```bash
D=https://DITT.DOMENE.no
for f in lib.php config.php bin/set-password.php README.md .git/config deploy/nginx-unifispec.conf; do
  printf '%-32s %s\n' "$f" "$(curl -s -o /dev/null -w '%{http_code}' $D/$f)"
done                                  # alle skal gi 404
curl -sI $D/ | grep -iE 'strict-transport|content-security|x-frame'
sudo ls -l /var/lib/unifispec          # unifispec.sqlite eid av unifispec, 640/644
```

---

## Oppdatering

```bash
cd /var/www/unifispec
sudo git pull
sudo systemctl reload php$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')-fpm
```

Databaseskjemaet oppdateres automatisk ved neste sidevisning. Endringer i `deploy/` må kopieres inn manuelt, som i steg 5 og 7.

## Sikkerhetskopi

```bash
# Konsistent kopi mens appen kjører
sudo -u unifispec sqlite3 /var/lib/unifispec/unifispec.sqlite ".backup '/var/lib/unifispec/backup-$(date +%F).sqlite'"
```

Du kan også laste ned alle produkter, kriterier og regler som JSON under **Admin → Innstillinger**.

Gjenoppretting gjør du ved å stoppe PHP-FPM, legge kopien tilbake som `unifispec.sqlite` (eier `unifispec`) og starte PHP-FPM igjen.

---

## Slik fungerer reglene

- **Kriterium** er et spørsmål selgeren svarer på. Det finnes to typer:
  - **Valg**: avkrysning (Ja/Nei eller egne svaralternativ).
  - **Tall**: f.eks. m², antall brukere eller kablede enheter.
- **Regel** bestemmer hvilke produkter et svar gir, og hvor mange.
  - For valg: «Når svaret er X → gi N × produkt».
  - For tall: «Når tallet er fra–til → gi N × produkt». Feltet **Per** gir N per påbegynte enhet. Eksempel: Per = 120 og 300 m² gir 3 stk.
  - **Kun hvis** (valgfritt) lar regelen slå inn bare når et annet spørsmål har et bestemt svar. Slik kan areal-spørsmålet gi U6-Pro ved WiFi 6 og U7-Pro ved WiFi 7.
- Hvis flere regler gir samme produkt, legges antallene sammen. Under hver linje står det hvorfor produktet er med.
- Når du sletter et produkt eller et svaralternativ, slettes også reglene som bruker det. Produkter og kriterier kan også bare slås av («Aktiv»).

## Eksempeldata

Ved første oppstart legges det inn 5 kriterier og 11 produkter: gateway, switcher 8/16/24/48, WiFi 6/7 og utendørs-AP. **Sjekk SKU-er og tommelfingerregler mot gjeldende UniFi-sortiment før appen tas i bruk.** Alt kan endres eller slettes i admin-panelet.

## Lokal testing

```bash
export UNIFISPEC_DB=/tmp/unifispec-test/db.sqlite
printf 'testpassord1234\ntestpassord1234\n' | php bin/set-password.php
php -S 127.0.0.1:8080
# http://127.0.0.1:8080/index.php og /admin.php
```

`php -S` er kun for testing. Bruk aldri den innebygde serveren i drift.
