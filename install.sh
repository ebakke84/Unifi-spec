#!/usr/bin/env bash
# UniFi Spec – installasjon og oppdatering
# For Ubuntu (laget for 26.04) / Debian med nginx installert fra apt.
# Laget for å kunne kjøres på en server med andre nettsteder og PHP-apper:
# skriptet sjekker konflikter først, viser en plan og endrer ingenting før du bekrefter.
#
#   sudo ./install.sh --check        # kun kontroller + plan, endrer ingenting
#   sudo ./install.sh                # installer (spør om det som trengs)
#   sudo ./install.sh                # senere: oppdater med lagrede valg
#   sudo ./install.sh --help
set -Eeuo pipefail
umask 022

# ---------- Faste navn og stier ----------
readonly MARKER="Administreres av UniFi Spec install.sh"
readonly APP_USER=unifispec
readonly APP_DIR=/var/www/unifispec
readonly DATA_DIR=/var/lib/unifispec
readonly LOG_DIR=/var/log/unifispec
readonly ACME_DIR=/var/www/letsencrypt
readonly CONF_DIR=/etc/unifispec
readonly CONF_FILE=$CONF_DIR/install.conf
readonly HTPASSWD=/etc/nginx/unifispec.htpasswd
readonly NGINX_SITE=/etc/nginx/sites-available/unifispec
readonly NGINX_LINK=/etc/nginx/sites-enabled/unifispec
readonly LOGROTATE=/etc/logrotate.d/unifispec
readonly FPM_SOCK=/run/php/unifispec.sock
readonly DB=$DATA_DIR/unifispec.sqlite
SRC_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
readonly SRC_DIR
readonly APP_FILES=(index.php admin.php lib.php config.php app.js theme.js style.css bin/cli.php)
# Navn vi bruker i nginx sin felles http-kontekst – må ikke finnes fra før
readonly NGINX_NAMES='unifispec_(post_key|post|admin|ssl|noquery|from_proxy|https)'

# Reserveliste hvis Cloudflare sine IP-lister ikke kan hentes (https://www.cloudflare.com/ips/)
readonly CF_FALLBACK="173.245.48.0/20,103.21.244.0/22,103.22.200.0/22,103.31.4.0/22,141.101.64.0/18,108.162.192.0/18,190.93.240.0/20,188.114.96.0/20,197.234.240.0/22,198.41.128.0/17,162.158.0.0/15,104.16.0.0/13,104.24.0.0/14,172.64.0.0/13,131.0.72.0/22,2400:cb00::/32,2606:4700::/32,2803:f800::/32,2405:b500::/32,2405:8100::/32,2a06:98c0::/29,2c0f:f248::/32"

# ---------- Valg (flagg, spørsmål eller lagret i $CONF_FILE) ----------
DOMAIN=""
TLS=""                 # letsencrypt | custom | none
EMAIL=""
CERT="" KEY=""
PROXY=""               # none | cloudflare | other
TRUSTED_PROXIES=""     # for PROXY=other
ORIGIN_LOCK=yes        # bak proxy: avvis trafikk som ikke kommer fra proxyen
SITE_ALLOW=""
ADMIN_ALLOW=""
ADMIN_USER=admin      # brukernavn for første administrator
SITE_TITLE=""          # app-innstillinger (lagres i databasen, ikke i install.conf)
CURRENCY=""
PASSWORD_STDIN=no
ACTION="" ACTION_ARG=""
INSECURE_HTTP=no
PHPV=""

CHECK_ONLY=no RECONFIGURE=no ASSUME_YES=no UNINSTALL=no PURGE=no
INSTALLED=no
declare -A SET=()      # hvilke valg som er gitt som flagg (vinner over lagrede)
PLAN=() PKGS=() GENERATED=() WARNINGS=()
PROXY_CIDRS=""
HAVE_IPV6=yes
SSL_CERT="" SSL_KEY=""

# ---------- Utskrift ----------
if [[ -t 1 ]]; then B=$'\e[1m' D=$'\e[2m' G=$'\e[32m' Y=$'\e[33m' R=$'\e[31m' N=$'\e[0m'; else B= D= G= Y= R= N=; fi
step() { echo; echo "${B}==> $*${N}"; }
ok()   { echo "  ${G}✓${N} $*"; }
warn() { echo "  ${Y}!${N} $*"; WARNINGS+=("$*"); }
info() { echo "    $*"; }
die()  { echo; echo "${R}STOPP:${N} $*" >&2; exit 1; }
trap 'echo "${R}Uventet feil på linje $LINENO:${N} $BASH_COMMAND" >&2; exit 1' ERR
interactive() { [[ -t 0 ]]; }

usage() {
cat <<EOF
Bruk: sudo $0 [valg]

Installasjon og oppdatering
  (ingen valg)               Første gang: installer (spør om det som trengs). Senere: oppdater med lagrede valg.
  --check                    Kjør alle kontroller og vis plan – endrer ingenting
  -y, --yes                  Ikke spør om bekreftelse (for automatisering)
  --reconfigure              Spør om alle innstillinger på nytt
  --show-config              Vis lagrede valg, app-innstillinger og administratorer
  --uninstall [--purge]      Fjern appen (--purge: også database, logger og systembruker)

Domene og SSL
  --domain NAVN              Domenet siden skal ligge på
  --tls letsencrypt          Sertifikat fra Let's Encrypt (standard)
  --tls custom --cert F --key F
                             Eget sertifikat, f.eks. Cloudflare Origin Certificate eller wildcard
  --tls none                 Ingen SSL på serveren (kun port 80) – for bruk bak Cloudflare/proxy
  --email ADRESSE            E-post til Let's Encrypt

Proxy foran serveren
  --proxy none               Ingen proxy (standard)
  --proxy cloudflare         Cloudflare: ekte klient-IP fra CF-Connecting-IP
  --proxy other --trusted-proxies LISTE
                             Annen reverse proxy / load balancer (X-Forwarded-For)
  --origin-lock              Avvis trafikk som ikke kommer via proxyen (standard bak proxy)
  --no-origin-lock           Tillat også trafikk direkte til serveren (frarådes)

Tilgang (IP-nett kommaseparert, IPv4/IPv6)
  --site-allow LISTE         Begrens HELE nettstedet til IP-nett
  --no-site-allow            Fjern begrensningen – salgssiden åpen for alle
  --admin-allow LISTE        Begrens admin til IP-nett
  --no-admin-allow           Fjern begrensningen – innloggingssiden åpen for alle
  --insecure-http            Tillat HTTP uten SSL og uten proxy (kun for test)
  --no-insecure-http         Slå av igjen

Administratorer (innlogging med brukernavn og passord)
  --admin-user NAVN          Brukernavn for første administrator ved installasjon (standard: admin)
  --list-admins              Vis administratorer
  --add-admin NAVN           Legg til administrator
  --admin-password NAVN      Sett nytt passord (nullstiller også innloggingssperre)
  --remove-admin NAVN        Slett administrator (ikke den siste)
  --password-stdin           Les passordet fra stdin i stedet for å spørre (for automatisering)

App
  --site-title TEKST         Sidetittel (vises øverst og i fanen)
  --currency TEKST           Valuta for veiledende priser (standard: kr)
  --reset-catalog            Tilbakestill produkter, spørsmål og regler til standardoppsettet

Lagrede valg: $CONF_FILE
EOF
}

set_action() {
    [[ -z $ACTION ]] || die "bare én av --list-admins/--add-admin/--admin-password/--remove-admin/--show-config/--reset-catalog om gangen"
    ACTION=$1; ACTION_ARG=${2-}
}
parse_args() {
    while [[ $# -gt 0 ]]; do
        case "$1" in
            --check)            CHECK_ONLY=yes ;;
            -y|--yes)           ASSUME_YES=yes ;;
            --reconfigure)      RECONFIGURE=yes ;;
            --uninstall)        UNINSTALL=yes ;;
            --purge)            PURGE=yes ;;
            --domain)           DOMAIN=${2:?}; SET[DOMAIN]=1; shift ;;
            --tls)              TLS=${2:?}; SET[TLS]=1; shift ;;
            --email)            EMAIL=${2:?}; SET[EMAIL]=1; shift ;;
            --cert)             CERT=${2:?}; SET[CERT]=1; shift ;;
            --key)              KEY=${2:?}; SET[KEY]=1; shift ;;
            --proxy)            PROXY=${2:?}; SET[PROXY]=1; shift ;;
            --trusted-proxies)  TRUSTED_PROXIES=${2:?}; SET[TRUSTED_PROXIES]=1; shift ;;
            --origin-lock)      ORIGIN_LOCK=yes; SET[ORIGIN_LOCK]=1 ;;
            --no-origin-lock)   ORIGIN_LOCK=no; SET[ORIGIN_LOCK]=1 ;;
            --site-allow)       SITE_ALLOW=${2:?}; SET[SITE_ALLOW]=1; shift ;;
            --no-site-allow)    SITE_ALLOW=""; SET[SITE_ALLOW]=1 ;;
            --admin-allow)      ADMIN_ALLOW=${2:?}; SET[ADMIN_ALLOW]=1; shift ;;
            --no-admin-allow)   ADMIN_ALLOW=""; SET[ADMIN_ALLOW]=1 ;;
            --insecure-http)    INSECURE_HTTP=yes; SET[INSECURE_HTTP]=1 ;;
            --no-insecure-http) INSECURE_HTTP=no; SET[INSECURE_HTTP]=1 ;;
            --admin-user)       ADMIN_USER=${2:?}; shift ;;
            --password-stdin)   PASSWORD_STDIN=yes ;;
            --site-title)       SITE_TITLE=${2:?}; shift ;;
            --currency)         CURRENCY=${2:?}; shift ;;
            --list-admins)      set_action list-admins ;;
            --add-admin)        set_action add-admin "${2:?}"; shift ;;
            --admin-password)   set_action admin-password "${2:?}"; shift ;;
            --remove-admin)     set_action remove-admin "${2:?}"; shift ;;
            --show-config)      set_action show-config ;;
            --reset-catalog)    set_action reset-catalog ;;
            --reset-passwords)  die "--reset-passwords er erstattet av --admin-password NAVN (se --list-admins)" ;;
            --no-basic-auth|--admin-open)
                                echo "Merk: $1 trengs ikke lenger – basic auth er erstattet av innloggingssiden. Ignorert." ;;
            --basic-auth-user)  echo "Merk: --basic-auth-user trengs ikke lenger. Ignorert."; shift ;;
            -h|--help)          usage; exit 0 ;;
            *) die "ukjent valg: $1 (se --help)" ;;
        esac
        shift
    done
    if [[ -n $CERT && -z $TLS ]]; then TLS=custom; SET[TLS]=1; fi
    return 0
}

# ---------- Små hjelpere ----------
gen_pw()       { local s; s=$(openssl rand -base64 48 | tr -dc 'A-Za-z0-9'); printf '%s' "${s:0:20}"; }
pkg_installed(){ local st; st=$(dpkg-query -W -f='${Status}' "$1" 2>/dev/null || true); [[ $st == *'install ok installed'* ]]; }
has_marker()   { [[ -f $1 ]] && grep -q "$MARKER" "$1"; }
nginx_version(){ local v; v=$(nginx -v 2>&1 || true); [[ $v =~ ([0-9]+\.[0-9]+\.[0-9]+) ]] && echo "${BASH_REMATCH[1]}"; return 0; }
version_ge()   { local x; x=$(printf '%s\n' "$2" "$1" | sort -V); [[ ${x%%$'\n'*} == "$2" ]]; }
plan()         { PLAN+=("$*"); }
csv_items()    { local IFS=','; local -a a; read -ra a <<<"$1"; local x; for x in "${a[@]}"; do x=${x// /}; [[ -n $x ]] && echo "$x"; done; return 0; }

valid_domain() { [[ $1 =~ ^([A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,63}$ ]]; }
valid_cidr()   {
    local ip=${1%/*} pfx=""; [[ $1 == */* ]] && pfx=${1#*/}
    if [[ $ip =~ ^([0-9]{1,3})\.([0-9]{1,3})\.([0-9]{1,3})\.([0-9]{1,3})$ ]]; then
        local o; for o in "${BASH_REMATCH[@]:1}"; do (( 10#$o <= 255 )) || return 1; done
        [[ -z $pfx ]] || { [[ $pfx =~ ^[0-9]{1,2}$ ]] && (( 10#$pfx <= 32 )); }
    elif [[ $ip =~ ^[0-9A-Fa-f:]+$ && $ip == *:* ]]; then
        [[ -z $pfx ]] || { [[ $pfx =~ ^[0-9]{1,3}$ ]] && (( 10#$pfx <= 128 )); }
    else return 1; fi
}
valid_cidr_list() { local x; while read -r x; do [[ -z $x ]] || valid_cidr "$x" || return 1; done < <(csv_items "$1"); return 0; }

ask() { # ask VAR "Spørsmål" [standard]
    local __v=$1 __q=$2 __def=${3-} __ans=""
    if ! interactive; then printf -v "$__v" '%s' "$__def"; return 0; fi
    read -rp "  $__q${__def:+ [$__def]}: " __ans || true
    printf -v "$__v" '%s' "${__ans:-$__def}"
}
ask_choice() { # ask_choice VAR "Spørsmål" standard valg1 valg2 ...
    local __cv=$1 q=$2 def=$3; shift 3; local reply="" c
    while true; do
        ask reply "$q ($(IFS=/; echo "$*"))" "$def"
        for c in "$@"; do [[ $reply == "$c" ]] && { printf -v "$__cv" '%s' "$c"; return 0; }; done
        interactive || die "ugyldig svar: $reply"
        echo "    Svar en av: $*"
    done
}
ask_yn() { local yn=""; ask yn "$1 (j/n)" "$2"; [[ $yn =~ ^[jJyY] ]]; }

# Forklaringstekst før et spørsmål (grå, innrykket)
explain() { local l; for l in "$@"; do echo "    ${D}$l${N}"; done; }
# Nummerert meny: menu VAR STANDARD "Spørsmål" "valg 1" "valg 2" ... → VAR = valgt nummer
menu() {
    local __mv=$1 def=$2 q=$3; shift 3
    local n=$# i=1 reply=""
    echo; echo "  ${B}$q${N}"
    for o in "$@"; do printf '    %s%d)%s %s\n' "$B" "$i" "$N" "$o"; i=$((i+1)); done
    if ! interactive; then printf -v "$__mv" '%s' "$def"; return 0; fi
    while true; do
        read -rp "  Velg 1–$n [$def]: " reply || true
        reply=${reply:-$def}
        if [[ $reply =~ ^[0-9]+$ ]] && (( reply >= 1 && reply <= n )); then printf -v "$__mv" '%s' "$reply"; return 0; fi
        echo "    Skriv et tall fra 1 til $n."
    done
}
# Spør om IP-liste til den er gyldig. Godtar også mellomrom som skilletegn.
ask_ip_list() { # ask_ip_list VAR "Spørsmål" standard
    local __iv=$1 q=$2 def=$3 v
    while true; do
        ask v "$q" "$def"
        v=$(echo "$v" | tr -s ' ;' ',,' | sed 's/^,//; s/,$//')
        [[ -n $v ]] || { echo "    Skriv minst én adresse."; continue; }
        if valid_cidr_list "$v"; then printf -v "$__iv" '%s' "$v"; return 0; fi
        echo "    Det ser ikke ut som IP-adresser. Eksempel: 203.0.113.10  eller  192.168.10.0/24"
    done
}
ask_secret() { # resultat i $SECRET
    local label=$1 a b
    if ! interactive; then SECRET=$(gen_pw); remember_generated "$label"; return 0; fi
    while true; do
        read -rsp "  $label (minst 12 tegn – trykk Enter for å lage et sterkt passord automatisk): " a; echo
        if [[ -z $a ]]; then SECRET=$(gen_pw); remember_generated "$label"; return 0; fi
        (( ${#a} >= 12 )) || { echo "    For kort."; continue; }
        read -rsp "  Gjenta: " b; echo
        [[ $a == "$b" ]] && { SECRET=$a; return 0; }
        echo "    Passordene er ikke like."
    done
}
remember_generated() {
    GENERATED+=("$1: $SECRET")
    echo "  ${Y}Generert${N} $1: ${B}$SECRET${N}  ← lagre i passordhvelvet nå"
}
confirm() {
    [[ $ASSUME_YES == yes ]] && return 0
    interactive || die "ikke-interaktiv kjøring krever --yes (kjør gjerne --check først)"
    local ans=""; read -rp "  $1 (j/N): " ans || true
    [[ $ans =~ ^[jJyY] ]]
}

# ---------- Lagrede valg ----------
readonly SAVED_VARS=(DOMAIN TLS EMAIL CERT KEY PROXY TRUSTED_PROXIES ORIGIN_LOCK SITE_ALLOW ADMIN_ALLOW INSECURE_HTTP PHPV)
load_conf() {
    [[ -f $CONF_FILE ]] || return 0
    INSTALLED=yes
    local line k v
    # Leses som data (ikke 'source'), kun kjente nøkler
    while IFS= read -r line; do
        [[ $line =~ ^([A-Z_]+)=(.*)$ ]] || continue
        k=${BASH_REMATCH[1]}; v=${BASH_REMATCH[2]}
        [[ " ${SAVED_VARS[*]} " == *" $k "* ]] || continue
        [[ -n ${SET[$k]+x} ]] && continue                     # flagg vinner
        if [[ $RECONFIGURE == yes && $k != PHPV ]]; then      # brukes som forslag ved spørsmål
            v=${v#\'}; v=${v%\'}; printf -v "$k" '%s' "$v"; continue
        fi
        v=${v#\'}; v=${v%\'}
        printf -v "$k" '%s' "$v"
    done <"$CONF_FILE"
    return 0
}
save_conf() {
    install -d -o root -g root -m 700 "$CONF_DIR"
    local tmp v; tmp=$(mktemp "$CONF_DIR/.install.conf.XXXXXX")
    {
        echo "# $MARKER – $(date -Is)"
        for v in "${SAVED_VARS[@]}"; do printf "%s='%s'\n" "$v" "${!v//\'/}"; done
    } >"$tmp"
    chmod 600 "$tmp"; mv "$tmp" "$CONF_FILE"
}

# ============================================================
#  1. KONTROLLER (endrer ingenting)
# ============================================================
check_system() {
    step "System"
    local id="" pretty=""
    if [[ -r /etc/os-release ]]; then id=$(. /etc/os-release; echo "${ID:-}"); pretty=$(. /etc/os-release; echo "${PRETTY_NAME:-}"); fi
    case $id in
        ubuntu|debian) ok "$pretty" ;;
        *) die "laget for Ubuntu/Debian – fant ${pretty:-ukjent OS}" ;;
    esac
    command -v systemctl >/dev/null || die "systemd mangler"
    local f cmd
    for f in "${APP_FILES[@]}" deploy/php-fpm-unifispec.conf deploy/logrotate-unifispec; do
        [[ -f $SRC_DIR/$f ]] || die "finner ikke $f – kjør skriptet fra en klon av repoet"
    done
    for cmd in openssl ss dpkg-query runuser; do command -v "$cmd" >/dev/null || die "mangler kommando: $cmd"; done
    [[ -f /proc/net/if_inet6 ]] || { HAVE_IPV6=no; warn "IPv6 er av på serveren – lytter kun på IPv4"; }
    ok "nødvendige verktøy finnes"
}

check_nginx() {
    step "nginx"
    command -v nginx >/dev/null || die "nginx er ikke installert. Installer først: sudo apt install nginx"
    local p found=no
    for p in nginx nginx-core nginx-full nginx-light nginx-extras; do pkg_installed "$p" && found=yes; done
    [[ $found == yes ]] || die "nginx ser ikke ut til å være installert fra apt"
    ok "nginx $(nginx_version) fra apt"
    [[ -f /etc/nginx/snippets/fastcgi-php.conf ]] || die "mangler /etc/nginx/snippets/fastcgi-php.conf"
    [[ -d /etc/nginx/sites-available && -d /etc/nginx/sites-enabled ]] || die "mangler /etc/nginx/sites-available eller sites-enabled"

    # Eksisterende oppsett må være gyldig FØR vi rører noe
    if ! nginx -t >/dev/null 2>&1; then
        nginx -t 2>&1 | sed 's/^/    /' || true
        die "nåværende nginx-oppsett feiler 'nginx -t'. Rett dette først – skriptet endrer ikke et ødelagt oppsett."
    fi
    ok "eksisterende nginx-oppsett er gyldig (nginx -t)"

    local dump others hits clash
    dump=$(nginx -T 2>/dev/null)
    grep -qE '^\s*include\s+/etc/nginx/sites-enabled/\*' <<<"$dump" \
        || die "nginx.conf inkluderer ikke /etc/nginx/sites-enabled/* – tilpasset oppsett, installer manuelt"

    # Alt fra andre filer enn vår egen
    others=$(awk -v a="$NGINX_SITE" -v b="$NGINX_LINK" '
        /^# configuration file /{ f=$4; sub(/:$/,"",f); skip=(f==a||f==b); next }
        !skip' <<<"$dump")

    # Samme server_name i et annet nettsted?
    hits=$(awk -v a="$NGINX_SITE" -v b="$NGINX_LINK" -v d="$DOMAIN" '
        /^# configuration file /{ f=$4; sub(/:$/,"",f); next }
        f!=a && f!=b { sub(/#.*/, ""); buf[f] = buf[f] " " $0 }      # uten kommentarer, hele filen samlet
        END {
            for (f in buf) {
                t = buf[f]; gsub(/[{}]/, ";", t)                     # også én-linjes server { … }
                n = split(t, st, ";")
                for (j = 1; j <= n; j++) {
                    m = split(st[j], w, /[ \t\r\n]+/); k = 1; while (k <= m && w[k] == "") k++
                    if (w[k] != "server_name") continue
                    for (i = k + 1; i <= m; i++) if (tolower(w[i]) == tolower(d)) { print f; break }
                }
            }
        }' <<<"$dump" | sort -u)
    [[ -z $hits ]] || die "domenet $DOMAIN brukes allerede av et annet nettsted i nginx:
$(sed 's/^/      /' <<<"$hits")"
    ok "ingen andre nettsteder bruker $DOMAIN"

    # Navnekollisjoner i den felles http-konteksten
    clash=$(grep -oE "\b${NGINX_NAMES}\b" <<<"$others" | sort -u | tr '\n' ' ' || true)
    [[ -z $clash ]] || die "nginx-navn som skriptet bruker finnes allerede i annen konfig: $clash"
    ok "ingen kollisjon med zone-/variabelnavn i andre nettsteder"

    # Våre egne filer – finnes de uten å være laget av oss?
    if [[ -e $NGINX_SITE ]] && ! has_marker "$NGINX_SITE"; then die "$NGINX_SITE finnes og er ikke laget av dette skriptet"; fi
    if [[ -L $NGINX_LINK && $(readlink -f "$NGINX_LINK") != "$NGINX_SITE" ]]; then die "$NGINX_LINK peker et annet sted"; fi
    if [[ -e $NGINX_LINK && ! -L $NGINX_LINK ]]; then die "$NGINX_LINK finnes og er ikke en symlink fra dette skriptet"; fi
    ok "nginx-filene til UniFi Spec er ledige eller våre egne"

    if [[ $TLS != none ]] && ! grep -qE 'listen[^;]*443[^;]*default_server' <<<"$others"; then
        warn "ingen annen server er default_server på 443 – HTTPS-forespørsler med ukjent vertsnavn kan havne på UniFi Spec"
    fi
    return 0
}

check_ports() {
    step "Porter"
    local p line bad="" ports="80"
    [[ $TLS != none ]] && ports="80 443"
    for p in $ports; do
        while IFS= read -r line || [[ -n $line ]]; do
            [[ -z $line || $line == *'"nginx"'* ]] && continue
            bad+="      port $p: $line"$'\n'
        done < <(ss -H -ltnp "sport = :$p" 2>/dev/null || true)
    done
    [[ -z $bad ]] || die "andre programmer enn nginx lytter på web-portene:
$bad      Stopp/flytt dem først (f.eks. apache2)."
    ok "port ${ports// //} er ledig eller brukt av nginx"
}

check_php() {
    step "PHP"
    local -a fpmv=() cand=()
    local d v f clash="" cli
    for d in /etc/php/*/fpm; do [[ -d $d ]] && fpmv+=("$(basename "$(dirname "$d")")"); done
    if (( ${#fpmv[@]} )); then
        mapfile -t fpmv < <(printf '%s\n' "${fpmv[@]}" | sort -V)
        ok "PHP-FPM finnes fra før: ${fpmv[*]} (andre pooler og php.ini endres ikke)"
    fi

    if [[ -n $PHPV && -d /etc/php/$PHPV/fpm ]]; then
        ok "bruker PHP $PHPV (fra forrige installasjon)"
    elif (( ${#fpmv[@]} )); then
        for v in "${fpmv[@]}"; do version_ge "$v" 8.1 && cand+=("$v"); done
        (( ${#cand[@]} )) || die "installert PHP-FPM (${fpmv[*]}) er eldre enn 8.1. Installer php8.1-fpm eller nyere ved siden av."
        cli=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null || true)
        PHPV=${cand[-1]}
        for v in "${cand[@]}"; do [[ $v == "$cli" ]] && PHPV=$v; done
        ok "bruker eksisterende PHP $PHPV med egen pool"
    else
        PHPV=""
        PKGS+=(php-fpm php-sqlite3)
        plan "installere php-fpm og php-sqlite3 (distribusjonens standardversjon)"
    fi

    if [[ -n $PHPV ]]; then
        pkg_installed "php$PHPV-fpm" || die "php$PHPV-fpm er ikke installert fra apt (fant /etc/php/$PHPV/fpm)"
        if ! pkg_installed "php$PHPV-sqlite3"; then
            PKGS+=("php$PHPV-sqlite3")
            plan "installere php$PHPV-sqlite3 (blir tilgjengelig for alle PHP $PHPV-pooler, endrer ikke oppførselen deres)"
        fi
        [[ -x /usr/bin/php$PHPV ]] || { PKGS+=("php$PHPV-cli"); plan "installere php$PHPV-cli (trengs for å sette admin-passord)"; }
        if ! "php-fpm$PHPV" -t >/dev/null 2>&1; then
            "php-fpm$PHPV" -t 2>&1 | sed 's/^/    /' || true
            die "nåværende PHP $PHPV-FPM-oppsett feiler 'php-fpm$PHPV -t'. Rett dette først."
        fi
        ok "eksisterende PHP $PHPV-FPM-oppsett er gyldig"
    fi

    # Pool-navn / socket brukt av noen andre?
    for f in /etc/php/*/fpm/pool.d/*.conf /etc/php/*/fpm/php-fpm.conf; do
        [[ -f $f ]] || continue
        if [[ $(basename "$f") == unifispec.conf ]]; then
            has_marker "$f" || die "$f finnes og er ikke laget av dette skriptet"
            continue
        fi
        if grep -qE '^\s*\[unifispec\]|unifispec\.sock' "$f"; then clash+=" $f"; fi
    done
    [[ -z $clash ]] || die "PHP-FPM-pool 'unifispec' eller $FPM_SOCK brukes allerede i:$clash"
    ok "pool-navn og socket er ledige eller våre egne"
}

check_paths() {
    step "Filer, mapper og bruker"
    local p
    if [[ $INSTALLED == yes ]]; then
        ok "eksisterende UniFi Spec-installasjon – oppdateres"
        id "$APP_USER" >/dev/null 2>&1 || plan "opprette systembruker $APP_USER (forrige kjøring ble avbrutt før den ble laget)"
        if [[ -e $LOGROTATE ]] && ! has_marker "$LOGROTATE"; then die "$LOGROTATE er ikke laget av dette skriptet"; fi
        return 0
    fi
    for p in "$APP_DIR" "$APP_DIR.new" "$DATA_DIR" "$LOG_DIR" "$CONF_DIR" "$LOGROTATE"; do
        [[ -e $p ]] && die "$p finnes allerede, men ingen UniFi Spec-installasjon er registrert. Flytt/fjern den først."
    done
    id "$APP_USER" >/dev/null 2>&1 && die "systembrukeren $APP_USER finnes allerede (ikke laget av dette skriptet)"
    getent group "$APP_USER" >/dev/null && die "gruppen $APP_USER finnes allerede"
    id www-data >/dev/null 2>&1 || die "brukeren www-data mangler (nginx fra apt forventes)"
    ok "ingen eksisterende filer, mapper eller brukere med samme navn"
}

check_tools() {
    pkg_installed sqlite3 || { PKGS+=(sqlite3); plan "installere sqlite3 (sikkerhetskopi)"; }
    command -v curl >/dev/null || { PKGS+=(curl); plan "installere curl"; }
    if [[ $TLS == letsencrypt ]] && ! command -v certbot >/dev/null; then
        PKGS+=(certbot); plan "installere certbot"
    fi
    return 0
}

# ---------- Innstillinger ----------
configure() {
    step "Innstillinger"
    if [[ $INSTALLED == yes && $RECONFIGURE == no ]]; then
        ok "bruker lagrede innstillinger (endre med --reconfigure)"; return 0
    fi
    if interactive; then
        echo "    Svar på noen spørsmål. Trykk Enter for å velge forslaget i [klammer]."
        echo "    Ingenting endres på serveren før du har sett en oppsummering og sagt ja."

        # --- 1. Adresse ---
        if [[ -z ${SET[DOMAIN]+x} ]]; then
            echo; echo "  ${B}Hvilken nettadresse skal siden ha?${N}"
            explain "Skriv bare navnet, uten https://. DNS for navnet må peke til denne serveren (eller til Cloudflare)." \
                    "Eksempel: spec.firma.no"
            while true; do
                ask DOMAIN "Adresse" "$DOMAIN"
                DOMAIN=${DOMAIN#http://}; DOMAIN=${DOMAIN#https://}; DOMAIN=${DOMAIN%%/*}; DOMAIN=${DOMAIN,,}
                valid_domain "$DOMAIN" && break
                echo "    Det ser ikke ut som en nettadresse. Eksempel: spec.firma.no"
            done
        fi

        # --- 2. Hvordan siden nås (SSL + proxy i ett) ---
        if [[ -z ${SET[TLS]+x} && -z ${SET[PROXY]+x} ]]; then
            local cur=1
            case "${PROXY:-none}/${TLS:-letsencrypt}" in
                none/letsencrypt) cur=1 ;; cloudflare/custom) cur=2 ;; cloudflare/none) cur=3 ;;
                none/custom) cur=4 ;; other/*) cur=5 ;; none/none) cur=6 ;; cloudflare/letsencrypt) cur=2 ;;
            esac
            local how
            menu how "$cur" "Hvordan skal siden nås fra internett?" \
                "Direkte til serveren – gratis sertifikat fra Let's Encrypt lages automatisk  ${D}(vanligst)${N}" \
                "Via Cloudflare (oransje sky) – med Cloudflare Origin-sertifikat på serveren  ${D}(anbefalt med Cloudflare)${N}" \
                "Via Cloudflare – uten sertifikat på serveren  ${D}(enklere, men ukryptert mellom Cloudflare og serveren)${N}" \
                "Direkte til serveren – med eget sertifikat, f.eks. firmaets wildcard" \
                "Via en annen proxy eller lastbalanserer" \
                "Kun test – vanlig http uten kryptering"
            case $how in
                1) PROXY=none;       TLS=letsencrypt ;;
                2) PROXY=cloudflare; TLS=custom ;;
                3) PROXY=cloudflare; TLS=none ;;
                4) PROXY=none;       TLS=custom ;;
                5) PROXY=other
                   local pc; menu pc "$([[ $TLS == custom ]] && echo 2 || echo 1)" "Snakker proxyen kryptert (https) med denne serveren?" \
                       "Nei – proxyen tar seg av https, serveren får vanlig http" \
                       "Ja – serveren skal ha eget sertifikat"
                   [[ $pc == 2 ]] && TLS=custom || TLS=none ;;
                6) PROXY=none; TLS=none; INSECURE_HTTP=yes
                   warn "passord og data sendes ukryptert – bruk dette bare til testing" ;;
            esac
        fi

        if [[ $TLS == custom && -z ${SET[CERT]+x} ]]; then
            echo; echo "  ${B}Hvor ligger sertifikatet?${N}"
            if [[ $PROXY == cloudflare ]]; then
                explain "Lag det i Cloudflare: SSL/TLS → Origin Server → Create Certificate (PEM)." \
                        "Lagre sertifikatet og nøkkelen som filer på serveren, f.eks.:" \
                        "  /etc/ssl/cloudflare/$DOMAIN.pem   og   /etc/ssl/private/$DOMAIN.key" \
                        "Husk å sette SSL/TLS-modus i Cloudflare til «Full (strict)»."
            else
                explain "Du trenger to filer: sertifikatet (gjerne «fullchain») og den private nøkkelen, i PEM-format."
            fi
            while true; do ask CERT "Sertifikatfil" "${CERT:-/etc/ssl/cloudflare/$DOMAIN.pem}"; [[ -r $CERT ]] && break; echo "    Finner ikke filen $CERT."; done
            while true; do ask KEY  "Nøkkelfil" "${KEY:-/etc/ssl/private/$DOMAIN.key}"; [[ -r $KEY ]] && break; echo "    Finner ikke filen $KEY."; done
        fi

        if [[ $TLS == letsencrypt && -z ${SET[EMAIL]+x} ]]; then
            echo; echo "  ${B}E-post for varsel om sertifikatet${N}"
            explain "Let's Encrypt sender e-post hvis sertifikatet ikke blir fornyet. Valgfritt – trykk Enter for å hoppe over."
            ask EMAIL "E-post" "$EMAIL"
        fi

        if [[ $PROXY == other && -z ${SET[TRUSTED_PROXIES]+x} ]]; then
            echo; echo "  ${B}Hvilken IP-adresse har proxyen?${N}"
            explain "Adressen proxyen kobler til denne serveren fra. Bare trafikk fra den slippes inn." \
                    "Flere adresser skilles med komma. Eksempel: 10.0.0.5  eller  10.0.0.0/24"
            ask_ip_list TRUSTED_PROXIES "Proxyens IP" "$TRUSTED_PROXIES"
        fi

        # --- 3. Hvem får åpne siden ---
        local ipnote="Tips: Det er kontorets offentlige IP som teller, ikke interne adresser som 192.168.x.x. Åpne ifconfig.me fra kontoret for å se den."
        if [[ -z ${SET[SITE_ALLOW]+x} ]]; then
            local who
            menu who "$([[ -n $SITE_ALLOW ]] && echo 2 || echo 1)" "Hvem skal kunne åpne salgssiden?" \
                "Alle på internett  ${D}(selgerne kan bruke den hvor som helst)${N}" \
                "Bare fra bestemte IP-adresser, f.eks. kontoret eller VPN"
            if [[ $who == 2 ]]; then
                explain "Skriv adressene med komma mellom. Én adresse: 203.0.113.10 – et helt nett: 203.0.113.0/24" "$ipnote"
                ask_ip_list SITE_ALLOW "IP-adresser" "$SITE_ALLOW"
            else
                SITE_ALLOW=""
            fi
        fi
        if [[ -z ${SET[ADMIN_ALLOW]+x} ]]; then
            local adm
            menu adm "$([[ -n $ADMIN_ALLOW ]] && echo 2 || echo 1)" "Hvem skal kunne åpne admin-innloggingen?" \
                "$([[ -n $SITE_ALLOW ]] && echo "De samme som salgssiden" || echo "Alle på internett")  ${D}(beskyttet av brukernavn, passord og sperre etter 5 feil)${N}" \
                "Bare fra bestemte IP-adresser  ${D}(ekstra sikkert)${N}"
            if [[ $adm == 2 ]]; then
                explain "Skriv adressene med komma mellom. Én adresse: 203.0.113.10 – et helt nett: 203.0.113.0/24" "$ipnote"
                ask_ip_list ADMIN_ALLOW "IP-adresser for admin" "$ADMIN_ALLOW"
            else
                ADMIN_ALLOW=""
            fi
        fi
    fi
    TLS=${TLS:-letsencrypt}
    PROXY=${PROXY:-none}
    ok "valg registrert"
}

validate() {
    [[ -n $DOMAIN ]]                 || die "domene mangler (--domain)"
    valid_domain "$DOMAIN"           || die "ugyldig domene: $DOMAIN"
    [[ $TLS =~ ^(letsencrypt|custom|none)$ ]]   || die "--tls må være letsencrypt, custom eller none"
    [[ $PROXY =~ ^(none|cloudflare|other)$ ]]   || die "--proxy må være none, cloudflare eller other"
    valid_cidr_list "$SITE_ALLOW"      || die "ugyldig IP-liste (site-allow): $SITE_ALLOW"
    valid_cidr_list "$ADMIN_ALLOW"     || die "ugyldig IP-liste (admin-allow): $ADMIN_ALLOW"
    valid_cidr_list "$TRUSTED_PROXIES" || die "ugyldig IP-liste (trusted-proxies): $TRUSTED_PROXIES"
    [[ $ADMIN_USER =~ ^[A-Za-z0-9._-]{1,32}$ ]] || die "ugyldig brukernavn for administrator: $ADMIN_USER"
    [[ -z $SITE_TITLE || ${#SITE_TITLE} -le 80 ]] || die "sidetittelen kan være maks 80 tegn"
    [[ -z $CURRENCY || ${#CURRENCY} -le 10 ]] || die "valuta kan være maks 10 tegn"
    if [[ -n $EMAIL && ! $EMAIL =~ ^[^[:space:]@]+@[^[:space:]@]+\.[^[:space:]@]+$ ]]; then die "ugyldig e-post: $EMAIL"; fi

    if [[ $TLS == custom ]]; then
        [[ -r $CERT && -r $KEY ]] || die "finner ikke sertifikat/nøkkel: '$CERT' / '$KEY'"
        openssl x509 -in "$CERT" -noout 2>/dev/null || die "$CERT er ikke et gyldig PEM-sertifikat"
        openssl pkey -in "$KEY" -noout 2>/dev/null  || die "$KEY er ikke en gyldig PEM-nøkkel"
        [[ $(openssl x509 -in "$CERT" -noout -pubkey | openssl sha256) == "$(openssl pkey -in "$KEY" -pubout | openssl sha256)" ]] \
            || die "sertifikat og nøkkel hører ikke sammen"
        openssl x509 -in "$CERT" -noout -checkend 0 >/dev/null || die "sertifikatet $CERT er utløpt"
        [[ $(openssl x509 -in "$CERT" -noout -checkhost "$DOMAIN" 2>/dev/null || true) == *'does match'* ]] \
            || warn "sertifikatet ser ikke ut til å gjelde $DOMAIN"
        openssl x509 -in "$CERT" -noout -checkend $((30*86400)) >/dev/null || warn "sertifikatet utløper innen 30 dager"
        [[ $CERT == /etc/* || $CERT == /usr/* ]] || warn "sertifikatet ligger i $(dirname "$CERT") – flytt gjerne til /etc/ssl/ så det ikke slettes ved et uhell"
    fi
    if [[ $PROXY == other && -z $TRUSTED_PROXIES ]]; then die "--proxy other krever --trusted-proxies"; fi
    if [[ $TLS == none && $PROXY == none && $INSECURE_HTTP != yes ]]; then
        die "--tls none uten proxy betyr ukryptert trafikk. Bruk --proxy cloudflare/other, eller --insecure-http for test."
    fi
    if [[ $PROXY == cloudflare && $TLS == letsencrypt ]]; then
        warn "Let's Encrypt bak Cloudflare kan feile («Always Use HTTPS»). Anbefalt: Cloudflare Origin Certificate med --tls custom og SSL-modus Full (strict)."
    fi
    if [[ $PROXY == cloudflare && $TLS == none ]]; then
        warn "trafikken mellom Cloudflare og serveren blir ukryptert (Cloudflare «Flexible»). Tryggere: Origin Certificate med --tls custom."
    fi
    if [[ $PROXY != none && $ORIGIN_LOCK == no ]]; then
        warn "uten origin-lås kan serveren nås direkte utenom proxyen"
    fi
    return 0
}

resolve_proxy_ips() {
    PROXY_CIDRS=""
    case $PROXY in
        cloudflare)
            local list="" x all_ok=yes n=0
            if command -v curl >/dev/null; then
                list=$( { curl -fsS --max-time 10 https://www.cloudflare.com/ips-v4 && echo && curl -fsS --max-time 10 https://www.cloudflare.com/ips-v6; } 2>/dev/null | tr -s '\n' ',' ) || list=""
            fi
            list=${list%,}
            while read -r x; do [[ -z $x ]] && continue; n=$((n+1)); valid_cidr "$x" || all_ok=no; done < <(csv_items "$list")
            if [[ $all_ok == yes ]] && (( n >= 10 )); then
                PROXY_CIDRS=$list; ok "hentet Cloudflare sine IP-nett ($n stk)"
            else
                PROXY_CIDRS=$CF_FALLBACK; warn "kunne ikke hente Cloudflare sine IP-nett – bruker innebygd liste"
            fi ;;
        other) PROXY_CIDRS=$TRUSTED_PROXIES ;;
    esac
    return 0
}

show_plan() {
    step "Oppsummering – dette blir gjort"
    case $TLS in
        letsencrypt) info "SSL        : Let's Encrypt (fornyes automatisk)" ;;
        custom)      info "SSL        : eget sertifikat $CERT" ;;
        none)        info "SSL        : ingen på serveren (kun port 80)" ;;
    esac
    case $PROXY in
        none)        info "Proxy      : ingen" ;;
        cloudflare)  info "Proxy      : Cloudflare – ekte klient-IP fra CF-Connecting-IP$([[ $ORIGIN_LOCK == yes ]] && echo ", kun trafikk via Cloudflare slippes inn")" ;;
        other)       info "Proxy      : $TRUSTED_PROXIES – X-Forwarded-For$([[ $ORIGIN_LOCK == yes ]] && echo ", kun trafikk via proxyen slippes inn")" ;;
    esac
    info "Domene     : $DOMAIN"
    info "Salgsside  : $([[ -n $SITE_ALLOW ]] && echo "kun fra $SITE_ALLOW" || echo "åpen")"
    local adm="innloggingsside (brukernavn + passord, sperre etter 5 feil)"
    if [[ -n $ADMIN_ALLOW ]]; then adm+=", kun fra $ADMIN_ALLOW"
    elif [[ -n $SITE_ALLOW ]]; then adm+=", kun fra $SITE_ALLOW"; fi
    info "Admin      : $adm"
    echo
    if [[ $INSTALLED == no ]]; then
        plan "opprette systembruker $APP_USER (ingen innlogging)"
        plan "opprette $APP_DIR (kode, root-eid, skrivebeskyttet), $DATA_DIR og $LOG_DIR"
    else
        plan "oppdatere koden i $APP_DIR (database og passord beholdes)"
    fi
    plan "skrive PHP-FPM-pool for PHP ${PHPV:-(ny)} og gjøre graceful reload (andre pooler kjører videre)"
    if [[ $TLS == letsencrypt && ! -f /etc/letsencrypt/live/$DOMAIN/fullchain.pem ]]; then
        plan "hente Let's Encrypt-sertifikat for $DOMAIN (certbot --webroot, rører ikke andre sertifikater)"
    fi
    plan "skrive $NGINX_SITE, teste med nginx -t og gjøre graceful reload (rulles tilbake ved feil)"
    plan "skrive $LOGROTATE"
    local p; for p in "${PLAN[@]}"; do info "• $p"; done
    echo
    info "Endres IKKE: nginx.conf, php.ini, andre nettsteder/pooler, default-site, brannmur, andre sertifikater."
    info "Ingen eksisterende pakker oppgraderes (apt --no-upgrade)."
}

# ============================================================
#  2. INSTALLASJON
# ============================================================
install_packages() {
    step "Pakker"
    if (( ${#PKGS[@]} == 0 )); then ok "alt som trengs er installert"; return 0; fi
    # needrestart (Ubuntu) kan ellers restarte andre tjenester etter apt – kun list, ikke restart
    export DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=l NEEDRESTART_SUSPEND=1
    apt-get update -qq
    apt-get install -y -qq --no-upgrade --no-install-recommends "${PKGS[@]}" >/dev/null
    if [[ -z $PHPV ]]; then
        local d; for d in /etc/php/*/fpm; do [[ -d $d ]] && PHPV=$(basename "$(dirname "$d")"); done
        [[ -n $PHPV ]] || die "fant ikke PHP-FPM etter installasjon"
        version_ge "$PHPV" 8.1 || die "PHP $PHPV er for gammel (krever 8.1+)"
    fi
    local extra=()
    [[ -x /usr/bin/php$PHPV ]] || extra+=("php$PHPV-cli")
    pkg_installed "php$PHPV-sqlite3" || extra+=("php$PHPV-sqlite3")
    if (( ${#extra[@]} )); then
        apt-get install -y -qq --no-upgrade --no-install-recommends "${extra[@]}" >/dev/null
        PKGS+=("${extra[@]}")
    fi
    ok "installert: ${PKGS[*]}"
}

verify_php_modules() {
    compgen -G "/etc/php/$PHPV/fpm/conf.d/*pdo_sqlite*" >/dev/null || die "pdo_sqlite er ikke aktivert for PHP $PHPV-FPM"
    [[ -x /usr/bin/php$PHPV ]] || die "/usr/bin/php$PHPV mangler etter installasjon (php$PHPV-cli)"
    local mods; mods=$("/usr/bin/php$PHPV" -m 2>/dev/null || true)
    grep -qix 'pdo_sqlite' <<<"$mods" || die "pdo_sqlite mangler for php$PHPV-cli"
    ok "PHP $PHPV med pdo_sqlite"
}

create_user_dirs() {
    step "Bruker og mapper"
    if ! id "$APP_USER" >/dev/null 2>&1; then
        useradd --system --user-group --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin "$APP_USER"
        ok "systembruker $APP_USER"
    fi
    install -d -o "$APP_USER" -g "$APP_USER" -m 750 "$DATA_DIR" "$DATA_DIR/sessions" "$LOG_DIR"
    find "$DATA_DIR" "$LOG_DIR" -mindepth 1 \( ! -user "$APP_USER" -o ! -group "$APP_USER" \) -exec chown "$APP_USER:$APP_USER" {} +
    [[ -d $ACME_DIR ]] || install -d -o root -g root -m 755 "$ACME_DIR"
    ok "$DATA_DIR og $LOG_DIR (750, $APP_USER)"
}

deploy_code() {
    step "Kode → $APP_DIR"
    local new=$APP_DIR.new old=$APP_DIR.old f
    rm -rf "$new" "$old"
    install -d -o root -g root -m 755 "$new" "$new/bin"
    for f in "${APP_FILES[@]}"; do install -o root -g root -m 644 "$SRC_DIR/$f" "$new/$f"; done
    [[ -d $APP_DIR ]] && mv "$APP_DIR" "$old"
    mv "$new" "$APP_DIR"
    rm -rf "$old"
    ok "${#APP_FILES[@]} appfiler, root-eid og skrivebeskyttet"
    if [[ -d $SRC_DIR/.git ]] && command -v git >/dev/null; then ok "versjon $(git -C "$SRC_DIR" rev-parse --short HEAD 2>/dev/null || echo ?)"; fi
    return 0
}

fpm_reload() { # graceful – andre pooler avbrytes ikke
    local svc="php$1-fpm"
    if systemctl is-active --quiet "$svc"; then systemctl reload "$svc"; else systemctl enable --quiet --now "$svc"; fi
}

setup_php_fpm() {
    step "PHP-FPM-pool (PHP $PHPV)"
    local pool=/etc/php/$PHPV/fpm/pool.d/unifispec.conf f v backup="" i
    # Ved bytte av PHP-versjon: fjern vår pool fra gammel versjon
    for f in /etc/php/*/fpm/pool.d/unifispec.conf; do
        [[ -f $f && $f != "$pool" ]] && has_marker "$f" || continue
        v=${f#/etc/php/}; v=${v%%/*}
        rm -f "$f"; fpm_reload "$v" || true; ok "fjernet gammel pool for PHP $v"
    done
    [[ -f $pool ]] && { backup=$(mktemp); cp -a "$pool" "$backup"; }
    install -o root -g root -m 644 "$SRC_DIR/deploy/php-fpm-unifispec.conf" "$pool"
    if ! "php-fpm$PHPV" -t >/dev/null 2>&1; then
        "php-fpm$PHPV" -t 2>&1 | sed 's/^/    /' || true
        if [[ -n $backup ]]; then mv "$backup" "$pool"; else rm -f "$pool"; fi
        die "PHP-FPM-testen feilet med den nye poolen – fjernet igjen, ingenting er lastet"
    fi
    [[ -n $backup ]] && rm -f "$backup"
    fpm_reload "$PHPV"
    for i in {1..40}; do [[ -S $FPM_SOCK ]] && break; sleep 0.25; done
    [[ -S $FPM_SOCK ]] || die "$FPM_SOCK ble ikke opprettet – se: journalctl -u php$PHPV-fpm"
    install -o root -g root -m 644 "$SRC_DIR/deploy/logrotate-unifispec" "$LOGROTATE"
    ok "pool lastet med graceful reload"
}

# ---------- nginx-konfig ----------
listen_lines() { # listen_lines PORT [ssl]
    local port=$1 ssl=${2-}
    echo "    listen $port${ssl:+ ssl};"
    [[ $HAVE_IPV6 == yes ]] && echo "    listen [::]:$port${ssl:+ ssl};"
    return 0
}
allow_lines() { local x; while read -r x; do echo "$2allow $x;"; done < <(csv_items "$1"); echo "$2deny  all;"; }

app_server_body() {
    local https_param="" x
    [[ $TLS == none && $PROXY != none ]] && https_param="        fastcgi_param HTTPS \$unifispec_https if_not_empty;"
    if [[ $PROXY != none ]]; then
        echo "    # Ekte klient-IP fra proxyen"
        while read -r x; do echo "    set_real_ip_from $x;"; done < <(csv_items "$PROXY_CIDRS")
        if [[ $PROXY == cloudflare ]]; then
            echo "    real_ip_header CF-Connecting-IP;"
        else
            echo "    real_ip_header X-Forwarded-For;"
            echo "    real_ip_recursive on;"
        fi
        if [[ $ORIGIN_LOCK == yes ]]; then
            echo "    # Origin-lås: kun trafikk som kommer via proxyen (og localhost)"
            echo "    if (\$unifispec_from_proxy = 0) { return 444; }"
        fi
        echo
    fi
    echo "    root $APP_DIR;"
    echo "    server_tokens off;"
    echo "    client_max_body_size 64k;"
    echo
    [[ $TLS != none ]] && echo '    add_header Strict-Transport-Security "max-age=31536000" always;'
    echo '    add_header X-Content-Type-Options "nosniff" always;'
    echo '    add_header X-Frame-Options "DENY" always;'
    echo '    add_header Referrer-Policy "same-origin" always;'
    echo
    echo "    # Logg uten query-string (kundenavn og svar havner ikke i loggen)"
    echo "    access_log /var/log/nginx/unifispec.access.log unifispec_noquery;"
    echo "    error_log  /var/log/nginx/unifispec.error.log;"
    echo
    echo "    # Tilgang til hele nettstedet"
    if [[ -n $SITE_ALLOW ]]; then allow_lines "$SITE_ALLOW" "    "; else echo "    # (åpent)"; fi
    echo
    echo "    # Kun disse filene er tilgjengelige – alt annet gir 404"
    echo "    location = / {"
    echo "        rewrite ^ /index.php last;"
    echo "    }"
    echo
    echo "    location = /index.php {"
    echo "        include snippets/fastcgi-php.conf;"
    [[ -n $https_param ]] && echo "$https_param"
    echo "        fastcgi_pass unix:$FPM_SOCK;"
    echo "    }"
    echo
    echo "    location = /admin.php {"
    if [[ -n $ADMIN_ALLOW ]]; then allow_lines "$ADMIN_ALLOW" "        "
    elif [[ -n $SITE_ALLOW ]]; then echo "        # (arver IP-begrensningen for nettstedet)"; fi
    echo
    echo "        limit_req zone=unifispec_admin burst=60 nodelay;"
    echo "        limit_req zone=unifispec_post  burst=10 nodelay;"
    echo "        limit_req_status 429;"
    echo
    echo "        include snippets/fastcgi-php.conf;"
    [[ -n $https_param ]] && echo "$https_param"
    echo "        fastcgi_pass unix:$FPM_SOCK;"
    echo "    }"
    echo
    echo "    location = /style.css { expires 1h; }"
    echo "    location = /app.js    { expires 1h; }"
    echo "    location = /theme.js  { expires 1h; }"
    echo
    echo "    location / {"
    echo "        return 404;"
    echo "    }"
}

render_nginx() { # render_nginx full|bootstrap
    local mode=$1 x
    cat <<EOF
# $MARKER
# Ikke rediger – filen skrives på nytt ved neste kjøring. Endre med: sudo ./install.sh --reconfigure
# Domene: $DOMAIN · SSL: $TLS · Proxy: $PROXY

map \$request_method \$unifispec_post_key {
    POST    \$binary_remote_addr;
    default "";
}
limit_req_zone \$unifispec_post_key  zone=unifispec_post:10m  rate=20r/m;
limit_req_zone \$binary_remote_addr zone=unifispec_admin:10m rate=120r/m;

log_format unifispec_noquery '\$remote_addr - \$remote_user [\$time_local] '
                             '"\$request_method \$uri \$server_protocol" \$status \$body_bytes_sent '
                             '"\$http_user_agent"';
EOF
    if [[ $PROXY != none ]]; then
        echo
        echo "# Kommer forespørselen fra proxyen? (brukes til origin-lås)"
        echo "geo \$realip_remote_addr \$unifispec_from_proxy {"
        echo "    default 0;"
        echo "    127.0.0.1 1;"
        echo "    ::1 1;"
        while read -r x; do echo "    $x 1;"; done < <(csv_items "$PROXY_CIDRS")
        echo "}"
        if [[ $TLS == none ]]; then
            echo
            echo "# Proxyen terminerer SSL – fortell PHP om den opprinnelige forespørselen var HTTPS"
            echo "map \$http_x_forwarded_proto \$unifispec_https {"
            echo "    default \"\";"
            echo "    https   on;"
            echo "}"
        fi
    fi
    echo

    if [[ $TLS == none ]]; then
        echo "server {"
        listen_lines 80
        echo "    server_name $DOMAIN;"
        echo
        app_server_body
        echo "}"
        return 0
    fi

    echo "server {"
    listen_lines 80
    echo "    server_name $DOMAIN;"
    echo "    server_tokens off;"
    echo
    echo "    location ^~ /.well-known/acme-challenge/ {"
    echo "        root $ACME_DIR;"
    echo "        default_type text/plain;"
    echo "    }"
    echo "    location / {"
    echo "        return 301 https://\$host\$request_uri;"
    echo "    }"
    echo "}"
    [[ $mode == bootstrap ]] && return 0

    echo
    echo "server {"
    listen_lines 443 ssl
    version_ge "$(nginx_version)" 1.25.1 && echo "    http2 on;"
    echo "    server_name $DOMAIN;"
    echo
    echo "    ssl_certificate     $SSL_CERT;"
    echo "    ssl_certificate_key $SSL_KEY;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"
    echo "    ssl_prefer_server_ciphers off;"
    echo "    ssl_session_cache shared:unifispec_ssl:10m;"
    echo "    ssl_session_tickets off;"
    echo
    app_server_body
    echo "}"
}

write_nginx() { # write_nginx full|bootstrap
    local mode=$1 backup="" had_link=no tmp
    [[ -f $NGINX_SITE ]] && { backup=$(mktemp); cp -a "$NGINX_SITE" "$backup"; }
    [[ -L $NGINX_LINK ]] && had_link=yes
    tmp=$(mktemp /etc/nginx/sites-available/.unifispec.XXXXXX)
    render_nginx "$mode" >"$tmp"; chmod 644 "$tmp"; mv "$tmp" "$NGINX_SITE"
    ln -sfn "$NGINX_SITE" "$NGINX_LINK"
    if ! nginx -t >/dev/null 2>&1; then
        nginx -t 2>&1 | sed 's/^/    /' || true
        if [[ -n $backup ]]; then mv "$backup" "$NGINX_SITE"; else rm -f "$NGINX_SITE"; fi
        [[ $had_link == no ]] && rm -f "$NGINX_LINK"
        die "nginx -t feilet med ny konfig – forrige tilstand er lagt tilbake, nginx er ikke lastet på nytt"
    fi
    [[ -n $backup ]] && rm -f "$backup"
    if systemctl is-active --quiet nginx; then systemctl reload nginx; else systemctl enable --quiet --now nginx; fi
    return 0
}

setup_tls() {
    step "SSL"
    case $TLS in
        none)
            ok "ingen sertifikat på serveren – $([[ $PROXY == none ]] && echo "ren HTTP (--insecure-http)" || echo "proxyen terminerer SSL")"; return 0 ;;
        custom)
            SSL_CERT=$CERT SSL_KEY=$KEY; ok "eget sertifikat $CERT"; return 0 ;;
    esac
    SSL_CERT=/etc/letsencrypt/live/$DOMAIN/fullchain.pem
    SSL_KEY=/etc/letsencrypt/live/$DOMAIN/privkey.pem
    if [[ -f $SSL_CERT ]]; then ok "Let's Encrypt-sertifikat finnes for $DOMAIN"; return 0; fi
    write_nginx bootstrap
    local mail=(--register-unsafely-without-email); [[ -n $EMAIL ]] && mail=(--email "$EMAIL")
    info "henter sertifikat for $DOMAIN (DNS må peke hit og port 80 være åpen inn)…"
    if ! certbot certonly --webroot -w "$ACME_DIR" -d "$DOMAIN" --cert-name "$DOMAIN" "${mail[@]}" \
            --agree-tos --non-interactive --keep-until-expiring --deploy-hook "systemctl reload nginx"; then
        if [[ $INSTALLED == no ]]; then rm -f "$NGINX_LINK" "$NGINX_SITE"; nginx -t >/dev/null 2>&1 && systemctl reload nginx || true; fi
        die "certbot feilet. Sjekk DNS for $DOMAIN og at port 80 er åpen inn. (Alternativ: --tls custom)"
    fi
    [[ -f $SSL_CERT ]] || die "certbot fullførte, men $SSL_CERT finnes ikke"
    ok "sertifikat hentet (fornyes automatisk av certbot)"
}

app_cli() { runuser -u "$APP_USER" -- "/usr/bin/php$PHPV" "$APP_DIR/bin/cli.php" "$@"; }
# Kjør en cli-kommando: vis resultatet som ✓, eller stopp med feilmeldingen fra appen. Passord via $1 (tom = ingen stdin).
cli_do() {
    local input=$1 out; shift
    if [[ -n $input ]]; then out=$(printf '%s\n' "$input" | app_cli "$@" 2>&1) || die "${out#Feil: }"
    else out=$(app_cli "$@" </dev/null 2>&1) || die "${out#Feil: }"; fi
    ok "$out"
}

# Tidligere versjoner brukte nginx basic auth – erstattet av innloggingssiden
cleanup_legacy() {
    if [[ $INSTALLED == yes && -f $HTPASSWD ]]; then rm -f "$HTPASSWD"; ok "fjernet gammel basic auth (erstattet av innloggingssiden)"; fi
    return 0
}

read_new_password() { # resultat i $SECRET
    if [[ $PASSWORD_STDIN == yes ]]; then
        IFS= read -r SECRET || die "fikk ikke passord på stdin"
        (( ${#SECRET} >= 12 )) || die "passordet må være minst 12 tegn"
        return 0
    fi
    ask_secret "$1"
}

setup_first_admin() {
    step "Administrator"
    local n; n=$(app_cli user:count 2>/dev/null || echo 0)
    if [[ $n =~ ^[0-9]+$ ]] && (( n > 0 )); then
        ok "$n administrator(er) finnes (se --list-admins)"; return 0
    fi
    if interactive && [[ $PASSWORD_STDIN == no ]]; then
        echo "    Nå lager vi den første administratoren – det er denne du logger inn i admin med."
        echo "    Flere kan legges til senere med: sudo $0 --add-admin NAVN"
        local u; while true; do
            ask u "Brukernavn" "$ADMIN_USER"
            [[ $u =~ ^[A-Za-z0-9._-]{1,32}$ ]] && break; echo "    Bokstaver, tall, punktum, bindestrek og understrek – maks 32 tegn."
        done
        ADMIN_USER=$u
    fi
    read_new_password "Velg passord for '$ADMIN_USER'"
    cli_do "$SECRET" user:add "$ADMIN_USER"
    chmod 640 "$DB"
}

apply_app_settings() {
    [[ -n $SITE_TITLE || -n $CURRENCY ]] || return 0
    step "App-innstillinger"
    [[ -n $SITE_TITLE ]] && cli_do "" setting:set site_title "$SITE_TITLE"
    [[ -n $CURRENCY ]]   && cli_do "" setting:set currency "$CURRENCY"
    return 0
}

# ---------- Hurtighandlinger på en installert app (uten full kjøring) ----------
run_action() {
    [[ -f $CONF_FILE ]] || die "UniFi Spec er ikke installert ennå – kjør sudo $0 først"
    load_conf
    [[ -n $PHPV && -x /usr/bin/php$PHPV ]] || die "finner ikke PHP for installasjonen (PHPV='$PHPV') – kjør sudo $0 for å reparere"
    [[ -f $APP_DIR/bin/cli.php ]] || die "$APP_DIR/bin/cli.php mangler – kjør sudo $0 for å oppdatere"
    local u=$ACTION_ARG
    case $ACTION in
        add-admin|admin-password|remove-admin)
            [[ $u =~ ^[A-Za-z0-9._-]{1,32}$ ]] || die "ugyldig brukernavn: $u"
            if app_cli user:exists "$u" </dev/null; then
                [[ $ACTION != add-admin ]] || die "administratoren '$u' finnes allerede – bruk --admin-password $u for nytt passord"
            else
                [[ $ACTION == add-admin ]] || die "finner ikke administratoren '$u' (se --list-admins)"
            fi ;;
    esac
    case $ACTION in
        list-admins)
            step "Administratorer"; app_cli user:list | sed 's/^/    /' ;;
        add-admin)
            step "Ny administrator: $u"
            read_new_password "Passord for '$u'"
            cli_do "$SECRET" user:add "$u" ;;
        admin-password)
            step "Nytt passord: $u"
            read_new_password "Nytt passord for '$u'"
            cli_do "$SECRET" user:passwd "$u" ;;
        remove-admin)
            step "Slett administrator: $u"
            confirm "Slette administratoren '$u'?" || die "avbrutt"
            cli_do "" user:del "$u" ;;
        reset-catalog)
            step "Tilbakestill produkter, spørsmål og regler"
            info "Alle produkter, spørsmål og regler erstattes med standardoppsettet. Administratorer og innstillinger beholdes."
            confirm "Fortsette?" || die "avbrutt"
            cli_do "" catalog:reset ;;
        show-config)
            step "Installasjon ($CONF_FILE)"
            local v; for v in "${SAVED_VARS[@]}"; do printf '    %-16s %s\n' "$v" "${!v:-–}"; done
            step "App"
            printf '    %-16s %s\n' "Sidetittel" "$(app_cli setting:get site_title)" "Valuta" "$(app_cli setting:get currency)"
            step "Administratorer"; app_cli user:list | sed 's/^/    /' ;;
    esac
    return 0
}

verify() {
    step "Kontroll"
    local scheme=https port=443 code f bad=0
    local -a k=()
    [[ $TLS == none ]] && { scheme=http; port=80; }
    [[ $TLS == custom ]] && k=(-k)
    local base="$scheme://$DOMAIN"
    _get() { curl -s "${k[@]}" --resolve "$DOMAIN:$port:127.0.0.1" -o /dev/null -w '%{http_code}' --max-time 10 "$base/$1" 2>/dev/null || true; }
    for f in lib.php config.php bin/cli.php .git/config README.md install.sh deploy/php-fpm-unifispec.conf; do
        code=$(_get "$f"); if [[ $code == 200 ]]; then warn "/$f svarer 200 – skal ikke være tilgjengelig!"; bad=1; fi
    done
    (( bad == 0 )) && ok "interne filer er ikke tilgjengelige"
    code=$(_get index.php)
    case $code in
        200) ok "salgssiden svarer (200)" ;;
        403) ok "salgssiden: 403 fra localhost (forventet med IP-begrensning)" ;;
        *)   warn "salgssiden svarte '${code:-ingen svar}' fra localhost" ;;
    esac
    code=$(_get admin.php)
    case $code in
        200) ok "innloggingssiden for admin svarer (200)" ;;
        403) ok "admin: 403 fra localhost (forventet med IP-begrensning)" ;;
        *)   warn "admin svarte '${code:-ingen svar}'" ;;
    esac
    local ufw_st=""; command -v ufw >/dev/null && ufw_st=$(ufw status 2>/dev/null || true)
    if [[ $ufw_st == *"Status: active"* ]]; then
        grep -qE "(^| )($port|Nginx)" <<<"$ufw_st" || warn "ufw er aktiv uten åpning for port $port – f.eks.: sudo ufw allow 'Nginx Full'"
    fi
    return 0
}

summary() {
    step "Ferdig"
    local scheme=https g w
    [[ $TLS == none && $PROXY == none ]] && scheme=http
    info "Salgsside : $scheme://$DOMAIN/"
    info "Admin     : $scheme://$DOMAIN/admin.php"
    info "            logg inn med brukernavn og passord (administratorer: --list-admins)"
    if [[ $PROXY == cloudflare ]]; then
        info "Cloudflare: DNS-oppføringen må være «proxied» (oransje sky)."
        [[ $TLS != none ]] && info "            SSL/TLS-modus i Cloudflare: Full (strict)."
        info "            Kjør skriptet av og til for å oppdatere Cloudflare sine IP-nett."
    fi
    info "Valg      : $CONF_FILE (endre med --reconfigure)"
    info "Oppdater  : cd $SRC_DIR && git pull && sudo ./install.sh"
    if (( ${#GENERATED[@]} )); then
        echo; echo "  ${Y}Genererte passord – vises ikke igjen:${N}"
        for g in "${GENERATED[@]}"; do info "$g"; done
    fi
    if (( ${#WARNINGS[@]} )); then
        echo; echo "  ${Y}Advarsler underveis:${N}"
        for w in "${WARNINGS[@]}"; do info "! $w"; done
    fi
    return 0
}

# ============================================================
#  3. AVINSTALLERING
# ============================================================
uninstall() {
    step "Avinstallerer UniFi Spec"
    [[ -f $CONF_FILE ]] || die "ingen UniFi Spec-installasjon er registrert ($CONF_FILE mangler)"
    load_conf
    info "Fjerner nginx-site, PHP-FPM-pool, kode og logrotate$([[ $PURGE == yes ]] && echo ", database, logger og systembruker")."
    info "Pakker (php-fpm, certbot …) og andre nettsteder røres ikke."
    confirm "Fortsette?" || die "avbrutt"
    local f v
    if has_marker "$NGINX_SITE"; then
        rm -f "$NGINX_LINK" "$NGINX_SITE" "$HTPASSWD"
        if nginx -t >/dev/null 2>&1; then systemctl reload nginx; else warn "nginx -t feiler etter fjerning – sjekk manuelt"; fi
        ok "nginx-site fjernet"
    fi
    for f in /etc/php/*/fpm/pool.d/unifispec.conf; do
        has_marker "$f" || continue
        v=${f#/etc/php/}; v=${v%%/*}
        rm -f "$f"; fpm_reload "$v" || true
        ok "PHP $v-pool fjernet (graceful reload)"
    done
    if has_marker "$LOGROTATE"; then rm -f "$LOGROTATE"; fi
    rm -rf "$APP_DIR" "$CONF_DIR"
    ok "kode og lagrede valg fjernet"
    if [[ $PURGE == yes ]]; then
        rm -rf "$DATA_DIR" "$LOG_DIR"
        userdel "$APP_USER" 2>/dev/null || true
        ok "database, logger og systembruker slettet"
    else
        ok "database beholdt i $DATA_DIR (slett med --uninstall --purge)"
    fi
    [[ $TLS == letsencrypt ]] && info "Let's Encrypt-sertifikatet er beholdt. Fjern med: sudo certbot delete --cert-name $DOMAIN"
    return 0
}

# ============================================================
main() {
    parse_args "$@"
    [[ $EUID -eq 0 ]] || die "må kjøres som root (sudo $0)"
    if [[ $UNINSTALL == yes ]]; then uninstall; exit 0; fi
    if [[ -n $ACTION ]]; then run_action; exit 0; fi

    # 1. Kontroller – endrer ingenting
    load_conf
    check_system
    configure
    validate
    check_nginx
    check_ports
    check_php
    check_paths
    check_tools
    resolve_proxy_ips
    show_plan

    if [[ $CHECK_ONLY == yes ]]; then
        step "Kun kontroll (--check)"; ok "alle kontroller bestått – ingenting er endret"; exit 0
    fi
    echo
    confirm "Ser dette riktig ut? Installer nå?" || die "avbrutt – ingenting er endret"
    save_conf   # registrer installasjonen før første endring, så en ny kjøring kan fullføre etter en feil

    # 2. Endringer
    install_packages
    verify_php_modules
    create_user_dirs
    deploy_code
    setup_php_fpm
    setup_tls
    cleanup_legacy
    step "nginx"
    write_nginx full
    ok "$NGINX_SITE skrevet, testet og lastet (graceful reload)"
    setup_first_admin
    apply_app_settings
    save_conf
    verify
    summary
}

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then main "$@"; fi
