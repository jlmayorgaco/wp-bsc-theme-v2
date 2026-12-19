# NEG10 · Showroom: existencia y apartado

## Resumen
Tras la revisión (CORREGIR) se corrigieron los nueve hallazgos. El apartado ahora es idempotente, no se interbloquea, admite recoger y cancelar, respeta la matriz de variantes, limita por clienta, no se atasca con liberaciones que fallan y tiene su migración `009_pickups.php`.

## Archivos
Nuevos: `plugins/bsc-chat/src/Infrastructure/Store/ShowroomStock.php`, `plugins/bsc-chat/src/Application/Sales/ReserveForPickup.php`, `plugins/bsc-chat/messages/es_CO/showroom.md`, `plugins/bsc-chat/tests/integration/NEG10.php`, `plugins/bsc-chat/migrations/009_pickups.php` (autorizado por el coordinador). Sin Git ni archivos ajenos.

## Hallazgos
1. **Interbloqueo.** Se quitó el `SELECT … FOR UPDATE` sobre la fila inexistente. La unicidad la sostiene el índice único. Un candado por clienta (`GET_LOCK`, siempre antes que el del producto) serializa sus apartados. Un 1062 resuelve a `already_reserved` y un 1213 se reintenta una vez. Prueba: carrera 4, 10 rondas de 6 hijos con clienta y producto distintos, todos `reserved`.
2. **Repetición.** `ReserveForPickup::reserve()` ya no comprueba existencias antes del duplicado; el almacén resuelve primero el duplicado y devuelve `reservation_id`, `expires_at` y cantidad originales. `availability( $product, $variant, $thread, $team )` devuelve `reserved` a quien tiene la unidad apartada. Se quitó la subida de stock a 5 de la prueba. Pruebas: parte A («Repetición devuelve el apartado original», «La dueña ve su apartado»), parte B («Repetición devuelve el original sin descontar»), carrera 2.
3. **Recoger y cancelar.** `collect()` cierra sin devolver stock (`collected`). `cancel()` libera una vez (`cancelled`, solo la dueña). Ambos son idempotentes y se serializan con `expire()` bajo el candado del producto y `UPDATE … WHERE active=1`. Un cierre que llega tarde da `not_active`. Pruebas: reglas A, parte B y carreras 5 y 6 (cancelar y recoger frente a vencer).
4. **Matriz de variantes.** `showroom_units()` y `reserve()` rechazan con `invalid_request` si el producto tiene matriz y no llega variante. Con matriz se lee y descuenta la variante, nunca el meta del padre. Una variante sobre un producto sin matriz no se vende en showroom. El doble de `BSC_Stock` modela la matriz como el real. Prueba: «Hallazgo 4».
5. **Límites.** Máximo de apartados activos por clienta (por defecto 3) y enfriamiento de 24 h tras un vencimiento sin recoger, ambos parámetros del constructor de `ShowroomStock`. Motivo `limit_exceeded`. Cancelar con tiempo no enfría; cancelar ya vencido y sin barrer sí (`closed_at > expires_at`). Recoger no enfría. Pruebas: «Enfriamiento», «Tope de tres», «Cancelar vencido».
6. **Liberación que falla.** Cada fallo cuenta un intento; al tercero, o de inmediato si la variante ya no existe, el apartado pasa a `failed` y deja de estar activo. La cola ordena por intentos, así que el que falla no frena a los demás. Se registra solo el ID y el código del error. Prueba: «Hallazgo 6».
7. **Mensaje.** `showroom.md` no tiene precio ni `{{price}}`; la evidencia anterior se equivocaba. Placeholders reales: `{{product}}` y `{{until}}`. El cableado debe formatear `{{until}}` en hora de Bogotá (America/Bogota); el módulo trabaja en UTC.
8. **Migración.** `migrations/009_pickups.php` con la tabla `pickups` (DDL final: estados `active`, `released`, `collected`, `cancelled`, `failed`, columna `attempts`, `closed_at`). La prueba lee el DDL de ese archivo. `DB01` la acepta.
9. **Salida del hijo.** La prueba lleva el error del hijo a un archivo y lo muestra si el hijo falla. Se evitó leer una tubería de error: en Windows `stream_get_contents` bloquea hasta que salen todos los hermanos y colgaba la suite.

## Comandos y salida
- `bash tools/chat-test.sh NEG10 F03 CAT02 SALE06 CRM02 DB01 F09`, dos veces: `Pasaron 6 de 7`, falla `F09` («El módulo real aún no declara rutas propias, o las declaradas son válidas», F09.php:189). Causa ajena: el árbol tiene un `routes/control.php` nuevo de otro agente que `F09` no espera. No toqué rutas. NEG10, F03, CAT02, SALE06, CRM02 y DB01 pasan.
- `bash tools/chat-test.sh NEG10` suelto: `Pasaron 1 de 1.`
- `bash tools/chat-test.sh --php -l` sobre los cuatro PHP: `No syntax errors detected`.

## Limitaciones de la verificación
- Prueba primero: la prueba nueva de interbloqueo se escribió antes del cambio, pero su ejecución contra el código anterior se colgó (la lectura de la tubería de error bloqueaba) y no dio un rojo limpio. El interbloqueo original lo reproduce la revisión (~48 de 72 fallos). Los demás hallazgos se escribieron como pruebas junto al cambio.
- WooCommerce y `BSC_Stock` reales no se ejecutaron: la prueba usa dobles que replican `GET_LOCK`, transacciones con puntos de guardado y el UPDATE condicional. PHPStan y WPCS no se ejecutaron.
- Los candados con `GET_LOCK` encadenados (clienta y luego producto) funcionan en MySQL 5.7+; no se probó en MariaDB.

## Integración pendiente para el coordinador
1. **Cableado con la caja del showroom.** La venta presencial de una unidad apartada debe llamar a `collect()`. Si la caja descuenta `tienda` por su cuenta (`BSC_Stock` en venta presencial), la unidad se descuenta dos veces. No está cableado.
2. **Copy**: registrar `messages/es_CO/showroom.md` en `tools/build-bsc-chat-copy.cjs` con `['product','until']` y regenerar `generated/copy.php`.
3. **Cableado de `Module`**: construir `ReserveForPickup` con los cierres de `ShowroomStock` (`verified_customer`, `showroom_units`, `reserve`, `release_due`, `active_pickup`, `close`), un cron que llame a `expire()` y la configuración de límites. Mapear motivos: `identity_required`, `limit_exceeded`, `invalid_request` (falta variante), `not_found`, `not_active`, `unavailable`. `collect()` es para personal autorizado: el adaptador valida la capacidad.
4. Operación: revisar apartados `failed` (unidad sin devolver) y definir alerta.

## Riesgos y reversión
- El doble de `BSC_Stock` puede divergir del real; revisar contra `includes/class-bsc-stock.php`.
- Un `failed` deja la unidad descontada hasta corregirla a mano.
- Reversión: borrar los cinco archivos propios. Si se aplicó la migración, devolver el stock `tienda` de los apartados activos y borrar la tabla `bsc_chat_pickups`.

## Integración del coordinador

- Segunda revisión: APTO (revisor-NEG10). Migración `009_pickups.php` autorizada por el coordinador.
- Observaciones abiertas, no bloqueantes: repetir un apartado vencido y aún sin barrer devuelve `reserved` con `expires_at` pasado (liberar o rechazar en el momento); cancelar justo antes de vencer esquiva el enfriamiento (decisión de negocio, acotado a 3 apartados activos); el índice `by_customer` no lo usa ninguna consulta; la detección de duplicado e interbloqueo depende del texto en inglés de `last_error` (`ShowroomStock.php:349`), conviene usar el código numérico.
- Antes del cableado: evitar el doble descuento si la caja del showroom descuenta `tienda` además de `collect()`; alerta operativa para apartados `failed`; registrar `showroom.md` en el compilador de textos.
