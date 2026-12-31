#!/usr/bin/env bash
# Recupera desde cero el entorno local de pruebas de BSC Chat: el MySQL desechable de tools/chat-test.sh y datos sintéticos.
# Uso desde la raíz del tema:
#   bash tools/chat-env.sh up        crea o reutiliza el contenedor y espera a que responda (idempotente)
#   bash tools/chat-env.sh down      borra el contenedor y sus datos en memoria (idempotente)
#   bash tools/chat-env.sh seed      siembra datos sintéticos con el prefijo ops11seed_ (borra y recrea solo ese prefijo)
#   bash tools/chat-env.sh health    comprueba contenedor, puerto solo en loopback, base, tablas, conteos y lectura descifrada
#   bash tools/chat-env.sh reset     down + up + seed + health
#   bash tools/chat-env.sh clean     borra las tablas del prefijo sembrado
#   bash tools/chat-env.sh status    estado del contenedor, sin secretos
#   bash tools/chat-env.sh php ARGS  ejecuta PHP con la base desechable exportada (por ejemplo, ops11-load.php)
# Ajustes: BSC_CHAT_TEST_DB_PORT (33406), BSC_CHAT_TEST_DB_CONTAINER (bsc-chat-test-mysql; debe empezar por bsc-chat- y
# terminar en mysql) y BSC_CHAT_ENV_PREFIX (ops11seed_). Las opciones extra de seed/health/clean pasan a ops11-env.php.
# Atención: `down` y `reset` sobre el contenedor por omisión cortan cualquier `tools/chat-test.sh` que esté corriendo.
set -u
cd "$(dirname "$0")/.."

cmd="${1:-}"
[ $# -gt 0 ] && shift
PORT="${BSC_CHAT_TEST_DB_PORT:-33406}"
NAME="${BSC_CHAT_TEST_DB_CONTAINER:-bsc-chat-test-mysql}"
PREFIX="${BSC_CHAT_ENV_PREFIX:-ops11seed_}"
if ! printf %s "$NAME" | grep -Eqx 'bsc-chat-[a-z0-9-]*mysql'; then
	echo "BSC_CHAT_TEST_DB_CONTAINER debe empezar por bsc-chat- y terminar en mysql." >&2
	exit 2
fi
if ! printf %s "$PORT" | grep -Eqx '[1-9][0-9]{3,4}' || [ "$PORT" -gt 65535 ]; then
	echo "BSC_CHAT_TEST_DB_PORT inválido." >&2
	exit 2
fi
LOCAL_DIR="$(cd "$(git rev-parse --git-common-dir)" && pwd)/bsc-chat-local"
SECRET_FILE="$LOCAL_DIR/test-db.secret"
export MSYS_NO_PATHCONV=1

need_docker() {
	command -v docker >/dev/null 2>&1 || { echo "Docker no disponible." >&2; exit 1; }
}

# Crea la credencial local de un solo uso si falta. Nunca se imprime.
secret() {
	mkdir -p "$LOCAL_DIR"
	if [ ! -s "$SECRET_FILE" ]; then
		bash tools/chat-test.sh --php -r 'echo bin2hex(random_bytes(16));' > "$SECRET_FILE.$$" && mv -f "$SECRET_FILE.$$" "$SECRET_FILE"
	fi
	cat "$SECRET_FILE"
}

running() {
	docker ps --format '{{.Names}}' | tr -d '\r' | grep -qx "$NAME"
}

ready() {
	docker exec -e MYSQL_PWD="$(secret)" "$NAME" mysql -ubsc_chat_test -e 'SELECT 1' bsc_chat_test_main >/dev/null 2>&1
}

up() {
	need_docker
	if running; then
		echo "Contenedor $NAME ya en marcha."
	else
		# Mismos parámetros que tools/chat-test.sh: solo loopback, datos en tmpfs, sin binlog.
		docker rm -f "$NAME" >/dev/null 2>&1
		local s
		s="$(secret)"
		docker run -d --name "$NAME" --tmpfs /var/lib/mysql -p "127.0.0.1:$PORT:3306" \
			-e MYSQL_ROOT_PASSWORD="$s" -e MYSQL_DATABASE=bsc_chat_test_main \
			-e MYSQL_USER=bsc_chat_test -e MYSQL_PASSWORD="$s" mysql:8.0 --skip-log-bin >/dev/null \
			|| { echo "No se pudo iniciar $NAME." >&2; return 1; }
		echo "Contenedor $NAME creado en 127.0.0.1:$PORT."
	fi
	for _ in $(seq 1 60); do
		ready && { echo "MySQL responde."; return 0; }
		sleep 2
	done
	echo "MySQL no respondió en 120 s." >&2
	return 1
}

down() {
	need_docker
	if docker ps -a --format '{{.Names}}' | tr -d '\r' | grep -qx "$NAME"; then
		docker rm -f "$NAME" >/dev/null && echo "Contenedor $NAME borrado."
	else
		echo "Contenedor $NAME no existe."
	fi
}

php_env() {
	running || { echo "Contenedor $NAME detenido: ejecutar bash tools/chat-env.sh up." >&2; return 1; }
	BSC_CHAT_TEST_DB_DISPOSABLE=1 BSC_CHAT_TEST_DB_HOST="127.0.0.1:$PORT" BSC_CHAT_TEST_DB_NAME=bsc_chat_test_main \
	BSC_CHAT_TEST_DB_USER=bsc_chat_test BSC_CHAT_TEST_DB_PASSWORD="$(secret)" \
		bash tools/chat-test.sh --php "$@"
}

health() {
	need_docker
	local ok=0
	if running; then echo "PASS contenedor $NAME en marcha"; else echo "FAIL contenedor $NAME detenido o ausente"; echo "Entorno con fallos: ejecutar bash tools/chat-env.sh reset."; return 1; fi
	local bind
	bind="$(docker port "$NAME" 3306/tcp 2>/dev/null | tr -d '\r')"
	if [ "$bind" = "127.0.0.1:$PORT" ]; then echo "PASS puerto publicado solo en loopback ($bind)"; else echo "FAIL publicación inesperada del puerto: ${bind:-ninguna}"; ok=1; fi
	local mount
	mount="$(docker inspect --format '{{json .HostConfig.Tmpfs}}' "$NAME" 2>/dev/null | tr -d '\r')"
	case "$mount" in *'/var/lib/mysql'*) echo "PASS datos en tmpfs (desechables)";; *) echo "FAIL los datos no están en tmpfs"; ok=1;; esac
	if ready; then echo "PASS MySQL acepta al usuario de prueba"; else echo "FAIL MySQL no responde"; return 1; fi
	php_env plugins/bsc-chat/tests/performance/ops11-env.php health --prefix="$PREFIX" "$@" || ok=1
	return $ok
}

case "$cmd" in
	up) up ;;
	down) down ;;
	seed) up >/dev/null && php_env plugins/bsc-chat/tests/performance/ops11-env.php seed --prefix="$PREFIX" "$@" ;;
	clean) php_env plugins/bsc-chat/tests/performance/ops11-env.php clean --prefix="$PREFIX" ;;
	health) health "$@" ;;
	reset) down && up && php_env plugins/bsc-chat/tests/performance/ops11-env.php seed --prefix="$PREFIX" "$@" && health ;;
	status)
		need_docker
		docker ps -a --filter "name=^${NAME}$" --format '{{.Names}} · {{.Status}} · {{.Ports}}' | tr -d '\r' | grep . || echo "Contenedor $NAME no existe."
		;;
	php) php_env "$@" ;;
	*)
		sed -n '2,15p' "$0" | sed 's/^# \{0,1\}//'
		[ -z "$cmd" ] && exit 0
		exit 2
		;;
esac
