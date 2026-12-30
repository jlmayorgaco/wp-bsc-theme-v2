# MVP01 · Cierre del MVP simulado en local

Ejecutor: sonnet-MVP01. Rama MVP2. Sin commits ni push. Todo ocurrió en la máquina local (https://bsc.local), sin red externa, sin pagos y sin llamar a Wompi.

## Resultado

El recorrido completo corre solo en https://bsc.local y **pasó dos veces seguidas** (1,8 min y 2,0 min): `tests/e2e/smoke/bsc-chat-mvp.spec.js`. La guía para repetirlo a mano es `docs/chat-bsc/PROBAR-LOCAL.md`. Capturas y bitácora: `docs/chat-bsc/evidencia/MVP01-capturas/` (01 a 15 y `mvp-run.log.txt`).

## Qué se hizo, por archivo

| Archivo | Cambio |
|---|---|
| `plugins/bsc-chat/assets/js/widget.js` (+36/−4) | Si la página trae `data-viewer` y `data-nonce` (clienta con sesión de WordPress), el widget llama a `POST /web/context` con `credentials: 'same-origin'` y `X-WP-Nonce` antes de cada mensaje (una vez por sesión, página y 15 min). Es la **única** llamada con cookie: el resto sigue con `credentials: 'omit'`. La conversación guardada en `sessionStorage` lleva la huella; si en la pestaña cambió la persona (o cerró sesión), se descarta y se abre otra. Sin sesión: igual que antes. Un fallo del contexto no bloquea el mensaje. |
| `plugins/bsc-chat/src/Storefront/Widget.php` (+27/−2) | `session_attributes()`: solo con sesión emite `data-viewer` (huella corta de 16 hex, no el id), `data-nonce` y, en producto o categoría, `data-kind` y `data-id`. La visitante recibe exactamente el HTML de antes. |
| `plugins/bsc-chat/src/Http/Routes.php` (**fuera de la lista**, +3/−1) | `Sales_search` (`GET /products`) se autoriza con el permiso de vender y sin exigir titularidad (no hay hilo en la ruta: el `scope` salía con `assignee = null` y la política lo negaba siempre). `Sales_quote` (`GET …/cart`) se autoriza con `bsc_chat_read`, así que la bolsa se ve en solo lectura antes de tomar el chat (la política ya exige `bsc_chat_assign` para leer el hilo de otra). Editar, preparar, enviar y cancelar siguen exigiendo vender y ser titular. `Sales_orders` no se tocó. |
| `plugins/bsc-chat/src/Infrastructure/AI/SimulatedAssistant.php` (+43) | `postsale()`, `order_number()` y `new_address()`: reconocen «cambiar la dirección» y «me reenvías el link de pago». Quedan fuera si hay señal de salud o reclamo. |
| `plugins/bsc-chat/src/Module.php` (+66/−3) | `postsale_turn()` (primero `delivery_reply`, luego, solo en simulación, `simulated_postsale()`). Esa llama a `ChangeAddress` o `ResendPayLink` con el pedido que la clienta nombra o el más reciente (el más reciente por cobrar para el enlace), y responde con el texto aprobado que devuelven; sin clienta verificada, el de verificación con el acceso de SALE06. Solo con el hilo en bot. PHPCS de `Module.php`: 36 errores, los mismos que en HEAD. |
| `plugins/bsc-chat/app/src/sections/conversations/Cart.jsx` (+3/−2) | Los pedidos del hilo solo se piden cuando la usuaria es la titular: antes de tomar daban un 403 inútil en cada consulta. |
| `plugins/bsc-chat/assets/app/app.js`, `.map`, `app.asset.php` | `npm run build:app` (app.js 83 370 B). |
| `plugins/bsc-chat/tests/integration/MVP01.php` (nuevo) | Intenciones (positivas y negativas), número de pedido y dirección; HTML del widget (visitante igual que antes, clienta con huella y nonce, el id de usuario no sale, otra persona otra huella); fuente de `widget.js` (cookie solo en `/web/context`); permisos de las rutas de venta. |
| `plugins/bsc-chat/tests/integration/CON04.php` (**fuera de la lista**, +1/−1) | Su comprobación estática buscaba `self::delivery_reply` en el cableado de `ProcessTurn`; ahora acepta `postsale_turn` y comprueba que este llama primero a `delivery_reply`. |
| `tests/e2e/smoke/bsc-chat-app01.spec.js` (+1/−1) | Ver «Spec de APP01». |
| `tests/e2e/smoke/bsc-chat-mvp.spec.js` (nuevo) | El recorrido de punta a punta contra el sitio real. Solo corre con `BSC_MVP_LIVE=1`. |
| `tools/bsc-chat-local-demo.php` (nuevo) | Subcomandos `preparar`, `pedido`, `pagar <pedido>`, `guia <pedido>`, `entrega`, `estado`, `cookie`, `apagar`, `encender`. Usa el PHP de Local y se relanza solo con `mysqli` si falta. |
| `docs/chat-bsc/PROBAR-LOCAL.md` (nuevo) | Guía para el usuario. |
| `docs/chat-bsc/evidencia/MVP01-capturas/` (nuevo) | 16 capturas y bitácora. |

Fuera del repo: el mu-plugin `bsc-chat-local.php` **no se tocó** (ya traía las banderas y los plazos).

## Spec de APP01

Causa: el spec afirmaba que «Conversaciones» enlaza a la vista PHP (`…page=bsc-chat-inbox`), pero APP02 la migró y ahora enlaza a `#/conversaciones`. Eso era lo único que fallaba (1 de 13). Corregido el valor esperado. **No** reproduje el mensaje «No encontramos esta sección» tal cual: esa cadena solo la pinta la aplicación con una ruta inexistente y el spec la espera en otra prueba (que pasa). Sin `BSC_PHP` (ruta a `php.exe`) el spec falla entero por `spawnSync php ENOENT`; con él, 39 de 39 en los tres proyectos.

## Prueba de punta a punta

`BSC_MVP_LIVE=1 NODE_PATH=<tema>/node_modules npx playwright test tests/e2e/smoke/bsc-chat-mvp.spec.js --project=desktop --workers=1 --retries=0`

Pasos (todos con afirmaciones, no solo capturas):
1. La clienta inicia sesión con usuario y contraseña (formulario real), abre un producto, saluda y pregunta. Todas las llamadas a `/web/context` dan 200.
2. Pide comprar y dice «sí».
3. La asesora ve la bolsa **antes de tomar** (sin «No puedes ver la bolsa»), toma el chat, busca «serum» en el catálogo (lista real, sin «no autorizó»), prepara y envía el enlace. Ninguna llamada de lectura da 403.
4. La clienta recibe el enlace, lo abre, acepta y llega a `/checkout/` con el producto. **No paga.**
5. La asesora toca «Devolver al bot»; la clienta escribe «Hola» (ver abajo). `pedido` y `pagar` crean el pedido y simulan el pago (evento sintético): aviso «quedó confirmado».
6. `guia`: aviso de guía.
7. `entrega`: pregunta de entrega; la clienta responde «1» y queda «en tus manos».
8. «¿Dónde está mi pedido?»: estado con el número del pedido.
9. Con sesión: «me reenvías el link de pago» (el pedido ya está pagado: «no tiene nada pendiente por cobrar») y «cambiar la dirección a …» («no se puede modificar desde aquí»). Sin sesión: «necesito confirmar que la cuenta es tuya», sin el número del pedido.

Resultado: dos corridas seguidas pasan (captura 14 y 15). Una tercera corrida anterior también pasó. Un intento intermedio falló por un 502 de Local en el envío del enlace mientras corría otra tarea pesada; se añadió el reintento con el mismo botón que la propia interfaz ofrece (misma clave: un solo envío) y después no hubo más fallos.

La prueba no puede crear el pedido desde el checkout: pagarlo implicaría Wompi. El pedido lo crea `tools/bsc-chat-local-demo.php pedido` a partir de la cotización del chat, como hizo CON04.

## Comandos y resultados

| Comando | Resultado |
|---|---|
| `bash tools/chat-test.sh MVP01 CON02 CON03 CON04 APP01 APP02 WEB05` | 7 de 7 (CON04 falló una vez por su comprobación estática, ya ajustada). |
| `bash tools/chat-test.sh` (suite completa) | **116 de 116**. |
| `npx playwright test …bsc-chat-app01/app02/app06/web02.spec.js --workers=1` (con `BSC_PHP`) | 261 pasan. |
| `BSC_MVP_LIVE=1 …bsc-chat-mvp.spec.js --project=desktop` ×2 | 2 de 2 (1,8 y 2,0 min). |
| `npm run build:app`, `lint:app-build`, `lint:js`, `lint:chat-copy` | OK. |
| PHPCS (`phpcs.xml.dist`) | `Module.php`: 36 errores, igual que HEAD. `Routes.php`: 1 error (línea 171, de antes). `Widget.php`, `SimulatedAssistant.php` y `MVP01.php`: limpios. `tools/bsc-chat-local-demo.php`: 24 errores y 32 avisos de estilo de WordPress (escapado de salida de consola, «overriding globals» por `$order`/`$id` en un script de consola, SQL con prefijo interpolado); no los arreglé. |

## Hallazgos y lo que no funciona

1. **El bot no habla tras «Devolver al bot» hasta que la clienta escribe.** `DeliverMessage` exige `reason === null` para un mensaje del bot y `resume()` deja `awaiting_event`; el aviso de pago salía cancelado (`authorization_denied`). Es el diseño actual, no lo cambié: la guía y la prueba hacen que la clienta escriba «Hola». Si la asesora **no** devuelve el chat al bot, los avisos de posventa no llegan a la clienta.
2. **Solo se reconoce a la clienta en una página de producto o categoría.** `/web/context` exige `kind` y `id` de esos dos tipos. En el inicio u otra página trata a la clienta como visitante.
3. **El carrito guardado de la clienta de prueba** hace que el enlace pregunte «Combinar con mi carrito». `preparar` lo vacía (meta del carrito persistente y fila de sesión de WooCommerce).
4. El nonce viaja en el HTML de la página de la clienta; una página con caché pública para personas con sesión lo serviría viejo (el widget fallaría en el contexto y seguiría como visitante, sin exponer nada).
5. `Sales_orders` sigue exigiendo ser titular: antes de tomar, la interfaz ya no lo pide.
6. En la prueba, `wp-admin` lanza cuatro errores de JavaScript de scripts ajenos (jQuery de otros plugins: `hoverIntent`, etc.). Se anotan en el informe; la prueba solo exige que ninguno mencione el chat.
7. La guía mide 82 líneas, algo más de dos pantallas con los bloques de código.
8. Cambiar la dirección solo deja una solicitud para el equipo (como NEG03); con un pedido ya despachado la rechaza, y es lo que muestra la prueba.

## Datos creados en Local (todos de prueba)

- Producto `Serum Demo MVP` (id 69670, SKU `MVP01-DEMO`, 50.000 COP). `preparar` repone su stock a 20 y lo deja publicado.
- La clienta sintética recibe una contraseña aleatoria al ejecutar el comando de preparación. La salida solo se usa para iniciar la sesión de ese ensayo. Evitar guardarla.
- Pedidos de las corridas (69671 en adelante, uno por corrida, pagados con la transacción sintética `mvp01-tx-<pedido>`, con guía `22…` y entrega confirmada), con sus hilos web, cotizaciones, enlaces y eventos en las tablas del chat. Efectos del pago en WooCommerce: stock descontado y puntos Bubble para la clienta de prueba.
- Tres corridas sin éxito parcial dejaron hilos y cotizaciones sueltos y algún pedido pendiente o pagado sin cerrar.
- Los hilos de la asesora (admin, id 2) quedan en «Con el bot».
- Sin migraciones nuevas. Sin cambios en el mu-plugin.

## Integración del coordinador

(A completar por el coordinador.)

## Integración del coordinador

**Verificación.** Esta ficha va en modo rápido y solo en local: la verificó el coordinador, sin revisor independiente. La ficha se amplió para incluir `Routes.php`, `CON04.php` y `tools/bsc-chat-local-demo.php`.

**Seguridad del sitio local.** `demo apagar` renombraba el mu-plugin que, además de encender la demo, bloqueaba los correos, GA4 y Meta. Apagar la demo habría dejado salir correos a clientas reales de la copia de producción.
- El bloqueo pasó a `wp-content/mu-plugins/bsc-local-safety.php`, que queda siempre encendido. Está fuera del repo.
- La guía avisa que no hay que borrarlo.

**Antes de producción**
- Revisión especializada de:
  - la sesión del widget (cookie y nonce con `/web/context`, y el descarte del hilo si cambia la persona);
  - el permiso de `GET /products`;
  - la bolsa en solo lectura.
- Que el reconocimiento de la clienta funcione en todas las páginas, no solo en producto y categoría.
- Que el bot retome después de «Devolver al bot» sin esperar a que la clienta escriba.
- Corregir el PHPCS del script de demostración.
