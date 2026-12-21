# CAN04 · Continuidad Web a WhatsApp con verificación

**Estado:** implementada, cableada en `Module.php` y probada en local con MySQL desechable y dobles. Datos inventados, sin red externa, sin credenciales ni envíos.

## Versión y base

Rama `MVP2`, árbol de trabajo con cambios ajenos sin confirmar. Alias de reserva `sonnet-can04`. Archivos propios: `ContinueOnWhatsApp.php`, `RecordHandoffSummary.php`, `WhatsAppNumber.php`, `HandoffVault.php`, `ContactVault.php`, `WooSessionCart.php`, `LinkThreads.php`, `WebChatController.php`, `ChannelSetupController.php`, `routes/web.php`, `routes/channel-setup.php`, migración `026_web_handoff.php`, `widget.js`, contratos `WEB01.yaml` y `CAN04.yaml`, `registro.json`, `API.md`, matriz de privacidad, y las pruebas `CAN04`, `CX04`, `WEB05`, `QA07`, `ADM19`, `OPS03`, `WEB01` y el e2e can04. En `Module.php`: cableado de `continue_on_whatsapp`, `leave_contact`, `whatsapp_number`, `web_continue`, `continue_from_whatsapp`, `link_threads` y `ENCRYPTED_COLUMNS`.

## Resultado inicial (antes de cambiar)

- `ContinueOnWhatsApp` ya emitía enlace `wa.me` con código de un solo uso (WEB04) y `LinkThreads` ya lo canjeaba con comprobación de número y cuenta (CX04). Faltaba: conservar **productos y asunto**, entregarlos solo con el vínculo comprobado, el paso voluntario en el widget y la cobertura de duplicado/vencimiento/reuso/pérdida de conexión.
- `Module::link_threads()` construye el almacén de códigos con `handoff_unavailable` (siempre falla) y no existe ruta `/web/continue`; el widget no ofrecía nada. Por eso, hoy, ningún visitante real puede emitir el código.

## Qué cambió

- **Resumen mínimo.** `link( sid, con_código, bolsa, asunto )` guarda, con la misma vida del código (1 h), un resumen por lista blanca: asunto y, por línea, `id`, `qty` (1–99) y nombre (≤ 80 caracteres, máximo 20 líneas). Se descartan notas, dirección, teléfono, correo, token de pago y variación; también el texto con marcado, enlace, `@` o número de teléfono. El resumen **no viaja en el enlace**: el texto de `wa.me` sigue siendo solo el mensaje aprobado y el código.
- **Entrega solo con vínculo comprobado.** `redeem()` toma el resumen (una sola vez) y lo retiene; `claim_summary( resultado_de_from_whatsapp )` lo entrega únicamente si el resultado es `linked`. Código ajeno, otra cuenta, límite o fallo del almacén lo descartan sin entregar.
- **Fallos a mitad.** Si `issue` o `keep` fallan no se devuelve enlace y no queda código ni resumen; si `take` falla al canjear, el vínculo se hace sin resumen. Sin `keep`/`take` en el almacén el traspaso conserva la conversación y no inventa resumen.
- **Sin envío propio.** La clase no tiene puerto de salida ni llama a emisores (la prueba lo verifica por reflexión y lectura del código). La clienta abre la ventana de 24 h al escribir ella primero; no se envía ninguna plantilla ni mensaje no solicitado.
- **`WooSessionCart::handoff_lines()`**: solo `product_id`, `quantity`, `label`; sin carrito devuelve lista vacía.
- **`widget.js`**: tarjeta «Seguir por WhatsApp» que solo existe si `POST /web/continue {session}` responde `available`. Dos pasos voluntarios: el primer clic pide el enlace (`confirm`+`key` nueva por intento); el segundo, con el aviso «No enviamos nada hasta que tú pulses Enviar allí», abre WhatsApp con `window.open(…, 'noopener,noreferrer')`. El destino se valida (`https://wa.me/57` + 10 dígitos, un único parámetro `text`, sin credenciales ni fragmento, texto sin marcado) y vive solo en memoria; vence en el plazo que dice el servidor (≤ 3600 s).

## Resultados frente a lo esperado

| Criterio | Esperado | Observado |
|---|---|---|
| Móvil conserva productos y asunto, sin notas/dirección/token en el enlace | Resumen con ids, cantidades y nombres; enlace solo con `text` y código | `CAN04.php` (camino completo) y e2e 390×844: ✓. El enlace no contiene nombre de producto, dirección, teléfono ni sesión |
| Reuso, otra cuenta o vencimiento abren hilo independiente; sin permiso no se une por alias | Rechazo, sin vínculo ni resumen | Reuso (mismo y otro número), vencido a las 16:00:00 (a las 15:59:59 sí vale), otro número frente al teléfono dejado, otra cuenta (`mismatch`), texto con número escrito sin código: 0 vínculos, 0 entregas ✓ |
| Duplicados | Un código nuevo reemplaza al anterior y a su resumen | El viejo da `invalid`; el nuevo entrega su resumen ✓ |
| Dos visitantes, mismo número de WhatsApp | Cada código entrega lo suyo | ✓ |
| Pérdida de conexión | Recuperación sin residuos | `issue`/`keep` caen → sin enlace ni residuos; reintento limpio; `take` cae → vínculo sin resumen; almacén de vínculos caído → sin entrega ✓. e2e: red caída y 500 → mensaje de error, foco en el botón, conversación intacta, reintento con otra clave ✓ |
| 1366 × 768 y 390 × 844: teclado, recuperación, cero solicitudes a proveedores | Mayús+Tab llega al botón, Enter avanza; sin desbordes | ✓; 0 solicitudes a otro origen; `window.open` solo tras el segundo clic |
| Destino hostil (host ajeno, `http`, parámetros extra, `<img>`, otro país) | No se abre nada | 11 casos ✓ |

## Comandos y resultados

- `bash tools/chat-test.sh CAN04 WEB01 WEB03 WEB04 WEB05 CX04 CON04 NEG03 NEG05 CAN01 CAN02 CAN03 IA31 QA07 SEC01 SEC02 SEC03 SEC05 F03 F09 ADM19 OPS03 DB01 META04`: 24 de 24 ✓; además `ADM20` ✓ tras actualizar `ENCRYPTED_COLUMNS`. e2e `bsc-chat-can04.spec.js`: 8 ✓. `check-chat-contracts.cjs --strict`: 1 divergencia ajena (`ProjectViews.php`, Codex).
- e2e `bsc-chat-can04.spec.js` (8 pruebas), `bsc-chat-venta06.spec.js` y `bsc-chat-web02.spec.js`: 65 ✓ en una tanda; una falla intermitente de `web02` («con la ventana cerrada solo consulta poco tiempo…», reloj simulado bajo carga) que pasó sola al repetirla. `venta06` falló una vez por mi primera versión (la tarjeta compartía el selector `.bsc-web__go` y estaba siempre en el DOM); corregido creando la tarjeta solo cuando hay oferta.
- `node docs/chat-bsc/plan/tablero.cjs check` ✓, `git diff --check` ✓ en los archivos propios, `php -l` ✓. El e2e no reescribe capturas del repositorio (`BSC_CAN04_SHOTS` vacío).

## Cierre de los tres huecos

- **Resumen como aviso interno.** Al unir los hilos, `Module::continue_from_whatsapp` llama a `RecordHandoffSummary::record`: añade al hilo de WhatsApp un mensaje `system`/`event`/`Delivery::Internal` con asunto y líneas de la bolsa (reintenta una vez ante conflicto de versión). `CAN04.php::k4_note` lo prueba con `InboxReader` real sobre MySQL: aparece en la bandeja, no entra en la cola ni queda con salida pendiente, no está en claro y no aparece entre las notas privadas.
- **Número de WhatsApp configurable.** `WhatsAppNumber`: ajuste público `bsc_chat_whatsapp_number` (validado `+573XXXXXXXXX`), con `BSC_CHAT_WHATSAPP_NUMBER` solo de respaldo. Rutas `GET/PUT /channel-setup/whatsapp-number` (`bsc_chat_configure`, contrato `CAN04.yaml`), con constancia sin el número. **No se tocó `Channels.jsx`**; el campo queda listo para la interfaz (hunk propuesto abajo).
- **Prueba REST real de `POST /web/continue`** (`WEB05.php`): sesión inválida/alterada y origen ajeno → 403; cuerpo vacío, no JSON, `confirm` sin clave, clave no UUID, `confirm` no booleano o campo extra → 400, sin emitir códigos; misma `key` → mismo enlace sin otro código; otra `key` reemplaza al código previo; sexto intento por hora → 429; el tope es por sesión; la respuesta no lleva sesión, IP ni texto de la visitante.
- **Defectos hallados al probarlo y corregidos:** el tope del servicio compartía contador con el de la guarda (`continue`), así que se agotaba en el segundo clic → cubo propio `handoff`; los servicios `continue_on_whatsapp` y `link_threads` no se reconstruían al cambiar el catálogo en pruebas; `ENCRYPTED_COLUMNS` no listaba las columnas cifradas nuevas (la comprobación de clave perdida no las veía; ADM20 lo detectó).

### Hunk propuesto para `Channels.jsx` (no aplicado)

Campo de texto «Número de WhatsApp de la tienda» que hace `GET` al cargar y `PUT {number}` (con `Idempotency-Key`) al guardar sobre `/bsc-chat/v1/channel-setup/whatsapp-number`; muestra `number` y `source` (`setting`/`environment`), error 400 como «Escribe un celular colombiano de 10 dígitos» y vacío para quitar.

## Límites sin verificar

- `WooSessionCart::handoff_lines()` probado con un `WC()` simulado, no con WooCommerce real. No se usó el número oficial real, ni WhatsApp, ni Meta.
- La interfaz del número no existe hasta aplicar el hunk de arriba; mientras tanto se configura por API o por el entorno.
- La contraparte de `WhatsAppNumber` con `update_option` real se probó con el doble de opciones de WEB05.

## Reversión

Revertir `widget.js` quita la tarjeta (sin la ruta no aparecía de todos modos); revertir `ContinueOnWhatsApp.php` a su versión anterior deja el enlace con código sin resumen; `WooSessionCart::handoff_lines()` es aditivo. No hay migraciones ni datos que conservar. Retirar `CAN04.php` y el spec no afecta a otras suites.
