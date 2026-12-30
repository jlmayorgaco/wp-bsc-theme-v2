# VENTA03 · Cotizar varias líneas, variantes y cantidades

Base `e45fdce`, rama `MVP2`. Ejecutor `sonnet-venta03`. Datos sintéticos de SIM08 (`SeedShop`, semilla 42, tamaño `min`, la misma de `tests/fixtures/simulation/seed-42.json`), sin red, sin credenciales ni cambios en la tienda. Las pruebas usan un mundo transaccional en memoria (hilo, cotización, catálogo, reloj) que deshace lo escrito si la operación falla.

## Regla que se conserva

El texto de la clienta (o del modelo) solo aporta cantidades y nombres. La oferta exacta, el precio, la moneda, la variante, las existencias y el total los decide el servidor con `Catalog::find` (lectura exacta, solo lo público) y `can_fulfill` (solo lectura: preguntar nunca reserva). El redactor simulado no escribe precios, totales ni existencias: solo marcadores `[[name:]]` y `[[price:]]` sobre lo que traen las herramientas, que el guardia revisa.

## Qué cambió

- `Application/Sales/BuildSelection.php` (nuevo, puro, sin escribir):
  - `requests()` lee un mensaje o ráfaga consolidada («Dos limpiadores y un tónico», «2x tónico», «el tónico», «-2 tónicos», «quita el tónico»). Ignora un «sí» o un saludo suelto de la ráfaga.
  - `build()` resuelve cada línea contra el catálogo y devuelve `quote` (líneas, `units` y `total_cents` calculados con los precios de hoy) o `clarify` con un motivo y un resultado por línea: `too_many_lines`, `invalid_quantity`, `not_found`, `ambiguous_variant`, `unavailable`, `gone`, `insufficient_stock`. Nunca cotiza una parte ni omite una línea, ni elige entre presentaciones por la clienta.
  - `edit()` traduce «mejor tres aceites…» o «quita el tónico» a la propuesta de referencias (`l1`, `l2`…) que ya entiende `ConfirmSelection`. Cambiar una cantidad sube la versión de la cotización: la aprobación anterior queda de otra versión.
  - `proposal()` junta ambos caminos; es lo que llama `Module` y lo que llama la prueba.
- `Infrastructure/AI/SimulatedAssistant.php`: una lista de cantidades y productos sin verbo («dos limpiadores y un tónico») es tema `buy` (solo si antes era `unknown`). Con varias líneas o con cantidad, `write()` consulta cada línea aparte (máximo tres herramientas) y redacta una pregunta con las presentaciones reales de cada una; nada de totales. Un pedido de una sola línea sin cantidad conserva la respuesta anterior (CON02).
- `Module.php` (ediciones mínimas): `use BuildSelection;` y `simulated_quote()` pasa de «primera coincidencia, una línea, cantidad 1» a `BuildSelection::proposal()` con las lecturas reales (`BscCatalog::search_with_availability`, `can_fulfill`).
- `tests/integration/VENTA03.php`: nueva, 11 escenarios.

## Resultado inicial (por lectura del código en `e45fdce`, sin ejecutar)

`simulated_quote()` solo actuaba con tema `buy`, sin cotización viva, y tomaba el primer producto con existencias (cantidad 1, una línea). «Dos limpiadores y un tónico» no era `buy` (tema `unknown`, clasificador `Human`), así que la clienta no recibía cotización ni pregunta. Con una cotización viva no había forma de editar cantidades desde el texto.

## Resultado observado frente a esperado

| Criterio | Esperado | Observado |
| --- | --- | --- |
| «Dos limpiadores y un tónico» | Conserva ambas líneas y pregunta la variante antes de cotizar | `ambiguous`: 0 cotizaciones, sin bolsa; la sugerencia pregunta por el primer y el segundo producto y lista aceite 100/200 ml, espuma 120/150 ml y tónico 150/200 ml con el precio de la tienda; sin total. Un «sí» posterior no elige variante |
| Variante dicha | Dos líneas y tres unidades | `quote`: «dos aceites limpiadores de centella 100 ml y un tónico de artemisa 150 ml» → 2 líneas, 3 unidades, SKU exactos, suma $201.600 igual en `Cart::subtotal()` y en `BuildSelection::total_cents`; el texto lista «2 unidades de … a $61.100 cada una». El «sí» aprueba esa versión una vez; repetirlo no duplica |
| «Un protector solar suave y dos espumas calmantes» | Dos líneas, tres unidades y suma exacta, o pide la variante que falta | Pide la variante (protector 50/70 ml, espuma 120/150 ml). Con las variantes dichas: 2 líneas, 3 unidades, $202.600 |
| Variante inexistente / producto oculto o borrador | No se cotiza ni se cambia a otra | Oculto: `not_found`, la otra línea no se cotiza sola. Oculto entre la búsqueda y la lectura exacta: `gone`. Si se oculta «150 ml» y queda «200 ml», se pregunta; no se cambia en silencio |
| Cantidad 0, negativa o enorme | Se aclara, no se recorta | `invalid_quantity` para 0, -2, 999999 y para 20 + 1 de líneas duplicadas; 20 exactos cotiza. Por el flujo real, 500 y 999999 pasan a una asesora (el minimizador oculta cifras de dos o más dígitos) y no cotizan |
| Stock insuficiente | No omitir artículos ni cambiar marca | Tónico + cuatro sérums (hay 3): `insufficient_stock`, 0 cotizaciones, el texto nombra las dos líneas y no ofrece otro producto. Con tres, cotiza. Variante agotada: `unavailable`; si hay otra presentación disponible se pregunta, no se sustituye |
| Líneas duplicadas | Una sola línea | Dos mensajes iguales en uno se suman (2 + 1 = 3, una línea). En ráfaga manda la última cantidad |
| Precio cambiado entre propuesta y «sí» | No se aprueba el precio viejo | El «sí» vuelve a proponer con el de hoy (cotización v2, $85.000 en el texto, sin aprobación); otro «sí» aprueba solo v2 |
| Editar la cantidad invalida la aprobación previa | Versión nueva, propuesta nueva | Aprobada v1; reabierto el hilo, «mejor tres aceites…» → v2 con la otra línea intacta, propuesta v2 pendiente; cada aprobación lleva su versión. «Quita el tónico» → v2 con una línea |
| Cambio en ráfaga | Invalida la propuesta anterior | «sí\nmejor tres tónicos…» no aprueba nada: sube a v2; el «sí» siguiente aprueba solo v2. Una referencia que no es línea de la cotización («mejor tres cremas») no cambia nada |
| Repetir desde estado limpio y tras interrupción | Sin efectos duplicados | Cada escenario corre directo, invertido y repetido con la misma firma. Una falla al entregar deshace la cotización y el mensaje; el reintento cotiza una vez; repetir el evento viejo no escribe. Las existencias de la tienda quedan intactas en todos los escenarios |

## Comandos y resultados

- `php -l` en `BuildSelection.php`, `SimulatedAssistant.php`, `Module.php` y `VENTA03.php`: sin errores.
- `bash tools/chat-test.sh VENTA03`: pasa (11 escenarios, directo, invertido y repetido).
- Regresiones `bash tools/chat-test.sh CAT03 VENTA01 VENTA02 VENTA07 CON02 CON03 MVP01 SIM08 MSG02 F03 QA07`: 12 de 12.
- `node docs/chat-bsc/plan/tablero.cjs check`: validación correcta. `git diff --check` sobre los archivos propios: limpio.

## Cambios tras la revisión

- **Total:** `confirm`, `repriced` y `outdated` cierran con «El total es $201.600.» y «El envío se calcula aparte.». El total es el marcador `[[total:cart]]` que arma `AssistCheckout` con las líneas de la cotización; `GroundingGuard` solo lo acepta si existe un resultado de tipo `total` del servidor y sigue bloqueando un total o precio escrito (escenario `total_guard`). `copy.php` regenerado.
- **Ampolla:** «ampolla(s) de/para X» es producto (`RoutineQuestion::is_health`); «tengo/me salieron ampollas» sigue siendo riesgo (VENTA02 y VENTA03).
- **«Quiero» + cantidad + producto** es compra; «quiero saber/información/hablar con alguien» no.
- **Tope de herramientas:** una línea sin revisar dice «No alcancé a revisar alguno de los productos» y pide confirmarla.
- Archivos añadidos al alcance: `AssistCheckout.php`, `GroundingGuard.php`, `RoutineQuestion.php`, `confirm-selection.md`, `generated/copy.php`, `VENTA02.php`.

## Límites sin verificar

- La prueba replica el cableado de `Module::sales_turn` (no arranca WordPress ni `BscCatalog`): la búsqueda es un doble con la misma regla (subcadena sin acentos sobre nombre y SKU). `BscCatalog::search_with_availability` real, con nombres de la tienda en inglés y matrices de variantes, solo se leyó.
- Con varias líneas el redactor solo tiene tres consultas por turno: una línea sin medida se busca por su tipo de producto y trae todas las presentaciones. Con tres líneas muy ambiguas puede decir que de una no encuentra coincidencia.
- La respuesta de aclaración de compra sale como sugerencia a la asesora (la intención `buy` no está en las automáticas de `AutonomyPolicy`); solo la cotización y la aprobación (`AssistCheckout`) salen solas en la demostración.
- Una cifra de dos o más dígitos llega al redactor como «[número]» (minimización existente): «24 un» en una frase de aclaración no restringe la búsqueda del redactor; el servidor sí la usa al cotizar.

## Reversión

Quitar `use BuildSelection;` y restaurar el cuerpo anterior de `Module::simulated_quote()` (primera coincidencia con existencias, una línea, cantidad 1), y revertir en `SimulatedAssistant` la rama `BuildSelection` de `topic()` y `write()` (más `order()` y `head()`). `BuildSelection.php` y `VENTA03.php` pueden borrarse sin otros efectos. No hay datos persistidos nuevos: las claves de deduplicación (marcadores de propuesta y aprobación de `ConfirmSelection`) y las cotizaciones ya confirmadas no cambian de forma.
