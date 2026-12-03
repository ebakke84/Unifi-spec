#!/usr/bin/env bash
# UniFi Spec – installasjon og oppdatering
# For Ubuntu (testet mot 26.04) / Debian med nginx installert fra apt.
#
#   sudo ./install.sh                         # første installasjon (spør om det som trengs)
#   sudo ./install.sh                         # senere kjøringer = oppdatering med lagrede valg
#   sudo ./install.sh --reconfigure           # endre domene, tilgang osv.
#   sudo ./install.sh --help                  # alle valg
set -Eeuo pipefail

# ---------- Faste stier ----------
APP_USER=unifispec
APP_DIR=/var/www/unifispec
DATA_DIR=/var/lib/unifispec
LOG_DIR=/var/log/unifispec
ACME_DIR=/var/www/letsencrypt
CONF_DIR=/etc/unifispec
CONF_FILE=$CONF_DIR/install.conf
HTPASSWD=/etc/nginx/unifispec.htpasswd
NGINX_SITE=/etc/nginx/sites-available/unifispec
NGINX_LINK=/etc/nginx/sites-enabled/unifispec
LOGROTATE=/etc/logrotate.d/unifispec
DB=$DATA_DIR/unifispec.sqlite
SRC_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
APP_FILES=(index.php admin.php lib.php config.php app.js style.css bin/set-password.php)

# ---------- Valg (kan settes med flagg eller lagres i $CONF_FILE) ----------
DOMAIN=""
EMAIL=""
SITE_ALLOW=""          # kommaseparert, f.eks. "10.0.0.0/8,192.168.0.0/16" – tom = salgssiden er åpen
ADMIN_ALLOW=""         # kommaseparert – tom = ingen IP-begrensning på admin
BASIC_AUTH=yes         # nginx basic auth foran admin.php
BASIC_USER=admin
CERT=""                # eget sertifikat (fullchain) – tom = Let's Encrypt
KEY=""
ADMIN_OPEN=no

RECONFIGURE=no
RESET_PASSWORDS=no
UNINSTALL=no
PURGE=no
GENERATED=()           # passord som er generert i denne kjøringen (vises til slutt)

# ---------- Hjelpere ----------
c_ok=$'\e[32m'; c_warn=$'\e[33m'; c_err=$'\e[31m'; c_b=$'\e[1m'; c_0=$'\e[0m'
[[ -t 1 ]] || { c_ok=; c_warn=; c_err=; c_b=; c_0=; }
step() { echo; echo "${c_b}==> $*${c_0}"; }
ok()   { echo "  ${c_ok}✓${c_0} $*"; }
warn() { echo "  ${c_warn}!${c_0} $*"; }
die()  { echo "${c_err}FEIL:${c_0} $*" >&2; exit 1; }
trap 'die "uventet feil på linje $LINENO: $BASH_COMMAND"' ERR
interactive() { [[ -t 0 ]]; }

usage() {
    cat <<EOF
Bruk: sudo $0 [valg]

  --domain NAVN          Domenet siden skal ligge på (påkrevd første gang)
  --email ADRESSE        E-post til Let's Encrypt (varsler om utløp)
  --site-allow LISTE     Begrens HELE nettstedet til IP-nett, f.eks. "10.0.0.0/8,192.168.1.0/24"
  --admin-allow LISTE    Begrens admin.php til IP-nett (i tillegg til basic auth)
  --no-basic-auth        Ikke bruk basic auth foran admin (krever --admin-allow)
  --basic-auth-user NAVN Brukernavn for basic auth (standard: admin)
  --admin-open           Tillat admin uten noen nginx-beskyttelse (frarådes)
  --cert FIL --key FIL   Bruk eget sertifikat i stedet for Let's Encrypt
  --reconfigure          Spør/endre innstillinger på nytt i stedet for å bruke lagrede
  --reset-passwords      Sett nytt basic auth- og admin-passord
  --uninstall            Fjern appen (beholder databasen)
  --purge                Sammen med --uninstall: slett også database, logger og systembruker
  -h, --help             Denne hjelpen

Lagrede valg: $CONF_FILE
EOF
}

parse_args() {
    while [[ $# -gt 0 ]]; do
        case "$1" in
            --domain)          DOMAIN=${2:?}; shift ;;
            --email)           EMAIL=${2:?}; shift ;;
            --site-allow)      SITE_ALLOW=${2-}; shift ;;
            --admin-allow)     ADMIN_ALLOW=${2-}; shift ;;
            --no-basic-auth)   BASIC_AUTH=no ;;
            --basic-auth-user) BASIC_USER=${2:?}; shift ;;
            --admin-open)      ADMIN_OPEN=yes ;;
            --cert)            CERT=${2:?}; shift ;;
            --key)             KEY=${2:?}; shift ;;
            --reconfigure)     RECONFIGURE=yes ;;
            --reset-passwords) RESET_PASSWORDS=yes ;;
            --uninstall)       UNINSTALL=yes ;;
            --purge)           PURGE=yes ;;
            -h|--help)         usage; exit 0 ;;
            *) die "ukjent valg: $1 (se --help)" ;;
        esac
        shift
    done
}

gen_pw() { openssl rand -base64 32 | tr -dc 'A-Za-z0-9' | head -c 20; }
remember_generated() { # vis med en gang (i tilfelle skriptet stopper senere) og igjen til slutt
    GENERATED+=("$1: $2")
    echo "  ${c_warn}Generert${c_0} $1: ${c_b}$2${c_0}  ← lagre i passordhvelvet"
}

# Spør om passord (minst 12 tegn). Tomt svar = generer. Resultat i $SECRET.
ask_secret() {
    local prompt=$1 a b
    if ! interactive; then SECRET=$(gen_pw); remember_generated "$prompt" "$SECRET"; return; fi
    while true; do
        read -rsp "  $prompt (minst 12 tegn, tom = generer): " a; echo
        if [[ -z $a ]]; then SECRET=$(gen_pw); remember_generated "$prompt" "$SECRET"; return; fi
        if (( ${#a} < 12 )); then warn "for kort"; continue; fi
        read -rsp "  Gjenta: " b; echo
        [[ $a == "$b" ]] && { SECRET=$a; return; }
        warn "passordene er ikke like"
    done
}

ask() { # ask VAR "Spørsmål" [standard]
    local var=$1 q=$2 def=${3-} ans
    interactive || { printf -v "$var" '%s' "$def"; return; }
    read -rp "  $q${def:+ [$def]}: " ans
    printf -v "$var" '%s' "${ans:-$def}"
}

valid_domain() { [[ $1 =~ ^([A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,}$ ]]; }
valid_cidr_list() { # tom liste er gyldig
    local item
    [[ -z $1 ]] && return 0
    IFS=',' read -ra items <<<"$1"
    for item in "${items[@]}"; do
        item=${item// /}
        [[ $item =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}(/[0-9]{1,2})?$ || $item =~ ^[0-9A-Fa-f:]+:[0-9A-Fa-f:]*(/[0-9]{1,3})?$ ]] || return 1
    done
}

# Lager allow/deny-linjer med gitt innrykk
allow_lines() {
    local list=$1 indent=$2 item out=""
    IFS=',' read -ra items <<<"$list"
    for item in "${items[@]}"; do
        item=${item// /}; [[ -n $item ]] && out+="${indent}allow ${item};"$'\n'
    done
    out+="${indent}deny  all;"
    printf '%s' "$out"
}

save_conf() {
    install -d -m 700 "$CONF_DIR"
    umask 077
    {
        echo "# Lagret av install.sh $(date -Is)"
        for v in DOMAIN EMAIL SITE_ALLOW ADMIN_ALLOW BASIC_AUTH BASIC_USER CERT KEY ADMIN_OPEN; do
            printf '%s=%q\n' "$v" "${!v}"
        done
    } >"$CONF_FILE"
    umask 022
}

# ---------- Kontroller ----------
preflight() {
    [[ $EUID -eq 0 ]] || die "må kjøres som root (sudo $0)"
    [[ -r /etc/os-release ]] && . /etc/os-release
    case "${ID:-}" in
        ubuntu|debian) ok "${PRETTY_NAME:-$ID}" ;;
        *) warn "laget for Ubuntu/Debian – fant ${PRETTY_NAME:-ukjent}. Fortsetter likevel." ;;
    esac
    command -v nginx >/dev/null || die "nginx er ikke installert. Kjør: sudo apt install nginx"
    dpkg -s nginx >/dev/null 2>&1 || dpkg -s nginx-core >/dev/null 2>&1 || dpkg -s nginx-full >/dev/null 2>&1 \
        || warn "nginx ser ikke ut til å være installert fra apt – snippets/fastcgi-php.conf må finnes"
    [[ -f /etc/nginx/snippets/fastcgi-php.conf ]] || die "mangler /etc/nginx/snippets/fastcgi-php.conf (nginx fra apt forventes)"
    for f in "${APP_FILES[@]}" deploy/nginx-unifispec.conf deploy/php-fpm-unifispec.conf deploy/logrotate-unifispec; do
        [[ -f $SRC_DIR/$f ]] || die "finner ikke $f – kjør skriptet fra en klon av repoet"
    done
    ok "nginx $(nginx_version)"
}

nginx_version() { nginx -v 2>&1 | grep -oE '[0-9]+\.[0-9]+\.[0-9]+' | head -1; }
version_ge() { [[ "$(printf '%s\n' "$2" "$1" | sort -V | head -1)" == "$2" ]]; }

configure() {
    if [[ -f $CONF_FILE && $RECONFIGURE == no ]]; then
        # Flagg på kommandolinjen vinner over lagrede verdier
        local d=$DOMAIN e=$EMAIL sa=$SITE_ALLOW aa=$ADMIN_ALLOW ba=$BASIC_AUTH bu=$BASIC_USER c=$CERT k=$KEY ao=$ADMIN_OPEN
        # shellcheck disable=SC1090
        . "$CONF_FILE"
        [[ -n $d ]] && DOMAIN=$d; [[ -n $e ]] && EMAIL=$e; [[ -n $sa ]] && SITE_ALLOW=$sa; [[ -n $aa ]] && ADMIN_ALLOW=$aa
        [[ $ba == no ]] && BASIC_AUTH=no; [[ $bu != admin ]] && BASIC_USER=$bu
        [[ -n $c ]] && CERT=$c; [[ -n $k ]] && KEY=$k; [[ $ao == yes ]] && ADMIN_OPEN=yes
        ok "bruker lagrede innstillinger fra $CONF_FILE (oppdatering)"
        return
    fi

    step "Innstillinger"
    [[ -n $DOMAIN ]] || ask DOMAIN "Domene (f.eks. spec.firma.no)"
    [[ -n $DOMAIN ]] || die "domene mangler (--domain)"
    if [[ -z $CERT ]]; then
        [[ -n $EMAIL ]] || ask EMAIL "E-post til Let's Encrypt (tom = ingen)"
    fi
    if interactive && [[ $RECONFIGURE == yes || ! -f $CONF_FILE ]]; then
        echo
        echo "  Tilgang. Oppgi IP-nett kommaseparert (f.eks. 10.0.0.0/8,192.168.1.0/24)."
        ask SITE_ALLOW  "Begrens HELE nettstedet til disse nettene (tom = salgssiden er åpen)" "$SITE_ALLOW"
        ask ADMIN_ALLOW "Begrens admin til disse nettene (tom = ingen IP-begrensning)" "$ADMIN_ALLOW"
        local yn; ask yn "Basic auth (ekstra passord i nginx) foran admin? (j/n)" "$([[ $BASIC_AUTH == yes ]] && echo j || echo n)"
        [[ $yn =~ ^[jJyY] ]] && BASIC_AUTH=yes || BASIC_AUTH=no
        [[ $BASIC_AUTH == yes ]] && ask BASIC_USER "Brukernavn for basic auth" "$BASIC_USER"
    fi
}

validate() {
    valid_domain "$DOMAIN"            || die "ugyldig domene: $DOMAIN"
    valid_cidr_list "$SITE_ALLOW"     || die "ugyldig IP-liste i --site-allow: $SITE_ALLOW"
    valid_cidr_list "$ADMIN_ALLOW"    || die "ugyldig IP-liste i --admin-allow: $ADMIN_ALLOW"
    [[ $BASIC_USER =~ ^[A-Za-z0-9._-]+$ ]] || die "ugyldig brukernavn for basic auth"
    if [[ $BASIC_AUTH == no && -z $ADMIN_ALLOW && -z $SITE_ALLOW && $ADMIN_OPEN != yes ]]; then
        die "admin ville vært åpent for hele internett. Bruk basic auth, --admin-allow/--site-allow, eller --admin-open hvis du virkelig mener det."
    fi
    if [[ -n $CERT || -n $KEY ]]; then
        [[ -r $CERT && -r $KEY ]] || die "finner ikke sertifikat/nøkkel: $CERT / $KEY"
    fi
}

# ---------- Installasjon ----------
install_packages() {
    step "Pakker"
    local pkgs=(php-fpm php-sqlite3 sqlite3 openssl curl)
    [[ -z $CERT ]] && pkgs+=(certbot)
    export DEBIAN_FRONTEND=noninteractive
    apt-get update -qq
    apt-get install -y -qq "${pkgs[@]}" >/dev/null
    PHPV=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
    php -r 'exit(PHP_VERSION_ID >= 80100 ? 0 : 1);' || die "PHP 8.1 eller nyere kreves (fant $PHPV)"
    php -m | grep -qi '^pdo_sqlite$' || die "pdo_sqlite mangler etter installasjon av php-sqlite3"
    [[ -d /etc/php/$PHPV/fpm/pool.d ]] || die "finner ikke /etc/php/$PHPV/fpm/pool.d"
    ok "PHP $PHPV med pdo_sqlite, ${pkgs[*]}"
}

create_user_dirs() {
    step "Bruker og mapper"
    if ! id "$APP_USER" >/dev/null 2>&1; then
        useradd --system --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin "$APP_USER"
        ok "opprettet systembruker $APP_USER"
    else
        ok "systembruker $APP_USER finnes"
    fi
    install -d -o "$APP_USER" -g "$APP_USER" -m 750 "$DATA_DIR" "$DATA_DIR/sessions" "$LOG_DIR"
    find "$DATA_DIR" -mindepth 1 -exec chown "$APP_USER:$APP_USER" {} +
    install -d -o root -g root -m 755 "$ACME_DIR"
    ok "$DATA_DIR (750, $APP_USER) – database og sessions"
    ok "$LOG_DIR (750, $APP_USER) – PHP-feillogg"
}

deploy_code() {
    step "Kode → $APP_DIR"
    local new=$APP_DIR.new f
    rm -rf "$new"
    install -d -o root -g root -m 755 "$new" "$new/bin"
    for f in "${APP_FILES[@]}"; do
        install -o root -g root -m 644 "$SRC_DIR/$f" "$new/$f"
    done
    if [[ -d $APP_DIR ]]; then
        rm -rf "$APP_DIR.old"
        mv "$APP_DIR" "$APP_DIR.old"
    fi
    mv "$new" "$APP_DIR"
    rm -rf "$APP_DIR.old"
    ok "kun appfilene kopiert, eid av root og skrivebeskyttet (644/755)"
    if [[ -d $SRC_DIR/.git ]] && command -v git >/dev/null; then
        ok "versjon $(git -C "$SRC_DIR" rev-parse --short HEAD 2>/dev/null || echo ukjent)"
    fi
}

setup_php_fpm() {
    step "PHP-FPM-pool"
    local pool=/etc/php/$PHPV/fpm/pool.d/unifispec.conf
    install -o root -g root -m 644 "$SRC_DIR/deploy/php-fpm-unifispec.conf" "$pool"
    "php-fpm$PHPV" -t >/dev/null 2>&1 || { "php-fpm$PHPV" -t; die "PHP-FPM-konfig feiler"; }
    systemctl enable --quiet "php$PHPV-fpm"
    systemctl restart "php$PHPV-fpm"
    for _ in {1..20}; do [[ -S /run/php/unifispec.sock ]] && break; sleep 0.25; done
    [[ -S /run/php/unifispec.sock ]] || die "socket /run/php/unifispec.sock ble ikke opprettet"
    install -o root -g root -m 644 "$SRC_DIR/deploy/logrotate-unifispec" "$LOGROTATE"
    ok "$pool (bruker $APP_USER, open_basedir, farlige funksjoner av)"
}

render_nginx() { # render_nginx full|bootstrap  → stdout
    local mode=$1 tpl listen site admin=""
    tpl=$(<"$SRC_DIR/deploy/nginx-unifispec.conf")
    if [[ $mode == bootstrap ]]; then
        tpl=$(sed '/^# BEGIN HTTPS/,/^# END HTTPS/d' <<<"$tpl")
    else
        if version_ge "$(nginx_version)" 1.25.1; then
            listen=$'    listen 443 ssl;\n    listen [::]:443 ssl;\n    http2 on;'
        else
            listen=$'    listen 443 ssl http2;\n    listen [::]:443 ssl http2;'
        fi
        if [[ -n $SITE_ALLOW ]]; then site=$(allow_lines "$SITE_ALLOW" "    "); else site="    # (åpent)"; fi
        [[ -n $ADMIN_ALLOW ]] && admin+=$(allow_lines "$ADMIN_ALLOW" "        ")$'\n'
        if [[ $BASIC_AUTH == yes ]]; then
            admin+=$'        auth_basic "UniFi Spec admin";\n'"        auth_basic_user_file $HTPASSWD;"
        fi
        if [[ -z $admin && -n $SITE_ALLOW ]]; then admin="        # (arver IP-begrensningen for hele nettstedet)"
        elif [[ -z $admin ]]; then admin="        # (ingen ekstra beskyttelse – kun appens egen innlogging)"; fi
        tpl=${tpl//__LISTEN_SSL__/$listen}
        tpl=${tpl//__SSL_CERT__/$SSL_CERT}
        tpl=${tpl//__SSL_KEY__/$SSL_KEY}
        tpl=${tpl//__SITE_ACCESS__/$site}
        tpl=${tpl//__ADMIN_ACCESS__/${admin%$'\n'}}
    fi
    printf '%s\n' "${tpl//__DOMAIN__/$DOMAIN}"
}

write_nginx() { # write_nginx full|bootstrap
    local mode=$1 backup=""
    install -d -m 755 "$(dirname "$NGINX_SITE")" "$(dirname "$NGINX_LINK")"
    [[ -f $NGINX_SITE ]] && { backup=$(mktemp); cp -a "$NGINX_SITE" "$backup"; }
    render_nginx "$mode" >"$NGINX_SITE"
    chmod 644 "$NGINX_SITE"
    ln -sfn "$NGINX_SITE" "$NGINX_LINK"
    if ! nginx -t >/dev/null 2>&1; then
        nginx -t || true
        if [[ -n $backup ]]; then cp -a "$backup" "$NGINX_SITE"; else rm -f "$NGINX_SITE" "$NGINX_LINK"; fi
        die "nginx-konfig feilet – forrige versjon er lagt tilbake"
    fi
    [[ -n $backup ]] && rm -f "$backup"
    systemctl enable --quiet nginx
    systemctl reload nginx 2>/dev/null || systemctl restart nginx
}

setup_tls() {
    step "TLS-sertifikat"
    if [[ -n $CERT ]]; then
        SSL_CERT=$CERT; SSL_KEY=$KEY
        ok "bruker eget sertifikat $CERT"
        return
    fi
    SSL_CERT=/etc/letsencrypt/live/$DOMAIN/fullchain.pem
    SSL_KEY=/etc/letsencrypt/live/$DOMAIN/privkey.pem
    if [[ -f $SSL_CERT ]]; then
        ok "Let's Encrypt-sertifikat finnes for $DOMAIN (fornyes automatisk)"
        return
    fi
    write_nginx bootstrap
    local mail=(--register-unsafely-without-email)
    [[ -n $EMAIL ]] && mail=(--email "$EMAIL")
    echo "  Henter sertifikat for $DOMAIN (DNS må peke hit og port 80 må være åpen)…"
    certbot certonly --webroot -w "$ACME_DIR" -d "$DOMAIN" "${mail[@]}" \
        --agree-tos --non-interactive --deploy-hook "systemctl reload nginx" \
        || die "certbot feilet. Sjekk DNS for $DOMAIN og at port 80 er åpen inn, og kjør skriptet igjen. (Alternativ: --cert/--key)"
    ok "sertifikat hentet, automatisk fornying via certbot.timer"
}

setup_basic_auth() {
    [[ $BASIC_AUTH == yes ]] || { rm -f "$HTPASSWD"; return; }
    step "Basic auth for admin"
    if [[ -s $HTPASSWD && $RESET_PASSWORDS == no ]] && grep -q "^$BASIC_USER:" "$HTPASSWD"; then
        ok "beholder eksisterende passord for '$BASIC_USER' ($HTPASSWD)"
        return
    fi
    ask_secret "Basic auth-passord for '$BASIC_USER'"
    local hash; hash=$(openssl passwd -6 -stdin <<<"$SECRET")
    umask 027
    printf '%s:%s\n' "$BASIC_USER" "$hash" >"$HTPASSWD"
    umask 022
    chown root:www-data "$HTPASSWD"; chmod 640 "$HTPASSWD"
    ok "$HTPASSWD (root:www-data 640)"
}

setup_admin_password() {
    local has=0
    if [[ -f $DB ]]; then
        has=$(php -r '$d = new PDO("sqlite:" . $argv[1]); $s = $d->prepare("SELECT COUNT(*) FROM settings WHERE k = ?"); $s->execute([$argv[2]]); echo (int)$s->fetchColumn();' "$DB" admin_hash 2>/dev/null || echo 0)
    fi
    if [[ $has == 1 && $RESET_PASSWORDS == no ]]; then
        step "Admin-passord i appen"; ok "allerede satt (bytt i admin eller med --reset-passwords)"; return
    fi
    step "Admin-passord i appen"
    ask_secret "Admin-passord (innlogging i admin.php)"
    printf '%s\n%s\n' "$SECRET" "$SECRET" | runuser -u "$APP_USER" -- php "$APP_DIR/bin/set-password.php" >/dev/null
    chmod 640 "$DB" 2>/dev/null || true
    ok "satt – database $DB"
}

verify() {
    step "Kontroll"
    local base="https://$DOMAIN" res=(--resolve "$DOMAIN:443:127.0.0.1") code f bad=0
    local k=(); [[ -n $CERT ]] && k=(-k)
    for f in lib.php config.php bin/set-password.php .git/config README.md install.sh deploy/nginx-unifispec.conf; do
        code=$(curl -s "${k[@]}" "${res[@]}" -o /dev/null -w '%{http_code}' "$base/$f" || echo 000)
        if [[ $code == 200 ]]; then warn "/$f gir 200 – skal ikke være tilgjengelig!"; bad=1; fi
    done
    (( bad == 0 )) && ok "interne filer er ikke tilgjengelige (404/403)"
    code=$(curl -s "${k[@]}" "${res[@]}" -o /dev/null -w '%{http_code}' "$base/index.php" || echo 000)
    case $code in
        200) ok "salgssiden svarer (200)";;
        403) ok "salgssiden svarer 403 fra localhost (forventet med --site-allow)";;
        *)   warn "salgssiden svarte $code fra localhost";;
    esac
    code=$(curl -s "${k[@]}" "${res[@]}" -o /dev/null -w '%{http_code}' "$base/admin.php" || echo 000)
    case $code in
        401|403) ok "admin er beskyttet av nginx ($code uten innlogging)";;
        200)     [[ $ADMIN_OPEN == yes ]] && warn "admin er åpent (valgt med --admin-open)" || warn "admin svarte 200 uten nginx-innlogging";;
        *)       warn "admin svarte $code";;
    esac
    if command -v ufw >/dev/null && ufw status 2>/dev/null | grep -q "Status: active"; then
        ufw status | grep -qE '(80|443|Nginx)' || warn "ufw er aktiv uten regel for web. Kjør: sudo ufw allow 'Nginx Full'"
    fi
}

summary() {
    step "Ferdig"
    echo "  Salgsside : https://$DOMAIN/"
    echo "  Admin     : https://$DOMAIN/admin.php"
    [[ $BASIC_AUTH == yes ]] && echo "              → først nginx basic auth (bruker '$BASIC_USER'), deretter appens admin-passord"
    [[ -n $ADMIN_ALLOW ]] && echo "              → kun fra: $ADMIN_ALLOW"
    [[ -n $SITE_ALLOW ]]  && echo "  Hele siden kun fra: $SITE_ALLOW"
    echo "  Database  : $DB"
    echo "  Valg      : $CONF_FILE  (endre med --reconfigure)"
    echo "  Oppdater  : cd $SRC_DIR && git pull && sudo ./install.sh"
    if (( ${#GENERATED[@]} )); then
        echo
        echo "  ${c_warn}Genererte passord – lagre dem i passordhvelvet nå, de vises ikke igjen:${c_0}"
        printf '    %s\n' "${GENERATED[@]}"
    fi
}

uninstall() {
    [[ $EUID -eq 0 ]] || die "må kjøres som root"
    step "Avinstallerer UniFi Spec"
    rm -f "$NGINX_LINK" "$NGINX_SITE" "$HTPASSWD" "$LOGROTATE"
    nginx -t >/dev/null 2>&1 && systemctl reload nginx || warn "sjekk nginx -t"
    rm -f /etc/php/*/fpm/pool.d/unifispec.conf
    for s in /lib/systemd/system/php*-fpm.service; do
        [[ -e $s ]] && systemctl restart "$(basename "$s" .service)" || true
    done
    rm -rf "$APP_DIR" "$CONF_DIR"
    ok "nginx-site, PHP-FPM-pool og kode fjernet"
    if [[ $PURGE == yes ]]; then
        rm -rf "$DATA_DIR" "$LOG_DIR"
        userdel "$APP_USER" 2>/dev/null || true
        ok "database, logger og systembruker slettet"
    else
        ok "databasen er beholdt i $DATA_DIR (bruk --purge for å slette)"
    fi
    echo "  Let's Encrypt-sertifikat er beholdt. Fjern med: sudo certbot delete --cert-name <domene>"
}

main() {
    parse_args "$@"
    if [[ $UNINSTALL == yes ]]; then uninstall; exit 0; fi
    step "Kontrollerer system"
    preflight
    configure
    validate
    install_packages
    create_user_dirs
    deploy_code
    setup_php_fpm
    setup_tls
    setup_basic_auth
    write_nginx full
    ok "nginx-konfig skrevet og lastet ($NGINX_SITE)"
    setup_admin_password
    save_conf
    verify
    summary
}

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then main "$@"; fi
