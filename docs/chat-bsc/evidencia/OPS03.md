# OPS03 · Conectar el módulo supervisado y sus hooks

Base: commit `3630ccb` de `MVP2`. Estado: **corregido tras la revisión especializada, para nueva revisión**. No se marca aprobado.

## Resumen

`Module` pasó de resolver solo el modo a componer el módulo. Con el módulo encendido, `boot()` registra los ganchos de ARQUITECTURA §5 una sola vez. Los servicios se construyen bajo demanda, así que el arranque no toca base de datos, red ni WooCommerce. Con el módulo apagado no se registra nada, y los ganchos ya registrados salen sin hacer nada.

Camino conectado y probado:

1. Un hecho sintético entra por `Module::receive()`. Rechaza cuentas no configuradas antes de escribir.
2. El hecho se registra con su trabajo, se planifica en Action Scheduler (`bsc_chat_job`) y se procesa: hilo, texto cifrado, trabajo de turno.
3. `ProcessTurn` clasifica con reglas locales, prepara la sugerencia interna y traspasa el hilo a «en espera».
4. La asesora lo ve, lo toma y responde por las rutas REST reales, con `RequestGuard`, nonce y permisos.
5. `DeliverMessage` entrega a un transporte falso, una sola vez.

Rutas REST conectadas (21): Inbox (12), Notes (2), Assistant (4), Channels (1), Ops (2). El resto de ganchos: `admin_menu`, `admin_enqueue_scripts`, `rest_api_init`, `action_scheduler_init`, `bsc_chat_job`, `bsc_chat_watchdog`, `shutdown`, y los filtros de exportación y borrado de privacidad.

## Archivos

Modificados:

- `plugins/bsc-chat/src/Module.php`: composición, ganchos, `receive()`, `install()`, `override()` (solo simulación).
- `plugins/bsc-chat/bootstrap.php`: cargador automático de `BSC\Chat\*` desde `src/`. Antes no existía y las clases no se resolvían fuera de las pruebas.

Nuevo:

- `plugins/bsc-chat/tests/integration/OPS03.php`.
- `docs/chat-bsc/evidencia/OPS03.md`.

Sin cambios: `generated/copy.php`, `Routes.php`, `assets/js/app.js`. `Routes.php` recibió un volcado de depuración temporal que se restauró byte a byte desde copia. `app.js` ya funciona con las vistas de la bandeja y no necesitaba cambios.

## Comandos y salida

```
bash tools/chat-test.sh OPS03
Pasaron 1 de 1.

bash tools/chat-test.sh --php -l plugins/bsc-chat/src/Module.php
No syntax errors detected in plugins/bsc-chat/src/Module.php
(igual para bootstrap.php y tests/integration/OPS03.php)

npm run lint:js
OK tools\check-mojibake.js ... OK tools\test-production-concurrency.js   (sin errores)

bash tools/chat-test.sh
Pasaron 67 de 67.
```

La prueba falla contra la base: con el `Module.php` y `bootstrap.php` del commit `3630ccb` en una copia aparte termina con `Call to undefined method BSC\Chat\Module::install()`.

Repetición: OPS03 pasa dos veces seguidas (`chat-test.sh OPS03 OPS03`). Cada ejecución usa un prefijo de tablas aleatorio y borra solo sus tablas.

## Correcciones de la revisión

1. **Arranque contenido.** `boot()` va dentro de `try/catch (Throwable)`. Ante un fallo deja el modo en `off`, registra `boot_unavailable` y marca `$hooked` solo al terminar. Prueba: OPS03 copia el módulo sin `src/Admin/Menu.php` y lo arranca en un proceso aparte; sale `off|boot_unavailable` sin fatal.
2. **Sin reencolado.** `flush()` ya no usa `ActionScheduler::sweep`. Encola con `as_enqueue_async_action(..., 'bsc-chat', true)`: el sitio trae Action Scheduler con el parámetro `$unique` (`woocommerce/packages/action-scheduler/functions.php`). Prueba: tras un barrido repetido tres veces hay una sola acción para el trabajo pendiente.
3. **Trabajos ajenos.** La consulta de barrido filtra por los cuatro tipos que despacha el módulo (`meta_ingest_*`, `assistant.turn`, `message.send`). Elegí filtrar y no marcar: así no se tocan los `followup` ni otros que un consumidor futuro atenderá, y 100 de ellos no ocupan el límite del lote. Prueba: 101 `followup` vencidos no se encolan, siguen `pending`, y el evento real se procesa.
4. **Apagado y Action Scheduler.** Con el módulo apagado, una sola vez (opción `bsc_chat_retired`), `retire()` ejecuta `as_unschedule_all_actions('', [], 'bsc-chat')`. Solo cancela acciones del grupo del módulo y no toca tablas. Reactivar borra la opción. Prueba: apagar retira el barrido una sola vez aunque `action_scheduler_init` se dispare dos veces, y reactivar reprograma.
5. **F01 exacto.** `F01.php` define `add_filter` sobre el mismo registro y compara contra la lista exacta de 11 tuplas (gancho, función, prioridad, argumentos), incluidos los dos filtros de privacidad. Desviaciones de ARQUITECTURA §5 que el código mantiene: `admin_menu` usa prioridad 30 (§5 dice 32) por `Menu::register`, y `admin_body_class` (no figura en §5) aísla los estilos a la pantalla propia. Ambas son decisiones de F09 y de la bandeja.
6. **Cargador real.** OPS03 ya no registra cargador propio. Declara el transporte falso después de `require index.php`, y comprueba que una clase del módulo, antes no cargada, la resuelve solo el cargador de `bootstrap.php`, y que rechaza `BSC\Chat\..\Module` y `BSC\ChatX\Module`.
7. **Resultado negativo del esquema.** `schema_guard()` guarda también `0` en el transitorio durante 15 s (el positivo, 300 s). `install()` lo borra.

## Suites que antes fallaban

F01 y F09 pasan en el árbol actual. F09 falló antes por `routes/control.php` de ADM01 y el coordinador ajustó esa prueba.

## Criterios de aceptación

**1. Arranque en ensayo: evento sintético → hilo → sugerencia → traspaso → respuesta a transporte falso. Recarga sin doble registro.** Demostrado en `OPS03.php`:

- Un evento enviado dos veces deja un hilo y un evento.
- El hilo pasa a `waiting`. Los mensajes son el del cliente y uno de sistema `internal` («Sugerencia: …»). El transporte no recibe nada.
- La asesora toma el hilo y responde por REST. Con las salidas pausadas, que es el estado de instalación, la respuesta queda `cancelled` y no sale.
- Tras reanudar con `POST /pause`, el transporte falso recibe exactamente `(cuenta, remitente, texto)` una vez. El mensaje queda `accepted`. Repetir la cola no reenvía.
- Recarga: tras `Module::register()` y un segundo `after_setup_theme`, el total de ganchos no cambia. `action_scheduler_init` disparado dos veces programa el barrido una sola vez.

**2. Desactivar elimina superficie sin borrar datos. Ningún transporte real al instalar. La falta de una dependencia no bloquea caja ni portada.**

- Apagado: sin rutas, menú, recursos ni trabajos. `receive()` lanza `module_off`. Los conteos de hilos, mensajes, eventos y trabajos, y las tablas, quedan idénticos.
- Sin transporte real: no existe ninguno en el código. En supervisado, `override()` lanza `override_not_allowed`. Con una cuenta real configurada y la salida reanudada, la respuesta queda `cancelled` y el transporte no recibe nada. `wp_remote_post` y `wp_remote_request` están sustituidos para fallar si algo sale a la red. Al arrancar no hay webhooks públicos.
- Dependencias: sin clave de cifrado, `rest_api_init`, `bsc_chat_job` y `bsc_chat_watchdog` no lanzan y `Module::failure()` queda en un código fijo. Con una base sin esquema, `rest()` no registra rutas y `receive()` falla con `schema_unavailable`. Sin WooCommerce el módulo ya quedaba apagado (F01).

**3. Camino normal y adverso con datos sintéticos, sin residuos ni dependencia del orden.** Adversos cubiertos: cuenta ajena, evento repetido, sin nonce (`unauthenticated`), usuario sin permisos (`forbidden`), usuario de solo lectura intentando tomar (`forbidden`), salidas pausadas, canal real sin transporte, módulo apagado, clave ausente y esquema ausente. Prefijo aleatorio por ejecución y limpieza en `finally`.

## No se pudo probar o no se conectó

- **`node tools/build-bsc-chat-copy.cjs` falla.** Su lista `sources` exige `care.md`, `paid.md`, `tracking.md`, `reminder.md`, `delivery.md`, `workshop.md` y también `prompts/report-intent.md`, que tampoco existe. `generated/copy.php` sigue siendo `array()`. Efecto en producción: toda plantilla falla con `invalid_template`, el turno se captura y el hilo se traspasa sin sugerencia. Es seguro, pero el bot no propone texto. La prueba cubre ambos casos: catálogo inyectado (simulación) y catálogo vacío (supervisado). **Ajuste mínimo:** aportar los siete textos, o quitarlos de `sources` hasta que existan.
- **El tema no carga el módulo.** Ningún archivo del tema incluye `plugins/bsc-chat/index.php`. Mientras tanto el módulo no hace nada en la tienda. **Ajuste mínimo (`functions.php`, no mío):** `require_once get_stylesheet_directory() . '/plugins/bsc-chat/index.php';`.
- **Rutas de descriptores con manejador.** `Module::resolve()` lanza siempre: ninguna fábrica está conectada. Las rutas de ADM01 (`Control_summary`, sin manejador) quedan descubiertas pero sin registrar, hasta que ADM01 aporte su `bind()`. No conecté ADM01 ni NEG10.
- **Sin conectar, a propósito o por falta de la pieza:**
  - Webhooks y transporte Meta: no hay mapa de cuentas ni destino y la regla es no activar transporte real.
  - Cliente DeepSeek: sin clasificador, lo que las reglas locales no resuelven pasa a una persona.
  - Rutas de ventas, identidad, enlaces, seguimiento y privacidad REST, y las páginas de carrito y verificación.
  - Acuses de entrega: el callback `delivery` de `ProcessEvent` es vacío y quedan en el registro de eventos.
  - Retención automática: no hay política aprobada.
  - Ganchos de WooCommerce (`BindOrder`, `OnPaid`, `WooOrders`): las clases no existen en el árbol.
  - `bsc_order_tracking_saved`.
- **Publicación de configuración cerrada.** El corpus de evaluación empaquetado no existe (`tests/fixtures` no va en el paquete). `Assistant_publish` falla con `invalid_corpus` por diseño, para no saltarse la evaluación de IA09. Borrador y simulación funcionan.
- **Cuenta y equipo fijos:** equipo 1 y cuenta 1. La pertenencia es tener `bsc_chat_read`. Las cuentas del proveedor salen de `BSC_CHAT_WHATSAPP_ACCOUNT` y `BSC_CHAT_INSTAGRAM_ACCOUNT` (identificadores, no secretos). En simulación son fijas y ficticias.
- **Clave de cifrado:** `BSC_CHAT_ENCRYPTION_KEY` se interpreta como base64 de al menos 32 bytes y de ahí se derivan la clave de cifrado y la de huellas con HKDF. El formato no estaba definido en otro sitio. Sin rotación todavía.
- **WPCS y PHPStan:** no se ejecutaron. `vendor/` no contiene `phpcs` ni `phpstan`. Solo `php -l` y las suites del repositorio.
- **Playwright y accesibilidad:** sin cambios de interfaz, no aplica.

## Riesgos

- `Module.php` concentra la composición, porque la ficha no autoriza clases nuevas. Cuando el flujo se estabilice conviene extraerla a una clase propia.
- Tras cada confirmación `flush()` planifica los trabajos vencidos con encolado único. Si el Action Scheduler instalado ignorara `$unique`, el reclamo atómico de `Outbox` evita que una segunda acción haga nada.
- `schema_guard()` verifica el esquema completo y lo cachea 5 minutos (15 s si falta). Un cambio de esquema tarda hasta 5 minutos en notarse, salvo tras `install()`.
- Hay un estado estático por proceso. `boot()` reinicia los servicios, y las rutas ya registradas conservan los objetos de su generación. En producción `boot()` ocurre una vez antes de `rest_api_init`.
- La base de pruebas es compartida: el reloj de Docker puede ir por detrás del de PHP. `ops03_drain()` reintenta con el barrido periódico en vez de fallar.

## Reversión

No hay migraciones nuevas y `install()` no se ejecuta solo, así que revertir no toca datos. Para apagar sin tocar código: `BSC_CHAT_ENABLED=0` (basta con quitar la variable). Con eso las rutas, el menú y los recursos desaparecen en la siguiente petición. En la primera petición con Action Scheduler disponible se retiran el barrido recurrente y las acciones pendientes del grupo `bsc-chat`, una sola vez. Las tablas y los datos del chat permanecen, y al reactivar el barrido vuelve a programarse y los trabajos pendientes de la tabla se reencolan. Para revertir el código: restaurar `Module.php` y `bootstrap.php` del commit `3630ccb` y borrar `OPS03.php`.

## Instalación

El esquema se crea con una operación explícita: `wp eval 'BSC\Chat\Module::install();'` (o con `$grants` para conceder capacidades a roles existentes). No se ejecuta al activar ni al cargar el tema.

## Integración del coordinador

- Segunda revisión: APTO (revisor-OPS03), especializada. Ajuste de `F01.php` autorizado por el coordinador y validado por el revisor.
- Riesgo anotado: si una petición calcula «esquema no listo» antes de `install()` y escribe el transitorio negativo después del borrado, el módulo queda sin rutas hasta 15 s.
- El encolado único de Action Scheduler retrasa (no pierde) un reintento que vence mientras su propia acción sigue en curso; el barrido lo recoge en menos de 60 s. Sin prueba que modele el estado «en curso».
- Pendiente de decisión del usuario: incluir `plugins/bsc-chat/index.php` desde `functions.php` (el módulo sigue inactivo en la tienda). Bloqueo de `generated/copy.php` por siete textos fuente inexistentes.
- Pendiente de conexión con dueño por asignar: rutas por descriptor sin `handler` (ADM01, CX06), Meta, DeepSeek, ventas, identidad y ganchos de WooCommerce.
