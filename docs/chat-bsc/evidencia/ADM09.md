# ADM09 · Pestaña de chat en Clientes BSC

Ejecutor: `sonnet-ADM09`. Rama `MVP2`, sin comandos Git que cambien estado ni red. No se marca como aprobada.

## Resumen

La ficha de una clienta en Clientes BSC gana una pestaña «Chat» de solo lectura con conversaciones (enlazadas a la bandeja), perfil de piel, autorizaciones por canal y finalidad, puntos y próxima recompra estimada.

- **Quién aparece.** Solo una cuenta de WordPress con una identidad del chat vinculada por cuenta (`customer_id` puesto y `verified_at` vigente), con hilo en el equipo 1. Un hilo vinculado solo por código (CX04) no tiene `customer_id` ni verificación: no se consulta nunca. Una identidad con cuenta pero sin verificar, o con verificación futura, tampoco. La cuenta sin chat verificado muestra una sola línea («no tiene un chat verificado») y ningún dato más.
- **Permiso.** `bsc_chat_read` con la persona autenticada. Sin él, `view()` devuelve 403 con HTML vacío, `visible()` es falso y no se consulta la base. Módulo apagado o cuenta inválida: 404 vacío.
- **Notas privadas.** Solo se cuenta cuántas hay y solo con `bsc_chat_notes`. Su texto no se lee. Sin ese permiso no se ve ni el conteo. Un hilo con responsable distinto de la persona exige `bsc_chat_assign`, igual que `TeamPolicy`.
- **Módulo apagado.** `print_for()` y `enqueue()` no hacen nada. La pantalla de Clientes queda con el mismo HTML y los mismos scripts.
- **Recompra.** La fecha sale del último pedido (completado o en proceso) con un producto que declara `duration_days` (ADM04). Sin pedidos, sin duración, sin WooCommerce o con una fecha inválida muestra «Sin datos suficientes para estimar la próxima recompra». No multiplica por cantidad, así que puede adelantarse.
- **Puntos.** `bsc_bp_get_balance()` y el valor con `PointsValue` (NEG05, `points_to_currency` si existe). Saldo ilegible: «Puntos no disponibles», nunca un cero inventado.
- **Perfil de piel.** `SkinProfileStore::export_customer()` (IA18): solo con autorización vigente. Retirado: «Sin perfil de piel autorizado». Ilegible: aviso genérico y el resto del panel sigue, sin detalles técnicos.
- **Autorizaciones.** Última decisión por identidad y finalidad. Con dos identidades en el mismo canal gana la baja. Sin decisión: «Sin registro». No se lee la evidencia cifrada.
- **No se descifran mensajes ni identidades.** La lista muestra canal, estado, última actividad (hora de Bogotá), número de mensajes públicos y enlace. Máximo 20 hilos, con aviso de recorte.
- **Escapado.** Todo dato pasa por `esc_html`/`esc_attr`/`esc_url`. El JS no lee datos: solo alterna Ficha/Chat y escribe rótulos fijos con `textContent`.

## Diff por archivo

| Archivo | Cambio |
|---|---|
| `plugins/bsc-chat/src/Admin/CustomerTab.php` (nuevo, 644 líneas) | Clase con `view()`, `visible()`, `output()`, `available()`, `print_for()`, `enqueue()` y la construcción real (`wordpress()`, `next_purchase()`). Las lecturas ajenas llegan como funciones, por eso se prueba sin WordPress. |
| `plugins/bsc-chat/assets/js/customer-tab.js` (nuevo) | Barra de pestañas accesible (`role=tablist`, flechas, Inicio/Fin). Sin JS el panel queda visible debajo de la ficha. `#bsc-customer-chat` abre la pestaña Chat. |
| `admin/bsc-customers-page.php` (+12) | Dos llamadas detrás de `class_exists( '\BSC\Chat\Admin\CustomerTab' )`: `enqueue()` al final de `bsc_enqueue_customers_admin_assets()` y `print_for( $user->ID )` tras el formulario del editor. La bandera del módulo y el permiso se comprueban dentro de la clase. |
| `plugins/bsc-chat/tests/integration/ADM09.php` (nuevo) | Ver abajo. |

No se tocaron `Module.php`, `Routes.php`, `Menu.php`, `Assets.php`, `generated/copy.php`, el tablero, `backlog.json` ni `estado.json`. No hay CSS nuevo: se usan clases de WordPress y de `bsc-admin-panel`.

## Pruebas

`ADM09.php` usa MySQL desechable, tablas reales (`identities`, `threads`, `messages`, `consents`, `skin_profile`), cifrado real y dobles de WordPress. Los escenarios corren en orden, inverso y otra vez en orden; al final no quedan tablas ni filas.

| Escenario | Qué demuestra |
|---|---|
| `verificada` | Dos hilos con enlace a la bandeja, el más reciente primero, hora de Bogotá, conteo de mensajes y de notas, perfil, baja de promociones por WhatsApp, Instagram aparte, 1.470 puntos = $110.250, recompra con fecha y producto. |
| `sin_permiso` | Sin `bsc_chat_read` (con otros permisos, incluso reparto y configuración): 403, HTML vacío, nada impreso, pestaña no visible. Sin persona: 403. Cuenta 0: 404. |
| `sin_verificar` | Identidad sin verificar con hilo, puntos y recompra: ningún hilo, enlace, punto ni producto. Cuenta sin identidades igual. |
| `solo_codigo` | Hilo con identidad sin cuenta, identidad con cuenta pero sin verificar y verificación futura: ninguno aparece. |
| `mezcla` | Una identidad verificada no arrastra a las no verificadas (hilos, canales ni permisos). |
| `notas` | Con permiso: «2 notas privadas». Sin él: ni conteo ni la palabra «nota». Sin reparto no ve el hilo de otra persona. Otra persona ve los suyos. |
| `apagado` | 404 vacío, no visible, nada impreso, `print_for` vacío, `enqueue` no encola, `available()` falso. |
| `otra_clienta` | Con una segunda clienta y un hilo de otro equipo: ni hilos, ni perfil, ni permisos, ni puntos, ni recompra ajenos. La otra ve solo lo suyo. |
| `xss` | Nombre, producto y URL de la bandeja con `<script>`, `<img onerror>`, `<svg onload>`: analizado con DOM, no hay elementos inyectados ni atributos `on*`, y el texto se conserva escapado. |
| `sin_datos` | Sin recompra no inventa fecha, fecha inválida = sin datos, puntos ausentes ≠ 0, cero real se muestra, perfil retirado, perfil ilegible sin detalles técnicos, sin hilos, tope de 20 con aviso. |
| archivos | El JS existe, usa `textContent` y no contiene `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, `eval`, `new Function`, `fetch` ni `XMLHttpRequest`. LF en los cuatro archivos. El tema llama a la pestaña una vez en cada punto detrás de `class_exists`. |

La prueba se escribió primero y falló por `Class "BSC\Chat\Admin\CustomerTab" not found`.

Mutaciones comprobadas (se aplicaron, fallaron, se restauró el archivo): quitar el filtro de equipo, contar notas sin permiso, ignorar `bsc_chat_assign`, quitar la comprobación de `bsc_chat_read`, quitar el filtro de verificación del listado de hilos (esta no la detectaba y se añadió `mezcla`). Quitar `esc_html` del texto de metadatos no se detecta porque ese texto solo contiene números y rótulos fijos.

### Comandos y resultados

```
$ bash tools/chat-test.sh ADM09 F03
Pasaron 2 de 2.

$ bash tools/chat-test.sh                      (suite completa)
Pasaron 98 de 98.

$ bash tools/chat-test.sh --php -l <cada PHP tocado>   sin errores de sintaxis (CustomerTab, ADM09, bsc-customers-page)
$ php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist plugins/bsc-chat/src/Admin/CustomerTab.php admin/bsc-customers-page.php
  0 errores, 0 advertencias (la advertencia de base64_decode lleva phpcs:ignore justificado)
$ npm run -s lint:js                           OK (incluye customer-tab.js)
$ git diff --check                             sin salida
$ grep -c $'\r' <cada archivo>                 0 (LF)
```

## Riesgos

- `CustomerTab::wordpress()` repite la derivación de claves de `Module::crypto()` (`hash_hkdf` con las mismas etiquetas) porque ese método es privado. Si se cambia allí, hay que cambiarlo aquí.
- El equipo (`TEAM = 1`) está duplicado de `Module::TEAM`. La pertenencia por cuenta de canal que aplica `Module::member()` no se repite: la pestaña usa solo `bsc_chat_read` y el responsable del hilo.
- El enlace usa `?page=bsc-chat-inbox&thread=<id>`. La bandeja hoy no lee ese parámetro, así que abre la bandeja sin seleccionar el hilo.
- La recompra depende de que los productos tengan la duración cargada (ADM04). Sin ella dice que no hay datos.

## Reversión

Quitar las dos llamadas de `admin/bsc-customers-page.php` (12 líneas) devuelve la pantalla a su estado anterior. Los otros tres archivos son nuevos y pueden borrarse sin efecto: no hay migración, tabla, ruta ni opción.

## Pruebas sin ejecutar

- PHPStan: no está instalado en el entorno local (solo `phpcs`/`phpcbf`/`parallel-lint` en `tools/php-vendor`).
- Prueba visual (teclado, móvil, 320–1536 px) y Playwright: no se ejecutaron. No hay WordPress levantado en esta sesión. La barra de pestañas usa clases nativas `nav-tab` y atributos ARIA, sin CSS propio.
- `next_purchase()` y los lectores reales de puntos y nombre (`wc_get_orders`, `bsc_bp_get_balance`, `get_userdata`) no se ejecutan en la suite: llegan como funciones y se prueban con dobles. Hace falta una revisión manual con un pedido real.
- Clave de cifrado real del sitio en `wordpress()`: solo se comprobó con la clave de prueba de la suite.

## Dependencias para el coordinador

1. **Bandeja:** que lea `?thread=<id>` y seleccione el hilo (archivo de UI01–06, no mío). Sin eso el enlace abre la bandeja a secas.
2. **Opcional, `Module.php`:** exponer una fábrica pública de `Encryption` o de la pestaña para no duplicar la derivación de claves.
3. **Opcional, `Assets.php`/descriptor:** no se necesita. El script se encola desde `admin/bsc-customers-page.php` con `CustomerTab::enqueue()`.

## Ronda 2

Prueba en rojo primero (falló en `lista`, «el tope va en SQL», con los demás escenarios nuevos detrás). Después se implementó.

| # | Hallazgo | Cambio |
|---|---|---|
| 1 | Privacidad | Perfil de piel y autorizaciones exigen `bsc_chat_privacy`. Sin él: «Datos de privacidad: se requiere permiso de privacidad». No se consulta `skin_profile` ni `consents` (verificado con el registro de consultas). Las conversaciones siguen visibles. Escenario `privacidad`, con y sin permiso. |
| 2 | Pertenencia | Nuevo parámetro `member: fn( string $channel ): bool`. Hilos y autorizaciones se filtran por los canales a los que pertenece la persona, en SQL. Sin función: falla cerrado (sin hilos ni autorizaciones). En producción llama por reflexión a `Module::member()`, sin copiar la regla. Escenario `canales`. |
| 3 | Auditoría | Parámetro `audit`, respaldado por `AuditStore` (tabla `changes`): entidad `customer_chat`, actor, equipo y razón `c<cliente>.skin[.consents]`, sin contenido ni hilo (la bandeja filtra por entidad e hilo, así que no entra en su flujo de cambios). Se escribe antes de leer. No se audita si no se muestra nada (sin verificar, apagado, sin lectura, sin privacidad). Si la auditoría falla o no existe, los datos de privacidad no se muestran ni se leen. Escenario `auditoria`. |
| 4 | Claves | La prueba pone la misma clave maestra en el entorno, construye `CustomerTab::wordpress()` y `Module::crypto()` por reflexión y comprueba huella idéntica y cifrado intercambiable en los dos sentidos. También comprueba que la función de pertenencia real delega en `Module::member()`. |
| 5 | Límites SQL | `LIMIT 21` en la consulta de hilos (se muestran 20 y se avisa del recorte). Autorizaciones: solo la última versión por identidad y finalidad, con subconsulta `MAX(version)` sobre el índice único. |
| 6 | Enlace | Sigue documentado como dependencia: la bandeja no lee `?thread=`. |

### Resultados

```
$ bash tools/chat-test.sh ADM09 F03     Pasaron 2 de 2.
$ bash tools/chat-test.sh               Pasaron 98 de 98.
$ phpcs (CustomerTab.php, bsc-customers-page.php)   0 errores, 0 advertencias
$ --php -l (CustomerTab.php, ADM09.php)  sin errores
$ npm run -s lint:js                    OK
$ git diff --check / grep CR            limpio, 0 CR
```

Mutaciones comprobadas: quitar la exigencia de privacidad y hacer que la falta de función de pertenencia no cierre fallan la suite.

### Deudas

- `Module::member()` y `Module::crypto()` son privados: `CustomerTab` los usa por reflexión (pertenencia) y repite la derivación de claves (cifrado), vigilada por la prueba nueva. La deuda es exponer una fábrica pública en `Module` (cifrado, pertenencia y la pestaña) y retirar la reflexión.
- La auditoría agrega filas con `thread_id` nulo a `changes`. No salen en el flujo de cambios de la bandeja, pero conviene que BI o la retención las conozcan.
- Mismo `LIMIT 20`: los hilos más antiguos no se listan.

## Integración del coordinador

**Revisión estándar**
- **Ronda 1: CORREGIR.** Hallazgos:
  - Bastaba `read` para ver el perfil y las autorizaciones.
  - No se aplicaba la pertenencia por canal.
  - Las lecturas no quedaban auditadas.
  - La duplicación de claves no tenía prueba.
  - Faltaban límites en SQL.
- **Ronda 2:** se aplicaron todos los puntos tal como se pidieron. No queda ningún hallazgo medio ni alto. El coordinador cierra sin otra ronda y lo registra aquí.

**Deuda**
- `CustomerTab` usa reflexión para llamar a los métodos privados `Module::member()` y `Module::crypto()`. Hay que exponer fábricas públicas en `Module` y quitar la reflexión. Una prueba garantiza la equivalencia mientras tanto.
- La bandeja no lee `?thread=`, así que el enlace no selecciona el hilo.
