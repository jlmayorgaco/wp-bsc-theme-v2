#!/usr/bin/env bash
# BSC VPS. Read-only by default. Run as root with --repair to recover this site.
# From PowerShell in the theme directory, use the existing trusted SSH host:
# Get-Content -Raw scripts/recover-bsc-https.sh | ssh -T -o StrictHostKeyChecking=yes root@65.181.122.234 "tr -d '\r' | bash -s -- --repair"
set -eu -o pipefail
domain=bubblesskincare.com
cert=/etc/letsencrypt/live/$domain/fullchain.pem
profile=/etc/letsencrypt/renewal/${domain}_ecc/$domain.conf
conf=/etc/nginx/conf.d/force-ssl-$domain.conf
mode=${1:---check}
fail() { printf 'BSC: %s\n' "$*" >&2; exit 1; }
[[ $mode == --check || $mode == --repair ]] || fail 'Usa --check o --repair.'
[[ $(id -u) == 0 && -f /var/www/$domain/htdocs/wp-load.php ]] || fail 'Se requiere root en el VPS de BSC.'
cd /root
nginx -t
nginx -T 2>/dev/null | awk -v p="$cert;" '$1=="ssl_certificate" && $2==p {ok=1} END{exit !ok}' ||
    fail "Revisar la ruta del certificado activo de Nginx. No se confirmo $cert."
echo 'Certificado en disco:'
openssl x509 -in "$cert" -noout -subject -dates
if systemctl is-active --quiet cron && crontab -l 2>/dev/null | grep -E '^[^#]*acme\.sh.*--cron' >/dev/null; then
    echo 'Cron de acme.sh detectado para root.'
else
    echo 'Revisar la programacion de acme.sh. No se confirmo el cron de root.'
fi
if [[ $mode == --check ]]; then
    echo 'Solo diagnostico. No se aplicaron cambios.'
    exit 0
fi

https_ok() {
    local host
    for host in "$domain" "www.$domain"; do
        curl --noproxy '*' --resolve "$host:443:127.0.0.1" -fsS --max-time 12 -o /dev/null "https://$host/" || return 1
    done
}
if ! openssl x509 -in "$cert" -noout -checkend 0; then
    [[ -x /etc/letsencrypt/acme.sh && -f $profile ]] || fail 'No se encontro el perfil ECC de WordOps. Revisar el gestor instalado.'
    grep -Fqx "Le_Domain='$domain'" "$profile" && grep -Fqx "Le_Alt='www.$domain'" "$profile" ||
        fail 'El perfil ACME no coincide con los dos dominios de BSC.'
    echo 'Renovando solo el certificado de BSC con el perfil de WordOps.'
    /etc/letsencrypt/acme.sh --config-home /etc/letsencrypt/config --renew -d "$domain" --ecc </dev/null ||
        fail 'Fallo la renovacion. Revisar el registro ACME antes de reintentar.'
    openssl x509 -in "$cert" -noout -dates -checkend 0 || fail 'El certificado renovado no se instalo en la ruta activa.'
fi
if ! https_ok 2>/dev/null; then
    nginx -t && systemctl reload nginx || fail 'No se pudo recargar Nginx.'
    sleep 2
    https_ok || fail 'No se pudo validar HTTPS en ambos nombres.'
fi
echo 'HTTPS validado en el VPS, con y sin www.'

# Only add a missing HTTP virtual host if both names serve the Debian welcome page.
# Never overwrite an existing redirect or change the default for other sites.
http() { curl --noproxy '*' --resolve "$1:80:127.0.0.1" -sS --max-time 10 "${@:2}" "http://$1/"; }
redirect_ok() {
    local host result
    for host in "$domain" "www.$domain"; do
        result=$(http "$host" -o /dev/null -w '%{http_code} %{redirect_url}') || return 1
        [[ $result == "301 https://$domain/" || $result == "308 https://$domain/" ]] || return 1
    done
}
if redirect_ok; then echo 'HTTP ya redirige a HTTPS.'; exit 0; fi
for name in "$domain" "www.$domain"; do
    http "$name" | grep -F '<title>Welcome to nginx!</title>' >/dev/null ||
        fail 'La respuesta HTTP no es la pagina predeterminada. Revisar el virtual host existente.'
done
[[ ! -e $conf && ! -L $conf && ! -e $conf.disabled ]] || fail "Revisar la configuracion existente de $conf."
[[ -f $profile ]] && grep -Fqx "Le_Webroot='/var/www/html'" "$profile" ||
    fail 'Confirmar la ruta de validacion de ACME antes de modificar HTTP.'
umask 022
added=no
rollback() {
    if [[ $added == yes ]]; then
        echo 'Retirando solo el nuevo bloque HTTP de BSC.'
        unlink "$conf"
        nginx -t && systemctl reload nginx
    fi
}
trap rollback EXIT
set -C
exec 3>"$conf"
added=yes
cat >&3 <<'NGINX'
server {
    listen 80;
    server_name bubblesskincare.com www.bubblesskincare.com;
    location ^~ /.well-known/acme-challenge/ {
        root /var/www/html;
        default_type text/plain;
        try_files $uri =404;
    }
    location / { return 301 https://bubblesskincare.com$request_uri; }
}
NGINX
exec 3>&-
set +C
check=$(nginx -t 2>&1) || fail "$check"
[[ $check != *'conflicting server name'* ]] || fail "$check"
systemctl reload nginx
sleep 2
redirect_ok && https_ok || fail 'Fallo la verificacion de la nueva redireccion.'
added=no
echo 'BSC: HTTPS y redireccion HTTP verificados en el VPS.'
