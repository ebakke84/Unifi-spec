# Unifi-spec

UniFi Spec bruker PHP, SQLite og JavaScript uten byggetrinn. Se `index.php`, `lib.php` og `app.js` for bestillingsflyten.

## Arbeidsflyt

- Sjekk `git status` først og les relevante deler av `README.md`. Bevar andres lokale endringer.
- Hold hemmeligheter og reelle kundedata utenfor Git. Bruk lokale testdata som standard.
- Oppdater README når bruksmåten endres. Oppgi hvilke kontroller du kjørte og hva som gjenstår.

## Kontekst og sikkerhet

- Les kun filer og dokumentasjon relevante for oppgaven; unngå full repoanalyse med mindre det er nødvendig.
- Gjør små, målrettede endringer. Kjør relevante tester og utvid testdekningen ved behov.
- Unngå unødvendig kommandoutskrift og hold svar korte.
- Ikke rull ut eller endre produksjonssystemer eller nettverksutstyr uten eksplisitt godkjenning.
- Behold ren PHP/SQLite uten Composer, npm eller rammeverk; bevar CSP, CSRF og admin-tilgangskontroll.

## Kontroll

Kjør `php -l` på endrede PHP-filer og `node --check app.js` ved behov. Prøv en tom bestilling og en bestilling med flere produktlinjer mot lokale testdata.
