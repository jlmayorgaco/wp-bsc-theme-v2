# NEG02 · Completar rutina y umbral de envío gratis

Ejecutor: sonnet-NEG02. Rama `MVP2`. Sin Git que cambie estado, sin red. No se marca aprobada: queda para revisión.

## Resumen

Dos casos de uso sin modelo, en `Application/Sales`, con lecturas inyectadas como funciones (F03).

**`FreeShippingGap`** (función pública para CX03):

- `missing_cents(): ?int` devuelve centavos enteros o `null`. `null` significa «no digas nada».
- `evaluate()` devuelve estado, motivo estable, `gap_cents`, `threshold_cents` y `subtotal_cents`.
- `reply()` devuelve el texto de la plantilla `free-shipping-gap` con `{{gap}}`.
- Helpers estáticos: `to_cents( int|float|string pesos )` y `format( int centavos )`.

Regla copiada del tema (`bsc_cart_qualifies_for_free_shipping`, `inc/woocommerce.php:1444`):

- El umbral es inclusivo.
- Se compara con el `line_total` de las líneas que se envían, después de descuentos y sin impuestos.
- Las líneas virtuales (talleres) no suman.
- Un cupón de envío gratis califica.

Se calla con:

- umbral ausente, o cero (envío gratis para todos);
- umbral ambiguo: la opción del tema y los mínimos de zona dan más de un valor distinto;
- cupón de envío gratis;
- subtotal ya alcanzado;
- sin líneas que se envíen;
- cualquier dato ilegible, desbordamiento o fallo de lectura.

El importe nunca se escribe a mano: `format()` usa aritmética entera. `to_cents()` redondea por dígitos, con medio centavo hacia arriba: `249999.995` da `25000000`.

**`CompleteRoutine::suggest( $cart_key, $lines, ?SkinProfile, ?int $budget_cents, $ref_prefix )`**:

1. El paso de cada línea sale de su ficha (ADM04). Una línea sin ficha o sin paso hace que se calle (`unknown_cart_line`).
2. Faltan los pasos de `protector solar, crema, limpiador, sérum` que ninguna línea cubre, por prioridad.
3. Candidatos por paso (función inyectada). Cada uno necesita:
   - ficha del paso que falta;
   - oferta pública de hoy del mismo producto, con stock y precio positivo;
   - precio dentro del presupuesto (inclusivo);
   - nombre seguro, con el mismo filtro que NEG01;
   - no estar ya en el carrito.
4. Compatibilidad con **cada** línea del carrito por `CheckCompatibility::check('order', …)` (IA20). Quedan fuera:
   - cualquier derivación (par sensible sin curar, ficha o nombre faltante, conflicto de perfil, nombre hostil);
   - un par curado `avoid`.

   `separate` (crema solo de noche frente a protector de día) **no** excluye: son momentos distintos de la misma rutina.
5. Se escoge el más barato, y a igualdad el de menor id. Si ningún candidato de un paso sirve, se pasa al siguiente paso que falta.
6. Una sugerencia por carrito:
   - Antes de devolverla se guarda la marca `offered`. Si la marca no se puede leer o guardar, no se sugiere.
   - `decline( $cart_key )` guarda `declined`. Con cualquiera de las dos marcas no se vuelve a sugerir en ese carrito, aunque cambie su contenido.
7. El texto cita `[[name:p1]]` y `[[price:p1]]`; el elemento va en `options` con la forma de herramienta (pasa `GroundingGuard::check`). El paso viene de una lista cerrada, no de la clienta.

La sugerencia es una oferta: «Es solo una idea: si prefieres dejarlo así, está bien». La prueba rechaza «última», «oportunidad», «aprovecha», «ya», `!` y similares.

## Archivos (todos nuevos, LF, sin diff de archivos existentes)

| Archivo | Líneas |
|---|---|
| `plugins/bsc-chat/src/Application/Sales/FreeShippingGap.php` | 250 |
| `plugins/bsc-chat/src/Application/Sales/CompleteRoutine.php` | 372 |
| `plugins/bsc-chat/messages/es_CO/free-shipping-gap.md` | 1 |
| `plugins/bsc-chat/tests/integration/NEG02.php` | 744 |

No toqué `Module.php`, `generated/copy.php`, el tablero, `backlog.json`, `estado.json` ni archivos de otras fichas. La prueba está en `tests/integration/` como pide la ficha, pero no usa la base: todo llega por funciones, así que no hay residuos ni dependencia del orden.

## Comandos y resultados

```
bash tools/chat-test.sh NEG02                      (antes de implementar) → Class FreeShippingGap not found. Pasaron 0 de 1.
bash tools/chat-test.sh NEG02 NEG01 IA20 F03 IA14  → Pasaron 5 de 5.
bash tools/chat-test.sh                            → Pasaron 88 de 89. Falla CX03 (trabajo en curso ajeno, tests/unit/CX03.php); ADM18 pasó en esa ejecución.
bash tools/chat-test.sh --php -l <3 PHP>           → sin errores de sintaxis
phpcs --standard=phpcs.xml.dist (2 fuentes)        → sin errores (tras phpcbf de alineación)
phpstan analyse -c phpstan.neon (2 fuentes, 1G)    → sin errores
LF: grep -c $'\r' en los 4 archivos                → 0
```

Mutaciones temporales (revertidas, `cmp` idéntico):

| Mutación | Falla |
|---|---|
| quitar la comprobación de stock | «protector agotado: sugiere el sérum» |
| ignorar `declined` | «tras el no, gracias no vuelve a sugerir» |
| ignorar el cupón | «con cupón no dice nada» |
| permitir varios umbrales | «zonas con montos distintos: callar» |
| ignorar el par `avoid` | «un par avoid con la crema excluye ese protector» |

## Casos de la prueba (14 escenarios, dos pasadas, la segunda invertida)

| Caso pedido | Dónde |
|---|---|
| Rutina incompleta | «rutina: incompleta sugiere el protector más barato» (elemento, marcadores, guardia, sin monto a mano) |
| Todo en stock | «todo en stock y rutina completa»: rutina completa no sugiere ni deja marca |
| Un paso agotado | «paso agotado pasa al siguiente paso» |
| Par no compatible | «par no compatible o sin dato» (`avoid`, par contra cada línea, `combine`) |
| Familia sensible sin par curado | «familia sensible sin par curado» (retinol en el carrito, ácido o vitamina C en el candidato; con par curado sí) |
| Carrito sobre el umbral | «sobre o justo en el umbral» (justo, +1, muy por encima; un centavo antes sí falta) |
| Umbral ausente | «umbral ausente o cero» (null, 0, negativo, texto, decimal, booleano) |
| Varias zonas | «varias zonas» (montos distintos, uno que no coincide, todos iguales, un solo monto de zona, zona ilegible) |
| Cupón de envío gratis | «cupón de envío gratis» (más valores dudosos) |
| Impuestos o descuentos | «impuestos, descuentos y líneas virtuales» (los campos extra no cambian nada; la línea virtual no suma) |
| Redondeo en centavos | «redondeo en centavos» (`to_cents` con 12 válidos y 15 inválidos, `format`) |
| Nombres maliciosos | «nombres maliciosos» (12 nombres hostiles, todos hostiles, línea del carrito hostil, ingredientes hostiles) |

Además: rechazo y marca por carrito, fallos de lectura y escritura, clave de carrito y prefijo inválidos, plantilla rota, desbordamiento y capas (sin Infrastructure ni WordPress en el código).

## Criterios de la ficha

- **Carrito sin protector sugiere uno dentro del presupuesto.** Escenarios «incompleta» y «presupuesto»: el más barato que cabe; con tope menor que todos, se calla.
- **Tras rechazar no se repite.** «una sugerencia por carrito y rechazo»: `decline`, y también tras `offered`. Otro carrito sí recibe la sugerencia.
- **Camino normal y adverso, sin residuos ni orden.** Mundo nuevo por escenario, sin base ni red, dos pasadas.

## Pendiente para el coordinador

1. `tools/build-bsc-chat-copy.cjs`, en `sources`: `'messages/es_CO/free-shipping-gap.md': ['gap'],`
2. `MarkdownReplies::MARKERS`: `'free-shipping-gap' => array( 'gap' ),`
3. Regenerar `generated/copy.php`. Hasta entonces la prueba usa la réplica `Neg02Mirror` y lo avisa. Con el cableado correcto usa `MarkdownReplies` real sin cambiar la prueba.
4. El texto de la sugerencia de rutina vive como cadena en `CompleteRoutine`, con marcadores `[[name:]]` y `[[price:]]` (precedente: `RESTOCK` de IA20). La ficha solo me da un `.md`. Para llevarlo a fuente hace falta ampliar los archivos propios con `complete-routine.md` y las variables `step` y `options`.
5. `{{gap}}` no es un marcador de `GroundingGuard`: este solo conoce productos y conocimiento. El monto lo formatea el servidor y la plantilla se compone sin modelo, igual que `routine-proposal`. Si el texto pasara por el guardia, un `$` sin marcador se rechazaría; hay que componerlo después del guardia o añadir un tipo de marcador de importe (decisión de IA14).

## Plan de conexión (nada de esto toca archivos ajenos)

**Umbral y zonas.** Una clase de Infrastructure (p. ej. `Infrastructure/Store/WooShippingRules`) arma las reglas del servidor:

```php
'threshold_cents'       => FreeShippingGap::to_cents( get_option( 'bsc_free_shipping_threshold', 300000 ) ),
'zone_thresholds_cents' => /* min_amount de cada método free_shipping activo en las zonas de WC_Shipping_Zones */,
'free_shipping_coupon'  => bsc_cart_has_free_shipping_coupon(),
```

Decisión para el coordinador: la opción `bsc_free_shipping_threshold` solo existe si alguien la guardó, pero el checkout aplica por defecto 300000 (`inc/shipping-rates.php:14`, `inc/woocommerce.php:1450`). Si se lee con ese mismo valor por defecto, el chat coincide con la barra del checkout. Si se lee sin valor por defecto (`false` pasa a `null`), el chat calla hasta que se configure. Recomiendo lo primero, y que el default viva en una sola constante del tema. No inventé ninguna cifra en estos archivos.

**Subtotal.**

```php
foreach ( WC()->cart->get_cart() as $item ) {
	$lines[] = array(
		'net_cents' => FreeShippingGap::to_cents( (float) $item['line_total'] ),
		'ships'     => $item['data']->needs_shipping(),
	);
}
```

Esto es lo mismo que `bsc_cart_free_shipping_subtotal()`: neto de descuentos, sin impuestos, solo líneas que se envían. Un `to_cents` nulo debe tratarse como línea inválida, y entonces se calla. WooCommerce solo entra por estas funciones inyectadas (o por `StoreCart` para las líneas de rutina). Como el carrito de WEB03 vive en la cookie de la tienda, el cableado va en el mismo adaptador `WooSessionCart` o en uno hermano.

**Rutina.**

- `lines`: `StoreCart::lines()`.
- `facts`: `ProductFacts::for_product`.
- `offers`: `Catalog::find`. Un producto variable sin variación devuelve null o lanza, y se omite.
- `candidates`: consulta de catálogo por paso, ordenada por Growth.
- `CheckCompatibility`: las lecturas de IA20 (`facts`, `pairs`, `names`).
- `cart_key`: hash del `session_key()`, nunca la clave en claro.
- `state` y `remember`: almacén por hilo o por sesión web con TTL (p. ej. 30 días), vía `ThreadMemory`/`VisitorSession`.
- `decline()`: el despachador llama aquí cuando la intención es `decline-offer` justo después de una sugerencia.

**CX03.** Llamar `FreeShippingGap::missing_cents()`: `null` no muestra nada; un entero positivo es lo que falta, en centavos. El texto del widget debe formatear con `FreeShippingGap::format( $cents )`, o con una plantilla propia (`nudge-free-shipping.md`) y el mismo `format`. Nunca debe escribir una cifra a mano.

## Riesgo y reversión

- **Riesgo bajo.** Archivos nuevos e inertes hasta que `Module` los cablee. Si el umbral es ambiguo, la regla del tema cambia o el cálculo falla, el efecto es no decir nada.
- **Riesgo de datos.** Una línea del carrito sin ficha de rutina silencia toda sugerencia. Es una decisión consciente: se calla en vez de adivinar. Si hay muchos accesorios sin paso, habrá que decidir si se ignoran.
- **Riesgo de copia.** `safe_label` duplica el de `SuggestSubstitute` (privado). Conviene extraerlo a un solo lugar en una ficha de integración.
- **Reversión.** Borrar los cuatro archivos. No hay migraciones, ni datos, ni cambios en archivos compartidos.

## No se pudo probar

- WooCommerce real: zonas de envío, `line_total`, cupones y `needs_shipping()`. La prueba cubre solo el contrato de las funciones inyectadas. El cableado queda sin probar hasta que exista.
- El almacén real de marcas por carrito, con TTL y concurrencia. Dos peticiones simultáneas del mismo carrito podrían sugerir las dos antes de que la primera guarde la marca. El almacén real debería guardarla con una operación atómica «solo si no existe». Aquí `remember` es una función simple.
- Un revisor debe repetir la ejecución en limpio. No ejecuté `php -l` sobre el `.md`, que no es PHP.

## Ronda 2

Revisión: CORREGIR (menor). Primero se reescribieron las pruebas y fallaron (`faltan 55000 pesos`, porque las líneas ya no llevan `net_cents`). Después se hizo el cambio mínimo. **Esta sección sustituye lo que contradiga a las anteriores** (zonas, `net_cents`, texto de la rutina en el código y el cableado del umbral).

| # | Hallazgo | Cambio |
|---|---|---|
| 1 (media) | Umbral | `threshold_cents` es `null` **solo** si no se pudo leer la opción (motivo `no_threshold`). Está documentado en `FreeShippingGap`. La regla de zonas se eliminó: `zone_thresholds_cents` ya no existe, una clave de zona se ignora y no silencia (motivo `ambiguous` retirado). Escenario nuevo «umbral por defecto del tema»: sin opción guardada, el cableado simulado (`get_option` con 300000 por defecto) hace que el chat avise con `$55.000` frente a un subtotal de 245000. Una opción guardada como texto o decimal también avisa. |
| 2 (baja) | Centavos | Las líneas llevan `net` en pesos, en su unidad original (`line_total`). Se suman en pesos como el tema y se redondea **una sola vez**. Faltante menor de `MIN_GAP_CENTS = 100` no avisa (motivo `negligible`). Casos A y B del revisor: no avisan. Prueba de un solo redondeo: `3 × 33.335` da 10001 y no 10002. |
| 3 (baja) | Plantilla | El texto de la rutina sale de `messages/es_CO/complete-routine.md` con `{{step}}` y `{{product}}`. `product` se llena con `[[name:p1]] por [[price:p1]]`. `CompleteRoutine` recibe un `ReplyComposer` como último parámetro. Si la plantilla falla no se sugiere ni se deja marca. |
| 4 (baja) | Tope de 12 | Se leen hasta 100 candidatos. Se filtran por ficha, stock, presupuesto y nombre. Se ordenan por precio. Solo después se comprueba la compatibilidad (hasta 30). Con 13 candidatos: el decimotercero con stock se sugiere, el más barato gana aunque sea el último de la lista, y tras doce incompatibles se llega al compatible. |
| 5 (baja) | Filtro de nombres | `safe_label` sigue idéntico al de NEG01. La deuda está anotada en el docblock: unificarlo en un solo lugar y endurecerlo contra tono comercial («el mejor», «garantiza», «100 % original») y afirmaciones de salud («cura»). Ver el aviso de abajo. |
| 6 (info) | Par `alternate` | La sugerencia suma la indicación curada con la plantilla `compatibility` de IA20 (cita la línea del carrito como `[[name:p2]]`; `options` trae también ese elemento). Una crema solo de noche frente al protector suma `compatibility-separate`. Si el candidato tiene dos pares alternados, o la línea del carrito no se puede citar (sin oferta o nombre inseguro), se descarta ese candidato. El texto final va siempre por plantilla, nunca dentro de un turno redactado. |

### Aviso sobre el guardia

Las indicaciones curadas de IA20 empiezan con mayúscula («Usar en momentos distintos…»). `GroundingGuard` las lee como nombres propios y da la violación `product`. Por eso las pruebas pasan por el guardia solo el primer párrafo, el de `complete-routine` con marcadores. Las notas son texto de plantilla y no pasan por el guardia. Si el coordinador compone todo el texto antes del guardia, eso fallará. Debe componerlo después de él, o IA14 debe aceptar texto de plantilla.

### Marcadores para el coordinador

| Plantilla | Registrar en `tools/build-bsc-chat-copy.cjs` y en `MarkdownReplies::MARKERS` |
|---|---|
| `messages/es_CO/free-shipping-gap.md` | `['gap']` |
| `messages/es_CO/complete-routine.md` | `['step', 'product']` |

`compatibility` y `compatibility-separate` ya están registradas por IA20. Mientras falten los dos registros nuevos, la prueba usa la réplica `Neg02Mirror` y lo avisa.

### Plan de conexión (actualizado)

- **Umbral.** `threshold_cents = FreeShippingGap::to_cents( get_option( 'bsc_free_shipping_threshold', 300000 ) )`, o leer `threshold` de `bsc_get_free_shipping_progress_payload()` (`inc/checkout-review-summary-helpers.php:82`). `null` solo si no se pudo leer o convertir. No se lee ninguna zona.
- **Líneas.** `array( 'net' => $item['line_total'], 'ships' => $item['data']->needs_shipping() )`. Se pasa el valor original (float), sin convertir a centavos. `FreeShippingGap` suma y redondea.
- **Cupón.** `free_shipping_coupon => bsc_cart_has_free_shipping_coupon()`.
- **Rutina.** Como antes, más el compositor real (`MarkdownReplies::bundled()`). El llamador compone el texto final después de `GroundingGuard`, o lo trata como texto de plantilla, según el aviso anterior.

### Comandos y resultados

```
bash tools/chat-test.sh NEG02                      (con la prueba reescrita, antes del cambio) → faltan 55000 pesos. Pasaron 0 de 1.
bash tools/chat-test.sh NEG02 NEG01 IA20 F03 IA14  → Pasaron 5 de 5.
bash tools/chat-test.sh                            → Pasaron 89 de 89.
bash tools/chat-test.sh --php -l <3 PHP>           → sin errores de sintaxis
phpcs --standard=phpcs.xml.dist (2 fuentes)        → sin errores (tras phpcbf)
phpstan analyse -c phpstan.neon (2 fuentes, 1G)    → sin errores
LF: grep -c $'\r' en los 5 archivos                → 0
```

Mutaciones temporales (revertidas, `cmp` idéntico):

| Mutación | Falla |
|---|---|
| `MIN_GAP_CENTS = 1` | «faltante menor de un peso: callar» |
| tope de 12 comprobaciones | «tras doce incompatibles se sugiere el compatible» |
| sin indicación `alternate` | «añade la indicación curada» |
| redondeo por línea | «un solo redondeo: 10002» |

Líneas finales: `FreeShippingGap` 235, `CompleteRoutine` 451, `NEG02.php` 871, `free-shipping-gap.md` 1, `complete-routine.md` 1.

## Integración del coordinador

**Revisión estándar**
- **Ronda 1: CORREGIR (menor).** Hallazgos:
  - el umbral ausente callaba;
  - los centavos se redondeaban por línea;
  - el texto de la rutina estaba dentro de la clase;
  - el tope de 12 se aplicaba antes de ordenar;
  - el filtro de nombres era compartido;
  - faltaba la indicación del par `alternate`.
- **Ronda 2:** se aplicaron todos los puntos tal como se pidieron. Como no quedaban hallazgos de gravedad media o alta, el coordinador cierra sin otra ronda de revisión y lo registra aquí.

**Decisiones**
- El chat usa el mismo umbral que el checkout: `get_option('bsc_free_shipping_threshold', 300000)` o `bsc_get_free_shipping_progress_payload()`.
- Las zonas no cuentan.
- Si faltan menos de 100 centavos, no se avisa.

**Ampliación:** `messages/es_CO/complete-routine.md`.

**Textos registrados:** `free-shipping-gap` (`gap`) y `complete-routine` (`step`, `product`).

**Deuda**
- Unificar el filtro de nombres con NEG01 y endurecerlo frente al tono comercial y de salud.
- `GroundingGuard` marca como `product` las indicaciones curadas de IA20. El texto se compone después del guardia (IA25).
- Necesita un almacén atómico para la marca de «ya ofrecido» o «no, gracias» por carrito.
