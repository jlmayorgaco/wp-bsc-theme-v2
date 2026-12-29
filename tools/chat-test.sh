#!/usr/bin/env bash
# Ejecuta las suites de BSC Chat con PHP 8.2 (sodium, mysqli, mbstring) y un MySQL desechable en Docker.
# Uso desde la raíz del tema:
#   bash tools/chat-test.sh            todas las suites
#   bash tools/chat-test.sh IA08 F09   solo esos tickets
#   bash tools/chat-test.sh --php -l archivo.php   PHP con la misma configuración
# Ajustes locales opcionales: BSC_PHP (ruta a php.exe) y BSC_CHAT_TEST_DB_PORT.
set -u
cd "$(dirname "$0")/.."

PHP_BIN="${BSC_PHP:-}"
if [ -z "$PHP_BIN" ]; then
	for candidate in "$HOME"/AppData/Roaming/Local/lightning-services/php-8.2*/bin/win64/php.exe; do
		[ -x "$candidate" ] && PHP_BIN="$candidate" && break
	done
fi
[ -z "$PHP_BIN" ] && PHP_BIN="$(command -v php || true)"
if [ -z "$PHP_BIN" ]; then
	echo "No se encontró PHP 8.2. Definir BSC_PHP." >&2
	exit 2
fi

# El ejecutor lanza cada suite en un proceso hijo. La configuración viaja por PHPRC, no por argumentos.
PHP_ARGS=()
LOCAL_DIR="$(cd "$(git rev-parse --git-common-dir)" && pwd)/bsc-chat-local"
mkdir -p "$LOCAL_DIR/php"
EXT_DIR="$(dirname "$PHP_BIN")/ext"
if [ -d "$EXT_DIR" ] && ! "$PHP_BIN" -n -m | tr -d '\r' | grep -qix sodium; then
	{
		echo "extension_dir=\"$(cygpath -w "$EXT_DIR" 2>/dev/null || echo "$EXT_DIR")\""
		for ext in sodium mysqli mbstring openssl curl; do
			[ -f "$EXT_DIR/php_$ext.dll" ] && echo "extension=$ext"
		done
	} > "$LOCAL_DIR/php/php.ini.$$"
	# Reemplazo atómico: varias ejecuciones en paralelo comparten este archivo.
	mv -f "$LOCAL_DIR/php/php.ini.$$" "$LOCAL_DIR/php/php.ini"
	export PHPRC="$(cygpath -w "$LOCAL_DIR/php" 2>/dev/null || echo "$LOCAL_DIR/php")"
fi

if [ "${1:-}" = "--php" ]; then
	shift
	exec "$PHP_BIN" "${PHP_ARGS[@]}" "$@"
fi

# Base desechable: solo loopback, datos en memoria, credenciales locales sin valor fuera de este contenedor.
PORT="${BSC_CHAT_TEST_DB_PORT:-33406}"
NAME=bsc-chat-test-mysql
SECRET_FILE="$LOCAL_DIR/test-db.secret"
[ -s "$SECRET_FILE" ] || "$PHP_BIN" -r 'echo bin2hex(random_bytes(16));' > "$SECRET_FILE"
SECRET="$(cat "$SECRET_FILE")"

if command -v docker >/dev/null 2>&1; then
	export MSYS_NO_PATHCONV=1
	if ! docker ps --format '{{.Names}}' | grep -qx "$NAME"; then
		docker rm -f "$NAME" >/dev/null 2>&1
		docker run -d --name "$NAME" --tmpfs /var/lib/mysql -p "127.0.0.1:$PORT:3306" \
			-e MYSQL_ROOT_PASSWORD="$SECRET" -e MYSQL_DATABASE=bsc_chat_test_main \
			-e MYSQL_USER=bsc_chat_test -e MYSQL_PASSWORD="$SECRET" mysql:8.0 --skip-log-bin >/dev/null || echo "No se pudo iniciar MySQL desechable." >&2
	fi
	for _ in $(seq 1 60); do
		docker exec "$NAME" mysql -ubsc_chat_test -p"$SECRET" -e 'SELECT 1' bsc_chat_test_main >/dev/null 2>&1 && break
		sleep 2
	done
	export BSC_CHAT_TEST_DB_DISPOSABLE=1 BSC_CHAT_TEST_DB_HOST="127.0.0.1:$PORT" BSC_CHAT_TEST_DB_NAME=bsc_chat_test_main
	export BSC_CHAT_TEST_DB_USER=bsc_chat_test BSC_CHAT_TEST_DB_PASSWORD="$SECRET"
else
	echo "Docker no disponible. Las suites con MySQL fallarán." >&2
fi

if [ $# -eq 0 ]; then
	set -- $(ls plugins/bsc-chat/tests/unit plugins/bsc-chat/tests/integration | grep -E '^[A-Z]+[0-9]{2}\.php$' | sed 's/\.php$//' | sort -u)
fi

pass=0
failed=()
for id in "$@"; do
	out="$("$PHP_BIN" "${PHP_ARGS[@]}" plugins/bsc-chat/tests/run.php "$id" 2>&1)"
	code=$?
	# Una suite que sale en 0 sin imprimir nada no probó nada (por ejemplo, un `exit` de un descriptor sin ABSPATH).
	if [ $code -eq 0 ] && [ -z "$(printf %s "$out" | tr -d "[:space:]")" ]; then
		out="La suite terminó sin imprimir nada: no se ejecutó."
		code=1
	fi
	if [ $code -eq 0 ]; then
		pass=$((pass + 1))
	else
		failed+=("$id")
		echo "--- $id"
		echo "$out" | tail -8
	fi
done
echo "Pasaron $pass de $#."
[ ${#failed[@]} -eq 0 ] || { echo "Fallaron: ${failed[*]}"; exit 1; }
