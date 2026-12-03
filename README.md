# UniFi Spec

Et enkelt verktøy som lar selgere sette sammen en UniFi-bestilling uten teknisk kunnskap. Selgeren svarer på noen enkle spørsmål og får en ferdig liste med SKU-er og antall. Svarene kan for eksempel være WiFi 6 eller WiFi 7, areal i m² eller antall kablede enheter. Listen kan kopieres, lastes ned som CSV eller skrives ut.

Produkter, spørsmål (kriterier) og regler vedlikeholdes i et passordbeskyttet admin-panel.

- Laget i ren PHP med SQLite. Ingen Composer, ingen npm, ingen JS-rammeverk og ingen ekstern database.
- Streng Content-Security-Policy. All JavaScript ligger i `app.js`, uten inline-skript.
- Beskyttet mot CSRF på alle skjema. Session-cookie er satt med `HttpOnly`, `Secure` og `SameSite=Strict`.
- Innlogging sperres etter 5 feilede forsøk per IP per 15 minutter. Admin logges ut etter 2 timer uten aktivitet.
- Admin-passordet settes fra kommandolinjen. Ingen kan derfor «ta» admin-panelet før du har satt det opp.
- `install.sh` setter opp alt med ett skript: nginx, PHP-FPM, TLS, rettigheter og passord. Admin er låst som standard.

**Kom i gang:** `git clone … && cd Unifi-spec && sudo ./install.sh`. Se [Installasjon](#installasjon).

---

## Innhold

| Fil / mappe | Innhold |
|---|---|
| `install.sh` | Installerer og oppdaterer alt på Ubuntu/Debian med nginx |
| `index.php` | Salgssiden (spørsmål og bestillingsliste) |
| `admin.php` | Admin-panel for produkter, kriterier, regler og innstillinger |
| `lib.php` | Database, beregning, sikkerhet, eksempeldata og layout |
| `config.php` | Stien til databasen (standard: `/var/lib/unifispec/unifispec.sqlite`) |
| `app.js`, `style.css` | Frontend |
| `bin/set-password.php` | CLI-skript som setter eller endrer appens admin-passord |
| `deploy/` | Maler for nginx, PHP-FPM-pool og logrotate (brukes av `install.sh`) |

---

## Krav

- **Ubuntu 26.04** (fungerer også på 24.04 og Debian 12/13)
- **nginx installert fra apt** (`sudo apt install nginx`)
- Et **DNS-navn** som peker på serveren, med **port 80 og 443 åpne inn**. Port 80 trengs til Let's Encrypt. Har du eget sertifikat, trengs bare 443.

Skriptet installerer resten selv med apt:

| Pakke | Hvorfor |
|---|---|
| `php-fpm` (PHP 8.1+) | Kjører PHP-koden |
| `php-sqlite3` | PDO SQLite-driver (database) |
| `certbot` | TLS-sertifikat fra Let's Encrypt (hoppes over med `--cert/--key`) |
| `sqlite3`, `openssl`, `curl` | Sikkerhetskopi, passord-hashing og kontroll etter installasjon |

Det trengs ingen Composer, npm eller ekstern database.

---

## Installasjon

```bash
sudo apt install git
git clone https://github.com/ebakke84/Unifi-spec.git ~/unifi-spec
cd ~/unifi-spec
sudo ./install.sh
```

Skriptet spør om:

1. **Domene**, f.eks. `spec.firma.no`.
2. **E-post til Let's Encrypt.** Den er valgfri og brukes til varsler om sertifikater som snart utløper.
3. **Om hele nettstedet skal begrenses til IP-nett.** Tomt svar betyr at salgssiden er åpen.
4. **Om admin skal begrenses til IP-nett**, f.eks. kontornett eller VPN.
5. **Basic auth foran admin.** Dette er standard. Brukernavn og passord settes i nginx.
6. **Admin-passord i selve appen.**

Tomt svar på et passordspørsmål betyr at skriptet genererer et sterkt passord og viser det én gang.

Alt kan også gis som flagg, f.eks. for automatisering:

```bash
sudo ./install.sh --domain spec.firma.no --email drift@firma.no \
                  --admin-allow "10.0.0.0/8,192.168.10.0/24"
```

| Flagg | Betydning |
|---|---|
| `--domain NAVN` | Domenet siden skal ligge på |
| `--email ADRESSE` | E-post til Let's Encrypt |
| `--site-allow LISTE` | Begrens **hele** nettstedet til IP-nett (kommaseparert) |
| `--admin-allow LISTE` | Begrens `admin.php` til IP-nett |
| `--no-basic-auth` | Ikke bruk basic auth (krever `--admin-allow` eller `--site-allow`) |
| `--basic-auth-user NAVN` | Brukernavn for basic auth (standard `admin`) |
| `--cert FIL --key FIL` | Bruk eget sertifikat, f.eks. wildcard, i stedet for Let's Encrypt |
| `--reconfigure` | Endre lagrede valg (domene, tilgang osv.) |
| `--reset-passwords` | Sett nytt basic auth- og admin-passord |
| `--uninstall [--purge]` | Fjern appen. Med `--purge` slettes også database, logger og systembruker |

Valgene lagres i `/etc/unifispec/install.conf` (root, 600).

### Tilgang til admin – standard er låst

Skriptet nekter å sette opp admin åpent mot internett. Minst én av disse må være på:

| Oppsett | Hvordan |
|---|---|
| **Basic auth** (standard) | nginx krever eget brukernavn og passord **før** forespørselen når PHP. Etterpå kommer appens egen innlogging, så det blir to passord. |
| **IP-begrensning** | `--admin-allow` slipper bare inn kontornett/VPN. Kan kombineres med basic auth. Da må begge krav oppfylles. |
| **Hele siden intern** | `--site-allow` gjelder både salgssiden og admin. Dette er tryggest når bare egne selgere skal bruke siden. |

Hvis du virkelig vil ha admin uten noen nginx-beskyttelse, finnes `--admin-open`. Det frarådes.

### Hva skriptet gjør

| Steg | Resultat |
|---|---|
| Systembruker | `unifispec` uten innlogging og uten hjemmemappe. Appen kjører isolert fra andre nettsteder. |
| Kode | Bare appfilene kopieres til `/var/www/unifispec`. De eies av `root` og er skrivebeskyttet (644/755), så appen kan ikke endre sin egen kode. `.git`, `deploy/`, README og skript kommer ikke med. |
| Data | `/var/lib/unifispec` (750, `unifispec`) holder database og sessions utenfor webroot. Dette er den eneste mappen appen kan skrive til. |
| PHP-FPM | Egen pool som kjører som `unifispec`, med `open_basedir` og uten `display_errors`, `allow_url_fopen`, filopplasting eller `exec`/`shell_exec` m.fl. |
| TLS | Let's Encrypt via `certbot --webroot`, med automatisk fornying og reload av nginx. Alternativt eget sertifikat. |
| nginx | HTTP sendes videre til HTTPS. Oppsettet bruker TLS 1.2/1.3 og HSTS. **Bare** `index.php`, `admin.php`, `style.css` og `app.js` kan nås, og alt annet gir 404. Admin har rate limiting og beskyttelse som valgt over. Access-loggen skrives **uten query-string**, så kundenavn og svar ikke havner i loggen. Skriptet kjører `nginx -t` før reload og legger tilbake forrige konfig hvis testen feiler. |
| Basic auth | Passordet lagres som SHA-512-crypt i `/etc/nginx/unifispec.htpasswd` (root:www-data 640). |
| Admin-passord | Settes med `bin/set-password.php` som `unifispec`, slik at databasen får riktig eier. |
| Logrotate | PHP-feilloggen i `/var/log/unifispec` roteres ukentlig. |
| Kontroll | Skriptet sjekker til slutt at interne filer (`lib.php`, `config.php`, `.git` osv.) **ikke** kan nås, og at admin svarer 401/403 uten innlogging. |

Bruker serveren `ufw`, må web være åpnet: `sudo ufw allow 'Nginx Full'`. Skriptet varsler hvis det mangler.

---

## Oppdatering

```bash
cd ~/unifi-spec
git pull
sudo ./install.sh
```

Lagrede valg og passord beholdes, og databaseskjemaet oppdateres automatisk. Koden byttes ut i én operasjon, så siden aldri står halvveis oppdatert.

Glemt passord? Kjør `sudo ./install.sh --reset-passwords`.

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
