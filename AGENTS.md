# Unifi-spec

UniFi Spec bruker PHP, SQLite og JavaScript uten byggetrinn. Se `index.php`, `lib.php` og `app.js` for bestillingsflyten.

## Arbeidsflyt

- Les `README.md` og sjekk `git status` først. Bevar andres lokale endringer.
- Hold hemmeligheter og reelle kundedata utenfor Git. Bruk lokale testdata som standard.
- Oppdater README når bruksmåten endres. Oppgi hvilke kontroller du kjørte og hva som gjenstår.

## Kontroll

Kjør `php -l` på endrede PHP-filer og `node --check app.js` ved behov. Prøv en tom bestilling og en bestilling med flere produktlinjer mot lokale testdata.
