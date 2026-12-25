# UniFi Spec

Et enkelt verktøy som lar selgere sette sammen en UniFi-bestilling uten teknisk kunnskap. Selgeren svarer på noen enkle spørsmål og får en ferdig liste med SKU-er og antall. Svarene kan for eksempel være WiFi 6 eller WiFi 7, areal i m² eller antall kablede enheter. Listen kan kopieres, lastes ned som CSV eller skrives ut.

Produkter, spørsmål (kriterier) og regler vedlikeholdes i et passordbeskyttet admin-panel.

- Laget i ren PHP med SQLite. Ingen Composer, ingen npm, ingen JS-rammeverk og ingen ekstern database.
- Streng Content-Security-Policy. All JavaScript ligger i `app.js`, uten inline-skript.
- Beskyttet mot CSRF på alle skjema. Session-cookie er satt med `HttpOnly`, `Secure` og `SameSite=Strict`.
- Innlogging sperres etter 5 feilede forsøk per IP per 15 minutter. Admin logges ut etter 2 timer uten aktivitet.
- Admin har egen innloggingsside med brukernavn og passord, flere administratorer og sperre etter 5 feil per IP og per brukernavn. Første administrator lages fra kommandolinjen, så ingen kan «ta» admin-panelet før du har satt det opp.
- `install.sh` setter opp alt med ett skript: nginx, PHP-FPM, SSL eller Cloudflare/proxy, rettigheter og passord. Admin er låst som standard. Skriptet sjekker konflikter først, så det kan kjøres trygt på en server med andre nettsteder.

**Kom i gang:** `git clone … && cd Unifi-spec && sudo ./install.sh --check && sudo ./install.sh`. Se [Installasjon](#installasjon).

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
| `bin/cli.php` | Kommandolinje for administratorer og app-innstillinger (brukes av `install.sh`) |
| `deploy/` | Maler for PHP-FPM-pool og logrotate. nginx-konfigen genereres av `install.sh`. |

---

## Krav

- **Ubuntu 26.04** (fungerer også på 24.04 og Debian 12/13)
- **nginx installert fra apt** (`sudo apt install nginx`)
- Et **DNS-navn** for siden

Skriptet installerer selv det som mangler, med `apt --no-upgrade`. Pakker som allerede er installert, oppgraderes aldri.

| Pakke | Hvorfor | Når |
|---|---|---|
| `php-fpm` (PHP 8.1+) | Kjører PHP-koden | Bare hvis ingen PHP-FPM ≥ 8.1 finnes. Ellers brukes eksisterende versjon. |
| `php<versjon>-sqlite3` | PDO SQLite-driver | Hvis den mangler for valgt PHP-versjon |
| `certbot` | Let's Encrypt | Bare med `--tls letsencrypt`, og bare hvis certbot ikke finnes fra før (apt eller snap) |
| `sqlite3`, `curl` | Sikkerhetskopi og kontroll | Hvis de mangler |

---

## Installasjon

```bash
sudo apt install git
git clone https://github.com/ebakke84/Unifi-spec.git ~/unifi-spec
cd ~/unifi-spec
sudo ./install.sh --check     # anbefalt først: kontroller + plan, endrer ingenting
sudo ./install.sh
```

Skriptet stiller noen enkle spørsmål med nummererte valg. Trykk Enter for å velge forslaget i [klammer]:

1. **Hvilken nettadresse skal siden ha?** F.eks. `spec.firma.no`. Skriver du `https://` eller `/` på slutten, fjernes det automatisk.
2. **Hvordan skal siden nås fra internett?**
   1. Direkte til serveren – gratis sertifikat fra Let's Encrypt *(vanligst)*
   2. Via Cloudflare – med Cloudflare Origin-sertifikat på serveren *(anbefalt med Cloudflare)*
   3. Via Cloudflare – uten sertifikat på serveren
   4. Direkte til serveren – med eget sertifikat, f.eks. firmaets wildcard
   5. Via en annen proxy eller lastbalanserer
   6. Kun test – vanlig http uten kryptering
3. **Hvor ligger sertifikatet?** Bare ved valg 2 og 4. Skriptet sjekker at filene finnes.
4. **Hvem skal kunne åpne salgssiden?** Alle på internett, eller bare fra bestemte IP-adresser.
5. **Hvem skal kunne åpne admin-innloggingen?** Samme som salgssiden, eller bare fra bestemte IP-adresser.
6. **Brukernavn og passord** for første administrator.

Deretter vises en **oppsummering** av hva som blir gjort. Ingenting endres før du svarer ja. Passord kan du skrive inn selv, eller trykke Enter for å få et sterkt passord laget automatisk. Det vises bare én gang.

### SSL og proxy – velg ett oppsett

| Oppsett | Kommando | Merknad |
|---|---|---|
| **Direkte på nett, Let's Encrypt** | `--tls letsencrypt` | Standard. Port 80 og 443 må være åpne inn. |
| **Eget sertifikat** | `--tls custom --cert /etc/ssl/... --key /etc/ssl/...` | Sertifikat og nøkkel sjekkes: gyldig PEM, at de hører sammen, ikke utløpt og domenet. |
| **Cloudflare, Full (strict)** ⭐ | `--proxy cloudflare --tls custom --cert … --key …` | **Anbefalt bak Cloudflare.** Bruk et Cloudflare Origin Certificate, slik at trafikken er kryptert hele veien. |
| **Cloudflare, Flexible** | `--proxy cloudflare --tls none` | Ingen SSL på serveren. Trafikken mellom Cloudflare og serveren er ukryptert, så skriptet advarer. |
| **Annen proxy / load balancer** | `--proxy other --trusted-proxies "10.0.0.5"` | Ekte klient-IP hentes fra `X-Forwarded-For`. Kan kombineres med alle SSL-valg. |

**Bak proxy gjør skriptet i tillegg dette:**
- **Ekte klient-IP:** henter klientens IP fra `CF-Connecting-IP` eller `X-Forwarded-For`, men bare fra proxyens IP-nett. Uten dette ville IP-begrensning, rate limiting og innloggingssperre bare sett proxyens IP.
- **Origin-lås (standard):** trafikk som ikke kommer fra proxyen, avvises (`444`). Ingen kan dermed gå rundt Cloudflare ved å bruke serverens IP direkte. Slå av med `--no-origin-lock`.
- **Cloudflare-IP-nett:** hentes fra cloudflare.com ved hver kjøring, med en innebygd liste som reserve. Kjør skriptet av og til for å holde listen oppdatert.
- **HTTPS bak proxyen:** med `--tls none` får PHP vite at forespørselen opprinnelig var HTTPS, ut fra `X-Forwarded-Proto` fra proxyen. Da blir session-cookien fortsatt `Secure`.

Med `--tls none` uten proxy stopper skriptet, fordi passord da ville gått ukryptert. `--insecure-http` overstyrer dette, men bare for test.

### Alle flagg

Alt kan styres fra `install.sh` – du trenger ikke redigere filer eller bruke admin-panelet for oppsettet. `sudo ./install.sh --help` viser det samme.

**Installasjon og oppdatering**

| Flagg | Betydning |
|---|---|
| *(ingen)* | Første gang: installer. Senere: oppdater med lagrede valg |
| `--check` | Kjør alle kontroller og vis planen – **endrer ingenting** |
| `-y`, `--yes` | Ikke spør om bekreftelse (påkrevd ved ikke-interaktiv kjøring) |
| `--reconfigure` | Spør om alle innstillinger på nytt |
| `--show-config` | Vis lagrede valg, app-innstillinger og administratorer |
| `--uninstall [--purge]` | Fjern appen (`--purge`: også database, logger, systembruker) |

**Domene, SSL og proxy**

| Flagg | Betydning |
|---|---|
| `--domain NAVN` | Domenet |
| `--tls letsencrypt\|custom\|none` | SSL-valg (se over) |
| `--cert FIL --key FIL` | Sertifikat/nøkkel for `--tls custom` |
| `--email ADRESSE` | E-post til Let's Encrypt |
| `--proxy none\|cloudflare\|other` | Proxy foran serveren |
| `--trusted-proxies LISTE` | IP-nett til proxyen ved `--proxy other` |
| `--origin-lock` / `--no-origin-lock` | Avvis / tillat trafikk utenom proxyen |

**Tilgang**

| Flagg | Betydning |
|---|---|
| `--site-allow LISTE` / `--no-site-allow` | Begrens **hele** nettstedet til IP-nett / fjern begrensningen |
| `--admin-allow LISTE` / `--no-admin-allow` | Begrens admin til IP-nett / fjern begrensningen |
| `--insecure-http` / `--no-insecure-http` | Tillat `--tls none` uten proxy (kun test) / slå av |

**Administratorer**

| Flagg | Betydning |
|---|---|
| `--admin-user NAVN` | Brukernavn for første administrator ved installasjon (standard `admin`) |
| `--list-admins` | Vis administratorer |
| `--add-admin NAVN` | Legg til administrator |
| `--admin-password NAVN` | Sett nytt passord (nullstiller også innloggingssperren for brukeren) |
| `--remove-admin NAVN` | Slett administrator (den siste kan ikke slettes) |
| `--password-stdin` | Les passordet fra stdin i stedet for å spørre |

**App**

| Flagg | Betydning |
|---|---|
| `--site-title TEKST` | Sidetittel |
| `--currency TEKST` | Valuta for veiledende priser |
| `--reset-catalog` | Tilbakestill produkter, spørsmål og regler til standardoppsettet |

Eksempler:

```bash
sudo ./install.sh --add-admin kari                    # spør om passord
echo 'Et-langt-passord-123' | sudo ./install.sh --add-admin ola --password-stdin
sudo ./install.sh --admin-password kari               # glemt passord
sudo ./install.sh --admin-allow "203.0.113.10/32" --yes
sudo ./install.sh --no-admin-allow --yes
sudo ./install.sh --site-title "Firma UniFi Spec" --currency NOK --yes
```

Eksempel på ikke-interaktiv kjøring bak Cloudflare:

```bash
sudo ./install.sh --yes --domain spec.firma.no --proxy cloudflare \
     --tls custom --cert /etc/ssl/cf-origin.pem --key /etc/ssl/private/cf-origin.key \
     --admin-allow "10.0.0.0/8"
```

Valgene lagres i `/etc/unifispec/install.conf` (root, 600) og brukes ved neste kjøring.

### Innlogging til admin

Admin har en egen innloggingsside med **brukernavn og passord**. Det finnes ingen nettleser-popup (basic auth).

- Flere administratorer, administrert med `--add-admin`, `--admin-password` og `--remove-admin`. Hver administrator kan også bytte sitt eget passord under **Admin → Innstillinger**.
- Passord må være minst 12 tegn og lagres som hash.
- Etter 5 feilede forsøk sperres innloggingen i 15 minutter, både for IP-adressen og for brukernavnet. Den siste stopper også forsøk fra mange IP-er mot samme bruker.
- nginx har i tillegg rate limiting på admin, og admin logges ut etter 2 timer uten aktivitet.
- Vil du begrense hvem som i det hele tatt ser innloggingssiden, bruk `--admin-allow` med kontorets eller VPN-ens IP-er.

---

## Trygg på en server med andre nettsteder

Skriptet er laget for å kunne kjøres på en server som allerede har andre nettsteder og PHP-apper. **Før noe endres** kjører det disse kontrollene, og stopper med en forklaring hvis noe ikke stemmer:

| Kontroll | Stopper hvis … |
|---|---|
| OS og verktøy | ikke Ubuntu/Debian, eller systemd/`ss`/`openssl` mangler |
| nginx fra apt | nginx mangler, ikke er fra apt, eller mangler `sites-enabled` eller `snippets/fastcgi-php.conf` |
| **Eksisterende nginx-oppsett** | `nginx -t` feiler allerede. Skriptet bygger ikke videre på et ødelagt oppsett. |
| **Domenet** | et annet nettsted allerede har samme `server_name`. Sjekken dekker også oppsett på én linje og over flere linjer. |
| **nginx-navn** | zone-, map-, geo- eller log_format-navnene skriptet bruker (`unifispec_*`), finnes i annen konfig |
| **Porter** | et annet program enn nginx (f.eks. apache2) lytter på 80/443 |
| **PHP** | eksisterende PHP-FPM-oppsett feiler `php-fpm -t`, eller all PHP-FPM er eldre enn 8.1 |
| **PHP-FPM-pool** | poolnavnet `unifispec` eller socketen finnes i en annen pool |
| **Filer og bruker** | `/var/www/unifispec`, `/var/lib/unifispec`, systembrukeren `unifispec` o.l. finnes uten å være laget av skriptet |
| **Egne filer endret** | nginx-, pool- eller logrotate-filen mangler skriptets markør (er manuelt endret eller tilhører noe annet) |
| SSL | eget sertifikat er ugyldig, utløpt eller ikke passer til nøkkelen |
| Valg | ugyldig domene, IP-nett eller e-post; admin ville blitt åpent; ukryptert HTTP uten proxy |

**Det skriptet aldri gjør:**
- endrer `nginx.conf`, `php.ini`, andre nettsteder, andre PHP-pooler eller default-siten
- oppgraderer eksisterende pakker. Alle installasjoner bruker `apt --no-upgrade`.
- restarter tjenester. nginx og PHP-FPM får bare *graceful reload*, så andre nettsteder får ikke brudd.
- endrer brannmuren. Skriptet sier bare fra hvis ufw blokkerer.
- rører andre Let's Encrypt-sertifikater. Det bruker `certbot --webroot --cert-name <domene>`.

**Hvis noe feiler underveis:**
- Ny nginx- eller PHP-FPM-konfig testes med `nginx -t` / `php-fpm -t` før reload. Feiler testen, legges forrige versjon tilbake, og ingenting lastes.
- Installasjonen registreres før første endring. En ny kjøring av `sudo ./install.sh` fullfører den derfor etter at feilen er rettet.
- Koden byttes ut i én operasjon (`mv`), så siden står aldri halvveis oppdatert.

### Hva skriptet setter opp

| Del | Resultat |
|---|---|
| Systembruker | `unifispec` uten innlogging. Appen kjører isolert fra andre nettsteder. |
| Kode | `/var/www/unifispec`, kun appfilene, eid av root og skrivebeskyttet (644/755) |
| Data | `/var/lib/unifispec` (750, `unifispec`): database og sessions, utenfor webroot |
| PHP-FPM | Egen pool for `unifispec` med `open_basedir`. `display_errors`, `allow_url_fopen`, filopplasting og `exec`/`shell_exec` m.fl. er av. |
| nginx | Egen fil `sites-available/unifispec`. **Bare** `index.php`, `admin.php`, `style.css`, `app.js` og `theme.js` kan nås, og alt annet gir 404. Sikkerhetsheadere og HSTS (ved SSL) er på, og admin har rate limiting. Access-loggen er **uten query-string**, så kundenavn ikke havner i loggen. |
| Logrotate | `/etc/logrotate.d/unifispec` for PHP-feilloggen |
| Kontroll | Til slutt sjekker skriptet at interne filer **ikke** kan nås, og at admin krever innlogging. |

---

## Oppdatering

```bash
cd ~/unifi-spec
git pull
sudo ./install.sh
```

Lagrede valg, passord og database beholdes, og databaseskjemaet oppdateres automatisk. Bak Cloudflare oppdateres også listen over IP-nett.

- **Endre oppsett** (f.eks. fra Let's Encrypt til Cloudflare): `sudo ./install.sh --reconfigure`
- **Glemt passord:** `sudo ./install.sh --admin-password NAVN` (se `--list-admins`)
- **Oppgradert fra en versjon med basic auth?** Skriptet fjerner basic auth automatisk, og det gamle admin-passordet blir brukeren `admin`.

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

## PoE-kontroll

Bestillingslisten viser en PoE-kontroll som sammenligner WiFi-punktene med switchene:

- **Effekt:** maks forbruk for alle WiFi-punkter mot samlet PoE-budsjett (W)
- **PoE-porter:** antall WiFi-punkter mot antall PoE-porter
- **PoE++-porter:** enheter som krever PoE++ (U7-Pro-XGS) mot antall PoE++-porter

Holder det ikke, vises et varsel med forslag. Kontrollen tar bare med WiFi-punkter; kameraer, telefoner o.l. kommer i tillegg.
PoE-verdiene ligger på hvert produkt og kan endres i admin (felt for switch: budsjett, porter, herav PoE++; for enhet: forbruk og om den krever PoE++).

## Eksempeldata

Ved første oppstart legges standardoppsettet inn: brannmur (UCG-Fiber / UXG-Fiber), WiFi 6 (U6-Pro, U6-Mesh-Pro), WiFi 7 (U7-Pro-XG, U7-Pro-XGS), switcher (USW-Lite-8-PoE, USW-Pro og USW-Pro-Max 24/48 PoE, USW-Aggregation, USW-WAN-RJ45) og fibermoduler (UACC-OM-SM-10G-D-2). Selgeren oppgir antall WiFi-punkter (inne/ute) og antall 8-, 24- og 48-ports switcher. Under **Admin → Innstillinger → Tilbakestill** kan du laste standardoppsettet inn på nytt.

## Lokal testing

```bash
export UNIFISPEC_DB=/tmp/unifispec-test/db.sqlite
echo 'testpassord1234' | php bin/cli.php user:add admin
php -S 127.0.0.1:8080
# http://127.0.0.1:8080/index.php og /admin.php
```

`php -S` er kun for testing. Bruk aldri den innebygde serveren i drift.
