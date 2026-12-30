#!/usr/bin/env bash
# Ensayo local del webhook de despliegue (cicd/deploy.php) sin tocar producción.
#
# Monta un remoto bare descartable, un clon que hace de "producción", el
# webhook real servido con `php -S` y un servidor de humo que responde 500 si
# el tema desplegado contiene el archivo BROKEN. Después recorre:
#   1. despliegue A -> B
#   2. reversión con `git revert` -> C (avance rápido, contenido de A)
#   3. fallo de humo: reversión automática y marcador con el commit anterior
#   4. historial reescrito: deploy.php (reset --hard) lo aplica; `git merge --ff-only` lo rechaza
#   5. exclusión de artefactos de desarrollo
#
# Uso: BSC_REHEARSAL_PHP=/ruta/php [BSC_REHEARSAL_PHP_INI=/ruta/php.ini] tools/rehearse-deploy.sh [directorio]
# Requiere git, curl, openssl y bash. El directorio no debe existir.

set -u

here="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
work="${1:-${TMPDIR:-/tmp}/bsc-deploy-rehearsal}"
php_bin="${BSC_REHEARSAL_PHP:-php}"
php_ini="${BSC_REHEARSAL_PHP_INI:-}"
web_port="${BSC_REHEARSAL_WEBHOOK_PORT:-$((20000 + RANDOM % 10000))}"
smoke_port="${BSC_REHEARSAL_SMOKE_PORT:-$((30000 + RANDOM % 10000))}"
secret='ensayo-no-es-un-secreto'
pass=0
fail=0

native() { if command -v cygpath >/dev/null 2>&1; then cygpath -m "$1"; else printf '%s' "$1"; fi; }
php_run() { if [ -n "$php_ini" ]; then "$php_bin" -c "$php_ini" "$@"; else "$php_bin" "$@"; fi; }

check() {
	if [ "$2" = "$3" ]; then
		pass=$((pass + 1)); echo "  OK   $1"
	else
		fail=$((fail + 1)); echo "  FAIL $1 (esperado '$2', obtenido '$3')"
	fi
}

[ -e "$work" ] && { echo "El directorio $work ya existe; indica uno nuevo."; exit 2; }
mkdir -p "$work/web/wp-content/themes" "$work/dev"
work="$(cd "$work" && pwd)"
origin="$work/origin.git"
web="$work/web"
prod="$web/wp-content/themes/wp-bsc-theme-v2"
dev="$work/dev"
log="$work/bsc-deploy.log"
flag_cmd='git -c user.name=Ensayo -c user.email=ensayo@example.invalid'

git init -q --bare -b main "$origin"
git clone -q "$origin" "$dev" 2>/dev/null
cd "$dev" || exit 1
git config core.autocrlf false
git checkout -q -B main
mkdir -p cicd tools tests .github/workflows vendor/swiper
cp "$here/cicd/deploy.php" cicd/deploy.php
printf 'style\n' > style.css
printf 'dev only\n' > tools/dev.js
printf 'dev only\n' > tests/a.php
printf 'dev only\n' > .github/workflows/x.yml
printf 'lib\n' > vendor/swiper/swiper-bundle.min.js
printf 'A\n' > feature.txt
git add -A && $flag_cmd commit -q -m "A: base publicada"
sha_a="$(git rev-parse HEAD)"
git push -q origin main

printf 'B\n' > feature.txt
printf 'extra\n' > extra.txt
git add -A && $flag_cmd commit -q -m "B: cambio publicado"
sha_b="$(git rev-parse HEAD)"

# "Producción" parte de A.
git clone -q "$origin" "$prod" 2>/dev/null
git -C "$prod" checkout -q "$sha_a" -B main
git -C "$prod" config core.autocrlf false

# Servidor de humo: 200 salvo que el tema desplegado tenga un archivo BROKEN.
cat > "$work/smoke-router.php" <<PHP
<?php
if ( file_exists( '$(native "$prod")/BROKEN' ) ) { http_response_code( 500 ); echo 'fatal'; return; }
echo 'ok';
PHP

export GITHUB_WEBHOOK_SECRET="$secret"
export BSC_DEPLOY_WEBHOOK_ENABLED=1
export BSC_DEPLOY_WEB_ROOT="$(native "$web")"
export BSC_DEPLOY_REPO_DIR="$(native "$prod")"
export BSC_DEPLOY_LOG="$(native "$log")"
export BSC_DEPLOY_SMOKE_URL="http://127.0.0.1:$smoke_port/"
export BSC_DEPLOY_CACHE_DIR=''
export BSC_DEPLOY_REF=refs/heads/main

php_run -S "127.0.0.1:$smoke_port" "$(native "$work/smoke-router.php")" >"$work/smoke-server.log" 2>&1 &
smoke_pid=$!
# php -S no rellena filter_input(INPUT_SERVER): en la copia del ensayo se lee $_SERVER (FPM sí lo rellena).
# El resto de deploy.php es idéntico. Vive fuera del repo para que git clean no la borre.
mkdir -p "$work/webhook"
sed -E "s/filter_input\( INPUT_SERVER, ('[A-Z_0-9]+')[^)]*\)/( \$_SERVER[\1] ?? null )/" "$prod/cicd/deploy.php" > "$work/webhook/deploy.php"
php_run -S "127.0.0.1:$web_port" -t "$(native "$work/webhook")" >"$work/webhook-server.log" 2>&1 &
web_pid=$!
# Solo los dos procesos hijos de este script; en Git Bash `kill` no alcanza al php.exe nativo.
stop_children() {
	local pid winpid
	for pid in $smoke_pid $web_pid; do
		winpid="$(cat "/proc/$pid/winpid" 2>/dev/null)"
		if [ -n "$winpid" ]; then taskkill //F //PID "$winpid" >/dev/null 2>&1; else kill "$pid" 2>/dev/null; fi
	done
}
trap stop_children EXIT
for _ in $(seq 1 30); do
	curl -s -o /dev/null "http://127.0.0.1:$smoke_port/" && curl -s -o /dev/null "http://127.0.0.1:$web_port/deploy.php" && break
	sleep 0.3
done

# Entrega firmada como la de GitHub. Devuelve el código HTTP y deja el cuerpo en $work/last.txt.
deliver() {
	local payload="${1:-}" sig; [ -n "$payload" ] || payload='{"ref":"refs/heads/main"}'
	sig="sha256=$(printf '%s' "$payload" | openssl dgst -sha256 -hmac "$secret" | sed 's/^.* //')"
	curl -s -o "$work/last.txt" -w '%{http_code}' -X POST "http://127.0.0.1:$web_port/deploy.php" \
		-H 'X-GitHub-Event: push' -H "X-Hub-Signature-256: $sig" -H 'Content-Type: application/json' --data "$payload"
}
marker() { tr -d '\r\n' < "$web/deploy-version.txt"; }
head_of() { git -C "$prod" rev-parse HEAD; }

echo "== 0. Seguridad del webhook"
check "firma inválida -> 403" 403 "$(curl -s -o /dev/null -w '%{http_code}' -X POST "http://127.0.0.1:$web_port/deploy.php" -H 'X-GitHub-Event: push' -H 'X-Hub-Signature-256: sha256=00' --data '{}')"
check "push a otra rama -> 202 sin desplegar" 202 "$(deliver '{"ref":"refs/heads/MVP2"}')"
check "producción sigue en A" "$sha_a" "$(head_of)"

echo "== 1. Despliegue A -> B"
git -C "$dev" push -q origin main
check "webhook -> 200" 200 "$(deliver)"
check "HEAD de producción = B" "$sha_b" "$(head_of)"
check "marcador = B" "$sha_b" "$(marker)"
check "feature.txt = B" "B" "$(tr -d '\r\n' < "$prod/feature.txt")"

echo "== 2. Reversión con git revert (avance rápido) -> C"
cd "$dev" || exit 1
$flag_cmd revert --no-edit "$sha_b" >/dev/null
sha_c="$(git rev-parse HEAD)"
git push -q origin main
check "C desciende de B (sin reescribir historia)" 0 "$(git merge-base --is-ancestor "$sha_b" "$sha_c"; echo $?)"
check "webhook -> 200" 200 "$(deliver)"
check "HEAD de producción = C" "$sha_c" "$(head_of)"
check "marcador = C (no A ni B)" "$sha_c" "$(marker)"
check "árbol de C = árbol de A" "$(git rev-parse "$sha_a^{tree}")" "$(git rev-parse "$sha_c^{tree}")"
check "extra.txt desaparece" "no" "$([ -e "$prod/extra.txt" ] && echo si || echo no)"
check "la copia en producción avanza en rápido (git merge --ff-only)" 0 "$(git -C "$prod" merge-base --is-ancestor "$sha_b" "$sha_c"; echo $?)"

echo "== 5. Artefactos de desarrollo"
check "tools/ eliminado" no "$([ -e "$prod/tools" ] && echo si || echo no)"
check "tests/ eliminado" no "$([ -e "$prod/tests" ] && echo si || echo no)"
check ".github/ eliminado" no "$([ -e "$prod/.github" ] && echo si || echo no)"
check "cicd/deploy.php se conserva" si "$([ -e "$prod/cicd/deploy.php" ] && echo si || echo no)"
check "vendor/swiper se conserva" si "$([ -e "$prod/vendor/swiper/swiper-bundle.min.js" ] && echo si || echo no)"
check "robots.txt escrito" si "$([ -e "$web/robots.txt" ] && echo si || echo no)"

echo "== 3. Fallo de humo: reversión automática del webhook"
cd "$dev" || exit 1
printf 'roto\n' > BROKEN
git add -A && $flag_cmd commit -q -m "D: cambio que rompe la portada"
sha_d="$(git rev-parse HEAD)"
git push -q origin main
check "webhook -> 500" 500 "$(deliver)"
check "HEAD vuelve a C" "$sha_c" "$(head_of)"
check "marcador = C (no D): el verificador de Actions fallará" "$sha_c" "$(marker)"
check "el cuerpo informa la reversión" 1 "$(grep -c 'rolled back to' "$work/last.txt")"
check "BROKEN ya no está en producción" no "$([ -e "$prod/BROKEN" ] && echo si || echo no)"
# Reparación desde GitHub: revertir D (avance rápido) y volver a entregar.
$flag_cmd revert --no-edit "$sha_d" >/dev/null
sha_e="$(git rev-parse HEAD)"
git push -q origin main
check "webhook tras revertir D -> 200" 200 "$(deliver)"
check "marcador = E" "$sha_e" "$(marker)"

echo "== 4. Historial reescrito en main"
cd "$dev" || exit 1
git reset -q --hard "$sha_a"
printf 'F\n' > feature.txt
git add -A && $flag_cmd commit -q -m "F: historial reescrito"
sha_f="$(git rev-parse HEAD)"
git push -q --force origin main
check "E no es antecesor de F" 1 "$(git merge-base --is-ancestor "$sha_e" "$sha_f"; echo $?)"
# Lo que haría un servidor restringido a avance rápido:
git -C "$prod" fetch -q origin
check "git merge --ff-only se niega" 128 "$(git -C "$prod" merge --ff-only origin/main >/dev/null 2>&1; echo $?)"
check "producción no se movió con ff-only" "$sha_e" "$(head_of)"
# Lo que hace el deploy.php real: fetch + reset --hard origin/main.
check "deploy.php real -> 200" 200 "$(deliver)"
check "HEAD = F" "$sha_f" "$(head_of)"
check "marcador = F" "$sha_f" "$(marker)"

echo
echo "Resultado: $pass correctas, $fail fallidas. Registro del webhook: $log"
[ "$fail" -eq 0 ]
