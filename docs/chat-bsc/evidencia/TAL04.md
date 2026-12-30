# TAL04 · Asistencia por QR y kit de la sesión

Ejecutor: `sonnet-TAL04`. Rama `MVP2`, sin Git que cambie estado, sin red, sin `git stash`, sin matar procesos `php`. No se marca como aprobada: queda para revisión. **Nada conectado** en `Module.php`. Solo archivos propios de la ficha; no se tocó ningún archivo ajeno ni los de APP05, POS05 y MKT02.

## Qué hace

La autoridad de cupos sigue en `plugins/talleres`. El chat solo lee la plaza por el puerto `WorkshopBookings` (TAL02) y nunca escribe reservas, pedidos ni recordatorios.

### `CheckIn` (aplicación)

- **El QR es un código opaco.** `issue()` cifra pedido, taller y horario con `sodium_crypto_secretbox` y una clave derivada del secreto del servidor (nonce determinista: el mismo pedido da siempre el mismo código). No lleva nombre, correo, teléfono, hilo ni número de pedido legible; se verifica en la prueba contra el texto y contra el contenido decodificado. Solo se emite para una plaza `confirmed` y pagada del hilo dueño del pedido.
- **Un escaneo público no registra.** `preview()` solo lee y devuelve `status`, `title`, `label`, `start`. Código inválido, plaza cancelada o pendiente, pedido sin pago o servicio apagado devuelven exactamente lo mismo (`unavailable`).
- **El personal registra una vez.** `confirm()` exige permiso (`may`) **antes** de leer el código, mismo equipo que el pedido, plaza `confirmed` con pago acreditado, ventana de la sesión (4 h antes a 12 h después del inicio; si Talleres no publica hora no se limita) y personas entre 1 y las reservadas (0 = todas). El registro es atómico (`claim` devuelve verdadero solo a una llamada); la segunda recibe `duplicate` con el registro del primero. Si un intento pierde la carrera, relee y no escribe.
- **No infiere asistencia del pago.** Emitir el código, verlo o pagar no crean registro (probado). Confirmar asistencia no toca el pedido ni marca retiro: si hay productos físicos devuelve `physical` para que el personal los revise a mano.
- Estados: `recorded`, `duplicate`, `denied`, `invalid`, `not_confirmed` (con `pending`, `cancelled`, `missing` o `unpaid`), `outside_window`, `failed`, `off`. `can_confirm()` lo usa la página para decidir si muestra el formulario.
- El almacenamiento llega como funciones (`find`, `claim`, `may`, `enabled`): la capa de aplicación no conoce la base.

### `BuildSessionCart` (aplicación)

- Lee el kit curado de la sesión y quita lo que la clienta ya tiene (`have`, referencias `k1`, `k2`…). Pasa **solo las líneas elegidas** a `QuoteCart` (precios y existencias de hoy). La cantidad puede multiplicarse por las personas de la plaza (`per_seat`).
- La clienta debe haber visto el kit vigente: `seen` es la huella (`fingerprint`). Si el personal lo cambió, devuelve `changed` con el kit nuevo y no cotiza.
- **Separa entradas de productos físicos:** un producto que Talleres reconoce como entrada (`is_ticket`) nunca entra en la cotización, aunque llegue a la lista por una escritura directa.
- **Variante agotada o sin existencias para la cantidad:** se omite y se informa en `unavailable`. Nunca se sustituye por otra ni se da por confirmada. Si ninguna línea elegida se puede cotizar, no se escribe nada.
- Exige plaza `confirmed` y pagada del hilo (`not_booked` en otro caso). No exige asistencia ni la infiere: el kit sirve antes de la sesión.
- **Marca de origen de taller:** tras cotizar llama a `origin` y devuelve `origin` en el resultado. `origin_text()` da el texto del evento interno (`Origen taller · taller N sesión S · pedido M · kit H`), sin datos personales. Si la marca falla devuelve `origin_failed` y no se presenta; repetir con la versión nueva la deja.
- No aprueba nada: la clienta sigue diciendo «sí» sobre lo que ve con `ConfirmSelection` (SALE08).

### `WorkshopKits` (administración)

Guarda una lista corta (hasta 12 entradas) por taller y horario. Todo o nada: ante la primera entrada inválida no guarda nada. Rechaza la entrada al taller (`ticket`), productos desconocidos o variables sin variación (`unknown_product`), variación y clave juntas, cantidad fuera de 1–20, duplicados, más de 12 y horarios que Talleres no publica. Permiso y desafío los pone el módulo. `render()` devuelve el formulario escapado (vacío sin permiso). La huella cambia con cualquier edición.

### `WorkshopPage` (HTTP)

Adaptador listo para enganchar, sin registrar ganchos. GET público: taller y horario, sin formulario y sin escribir; inválido y cancelado reciben el mismo 404. POST (código en el cuerpo, no en la URL): requiere sesión de personal, desafío de sesión y origen exacto (misma lógica que `CartPage`; `Origin: null` solo con `Sec-Fetch-Site: same-origin`), limitador por cliente, 405 para otros métodos. Cabeceras como `CartPage` (sin caché, sin referer, sin indexación, CSP con `style-src 'self'`) y la hoja `customer.css` del mismo origen. Rechaza URL no `https` o con espacios.

## Archivos (todos nuevos)

| Archivo | Líneas |
|---|---|
| `plugins/bsc-chat/src/Application/Workshops/CheckIn.php` | 319 |
| `plugins/bsc-chat/src/Application/Workshops/BuildSessionCart.php` | 235 |
| `plugins/bsc-chat/src/Admin/WorkshopKits.php` | 242 |
| `plugins/bsc-chat/src/Http/WorkshopPage.php` | 215 |
| `plugins/bsc-chat/tests/integration/TAL04.php` | 1202 |
| `docs/chat-bsc/evidencia/TAL04.md` | este informe |

`git status` solo muestra esos cinco como nuevos (`??`); ningún archivo versionado fue modificado por esta tarea. No hubo puertos, plantillas ni cambios en archivos compartidos.

## La prueba

Carga el `store.php` **real** de Talleres (horarios y configuración) y el `BSC_DB_Lock` real sobre la base desechable; el `WorkshopBookings` lee de las filas reales de `bsc_workshop_bookings`. Dobles: WordPress (publicaciones, metadatos), pedido de tienda, catálogo y almacén de cotizaciones; `QuoteCart` es el real. Registro de asistencia, kits y marcas de origen en tablas (los procesos hijos ven lo mismo). Datos sintéticos, prefijo propio, tablas borradas al final. Lista de escenarios directa e invertida, cada uno con pila y taller nuevos.

| Escenario | Cubre |
|---|---|
| `checkin_normal` | Código opaco y determinista, sin nombre/correo/pedido/hilo; tres escaneos públicos sin escribir; el personal registra; repetir da `duplicate`; no cambia pedido ni reservas; pagar no infiere asistencia; llegan menos personas. |
| `checkin_adverse` | Apagado; sin permiso (ni con código basura); otro equipo; 8 códigos inválidos (alterado, otro secreto, truncado, forma); emisión solo al dueño; plaza pendiente/cancelada/sin pago/sin fila; ventana temprana, tardía y sin hora; más personas que las reservadas; falla del almacén y reintento; quien pierde la carrera ve el registro del otro. |
| `kit_normal` | Lista curada con referencias y huella; descarta lo que tiene y cotiza solo el resto; marca de origen sin datos personales; la entrada no es línea; nueva cotización reemplaza (versión 2) con cantidad por persona; ya tiene todo no escribe; kit editado exige verlo otra vez. |
| `kit_adverse` | Variante agotada omitida y sin sustituir; existencias insuficientes; todo agotado no escribe; entrada colada en la lista; plaza pendiente/cancelada/sin pago/otro hilo/sin hilo/otro horario/sin pedido; sin kit; referencias inválidas; versión de cotización vencida; origen que falla y reintento. |
| `kits_admin` | Guardar y leer; 11 rechazos sin cambiar lo guardado; falla del almacén; sin permiso; escape del formulario; 12 entradas caben y 13 no. |
| `page` | Público sin formulario ni datos personales; personal ve el formulario pero ver no registra; inválido = cancelado; POST sin desafío, otro sitio, otro origen, `null`, sin sesión, sin permiso; registra y avisa del retiro físico; repetir; limitador; apagada; URL inseguras; secreto corto. |
| `layers` | Ninguna de las cuatro clases usa WordPress, SQL ni funciones de Talleres; la aplicación solo usa dominio y puertos. |
| Carrera | **Dos procesos PHP reales** con barrera en la base y plazo de 60 s por fase, 5 rondas: siempre un `recorded` y un `duplicate`, y una sola fila. |

## Comandos y resultados

```
bash tools/chat-test.sh TAL04 TAL03 TAL02 TAL01 SALE08
  Pasaron 5 de 5.
bash tools/chat-test.sh TAL04                      (repetida tras las correcciones de estilo)
  Pasaron 1 de 1.
bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist \
  src/Application/Workshops/CheckIn.php src/Application/Workshops/BuildSessionCart.php src/Admin/WorkshopKits.php \
  src/Http/WorkshopPage.php tests/integration/TAL04.php
  sin errores ni avisos (4 / 4: la configuración excluye la prueba)
bash tools/chat-test.sh --php -l <cada PHP>        sin errores de sintaxis (5 de 5)
```

`php plugins/bsc-chat/tests/run.php TAL04` a pelo (sin el script) termina con «requiere la configuración MySQL desechable»: la suite necesita la base del script, igual que TAL01–TAL03.

## Fallos inyectados (la prueba los detecta)

Con `TAL04_MUTANT_DIR` la prueba carga copias mutadas (en el directorio temporal, fuera del repositorio; el código del repositorio no se tocó). Los doce fallan la suite:

| Mutante | Resultado |
|---|---|
| m1: `confirm` sin comprobar permiso | Falla: «adverso: sin permiso» |
| m2: `confirm` no reclama el registro | Falla: «normal: queda un registro» |
| m3: `preview` (escaneo público) registra | Falla: «normal: un escaneo público no registra asistencia» |
| m4: ignora el estado de la plaza | Falla: «adverso: plaza pending no se registra» |
| m5: `issue` sin comprobar el hilo dueño | Falla: «adverso: emisión solo para el dueño y su plaza» |
| m6: sin ventana de la sesión | Falla: «adverso: ventana too_early → recorded/recorded» |
| m7: la entrada del taller entra al kit cotizado | Falla: «kit adverso: la entrada del taller no se cotiza» |
| m8: ignora lo que la clienta ya tiene | Falla: «kit: solo las líneas elegidas» |
| m9: no exige haber visto el kit vigente | Falla: «kit: kit cambiado, se vuelve a mostrar» |
| m10: no omite la variante sin existencias | Falla: «kit adverso: 3 personas y solo 2 en existencias» |
| m11: la página no valida el desafío | Falla: «página: sin desafío» |
| m12: `WorkshopKits` acepta la entrada del taller | Falla: «admin: «ticket» → saved/saved» |

## Plan de conexión (no hecho)

1. **Interruptor.** Una bandera (p. ej. `BSC_CHAT_WORKSHOP_CHECKIN`), apagada por defecto, leída en cada llamada. Es el `enabled` de `CheckIn` y `WorkshopPage`.
2. **Registro de asistencia.** Una tabla `bsc_chat_workshop_attendance` (`order_id`, `workshop_id`, `slot_key`, `staff`, `present`, `at`) con **clave primaria (`order_id`, `workshop_id`, `slot_key`)**. `claim` = `INSERT IGNORE` y verdadero si `affected_rows = 1`; `find` = `SELECT`. Va en una migración nueva de DB (no es de esta ficha) y en un adaptador de `Infrastructure\Store`. Sin esa clave única la atomicidad se pierde: la prueba la usa.
3. **Kit curado.** `load`/`store` sobre un metadato del taller (por ejemplo `_bsc_chat_kit_<horario>` en la publicación `bsc_workshop`) con la lista que devuelve `WorkshopKits::read`. `slot_exists` = `bsc_workshops_settings( id )['slots'][ clave ]`. `is_ticket` = producto cuyo meta `_bsc_workshop_id` existe (el que crea `bsc_workshops_product`).
4. **Permiso.** `may( usuario, equipo )` sobre una capacidad nueva de personal de talleres (propuesta: `bsc_chat_workshop_checkin`, en `Capabilities`/`TeamPolicy`, que son de otras fichas). `WorkshopKits` usa otra para curar el kit (`bsc_chat_workshop_kits`).
5. **Ruta pública.** Una ruta en `Routes`/`Storefront` análoga a `CartRoute`: `GET /taller/<código>` (el código cumple `[A-Za-z0-9_-]{60,240}`) y `POST` a la URL limpia sin código. Construir `WorkshopPage` con `CheckIn`, el usuario actual de WordPress (`staff`), `wp_create_nonce`/`wp_verify_nonce` ligados a la sesión (`csrf_make`/`csrf_ok`), el limitador de `PublicGuard` (`allow`), la URL `https` de la página y `…/assets/css/customer.css`. Mismas cabeceras que `CartRoute`. El `client` es el hash de la IP que ya usan los limitadores de la ruta del carrito.
6. **Emisión del QR.** Al confirmarse la plaza (después de `OnBookingConfirmed::handle`), el mensaje de confirmación puede incluir el enlace con `CheckIn::issue( pedido, hilo, taller, horario )`. Hoy la plantilla `workshop-booking.md` no tiene marcador de enlace: añadirlo es una decisión de TAL02/CON01 (ver pendientes).
7. **Kit en el hilo.** Una herramienta del asistente que lea `WorkshopKits::read`, muestre el kit con sus referencias y su huella, y llame a `BuildSessionCart::handle` con lo que la clienta descarta. `origin` escribe un evento interno del hilo con `BuildSessionCart::origin_text( $origin )` (sin datos personales). Después sigue `ConfirmSelection` (SALE08): la propuesta queda sobre la cotización recién creada.
8. **Pantalla de administración.** `WorkshopKits::render` y `save` desde una pantalla de `Admin\Screens`/`Menu` (de APP05, no tocadas aquí), con el desafío de WordPress.
9. **Registro del módulo.** Instanciar `CheckIn`, `BuildSessionCart`, `WorkshopKits` y `WorkshopPage` en `Module`, con `WorkshopCheckout` (adaptador de TAL02) como `WorkshopBookings`, el `QuoteCart` y `Catalog` existentes y la tabla del punto 2.

## Decisiones pendientes

1. **Quién registra y con qué capacidad.** Propuse dos capacidades nuevas; decide el equipo si se reutiliza `bsc_chat_assign` u otra.
2. **Ventana de registro** (4 h antes, 12 h después) y qué hacer sin hora publicada (hoy no se limita). ¿Debe poder registrarse fuera de la ventana con una justificación?
3. **Quién puede pedir el kit.** Hoy basta una plaza `confirmed` y pagada, antes o después de la sesión. Si el negocio lo quiere solo tras asistir, `BuildSessionCart` debe consultar `find` (cambio de una condición).
4. **Cantidad por persona.** `per_seat` multiplica por las plazas de la línea; sobre 20 unidades la línea se omite como no disponible. ¿Se prefiere dividir o avisar a una asesora?
5. **Plantilla de texto.** Ni `CheckIn` ni `BuildSessionCart` redactan mensajes: devuelven estados. Los textos (QR, kit, aclaraciones) requieren una plantilla nueva registrada en `build-bsc-chat-copy.cjs`, `MarkdownReplies` y `CON01` (archivos ajenos; mismo patrón que TAL02/TAL03).
6. **Marca de origen.** Es un evento interno de texto. Si analítica (BI) necesita filtrarlo, conviene un campo estructurado en la cotización (cambio de `Domain\Sales\Cart`, que no es de esta ficha).
7. **Retiro físico pendiente.** La asistencia solo avisa `physical > 0`. El puerto no expone si el retiro está pendiente ni permite marcarlo; hace falta una lectura en `WorkshopBookings` para mostrar al personal si hay algo por entregar.
8. **Rotación del secreto.** Cambiar el secreto invalida todos los QR emitidos. Si hace falta rotar sin invalidar, el formato tiene un byte de versión (`1`) para añadir otra clave.
9. **Corrección de asistencia.** No existe «deshacer» un registro equivocado ni cambiar `present`. Hoy es inmutable por diseño («una vez»); un cambio sería una acción de gerencia con auditoría.

## Lo que no funcionó

- Mis primeras pruebas del kit compartían el contador de marcas de origen entre escenarios (la lista corre dos veces); se pasó a conteos relativos.
- En `kit_adverse` calculé la huella de las tablas de Talleres antes de crear los pedidos de apoyo, y la comparación final fallaba; se movió.
- Las pruebas iniciales de `page` mostraban el formulario al público porque la sesión de personal por defecto de la pila era la de una persona autorizada; la página parte ahora sin sesión.
- La primera versión de `WorkshopPage` y `WorkshopKits` tuvo avisos de PHPCS (Yoda, alineación de `@param`, `count()` en un `for`, `print` como nombre de parámetro, hoja de estilo no encolada, `base64_*` y `json_encode` desaconsejados); se corrigieron y las excepciones llevan `phpcs:ignore` justificado.
- La carrera de dos procesos prueba la atomicidad del registro **con la clave única de la tabla de la prueba**. No prueba un adaptador real, que no existe todavía; ver punto 2 del plan. Un mutante que quite esa atomicidad vive en el adaptador, no en `CheckIn`, así que la prueba de mutantes lo cubre solo de forma indirecta (m2: nadie reclama).
- No se ejecutó contra WordPress ni WooCommerce reales: ni la sesión de personal, ni los nonces, ni la ruta, ni el envío del QR en el mensaje.

## Reversión

Borrar los cinco archivos nuevos y este informe. No hay migración, ni cambios en archivos compartidos, ni escrituras en la base de producción. Nada está conectado en `Module.php`.

## Riesgo

Medio-bajo mientras no se conecte: el código es inerte. El riesgo está en la conexión: el almacén de asistencia **debe** tener clave única (si no, dos escaneos simultáneos duplicarían el registro), el secreto debe ser del servidor y de al menos 16 caracteres, y la ruta pública debe aplicar las mismas cabeceras y limitador que el carrito. Sin ejecutar: contra WordPress y WooCommerce reales.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. Pendiente: la tabla de asistencia con clave única, dos capacidades del personal, la ruta pública, la plantilla de texto, la conexión y las 9 decisiones de la evidencia.
