# VENTA04 · Recomendar dentro del presupuesto

Base `20fd05a`, rama `MVP2`. Ejecutor `luna-venta04`. Datos sintéticos de SIM08 (`SeedShop`, semilla 42, tamaño `min`, la misma de `tests/fixtures/simulation/seed-42.json`), sin red, sin credenciales ni cambios en la tienda. Las pruebas usan un mundo transaccional en memoria (hilo, catálogo, reloj) que deshace lo escrito si la operación falla.

## Regla que se conserva

El presupuesto lo interpreta el servidor. La clienta solo aporta un monto y su forma («tengo 80 mil», «máximo 100.000», «entre 50 y 70 mil», «hasta 1 palo»). Qué entra, qué queda cerca y si una suma cabe lo decide PHP con los precios y las existencias de este momento. El redactor simulado no escribe un importe: solo marcadores `[[name:]]` y `[[price:]]` sobre lo que trajo el catálogo, que el guardia revisa. Recomendar solo lee: no cotiza, no crea carrito, no reserva existencias ni elige una variante por la clienta (cotizar sigue siendo la selección explícita de VENTA03).

## Qué cambió

- `Application/Sales/WithinBudget.php` (nuevo, puro, sin escribir):
  - `parse()` lee el tope y devuelve `ok` (centavos COP `low`/`high`, `strict`), `ambiguous` (`why` = `currency` o `unit`) o `none`. «Menos de» y «por debajo de» excluyen el límite; «hasta», «máximo», «tengo», «con» y un rango lo admiten. Entiende `80 mil`, `100.000`, `$50.000`, `50k`, `150 lucas`, `1 palo`, `medio palo`, `un palo y medio`, `1,5 millones`, cifras en letras (`ochenta mil`, `treinta y cinco mil`, `ciento veinte mil`) y rangos con la unidad en un solo extremo (`entre 50 y 70 mil`). Una medida o un conteo (`100 ml`, `3 unidades`, `2 hijos`), un pedido (`pedido 123456`), un número largo (teléfono) o un monto absurdo no son un tope.
  - Un monto que no se puede fijar se pregunta, no se adivina: otra moneda (`dólares`, `usd`, `euros`, `pesos mexicanos`) o una cifra pequeña sin «mil» ni «pesos» (`tengo 80`, `tengo $80`, `entre 50 y 70`).
  - El envío se lee aparte: `included` («con envío incluido»), `excluded` («sin envío», «no incluye el envío») o `unknown`.
  - `mentions()` reconoce la forma de un tope aun con las cifras redactadas por la privacidad («máximo [número]»); nunca devuelve el monto.
  - `strip()` deja lo que pide la clienta sin el monto, las palabras de tope ni el envío (`un limpiador y un tónico, máximo 120 mil` → `un limpiador y un tonico`).
  - `select()` filtra una línea: hasta tres opciones comprables dentro de la ventana, de mayor a menor precio (la que mejor aprovecha el tope va primero). Un agotado o un precio nulo nunca se recomienda. Si nada cabe devuelve `impossible` con la oferta más cercana y su lado (`above`: supera el tope; `below`: no llega al rango). Si no hay nada comprable, `empty`.
  - `combo()` evalúa una selección de varias líneas con su cantidad: elige la suma que mejor aprovecha el tope. Si ninguna cabe devuelve `impossible`, la selección más cercana, `ask_expand` (pedir permiso para ampliar) y `each_fits` (cada línea cabría sola). Una línea sin existencias da `empty`: no se omite.
  - Envío incluido: sin costo del servidor devuelve `product_only` (se recomienda sobre el precio del producto y se avisa); con `shipping_cents` lo resta del tope conservando lo estricto. Sin decir nada se muestran las opciones y `ask_shipping` pregunta. «Barra» = 1.000 como «mil» y «luca». `clears()` reconoce «sin límite» y «olvida el presupuesto».
- `Application/Sales/BudgetMemory.php` (nuevo, ajeno a la lista de la ficha): guarda solo el número del tope (centavos) con su hora, caduca a las 2 horas (`TTL`), un tope nuevo reemplaza al anterior, `clear()` lo borra y un fallo del almacén da «sin tope». `Module` lo conecta a una opción transitoria por hilo (`bsc_chat_budget_<hash>`) con dos ediciones mínimas: el `use` y `$sim?->keep_budget(...)`. El tope nunca pasa por el modelo. «Tengo 80 mil» y después «¿qué limpiador me recomiendas?» usa el tope (solo temas de recomendación sin «rutina»/«piel»).
- `Infrastructure/AI/SimulatedAssistant.php`:
  - Tema nuevo `budget` (un tope de gasto). Va antes del bucle de temas, pero después de `points`, `order` y `routine`, que conservan su camino (la rutina con presupuesto sigue en `RoutineAdvisor`). Gana a `shipping` («tengo 80 mil con envío» no es una consulta de envío) y a `buy`. El clasificador lo trata como `Intent::LowerSpend`.
  - `write()` → `budgeted()`: una consulta de catálogo por línea (reusa el recorrido de VENTA03, extraído a `gather()` sin cambiar su comportamiento), `WithinBudget` decide y la respuesta lleva solo marcadores.
  - `read_turn()`: el contexto del redactor llega con las cifras redactadas (`máximo [número]`), así que el monto solo se lee del mensaje original, y solo para que el servidor filtre. Sin ese texto (campo de pruebas) no se adivina: pide repetir el tope.
- `Module.php` (una edición mínima, una línea después de crear `$sim`): `$sim?->read_turn( static fn(): string => self::$turn_text ?? '' );`. La línea `$sim = … new SimulatedAssistant() …` queda intacta (CON02 la fija).
- `tests/integration/VENTA04.php`: nueva, 14 escenarios.
- No hay plantillas `.md` nuevas: los textos de este camino son frases fijas del redactor simulado, revisadas por `GroundingGuard`.

## Resultado inicial (por lectura del código en `20fd05a`, sin ejecutar)

- «Tengo 80 mil», «máximo 100.000» o «hasta 1 palo» no coincidían con ningún tema (`unknown` → `Human`): pasaban a una asesora. «Entre 50 y 70 mil» igual.
- «Menos de 50 mil» caía en `lower`: ordenaba por precio ascendente y listaba los tres primeros resultados del catálogo, sin comparar con ningún monto (podía mostrar 62.000 con «menos de 50.000»).
- «Presupuesto» + «envío» caía en `shipping` y se respondía la política de envío sin recomendar nada.
- Nada leía una moneda ajena ni una cifra pequeña, y ningún camino preguntaba si el presupuesto incluía el envío.
- `RecommendProducts` y `BuildBundle` (CAT06) ya validaban `precio <= tope` con el tope en centavos, pero reciben el tope ya resuelto: nadie lo interpretaba desde el texto.

## Resultado observado frente a esperado

| Criterio | Esperado | Observado |
| --- | --- | --- |
| «Menos de $50.000» con 48.000, 50.000 y 62.000 | Solo 48.000 | `limit`: `refs = [a]` (48.000). Con «hasta $50.000» y «máximo 50.000»: 50.000 y 48.000. Un rango «entre 50 y 70 mil»: 62.000 y 50.000 |
| «Hasta» admite el límite | El límite exacto cabe | `limit` y `combo`: una suma igual al tope cabe con «tengo»; con «menos de» no |
| «Tengo 80 mil», «máximo 100.000», «entre 50 y 70 mil», «hasta 1 palo» | Se leen en COP | `parse`: 80.000, 100.000, 50.000–70.000 y 1.000.000. Por el flujo real (`flow_limit`) «un limpiador, tengo 80 mil» ofrece espuma 150 ml $79.900, espuma 120 ml $63.900 y aceite 100 ml $61.100 (no el de 200 ml, $103.800); «un tónico máximo 100.000» deja el de 150 ml ($79.400) y no el de 200 ml ($107.200); «un limpiador entre 50 y 70 mil» deja $63.900 y $61.100; «un sérum hasta 1 palo» deja la presentación de 30 ml y no la agotada de 50 ml |
| Dos artículos baratos que juntos exceden el total | No forman combo; se pide permiso para ampliar | `combo`: 40.000 + 45.000 con tope 70.000 → `impossible`, `each_fits`, `ask_expand`. Por el flujo real: «un limpiador y un tónico, máximo 120 mil» responde «Cada producto cabe por separado, pero juntos superan tu presupuesto…» y «¿Me autorizas a ampliar el presupuesto…?»; no abre cotización ni la presenta como si cupiera |
| Combo que sí cabe | Ofrece el que mejor aprovecha el tope | «un limpiador y un tónico, máximo 160 mil» → espuma 150 ml $79.900 + tónico 150 ml $79.400. «Dos limpiadores máximo 150 mil» cuenta la cantidad (2 × $63.900); con 100 mil pide permiso |
| Presupuesto imposible | Lo más cercano sin mentir | «un limpiador menos de 30 mil» → «Lo más cercano es Aceite limpiador de centella 100 ml, que cuesta $61.100 y supera tu presupuesto. ¿Quieres que lo considere o prefieres ajustar el presupuesto?». Si todo lo que cabe está agotado no recomienda un agotado |
| Presupuesto con envío | Preguntar si lo incluye | Sin decir nada: lista las opciones y pregunta «¿Tu presupuesto incluye el envío?». «Con envío incluido»: muestra las opciones aclarando que el precio es solo del producto, que el envío se calcula al finalizar la compra y que una asesora da el total exacto (`product_only`; ya no se promete calcularlo ni se pide la ciudad; con `shipping_cents` del servidor se resta y se conserva «menos de»). «Sin envío»: no pregunta |
| Moneda ambigua | Preguntar | «Tengo 20 dólares», «máximo 100 usd», «tengo 80»: pide confirmar el monto en moneda colombiana y no ofrece nada |
| Sin producto o sin el texto original | No inventar | «Tengo 80 mil» pregunta qué producto busca. Con las cifras redactadas («un limpiador máximo 100.000» sin texto original) pide repetir el tope |
| La tienda manda | Precio o existencias cambian la respuesta | `live_catalog`: tras subir el aceite de 100 ml a $90.000 y agotar la espuma de 150 ml, la misma pregunta solo ofrece la de 120 ml |
| Repetir desde estado limpio y tras interrupción | Sin efectos duplicados ni datos personales | Cada escenario corre directo, invertido y repetido con la misma firma. Una interrupción al publicar la respuesta deshace el turno (ni mensaje ni sugerencia); reintentar el mismo evento responde una vez, repetirlo no escribe de nuevo y da lo mismo que un estado limpio. Existencias, cotizaciones y carritos intactos en todos los escenarios. Solo hay datos inventados de SIM08 |

La prueba tiene dientes: con «menos de» tratado como inclusivo, con agotados recomendables o con el combo sin cantidades, `VENTA04` falla (comprobado a mano y restaurado).

## Comandos y resultados

- `bash tools/chat-test.sh VENTA04` → pasa (14 escenarios, directo, invertido y repetido).
- `bash tools/chat-test.sh CAT06 CON02 VENTA01 VENTA02 VENTA03 VENTA07 MVP01 SIM08 F03 IA12 IA14` → pasan. CAT06 (cobertura de base pedida por la ficha) pasa antes y después.
- `bash tools/chat-test.sh` (todas) → 174 de 180. Fallan `APP01`–`APP05`: «lo compilado coincide con las fuentes», porque otros ejecutores tienen cambios sin compilar en `plugins/bsc-chat/app/src` (Inbox, Home, live); no tocan mi cambio. `CON02` falló una vez porque fija la línea `$sim = … new SimulatedAssistant() …` de `Module`; se corrigió dejando esa línea intacta y conectando el lector en la línea siguiente, y desde entonces pasa.
- `php -l` en `WithinBudget.php`, `SimulatedAssistant.php`, `Module.php` y `VENTA04.php` → sin errores.
- `node docs/chat-bsc/plan/tablero.cjs check` → validación correcta. `git diff --check` → sin errores.

## Para VENTA05, IA29 e IA30

`WithinBudget::parse( $mensaje_original )` y `select()` / `combo()` son la autoridad del tope. Un proveedor real no ve el monto (la privacidad lo redacta): quien conecte ese camino debe llamar a `WithinBudget` desde el servidor con el mensaje original y entregar al modelo solo las referencias que caben (`refs`, `picks`, `nearest`) y el estado (`impossible`, `need_shipping`, `ask_shipping`, `ask_expand`). El modelo nunca calcula si algo cabe. El costo del envío (`shipping_cents`) lo debe calcular el servidor con la política y el destino; hoy este camino no lo tiene y por eso pregunta la ciudad.

## Límites sin verificar

- El costo del envío no se calcula (no hay tarifa estructurada por destino): se avisa y se ofrece una asesora.
- La memoria del tope usa una opción transitoria de WordPress, no probada contra WordPress real (en la prueba, un almacén en memoria con el reloj del mundo). De un rango solo se guarda el límite superior. Un `get_transient` con caché de objetos podría tardar en reflejar un borrado.
- El campo de pruebas (`play_turn`) no conecta el lector del texto original: allí un tope con cifras redactadas pide repetirlo.
- Con un proveedor real (DeepSeek) este camino no está conectado; solo el redactor simulado (IA29/IA30).
- Solo se probaron COP, español de Colombia y la tienda ficticia de la semilla 42. No se probó contra el catálogo real de WooCommerce ni en el navegador.
- No se probó un mensaje de varias líneas en ráfaga con dos topes distintos (toma el primero con palabra de tope).


## Cuándo se olvida el tope (revisión 2)

`BudgetMemory::clear()` se llama desde `Module::forget_budget()` en cuatro puntos:

- `ChatStore::save()` avisa cuando el estado del hilo cambia a resuelto, en espera o con una persona. Cubre resolver el hilo y pasarlo a una asesora, sea por derivación del bot, salida a una asesora o toma manual. Un mensaje nuevo no cambia el estado y no borra el tope. Si el aviso falla, el cambio de estado se guarda igual.
- `Module::withdraw()` (BAJA01) lo borra antes de cualquier salida, incluso en el canal web.
- `Module::unlink_identity()` lo borra por cada hilo de la identidad al borrar los datos de la clienta (`PrivacyStore::erase`, que usan `Retention` y `Audit_erase`).

Pruebas en `VENTA04`: `forget_state` (historial real en la base desechable: derivar, tomar y resolver borran solo su hilo y un tope nuevo después se guarda), `forget_wiring` (el módulo cablea retirada, borrado de datos y aviso del historial) y `forget_two` (dos hilos no se cruzan, ni al guardar, reemplazar, olvidar ni vencer).

Límite: la retirada y el borrado de datos no se ejecutan en la prueba porque dependen de `Module` y de WordPress; se fijan por el texto del módulo. Se comprobó que la prueba falla si se quita el aviso de `ChatStore`.
## Reversión

Quitar la línea `$sim?->read_turn(...)` de `Module::process_turn` y el método `read_turn()`, o simplemente borrar el tema `budget` del bloque que lo precede en `SimulatedAssistant::topic()`: el flujo vuelve al comportamiento anterior (`lower` / `unknown`). `WithinBudget.php` y `VENTA04.php` se pueden eliminar sin efecto en el resto (nada más los importa). No hay claves de deduplicación, cotizaciones ni datos confirmados que migrar: recomendar no escribe. La refactorización de `gather()` está cubierta por VENTA03 (pasa).
