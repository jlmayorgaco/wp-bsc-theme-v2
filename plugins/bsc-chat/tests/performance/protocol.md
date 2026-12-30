# QA04 · Protocolo del ensayo de carga y restauración

Este protocolo describe `pilot.php` (el ensayo) y `../integration/QA04.php` (su versión corta para el runner). Las cifras de cada corrida y los hallazgos están en `docs/chat-bsc/evidencia/QA04.md`.

## Qué es y qué no es

Es un ensayo reproducible, en un equipo de desarrollo, contra un MySQL desechable. Sirve para comparar una corrida con otra, para encontrar cuellos de botella y para comprobar que los datos quedan íntegros bajo concurrencia, caídas y restauración.

**No es carga de producción.** No usa WordPress, WooCommerce, Meta, Wompi ni un modelo de IA. Un solo equipo Windows ejecuta a la vez el generador de carga, los trabajadores y (dentro de Docker) la base de datos, así que compiten por la misma CPU y por la misma red local. Con diez chats y unos pocos mensajes por segundo no se prueba escala: se prueba contención. Una cifra de este ensayo no se traduce a «el sitio aguanta N clientas».

## Escenario

Cada actor es un proceso PHP aparte con su propia conexión MySQL (igual que las carreras de QA03). Los procesos se sincronizan con `READY` y una señal de salida común.

| Actor | Cuántos | Qué hace | Real o simulado |
|---|---|---|---|
| Chat | 10 | Cada uno es una clienta que escribe un mensaje cada 2–6 s (perfil `full`) o 1,5–3,5 s (perfil `short`). Cada quinto aviso se repite, como hace Meta al reintentar. El **acuse** es el tiempo de `IngestBatch::handle`: lo que tarda el webhook en dejar el aviso y su trabajo guardados. | Real: `IngestBatch`, `EventStore` |
| Trabajador | 3 | Reserva trabajos con `Outbox` y `Worker`: ingesta (`ProcessEvent`, `ChatStore`), turno del asistente y envío. Cada segundo recupera reservas vencidas (como el vigilante, que lo hace cada minuto). | Real: la cola, el hilo y la respuesta. Simulado: el proveedor y la entrega |
| Proveedor de IA | 1 (por trabajador) | Espera `--provider-ms` (800 ms en `full`, 300 en `short`, ±25 %) y devuelve un texto fijo. Un interruptor lo «cae»: lanza una excepción. | Simulado |
| Entrega del canal | — | Marca el mensaje como aceptado. No hay WhatsApp. | Simulado |
| Panel | 2 | Cada 0,25–0,6 s lee la lista de hilos y el detalle de uno al azar con `InboxReader` (descifra). | Real |
| Caja de referencia | 2 | Un comprador por vuelta: **cotización** (`CartStore::replace`, 1–2 líneas, con revisiones del mismo carrito) y **reserva** (asignación por comprador y descuento condicional de existencias; cada cuarta vuelta apunta a una unidad escasa de 15 unidades, cada séptima repite la reserva como un doble clic). | Cotización real; reserva simulada (tablas `pilot_stock` y `pilot_alloc`, regla de QA03; no es `BSC_Order_Stock`) |

Fases (cada repetición del perfil `full`; el perfil `short` hace una sola):

1. **Línea base**: solo la caja, 2 procesos, 5 s (2 s en `short`).
2. **Con carga**: los 17 actores a la vez durante 15 s (7 s en `short`), y luego el vaciado de la cola (plazo de 20 s).
3. Se repite tres veces (`--reps=3`). La degradación de la caja es el p95 con carga frente al p95 de su línea base de la misma repetición.
4. **Estrés** (solo `full`, sin objetivo): 10 chats cada 0,6–1,6 s y 6 trabajadores, 12 s. Busca el límite. Aquí solo la integridad es obligatoria; lo demás se informa como hallazgo.
5. **Fallos**: 6 chats, 3 trabajadores y un panel. El proveedor cae entre el 20 % y el 50 % de la fase y un trabajador se termina a la fuerza (`proc_terminate`) a mitad de un turno, hacia el 60 %. El trabajo queda reservado; su reserva (60 s) se vence a mano y la recuperación debe devolverlo a la cola. Los reintentos que la cola programa a 30 s se adelantan al volver el proveedor.
6. **Sonda H2**: una clienta, un mensaje, el proveedor caído en el primer intento. ¿Responde el turno reintentado?
7. **Respaldo y restauración** (abajo).

El informe junta las muestras de todos los procesos de cada rol.

## Qué se mide

- **Acuse** (p50, p95, máximo): tiempo de `IngestBatch::handle`. También se informan los intentos fallidos y el p95 contando esos intentos.
- **Caja**: cotización, reserva y la vuelta completa (p50, p95). Se compara con la línea base.
- **Edad de la cola**: cada 0,5 s, antigüedad del trabajo vencido más antiguo que sigue `pending`; también el tiempo de espera hasta la reserva de cada trabajo y el tiempo de vaciado tras terminar la carga.
- **Respuesta**: desde el registro del aviso hasta la primera respuesta del bot posterior (incluye el retardo del proveedor simulado).
- **Memoria pico de PHP** de cada proceso (`memory_get_peak_usage`, real y asignada), el máximo por rol.
- **MySQL**: consultas por proceso y por rol, tiempo por consulta (p50, p95, máximo), las formas de consulta que más tiempo suman, esperas de `GET_LOCK` (veces, total, máximo, tiempos agotados) y, del servidor, `Innodb_row_lock_waits`, `Innodb_row_lock_time`, y CPU y memoria del contenedor (`docker stats`, dos muestras en las fases con carga del perfil `full`).
- **CPU de PHP**: no se mide. PHP en Windows no tiene `getrusage`. El campo queda vacío en el informe.

Los percentiles son de rango más próximo. Las muestras son pocas (decenas por repetición), por eso hay tres repeticiones y se informa cada una. No se promedian percentiles.

## Invariantes (deben cumplirse siempre)

Integridad, también bajo estrés:

- Cada aviso único produce exactamente un mensaje de cliente; repetir un aviso devuelve la misma referencia.
- Ninguna respuesta del bot sigue a otra, y nunca hay más respuestas que preguntas en un hilo.
- Un solo envío por respuesta.
- La unidad escasa se vende exactamente `min(unidades, intentos distintos)` veces; las existencias nunca son negativas; descuentos y asignaciones coinciden en todos los productos; cada cotización suma sus líneas.
- Tras restaurar, cada tabla queda idéntica.

Vivacidad (con carga normal; en el estrés son hallazgos):

- Cada aviso procesado y cada hilo termina con una respuesta, **o** tiene un reintento previo (esa pérdida es el hallazgo H2 y se informa; una pérdida sin reintento hace fallar).
- La cola drena dentro del plazo. Si hace falta vencer reservas colgadas a mano porque una escritura de la cola falló, se informa como hallazgo H1.
- Ningún trabajo termina `failed` o `uncertain`.
- El trabajo del trabajador caído se recupera y se completa; la caída del proveedor se observa (al menos un fallo) y se absorbe.

## Respaldo y restauración

Solo sobre el contenedor `bsc-chat-test-mysql` (se comprueba que su puerto 3306 publicado sea el de la prueba) y solo sobre las tablas con el prefijo del ensayo. Nunca sobre la base de `bsc.local`.

1. Huella de cada tabla: filas, suma del CRC32 de la fila completa, sumas de dominio (mensajes, subtotales, líneas, versiones, existencias, trabajos por tipo y estado) y `CHECKSUM TABLE`.
2. `mysqldump --single-transaction` dentro del contenedor (contraseña por `MYSQL_PWD`, no por argumento).
3. Daño: `TRUNCATE` de mensajes, borrado de la mitad de los trabajos, subtotales en cero y `DROP` de las existencias. Se comprueba que la huella cambió.
4. `mysql < respaldo.sql` dentro del contenedor.
5. Misma huella que en el paso 1 en todas las tablas, y las asesoras leen y descifran los hilos restaurados.

## Cómo repetirlo

Desde la raíz del tema, con Docker en marcha:

```
# La suite corta del runner (unos 40 s). Imprime solo si falla.
bash tools/chat-test.sh QA04

# El piloto completo (unos 3 min), con las cifras en pantalla y un informe JSON.
SECRET="$(cat "$(cd "$(git rev-parse --git-common-dir)" && pwd)/bsc-chat-local/test-db.secret")"
BSC_CHAT_TEST_DB_DISPOSABLE=1 BSC_CHAT_TEST_DB_HOST=127.0.0.1:33406 BSC_CHAT_TEST_DB_NAME=bsc_chat_test_main \
BSC_CHAT_TEST_DB_USER=bsc_chat_test BSC_CHAT_TEST_DB_PASSWORD="$SECRET" \
  bash tools/chat-test.sh --php plugins/bsc-chat/tests/performance/pilot.php --profile=full --json=informe.json
```

(Si el contenedor no está en marcha, `bash tools/chat-test.sh QA04` lo crea. Con otro puerto, ajustar `BSC_CHAT_TEST_DB_HOST`.)

Opciones de `pilot.php`: `--profile=full|short`, `--provider-ms`, `--chats`, `--panels`, `--workers`, `--checkouts`, `--seconds`, `--base-seconds`, `--reps`, `--fault-seconds`, `--stress=0|1`, `--json=ruta`, `--keep` (no borra las tablas; hay que borrarlas a mano) y `--quiet`.

Ensayos de sensibilidad (el ensayo **debe** fallar o cambiar de cifra):

- `QA04_PROBE=oversell`: quita la guarda de existencias; falla «la caja no vende de más».
- `QA04_PROBE=bad_restore`: altera una fila después de restaurar; falla la restauración.
- `--no-revise`: cada comprador cotiza una sola vez, sin revisiones del carrito. Aísla el efecto de `CartStore::invalidate()` sobre la cola (hallazgo H1).
- `--checkouts=0`: sin caja. Comprueba la cola, los chats y los paneles sin cotizaciones.

Para comparar dos corridas: mismos parámetros, equipo sin otros trabajos pesados, Docker con los mismos recursos, y al menos tres repeticiones. Otras suites que usen la misma base a la vez distorsionan las cifras: no se debe correr el piloto en paralelo con `bash tools/chat-test.sh` completo.

## Umbrales propuestos

Objetivos de la ficha QA04 y guardas de la suite corta. La suite usa guardas holgadas para no dar falsos rojos; el veredicto sobre los objetivos sale del piloto completo.

| Métrica | Objetivo (piloto completo) | Guarda de `QA04.php` |
|---|---|---|
| Acuse p95 | < 1 000 ms | < 9 000 ms |
| Acuse p50 | < 250 ms | — |
| Degradación del p95 de la caja con carga | ≤ 10 % y, además, ≤ 25 ms de diferencia absoluta (por debajo de eso el 10 % es ruido) | caja p95 < 15 000 ms |
| Edad máxima de la cola (trabajo vencido más antiguo) | < 5 s | < 40 s |
| Vaciado de la cola tras la carga | < 10 s | < 35 s |
| Memoria pico de un proceso PHP | < 64 MB | < 128 MB |
| Reintentos por tiempo agotado de bloqueo | 0 | — |
| Cotizaciones fallidas por bloqueo | 0 | — |
| Respaldo y restauración | idéntica; restaurar < 30 s | idéntica; restaurar < 60 s |

Un objetivo incumplido deja el piloto **pendiente** y obliga a registrar el cuello de botella; no se cambia el umbral para que pase.

## Límites conocidos

- Una sola base, un solo equipo, tablas en `tmpfs`: no hay latencia de disco ni de red real.
- El proveedor de IA es una espera. El tiempo real de un modelo, sus reintentos y su cuota no se reproducen.
- No hay WordPress: no se ejercitan ganchos, caché de objetos, `admin-ajax`, la sesión del carrito ni WooCommerce. La reserva de la caja es un doble.
- No se mide CPU de PHP en Windows.
- Se miden hasta 17 procesos activos; el perfil `short` es una guarda de regresión, no una medición.
- La recuperación tras la caída de un trabajador vence la reserva a mano; el vigilante real tarda hasta un minuto más.
