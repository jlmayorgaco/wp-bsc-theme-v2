# OPS11 · Evidencia local: capacidad y recuperación del entorno

Base MVP2 `f289cc1`, rama `ticket/OPS11-carga-entorno`. PHP 8.2.27 CLI en Windows 11, MySQL 8.0.46 desechable en Docker y datos en `tmpfs`. No se usó red ni WordPress. Todos los datos son sintéticos. No se tocó la base de `bsc.local`, `wp-content/mu-plugins/` ni ninguna configuración del sitio. **Son medidas locales, no de producción ni de staging.** El detalle y la lectura de las cifras están en [capacidad-local.md](../../pruebas/capacidad-local.md).

## Qué cambió

- `plugins/bsc-chat/tests/performance/ops11-load.php` (nuevo): ensayo multiproceso con semilla fija. Fases: historia extensa, operación normal, cron detenido con ráfaga de 10 avisos, reanudación con un trabajador que abandona un turno y reentrega completa. Mide acuse, latencia por turno, bandeja, profundidad y edad de la cola, vaciado, memoria, SQL por rol y bloqueos de MySQL. Tiene límites duros de tamaño, modo `--plan-only` sin base y modo corto para CI.
- `plugins/bsc-chat/tests/performance/ops11-env.php` (nuevo): siembra idempotente con manifiesto, salud y limpieza por prefijo.
- `plugins/bsc-chat/tests/performance/ops11-lib.php` (nuevo): doble medido de `wpdb`, guardas de base desechable e instalación desde las migraciones del repositorio.
- `tools/chat-env.sh` (nuevo): `up`, `down`, `seed`, `health`, `reset`, `clean`, `status` y `php` sobre el contenedor de `tools/chat-test.sh`. Admite otro contenedor u otro puerto para no cortar ejecuciones en curso.
- `plugins/bsc-chat/tests/integration/OPS11.php` (nueva suite del runner).
- No se modificó código de producción del chat.

## Pasos reproducibles

1. `bash tools/chat-test.sh QA04 OPS09 OPS11` → `Pasaron 3 de 3.` Repite la cobertura de referencia de la ficha (QA04) y OPS09.
2. `BSC_CHAT_TEST_DB_CONTAINER=bsc-chat-ops11-mysql BSC_CHAT_TEST_DB_PORT=33416 bash tools/chat-env.sh <orden>`, con las órdenes en este orden: `status`, `health`, `up`, `up`, `seed`, `health`, `seed`, `seed --interrupt-after=2`, `health`, `seed`, `health`, `reset`, `down`, `down` y `health`.
3. `bash tools/chat-env.sh php plugins/bsc-chat/tests/performance/ops11-load.php --profile=full --json=…` sobre el mismo contenedor propio. Semilla 11, plan `347e64a0d99c…`, dos repeticiones y 132 avisos cada una.

## Resultados frente a lo esperado

| Paso | Esperado | Observado |
|---|---|---|
| Plan | Misma semilla, misma huella. Otra semilla cambia el contenido y no el volumen. Valores fuera de límite se rechazan. | Pasó: `117d76e86d3a` dos veces con la semilla 11, otra huella con la 12. Ocho valores fuera de límite salieron con código 2. |
| Guardas de entorno | Sin marca de base desechable, con host fuera de loopback, con una base que no es de prueba o con `root`, el ensayo y la siembra se niegan. | Pasó en los cuatro casos (código 1). |
| Entorno ausente | `health` en rojo. | `FAIL contenedor … detenido o ausente`, código 1. |
| `up` repetido | Crea una vez y luego reutiliza. | «creado», luego «ya en marcha». Ambos con código 0. |
| `seed` repetido | Mismos conteos y reemplazo solo del prefijo propio. | 6 hilos y 230 mensajes en las dos siembras, «reemplazó 14 tablas previas». |
| Siembra interrumpida | `health` en rojo hasta repetir la siembra. | Código 3 y `FAIL manifiesto … ausente`. Tras volver a sembrar, `Entorno sano.` |
| `health` sano | Loopback, `tmpfs`, base de prueba, 14 tablas, conteos y lectura descifrada. | 12 comprobaciones PASS. La bandeja lista 6 hilos y descifra 50 mensajes. |
| `reset` / `down` doble | Desde cero en un paso. `down` idempotente. | `reset` en 14,5 s y sano. Luego «borrado» y «no existe». |
| Cron detenido (B) | Nada se procesa y cada aviso nuevo queda pendiente. | Mensajes 582→582, trabajos hechos 273→273, 41 pendientes de 41 trabajos nuevos (r1 y r2). |
| Interrupción y reanudación (C) | El turno abandonado se recupera y termina una vez, y la cola se vacía. | Estado `done` con 2 intentos. Vaciado en 5,4 s (r1) y 6,5 s (r2). |
| Reentrega (D) | Mismas referencias, sin trabajos ni mensajes nuevos. | 132 referencias iguales. Trabajos 387→387, mensajes 655→655, 0 recuperados y 0 vencidos. |
| Sin duplicados | Un mensaje de clienta por aviso, una respuesta por turno y un envío por respuesta. | 132 mensajes de clienta para 132 avisos, 123 respuestas y 123 envíos. Ninguna respuesta sigue a otra y ningún hilo queda sin respuesta. |
| Estado limpio repetido | Cada repetición parte de cero y da los mismos conteos. | r1 y r2: 132, 132, 32 hilos y 387 trabajos. Las tablas del ensayo se borran al terminar. |
| Objetivos del plan | Acuse p95 ≤ 1 s, hilo utilizable p95 ≤ 1 s, turno p95 ≤ 5 s, memoria ≤ 64 MB. | Peor de dos repeticiones: 23,8 ms, 4,8 ms, 4 396 ms y 2 MB. Cumplen. El turno queda cerca del límite con la carga comprimida (ver capacidad-local.md). |
| Evidencia sin secretos | El informe y la salida no contienen la credencial ni textos de mensajes. | La suite comprueba que la contraseña no aparece en el informe ni en la salida. La salud imprime solo conteos. |

## Criterios

- **Fijar umbral de acuse y latencia con datos del plan.** Cumple: los objetivos salen de ROADMAP-PRODUCCION §5 y figuran en el código (`OPS11_TARGETS`) y en la documentación. Las guardas del modo corto están separadas.
- **Medir compra Woo con y sin módulo y distinguir medición local de staging.** Cumple en parte. Todo informe y documento lleva la advertencia de medición local. **Pendiente**: la compra de WooCommerce con y sin módulo exige un WordPress de staging con la tienda. Este ensayo no carga WordPress y la caja de QA04 es un doble. El lote 18 añade la comparación local (ver al final); la de staging sigue pendiente.
- **Sin proveedor la tienda permite pagar.** **Pendiente**: requiere WooCommerce y la pasarela de pruebas en staging. No se puede demostrar sin WordPress. El lote 18 lo comprueba en local, sin pasarela (ver al final).
- **Reanudar no duplica trabajos ni mezcla entornos.** Cumple en local: fases C y D, y guardas de base desechable y de prefijo. Cada repetición usa un prefijo nuevo y comprueba que parte vacío.
- **Repetir desde un estado limpio y después de una interrupción, con resultado trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.** Cumple en local: dos repeticiones con el mismo plan, interrupción de trabajador y de siembra, huella del plan en el informe, datos sintéticos y sin credencial.

## Límites sin verificar

- En `ops11-load.php`: WordPress, WooCommerce, Action Scheduler y cron reales. El vigilante se simula con un barrido cada segundo, y la reserva del trabajador caído se vence a mano en lugar de esperar 60 s.
- El proveedor de IA es una espera de 250 ms. Un modelo real tardará más y su latencia dominará el turno.
- La carga está comprimida: unos 8 avisos por segundo frente a 30 chats diarios. No se ensayó un día completo a ritmo real.
- No hay CPU de PHP (Windows no tiene `getrusage`), disco persistente ni red entre máquinas.
- Caída dentro de una entrega en curso: la cubre OPS09, no este ensayo.
- Falta la revisión independiente que pide la ficha.

## Reversión

Borrar los archivos nuevos listados en «Qué cambió». No hay migraciones, banderas ni código de producción que revertir. Las claves de deduplicación y los datos confirmados del sitio no se tocan. Para limpiar el entorno local: `bash tools/chat-env.sh clean`, o `down` si el contenedor es propio.

## Lote 18 · compra WooCommerce con y sin módulo (base `1ccde6a5`)

**Medición local en CLI, sin HTTP, pasarela ni proveedor. No es staging ni producción.** Script: `plugins/bsc-chat/tests/performance/ops11-woo.php`. Cifras y método en [capacidad-local.md](../../pruebas/capacidad-local.md).

| Comprobación | Observado (dos corridas desde cero, HPOS apagado y encendido) |
| --- | --- |
| Pedidos pagados | 33 de 33 en cada proceso, con y sin módulo; existencia descontada una vez por pedido |
| Proveedor ausente | IA y Meta encendidas sin credenciales, red bloqueada: el pedido se paga y el módulo no intenta HTTP (0) |
| Tablas del chat borradas | 3 de 3 pedidos pagados |
| Trabajos del chat por compras ajenas al chat | 0 |
| Base vacía, con la guarda (HPOS apagado y encendido) | `OPS11 Woo OK`; 33 de 33 por proceso |
| Base con una tabla centinela `lab_bsc_chat_centinela` (ambos modos) | Aborta con «la base no está vacía» (código 255); queda 1 tabla, la fila intacta y el `wp-content` temporal vacío |
| Mismo caso en una copia sin la guarda (HPOS apagado) | Termina en `OK` y destruye la centinela |
| `run.php OPS11` y `OPS09` en MySQL temporal | `OK` (53 comprobaciones en OPS11) |

El montaje carga del tema `inc/analytics/orders.php` y `inc/payments/wompi-compat.php` en las dos variantes. Sin el primero, el módulo contenía `paid_unavailable` en cada pago y la tienda seguía cobrando; el script falla en ese caso.

### No ejecutado y abierto

- **QA04 se ejecutó y falló en respaldo y restauración por falta de Docker; no se cuenta como aprobado.** Antes de ese paso completó la línea base, la carga, la caída de proveedor y trabajador y la sonda de reintento. `pilot.php` respalda y restaura con `docker exec`.
- **La restauración de la copia desechable, que pide la ficha, no se verificó en este lote.**
- De `ops11-load.php` solo se repitió el perfil corto, dentro de la suite OPS11. El perfil completo no.
- Sin HTTP, pasarela real, cola ejecutándose ni tráfico concurrente. Los umbrales de caja exigen staging.
- No se repitió la medición tras una interrupción a mitad; cada corrida parte de un MySQL nuevo.
- Repetir tras integrar #437, #439 y #444. Revisión independiente pendiente.

### Reversión

Borrar `ops11-woo.php`. No toca el producto.
