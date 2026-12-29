# TAL05 · Registrar asistencia y entregar kit sin duplicar

Base: `2e98cb7` (rama MVP2, árbol con cambios sin confirmar de otros). PHP 8.2, MySQL 8.0 desechable (`tools/chat-test.sh`). Alias `sonnet-tal05`. Todo con datos inventados y sin red.

## Qué había y qué falta (resultado inicial)

`bash tools/chat-test.sh TAL04` pasaba antes de empezar. TAL04 dejó las clases `CheckIn`, `WorkshopPage` y `WorkshopKits`, pero **ninguna estaba conectada**: `Module` no las construía, no existía ruta ni pantalla, el registro de asistencia y el kit vivían en tablas del doble de la prueba, no había tabla real, entrega de kit, auditoría ni cobertura de privacidad.

## Qué cambió

| Pieza | Cambio |
| --- | --- |
| `migrations/027_workshop_attendance.php` (nuevo) | Dos tablas nuevas, solo `CREATE`: `bsc_chat_workshop_attendance` y `bsc_chat_workshop_kit_delivery`. Clave primaria (pedido, taller, horario) = índice único. |
| `src/Infrastructure/Db/Attendance.php` (nuevo) | `claim` (INSERT IGNORE + auditoría en una transacción), `find`, `deliver_kit` (fila + inventario + auditoría en una transacción), `revert_kit` (devuelve la instantánea descontada), `export` y `erase` de privacidad. |
| `src/Admin/WorkshopKits.php` | Parámetros opcionales nuevos y métodos `state()` y `act('deliver'|'revert')`: permiso, desafío, plaza confirmada y pagada, asistencia previa, kit curado, catálogo vigente. Los 7 primeros parámetros y `save/read/render` no cambian. |
| `src/Http/WorkshopPage.php` | Parámetro opcional `WorkshopKits`; acciones `kit` y `kit_revert`; panel del personal (asistencia → entregar kit → corregir). Sin kit conectado se comporta como en TAL04. Sigue puro (sin WordPress ni SQL). |
| `src/Application/Workshops/CheckIn.php` | Método nuevo de solo lectura `resolve()` (identifica la plaza de un código con las mismas comprobaciones que `confirm`). Fuera de la reserva de la ficha: cambio aditivo mínimo. |
| `src/Module.php` | Cableado real (hunks abajo). |
| `tests/integration/TAL05.php` (nuevo) | Prueba de integración con MySQL real. |

### Hunks de `Module.php` (primera línea de cada uno, números del árbol actual)

1. `use` de `CheckIn`, `WorkshopKits`, `WorkshopPage` y `Attendance` (≈275–280).
2. `self::connect_workshop_attendance();` tras `connect_workshop_checkout()` en el arranque (≈597).
3. `return array_merge( $out, self::privacy_workshop_rows( $email, $erase ) );` al final de `privacy_web_contacts` (≈1554). Es la función que ya usan el exportador y el borrador de WordPress.
4. Bloque nuevo que empieza en el comentario «Asistencia por QR y entrega de kit de los talleres (TAL05)» (≈6612), justo antes de `on_workshop_order`: `connect_workshop_attendance`, `workshop_route_code`, `serve_workshop_page`, `workshop_admin_menu`, `workshop_admin_page`, `workshop_link_notice`, `workshop_page_url`, `workshop_ledger`, `check_in`, `workshop_kits`, `workshop_page`, `privacy_workshop_rows`.

No toqué los hunks de Codex (`evidence`, `probe`, `ChannelEvidence`, `paused`, observador de `connect_meta`).

## Cómo queda conectado

- Misma bandera `BSC_CHAT_WORKSHOPS` (apagada por defecto; no se añadió una variable nueva para no tocar `Configuration`/OPS12). Apagada o con el módulo apagado no se cuelga nada.
- **Página del personal**: `<tienda>/bsc-taller/` (formulario, POST) y `<tienda>/bsc-taller/<código>` (vista). Se engancha en `template_redirect` (prioridad 0). Sin la ruta no toca base ni WooCommerce.
- **Permiso**: capacidad `bsc_chat_orders` del equipo, con sesión de WordPress, desafío (`wp_create_nonce` de la página) y origen exacto. El público ve el taller y la hora, nunca botones ni lista.
- **Pantalla oculta de wp-admin** `admin.php?page=bsc-chat-taller` (capacidad `bsc_chat_orders`; curar el kit exige `bsc_chat_configure`): elegir sesión y curar el kit (`WorkshopKits::render/save`, guardado como metadato `_bsc_chat_workshop_kits` del taller, con bloqueo) y generar el enlace del QR de un pedido confirmado y pagado (`CheckIn::issue`, con desafío).
- **Inventario**: `wc_update_product_stock()` de WooCommerce sobre el producto que gestiona el inventario (variación con inventario del padre incluida); si el nivel queda negativo sin pedidos pendientes admitidos lanza `out_of_stock` y la transacción se deshace entera.
- **Auditoría**: `bsc_chat_changes` (entidades `workshop_attendance` y `workshop_kit`, motivos `marked`, `delivered`, `reverted`, con la persona que actuó y la hora), dentro de la misma transacción. Además cada fila guarda `staff_id`/`marked_at` y `delivered_by`/`delivered_at`/`reverted_by`/`reverted_at`.
- **IA**: la prueba recorre `src/` y `routes/` y exige que nadie fuera de `Module`, `WorkshopKits`, `WorkshopPage`, `Attendance` y `CheckIn` nombre la asistencia, el kit ni sus tablas; ninguna ruta REST (donde actúa el asistente) las toca.
- **Privacidad**: el exportador y el borrador de WordPress pasan por `privacy_web_contacts`, que ahora añade las filas de asistencia y kit de los pedidos con ese correo de facturación. Exportar muestra taller, sesión, pedido, personas y hora (nunca quién del personal marcó). Borrar marca `erased_at`, deja de exportar y **conserva la clave** (pedido, taller, horario) para que un código ya usado no registre ni entregue otra vez. La tabla no guarda nombre, correo ni teléfono.

## Resultados por criterio

| Criterio | Esperado | Observado |
| --- | --- | --- |
| Repetir escaneo o guardar simultáneo entrega una vez, con estado verificable | Una fila, un descuento, un duplicado informado | Secuencial: `recorded` y luego `duplicate` con la hora original; inventario 9/8/8 una sola vez. Dos procesos PHP reales a la vez, 5 rondas de asistencia y 5 de kit: siempre `{recorded, duplicate}` y `{delivered, duplicate}`, una fila, un descuento, una auditoría. Entrega y corrección a la vez (3 rondas): estado coherente con el inventario. |
| QR caducado, de otro taller o asistente no autorizada no revelan lista ni registran entrega | Sin datos, sin escritura | Sin permiso: `denied` sin título; código alterado, truncado, con otra clave, de otro equipo, sin pago, cancelado, fuera de ventana (muy pronto/muy tarde): sin asistencia, sin kit y sin cambios de auditoría. No hay ninguna lista en la página. |
| Repetir desde estado limpio y tras interrupción, sin efectos duplicados ni datos personales en la evidencia | Trazable | Fallo del registro de cambios (tabla renombrada): `failed`, sin fila; reintento registra una vez. Fallo a mitad del descuento de inventario: `failed`, inventario y fila intactos; reintento entrega una vez. Fallo a mitad de la corrección: sigue entregado, inventario intacto; reintento corrige. Lista corrida directa e invertida con base limpia por escenario. |
| Kit: reversible | Devuelve exactamente lo descontado | Corregir devuelve la instantánea aunque el kit se haya editado después; corregir dos veces no devuelve dos veces; se puede entregar de nuevo (`times` = 2). Productos sin inventario gestionado no se tocan ni se devuelven. |
| Migración aditiva e idempotente | Sin cambios al repetir | `Schema::migrate()` real dos veces: misma huella de columnas, datos conservados; el descubridor acepta la 027; el archivo no contiene `DROP/DELETE/TRUNCATE/ALTER/FOREIGN KEY`. |

Mutantes comprobados (la prueba falla): entrega que ignora el duplicado; asistencia que siempre dice «registrada» (la detecta la carrera); corrección que no devuelve inventario.

## Comandos y resultados

- `php -l` de los siete PHP tocados: sin errores.
- `bash tools/chat-test.sh TAL05`: pasa (3 ejecuciones seguidas).
- `bash tools/chat-test.sh TAL01 TAL02 TAL03 TAL04 CNX03 QA07 F03 ADM19 OPS03 ADM20 DB01 DB02 DB03 DB04 DB05 CAN04 F01 OPS02 SEC02 VENTA08 OPS04 OPS12 F09 ADM13 F02`: pasan todas (TAL04 pasó tras mover el enrutado fuera de `WorkshopPage`: su prueba de capas exige que no use `wp_*`).
- `node docs/chat-bsc/plan/tablero.cjs check`: validación correcta.
- `git diff --check` sobre los PHP tocados: limpio.

## Límites sin verificar

- WooCommerce real no se cargó: `wc_get_product`/`wc_update_product_stock` son dobles con inventario en MySQL real y la misma semántica de SQL atómico y transacción; falta recorrer un pedido real en bsc.local (no se escribió en esa base). WooCommerce puede disparar correos de «poco inventario» dentro de la transacción antes del `COMMIT`; si luego se deshace, el correo ya salió.
- La pantalla de wp-admin y la ruta `template_redirect` se probaron por contrato (ganchos y fuentes) y por sus piezas; no se abrieron en un navegador.
- Falta el último tramo hacia la clienta: nadie envía todavía el enlace del QR por el chat (hoy lo genera el personal en la pantalla de wp-admin). Fuera del alcance de esta ficha.
- No existe «deshacer asistencia»: una marca errónea se conserva (clave de deduplicación). La corrección cubre el kit y su inventario.
- El borrado de privacidad no elimina la fila (la conserva como clave sin datos personales; el pedido sigue siendo la única referencia). Decisión a revisar por BSC.
- Los pedidos sin hilo del chat (reservas hechas en la web de Talleres) no tienen QR del chat: `issue` exige el hilo dueño del pedido.
- Sin plantillas nuevas en `messages/es_CO`: nada que regenerar. No se tocó la app React ni `assets/`.

## Reversión

Apagar `BSC_CHAT_WORKSHOPS` desconecta ruta y pantalla en la siguiente petición. Las tablas y los metadatos de kit se conservan (no hay migración inversa a propósito: las claves de deduplicación y los datos confirmados no se pierden). Para volver a la implementación anterior: revertir `Attendance.php`, `027_workshop_attendance.php` (solo si las tablas están vacías), `TAL05.php`, los hunks de `Module.php`, `resolve()` en `CheckIn.php` y los parámetros opcionales de `WorkshopKits`/`WorkshopPage`.

## Revisión de integración con venta integral

TAL04 y TAL05 pasaron con la base MySQL desechable. Se verificó la competición de dos procesos por asistencia, entrega y corrección. La entrega del QR por chat debe probarse antes de ofrecerla a clientes.
