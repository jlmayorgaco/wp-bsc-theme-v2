# Capacidad local del chat y recuperación del entorno (OPS11)

> **Advertencia.** Todas las cifras de esta página se midieron en un equipo de desarrollo con un MySQL desechable en Docker (datos en `tmpfs`). Comparten CPU el generador de carga, los trabajadores y la base. No hay WordPress, WooCommerce, Meta ni modelo de IA. Sirven para comparar una corrida con otra y para detectar regresiones. **No son medidas de producción ni de staging** y no se traducen a «el sitio aguanta N clientas».

## Recuperar el entorno desde cero

`tools/chat-env.sh` administra el mismo contenedor que usa `tools/chat-test.sh` (`bsc-chat-test-mysql`, `127.0.0.1:33406`, MySQL 8.0, datos en memoria). Todas las órdenes son idempotentes.

| Orden | Qué hace |
|---|---|
| `bash tools/chat-env.sh up` | Crea el contenedor si falta o lo reutiliza y espera a que MySQL responda. |
| `bash tools/chat-env.sh seed` | Borra y recrea solo las tablas del prefijo `ops11seed_`. Siembra con el `ChatStore` real 5 hilos de 6 mensajes y un hilo de 200 mensajes, todos sintéticos y cifrados con claves de prueba. Escribe el manifiesto al final. |
| `bash tools/chat-env.sh health` | Comprueba que el contenedor esté en marcha, que el puerto esté publicado solo en loopback, que los datos estén en `tmpfs`, que el usuario de prueba entre y que la base sea `bsc_chat_test_*` con escritura. También revisa las 14 tablas, el manifiesto, los conteos esperados, la lectura descifrada de la bandeja y la ausencia de mensajes huérfanos. Sale con 1 si algo falla. |
| `bash tools/chat-env.sh reset` | `down`, `up`, `seed` y `health`. |
| `bash tools/chat-env.sh clean` | Borra las tablas del prefijo sembrado. |
| `bash tools/chat-env.sh down` | Borra el contenedor. Sus datos desaparecen. |
| `bash tools/chat-env.sh status` | Estado y puertos, sin secretos. |
| `bash tools/chat-env.sh php ARCHIVO …` | Ejecuta PHP con la base desechable exportada. |

- `down` y `reset` sobre el contenedor por omisión cortan cualquier `tools/chat-test.sh` en curso. Para ensayar sin molestar a otras ejecuciones, usar otro contenedor y otro puerto: `BSC_CHAT_TEST_DB_CONTAINER=bsc-chat-ops11-mysql BSC_CHAT_TEST_DB_PORT=33416 bash tools/chat-env.sh reset`. El nombre debe empezar por `bsc-chat-` y terminar en `mysql`, de modo que la herramienta no pueda borrar otro contenedor.
- La credencial es la misma de un solo uso que crea `tools/chat-test.sh` en el directorio común de git (`bsc-chat-local/test-db.secret`). Se pasa por variable de entorno (`MYSQL_PWD`) y nunca se imprime.
- Una siembra interrumpida queda sin manifiesto y `health` la marca en rojo. Para simularla: `bash tools/chat-env.sh seed --interrupt-after=2`. Repetir `seed` la repara.
- `health` informa cuántos prefijos más existen en la base. Pueden ser suites en curso de otras ejecuciones y no se tocan.
- La herramienta nunca se conecta a la base de `bsc.local`. `ops11-env.php` y `ops11-load.php` rechazan cualquier configuración que no sea `127.0.0.1`, base `bsc_chat_test_*`, usuario distinto de `root` y marca `BSC_CHAT_TEST_DB_DISPOSABLE=1`.

## Ensayo de capacidad con semilla fija

`plugins/bsc-chat/tests/performance/ops11-load.php` reproduce el escenario de la ficha: 30 conversaciones, dos asesoras, una ráfaga de 10 avisos en un solo lote, una historia extensa y el cron detenido. Cada repetición usa un prefijo de tablas nuevo y lo borra al final, incluso si falla.

```bash
# Modo corto (CI y runner): el ensayo tarda unos 7 s y la suite completa unos 15 s. 8 conversaciones, 36 avisos.
bash tools/chat-test.sh OPS11

# Perfil completo con informe JSON (unos 60 s, 30 conversaciones, 132 avisos, dos repeticiones).
bash tools/chat-env.sh php plugins/bsc-chat/tests/performance/ops11-load.php --profile=full --json=ops11.json

# Solo la huella del plan, sin base de datos: misma semilla, misma huella.
bash tools/chat-test.sh --php plugins/bsc-chat/tests/performance/ops11-load.php --plan-only --seed=11
```

### Fases

| Fase | Qué ocurre | Qué se comprueba |
|---|---|---|
| 0 · Historia | Un hilo con `--history` mensajes ya entregados (400 en el perfil completo). | Las asesoras leen su detalle en cada vuelta y el asistente carga los últimos 20 mensajes como contexto. |
| A · Normal | Las conversaciones se reparten entre `--clients` procesos. Hay `--turns` turnos por conversación, `--workers` trabajadores y dos asesoras. Uno de cada cuatro pasos repite el aviso como lo haría Meta. | La cola se vacía. Se miden el acuse, la latencia por turno, la bandeja y el SQL. |
| B · Cron detenido | Sin trabajadores llega un turno más por conversación, la ráfaga de 10 avisos y un mensaje en el hilo extenso. | No se crea ningún mensaje ni se termina ningún trabajo. Cada aviso queda como trabajo pendiente. |
| C · Reanudar con interrupción | Vuelven los trabajadores. El primero sale a mitad de su primer turno con la reserva tomada, como un proceso caído. Su reserva se vence y arranca un reemplazo. | La cola se vacía. El turno abandonado termina una sola vez, con dos intentos. |
| D · Reentrega | Se repiten todos los avisos con su instante original y se barre la cola. | Se devuelven las mismas referencias. No aparecen trabajos ni mensajes nuevos. No se recupera ninguna reserva y no quedan trabajos vencidos. |

Invariantes finales: cada aviso planificado aparece una vez y queda procesado. Hay un mensaje de clienta por aviso único y un hilo por conversación. Cada hilo termina con una respuesta y ninguna respuesta sigue a otra. Cada respuesta tiene un envío y figura entregada. No quedan trabajos vivos, fallidos ni inciertos. Tampoco hay procesos perdidos, errores de acuse, de bandeja o de trabajador, ni discrepancias en los avisos repetidos. Con dos o más repeticiones, cada una parte de cero y da los mismos conteos de avisos, mensajes de clienta e hilos.

**Real**: `IngestBatch`, `EventStore`, `ProcessEvent`, `ChatStore`, `UnitOfWork`, `Outbox`, `Worker`, `ReplyQueue`, `AuditStore`, `InboxReader` y `Encryption`. **Simulado**: el proveedor de IA (espera sembrada de `--provider-ms` ±25 %), la entrega del canal (marca el mensaje como aceptado) y el vigilante, que barre cada segundo en lugar de cada minuto.

### Semilla y límites

La semilla (`--seed`, 11 por omisión) fija el plan: remitentes, identificadores, textos, avisos repetidos y esperas entre pasos. La huella SHA-256 del plan figura en la salida y en el informe. Los tiempos dependen del equipo y cambian entre corridas.

Para no saturar la máquina, el ensayo rechaza (código 2) valores fuera de estos límites: `--chats` 1–30, `--clients` 1–6, `--turns` 1–5, `--workers` 1–4, `--panels` 0–2, `--burst` 0–10, `--history` 0–1000, `--provider-ms` 0–1000 y `--reps` 1–3. Como máximo corren 12 procesos PHP a la vez.

| Parámetro | Corto | Completo |
|---|---|---|
| Conversaciones / procesos de clienta / turnos | 8 / 3 / 2 | 30 / 6 / 3 |
| Trabajadores / asesoras | 2 / 2 | 2 / 2 |
| Ráfaga / historia | 10 / 60 | 10 / 400 |
| Proveedor simulado / espera entre pasos | 60 ms / 80–250 ms | 250 ms / 300–1200 ms |
| Repeticiones | 1 | 2 |

### Umbrales

El perfil completo compara con los objetivos del plan ([ROADMAP-PRODUCCION §5](../plan/ROADMAP-PRODUCCION.md#5-indicadores-y-límites-de-salida)). El corto aplica guardas holgadas que evitan falsos rojos en un equipo cargado y no certifican nada. Un objetivo incumplido aparece como `PEND` y no cambia el código de salida. La integridad sí lo cambia.

| Métrica | Objetivo (completo) | Guarda (corto) |
|---|---|---|
| Acuse p95 (`IngestBatch::handle` de un aviso) | ≤ 1 000 ms | ≤ 9 000 ms |
| Hilo extenso utilizable, p95 de la lectura del detalle por la asesora | ≤ 1 000 ms | ≤ 9 000 ms |
| Turno con operación normal p95: del último aviso del turno a la respuesta guardada | ≤ 5 000 ms (novedades visibles) | ≤ 30 000 ms |
| Memoria pico por proceso PHP | ≤ 64 MB | ≤ 128 MB |

El turno al reanudar (fase C) se informa sin umbral. Mide cuánto tarda en vaciarse una cola acumulada y depende del tamaño del atraso.

## Resultados observados (locales)

Rama `ticket/OPS11-carga-entorno` sobre MVP2 `f289cc1`, PHP 8.2.27 CLI en Windows 11 y MySQL 8.0.46 en Docker Desktop (22 CPU y 15,4 GiB visibles para Docker). El perfil completo corrió con la semilla 11 y el plan `347e64a0d99c`, en un contenedor propio (`bsc-chat-ops11-mysql`) sin otras suites en paralelo.

| Métrica | r1 | r2 |
|---|---|---|
| Acuse p50 / p95 / máx. (122 avisos) | 7,4 / 13,2 / 15,5 ms | 10,3 / 23,8 / 38,7 ms |
| Ráfaga de 10 avisos en un lote | 66 ms | 107 ms |
| Aviso repetido p95 | 8,9 ms | 13,0 ms |
| Turno normal p50 / p95 | 2 136 / 3 082 ms | 2 157 / 4 396 ms |
| Turno al reanudar p50 / p95 | 2 903 / 4 969 ms | 3 795 / 5 919 ms |
| Lista de la bandeja p95 / detalle p95 / hilo de 400 mensajes p95 | 11,6 / 2,0 / 3,0 ms | 12,0 / 4,7 / 4,8 ms |
| Pendientes máx. A / B / C | 28 / 41 / 41 | 34 / 41 / 41 |
| Edad máx. del pendiente más antiguo A / B / C | 1,6 / 5,2 / 5,5 s | 2,7 / 5,2 / 5,8 s |
| Vaciado A / C | 2,2 / 5,4 s | 3,6 / 6,5 s |
| Consultas MySQL del servidor / esperas de bloqueo de fila | 11 627 / 3 (2 ms) | 11 696 / 6 (24 ms) |
| Consultas de trabajadores en A: cantidad y p95 | 6 114, 1,3 ms | 6 120, 2,3 ms |
| Memoria pico por proceso (todos los roles) | 2 MB | 2 MB |
| Sembrar 400 mensajes de historia | 4,0 s | 4,0 s |

Las dos repeticiones dieron 132 avisos únicos, 132 mensajes de clienta, 123 respuestas con 123 envíos, 32 hilos y 387 trabajos. No hubo errores, trabajos fallidos ni inciertos, ni respuestas duplicadas o perdidas. Los cuatro objetivos se cumplieron, aunque el turno normal p95 de r2 (4,4 s) quedó cerca del límite de 5 s.

### Lectura de las cifras

- **La carga está comprimida.** 30 conversaciones con tres turnos en unos 12 s equivalen a unos 8 avisos por segundo. Los 30 chats diarios del plan son unos 30 turnos repartidos en horas. Con dos trabajadores y 250 ms de proveedor, la cola es el cuello de botella: el turno espera unos 2 s, frente a 0,26 s del proveedor simulado. Con el ritmo diario del plan, la cola no debería acumularse. Con un modelo real, el tiempo del proveedor dominará.
- **La memoria se mide por bloques.** `memory_get_peak_usage(true)` reserva de 2 MiB en 2 MiB. La cifra indica que ningún proceso pasó de un bloque, no que use exactamente 2 MB.
- **El SQL no limita aquí.** Las consultas tienen p95 de 1–2 ms y casi no hay esperas de bloqueo de fila. El disco en `tmpfs` y la red local favorecen esta medida.
- **Las corridas varían.** De r1 a r2 el acuse p95 casi se duplicó (13 → 24 ms) sin cambiar el código. Para comparar dos versiones, usar los mismos parámetros, el equipo sin otras cargas y al menos dos repeticiones.

## Límites conocidos

- Este ensayo (`ops11-load.php`) no carga WordPress. La compra con y sin módulo se mide aparte (abajo), en local; la de staging sigue pendiente.
- No se mide CPU de PHP, porque `getrusage` no existe en Windows, ni latencia de disco o red real.
- La interrupción hace salir a un trabajador a mitad de un turno de IA. No cubre una caída dentro de la entrega en curso (`in_flight`). OPS09 la cubre: queda incierta y no se reenvía.
- La reserva del trabajador caído se vence a mano. El vigilante real tardaría hasta un minuto más.
- Respaldo y restauración de la copia desechable: lo cubre el piloto QA04 (`mysqldump` y restauración con huellas idénticas), no esta herramienta. En el lote 18 QA04 falló en ese paso por falta de Docker, así que no se verificó.

## Compra WooCommerce con y sin módulo

**Local, CLI, sin HTTP.** WordPress 7.1.2, WooCommerce 11.1.2, PHP 8.2.29 y MySQL 8.0.35 temporal en Windows 11, base `1ccde6a5`. Cada pedido: carrito, `WC_Checkout::create_order` (con sus ganchos de reserva), `woocommerce_checkout_order_processed`, `payment_complete` y `bsc_wompi_payment_verified`. «Con módulo» es modo supervisado con posventa, enlace de pago, IA y Meta encendidas y sin credenciales.

Dos rondas alternadas (sin/con, con/sin) de 30 pedidos por variante, un proceso por variante y ronda, 3 de calentamiento fuera de las cifras. Se corrió dos veces desde cero. Los valores reúnen los 60 pedidos.

| Almacenamiento y corrida | Variante | p50 / p95 ms | SQL p50 / p95 | Pico p95 MiB |
| --- | --- | --- | --- | --- |
| Clásico, 1.ª | sin | 460 / 625 | 382 / 441 | 82,2 |
| | con | 459 / 606 | 389 / 419 | 85,4 |
| Clásico, 2.ª | sin | 525 / 682 | 380 / 444 | 82,2 |
| | con | 530 / 611 | 394 / 423 | 85,4 |
| HPOS, 1.ª | sin | 293 / 433 | 235 / 241 | 84,3 |
| | con | 347 / 706 | 246 / 252 | 87,5 |
| HPOS, 2.ª | sin | 366 / 430 | 235 / 241 | 84,3 |
| | con | 372 / 549 | 246 / 252 | 87,5 |

Arranque por proceso (una muestra por ronda): 47 consultas sin módulo y 53 con él.

**Lectura:** lo estable es el coste en consultas (con HPOS, unas 11 más por compra; 6 más al arrancar) y en memoria (unos 3 MiB). La latencia no permite afirmar una diferencia: el p50 varía entre 0 y 54 ms y el p95 cambia más de 100 ms entre corridas del mismo código. Con almacenamiento clásico las consultas crecen con el historial, y por eso el orden se alterna.

Una tercera corrida desde cero, ya con la guarda de base vacía, repitió con HPOS las consultas (235 frente a 246) y la memoria. En clásico subieron con módulo a 426 / 453 (p50 / p95) frente a 365 / 380 sin él: en clásico la diferencia de consultas no es estable entre corridas.

### Repetir

Requiere una base `wp_lab_*` vacía en `127.0.0.1`, un usuario distinto de root y un directorio vacío `ops11-woo-<32 hex>`. Si la base tiene alguna tabla, aborta antes de escribir. La guarda está en el proceso principal: las etapas hijas (`install`, `schema`, `measure`, `degraded`) son internas y no se invocan a mano. Nunca usa `wp-config.php`.

```
BSC_OPS11_WP_ROOT=<instalación con WooCommerce, solo bibliotecas> BSC_OPS11_WP_TEMP=<dir> \
BSC_OPS11_DB_HOST=127.0.0.1:<puerto> BSC_OPS11_DB_NAME=wp_lab_0 BSC_OPS11_DB_USER=<usuario> \
BSC_OPS11_DB_PASSWORD=<clave efímera> BSC_OPS11_HPOS=0 \
php plugins/bsc-chat/tests/performance/ops11-woo.php --json=<informe>.json
```
