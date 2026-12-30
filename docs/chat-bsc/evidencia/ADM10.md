# ADM10 · Vínculo entre Pedidos BSC y el chat

Ejecutor: `sonnet-ADM10`. Rama `MVP2`, sin Git que cambie estado ni red. No se marca como aprobada.

## Resumen

- **Del pedido al chat.** El panel de un pedido en Pedidos BSC (`?page=bsc-orders&bsc_chat_order=ID`) enlaza a su hilo con `?thread=` y muestra canal y estado. El vínculo sale de `bsc_chat_orders` (SALE04), limitado al equipo 1. Nunca se deduce por correo, teléfono o código (CX04).
- **«Escribir a la clienta».** Formulario POST con nonce por pedido, clave UUID de idempotencia y la versión del hilo. El hilo, el canal y el responsable no viajan en el formulario: el servidor los lee. Reutiliza `SendReply` (IN04) dentro de `RequestGuard::command`, así que el mensaje nace pendiente con su trabajo `message.send`; no hay transporte aquí.
- **Si no se puede escribir.** Botón `disabled` con el motivo y el correo del pedido (solo si es válido). Motivos: sin `bsc_chat_reply`, hilo resuelto, con el asistente o en espera, de otra asesora, baja de avisos de pedido, ventana de 24 h cerrada sin plantilla. El servidor repite la comprobación al enviar.
- **Visibilidad.** Sin `bsc_chat_read` → 403 y sin consulta. Sin pertenencia al canal o con hilo de otra persona sin `bsc_chat_assign` → 204, igual que un pedido sin chat (no revela que existe). Pertenencia y responsable por `TeamPolicy::allows`, la misma política de la bandeja.
- **Ventana.** `WindowStatus` + `ChannelPolicy` con `threads.last_inbound_at`, 86 400 s (igual que `Module::deliver()`). El canal web no tiene ventana. Sin plantillas aprobadas, fuera de ventana nunca se escribe.
- **Autorización.** Un `withdrawn` vigente en `order_updates` bloquea. Una baja de promociones no. Sin registro no bloquea: dentro de la ventana la respuesta es de servicio, como en `Module::deliver()`.
- **De la conversación a su pedido.** Para la bandeja (no es mía): `OrderLink::orders_of_thread( $thread_id )` devuelve `[ {order, url} ]` solo si la persona puede ver el hilo, y `OrderLink::url( $order )`. `StartFromOrder::check()` y `can_read()` quedan expuestos.
- **Módulo apagado.** `print_for()` no imprime, `handle_request()` devuelve 404, el hook de `admin_init` y la vista del panel quedan detrás de `class_exists` + `available()`: Pedidos BSC queda igual.
- **Idempotencia.** Misma clave y mismo cuerpo → mismo resultado, un solo mensaje. Misma clave con otro texto → `conflict` (409). Otra clave con versión vieja → `stale` (409).

## Diff por archivo

| Archivo | Cambio |
|---|---|
| `plugins/bsc-chat/src/Admin/OrderLink.php` (nuevo) | Panel, formulario, `handle_post`, `orders_of_thread`, `locator`, construcción real (`wordpress()`, pertenencia por reflexión de `Module::member`, igual que ADM09). |
| `plugins/bsc-chat/src/Application/Inbox/StartFromOrder.php` (nuevo) | `check()` (diagnóstico con motivo), `can_read()`, `handle()` (reevalúa en la transacción y delega en `SendReply`). |
| `admin/bsc-orders-page.php` (+43) | Un `admin_init` que procesa el POST y redirige con el código (detrás de `class_exists`), y un bloque en `bsc_render_orders_page` que muestra el panel si existe el módulo y está encendido. |
| `plugins/bsc-chat/tests/integration/ADM10.php` (nuevo) | Ver abajo. |

No se tocaron `Module.php`, `Routes.php`, `Assets.php`, `generated/copy.php`, el tablero, `backlog.json` ni `estado.json`. Sin JS ni CSS nuevos (clases de WordPress y `bsc-admin-panel`). Sin migración, ruta REST ni opción.

## Pruebas

`ADM10.php`: MySQL desechable, tablas reales, cifrado, `ChatStore`, `SendReply`, `RequestGuard`, `TeamPolicy`, `WindowStatus` y `ChannelPolicy` reales; WordPress y WooCommerce son dobles. Directo, inverso y otra vez directo; al final no quedan tablas.

| Escenario | Qué demuestra |
|---|---|
| `chat_con_hilo` | Enlace `?thread=`, formulario con nonce/versión/clave, sin hilo en el formulario; el envío escribe un mensaje `agent` pendiente con `actor_id`, un trabajo `message.send` y avanza la versión. |
| `sin_chat` | Pedido sin vínculo: 204, nada impreso, POST rechazado sin escribir; pedido inexistente 404. |
| `fuera_de_ventana` | WhatsApp e Instagram a 24 h 1 min: botón deshabilitado, motivo, correo, sin formulario, servidor `window_closed`. Sin mensaje entrante igual. Sin correo lo dice. Web escribe; a 23 h 59 min se escribe. |
| `sin_autorizacion` | Baja de avisos de pedido bloquea; una autorización posterior desbloquea; baja de promociones no bloquea. |
| `estado_y_dueno` | Resuelto, en espera, bot y de otra asesora: deshabilitado con motivo y 403 en el servidor. Sin reparto el hilo ajeno no se ve. |
| `permisos` | Sin lectura 403 y nada impreso; con lectura sin `reply` deshabilitado con motivo; sesión distinta 403. |
| `canal_ajeno` / `otro_equipo` | Sin pertenencia al canal o con hilo de otro equipo: no se muestra, no se escribe, no se expone desde el hilo. |
| `repetido` / `version` | Misma clave: un mensaje y un trabajo; otro texto con la misma clave: conflicto; versión vieja, futura o cambiada: `stale` sin escribir. |
| `peticion` | Nonce ausente, inválido o de otro pedido; campos faltantes; clave no UUID; texto vacío, con etiquetas, largo, nulo o UTF-8 inválido; sin guardia de idempotencia falla cerrado. Nada escribe. |
| `hilo_a_pedidos` | Pedidos de un hilo con su URL; hilo inválido o sin lectura: vacío. |
| `apagado` | 404 vacío, nada impreso, POST 404, `available()` falso. |
| `xss` | Número de pedido, correo y URL hostiles: sin `script`, `svg`, `img` ni `on*` (DOM); texto conservado escapado; código de resultado desconocido descartado. |
| `archivos` | Finales LF, tema detrás de `class_exists`, una llamada por punto, la clase no lee superglobales. |

La prueba se escribió primero y falló con `Class "BSC\Chat\Application\Inbox\StartFromOrder" not found`. Un fallo real de la primera pasada (hilos resueltos o sin dueño con estados imposibles) mostró que `Conversation` impone «con asesora ⇔ responsable»; se quitó el motivo `unowned` por inalcanzable.

### Comandos y resultados

```
$ bash tools/chat-test.sh ADM10 SALE04 F03          Pasaron 3 de 3.
$ bash tools/chat-test.sh ADM10 SALE04 F03 ADM09 IN04   Pasaron 5 de 5.
$ bash tools/chat-test.sh                           Pasaron 102 de 102.
$ bash tools/chat-test.sh --php -l <OrderLink, StartFromOrder, ADM10, bsc-orders-page>   sin errores de sintaxis
$ phpcs --standard=phpcs.xml.dist OrderLink.php StartFromOrder.php   sin errores ni avisos
$ phpstan --memory-limit=1G -c phpstan.neon OrderLink.php StartFromOrder.php   [OK] No errors
$ tests/architecture/edges.php                      código 0
$ npm run -s lint:js                                OK (sin JS nuevo)
$ git diff --check; grep -c $'\r' <3 archivos nuevos>   sin salida / 0
```

`admin/bsc-orders-page.php` ya tenía decenas de avisos de phpcs anteriores. Las lecturas GET del panel (líneas ~343-349) dan `NonceVerification.Recommended`: son navegación, y ahora llevan `phpcs:ignore` con motivo (ver ronda 2).

## Riesgos

- **Cola.** `Module` marca `self::$dirty = true` tras encolar una respuesta para vaciarla enseguida; aquí no se puede (es privado). El trabajo queda `pending` y sale en el siguiente ciclo del trabajador. Dependencia: que `Module` exponga el vaciado o que el ciclo sea corto.
- **Duplicación.** La derivación de claves (`Module::crypto()`), `TEAM`/`ACCOUNT`, la ventana de 86 400 s y la pertenencia por reflexión de `Module::member()` están copiadas, como en ADM09. Si cambian en `Module`, hay que cambiarlas aquí.
- **Autorización.** Sin registro de consentimiento no bloquea (servicio en ventana). Si negocio quiere exigir un `granted` explícito de `order_updates`, es un cambio de una línea en `locator()`.
- **Sin plantillas.** Hoy ninguna política aprueba plantillas, así que fuera de ventana nunca se escribe. Cuando existan, `StartFromOrder::reason()` debe ofrecerlas.
- **Sin WordPress/WooCommerce reales.** `wc_get_order`, nonces, `wp_safe_redirect`, `admin_init` y el render de la pantalla son dobles o no se ejecutaron.

## Pruebas sin ejecutar

- Navegador y pantalla real de Pedidos BSC (el bloque del tema y el redirect).
- `OrderLink::wordpress()` con la clave y la base reales.
- Envío real: sin transporte (la entrega es de OUT/META).

## Dependencias y reversión

- **Fila de la lista de pedidos.** No hay enlace al panel desde cada fila: haría falta tocar `admin/class-bsc-orders-table.php` (no es mío), p. ej. en `column_order_id`, con `OrderLink::url()` detrás de `class_exists`. Hoy se llega por la URL.
- **Bandeja.** No lee `?thread=` (igual que ADM09) y debe llamar a `OrderLink::orders_of_thread()` para mostrar el pedido de una conversación.
- **Copy.** Los textos de motivos y avisos están en `OrderLink` y no pasan por `generated/copy.php`.
- **Reversión.** Quitar los dos bloques de `admin/bsc-orders-page.php` y borrar los tres archivos nuevos. Sin migración, ruta ni opción; los mensajes ya enviados quedan en sus hilos.

## Ronda 2 (CORREGIR de la revisión)

La prueba se amplió primero y falló (`web caducada: botón deshabilitado`); después pasó.

| # | Hallazgo | Cambio | Prueba |
|---|---|---|---|
| 1 | Paridad con `Module` | `OrderLink::derive()` (claves) extraída para compararla; `membership()` sigue delegando por reflexión. | Bloque «Paridad» de `ADM10.php`: huella idéntica y cifrado cruzado en los dos sentidos con la misma clave maestra, `TEAM`/`ACCOUNT` contra las constantes de `Module`, `window_seconds` contra el literal de `Module::deliver()` (regex sobre `Module.php`) y contra la política real, `member` contra `Module::member()` en 2 permisos × 2 usuarios × 2 cuentas × 2 equipos × 4 canales, y `OrderLink::wordpress()` se construye con la clave. |
| 2 | Web y pausa | `StartFromOrder` recibe una compuerta `fn( hilo, canal ): string` (`''`, `web_closed`, `paused`); si lanza, `check_failed` y no se escribe. `OrderLink::gate()` descifra la identidad (`identity:<id>`), toma el `sid` y delega la sesión en `Module::web_session_alive()` y la pausa en `Module::ops()->state()` por reflexión; la web no tiene pausa. Motivos: «La clienta cerró el chat web; escríbele al correo.», «El envío por este canal está en pausa desde el Centro de control.» y «No se pudo comprobar el estado del canal». Con correo y botón deshabilitado como el resto. | `canal_estado` (vista y servidor), `compuerta` (sesión, pausa por canal, identidad ilegible). |
| 3 | `phpcs` GET | `phpcs:ignore` con motivo en las dos lecturas GET del panel. Nota de la evidencia corregida. | — |
| 4 | `admin_init` | El hook ahora exige `OrderLink::available()`: con el módulo apagado no hace nada y no redirige. | `archivos` sigue comprobando `class_exists`; el apagado de la clase lo cubre `apagado`. |

Mutaciones (se aplicaron, fallaron, se restauró el archivo): `'bsc-chat/encrypt/v1'`→`v2` falla en `decryption_failed` del cifrado cruzado; `'bsc-chat/fingerprint/v1'`→`v2` falla en «huella idéntica»; `WINDOW_SECONDS` 86400→43200 falla en «la ventana es la de Module::deliver()».

Nota honesta: en este PHPCS los avisos `NonceVerification.Recommended` siguen apareciendo incluso en las líneas que ya tenían `phpcs:disable` antes de ADM10 (`$date_start`, etc.), así que el reporte no honra esas anotaciones para ese sniff; las mías siguen el mismo patrón y no se pueden distinguir de las anteriores.

Riesgo nuevo: la compuerta de producción depende de dos métodos privados de `Module` (`web_session_alive`, `ops`); si se renombran, `wordpress()` devuelve null y el panel no aparece (falla cerrado). La prueba comprueba que existan y sean estáticos.

Comandos: `bash tools/chat-test.sh ADM10 SALE04 F03` y suite completa (ver abajo), `php -l`, PHPCS y PHPStan sobre `OrderLink.php` y `StartFromOrder.php`.

## Integración del coordinador

**Revisión estándar**
- Ronda 1: CORREGIR.
  - Faltaba la prueba de paridad con `Module`.
  - El botón web no comprobaba si la sesión seguía viva ni si el canal estaba en pausa.
  - Había avisos de PHPCS.
  - `admin_init` no se protegía con el módulo apagado.
- Ronda 2: se aplicaron todos los puntos tal como se pidieron. No quedan hallazgos medios ni altos, así que el coordinador cierra sin otra ronda y lo registra aquí.
- La verificación se hizo en un worktree aislado del trabajo en curso de ADM20.

**Deuda**
- `OrderLink` usa reflexión sobre métodos privados de `Module`: `crypto`, `member`, `web_session_alive` y `ops`. Hay que exponer fábricas públicas. La prueba de paridad protege contra divergencias.
- Falta el enlace al panel desde cada fila de la lista de pedidos (`class-bsc-orders-table.php`).
- La bandeja debe leer `?thread=` y usar `orders_of_thread()`.
- La cola se vacía en el siguiente ciclo del trabajador.
