<?php
// Konfigurasjon for UniFi Spec.
return [
    // SQLite-databasen. Skal ligge UTENFOR webroot, i en mappe kun PHP-FPM-brukeren kan skrive til.
    // Kan overstyres med miljøvariabelen UNIFISPEC_DB (f.eks. i PHP-FPM-poolen eller ved testing).
    'db_path' => getenv('UNIFISPEC_DB') ?: '/var/lib/unifispec/unifispec.sqlite',
];
