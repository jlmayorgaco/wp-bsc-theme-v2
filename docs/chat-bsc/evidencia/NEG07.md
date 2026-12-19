# NEG07 · Modo regalo

Ejecutor: sonnet-NEG07. Rama `MVP2`. Sin cambios de Git. Revisión estándar.

## Resumen

`GiftFinder::suggest( $budget_cents, $occasion, $ref_prefix )` propone hasta dos productos disponibles dentro del presupuesto, sin modelo y sin tocar la piel de la destinataria.

- **Entradas cerradas.**
  - Presupuesto: solo un `int` de 1 a `MAX_BUDGET_CENTS` (1.000.000.000 centavos, igual que `SaleState::MAX_BUDGET`). Texto, decimal, negativo, cero, booleano, `NAN` o tope superado devuelven `ask_budget` sin leer el catálogo.
  - Ocasión: `cumpleanos`, `amiga`, `mama`, `pareja` o `sin_especificar`. También valen «cumpleaños», «mamá» y «sin especificar». Cualquier otra cosa devuelve `ask_occasion` sin leer el catálogo. El catálogo recibe la clave cerrada, nunca el texto de la clienta. La frase del texto («para una amiga») la pone el servidor.
- **Elegibilidad.** La ficha debe seguir publicada y ser del producto. No puede traer ingredientes activos (retinoides, ácidos, vitamina C, benzoilo, peróxido, azelaico, hidroquinona) ni los avisos `patch_test`, `night_only` o `introduce_gradually`. Si faltan `ingredients` o `warning_codes`, no se ofrece, porque no se puede comprobar. Además la oferta se lee en ese momento, con stock, precio mayor que cero, producto igual al pedido y nombre seguro.
- **Selección.** Orden total por precio, producto, variación y nombre. Dentro del monto se toman los dos de mayor precio, que son los más cercanos al presupuesto (el límite es inclusivo). No se repite producto, variación exacta ni nombre. Con una sola opción lo dice (`one`). El resultado no depende del orden de los candidatos.
- **Sin opciones dentro del monto.** Lo dice y ofrece la más cercana por encima, la más barata (`closest`). Sin nada disponible pasa a una asesora (`handoff`, `no_candidate`).
- **Piel.** `suggest` no recibe perfil. No lee `skin_types` ni escribe «piel» en el código. Los textos no preguntan ni suponen nada de la destinataria.
- **Textos.** Precio y nombre salen por `[[price:REF]]` y `[[name:REF]]`. Sin cifras escritas, promesas de entrega ni descuentos.

Resultado: `{status, reason, handoff, text, budget_cents, occasion, options[]}`. Estados: `options`, `closest`, `ask_budget`, `ask_occasion` y `handoff`. Motivos: `within_budget`, `over_budget`, `invalid_budget`, `invalid_occasion`, `invalid`, `no_candidate` y `unavailable`. `options` trae los elementos con la forma de los resultados de herramienta (`GroundingGuard::check`).

## Archivos (todos nuevos)

| Archivo | Contenido |
|---|---|
| `plugins/bsc-chat/src/Application/Sales/GiftFinder.php` | Caso de uso (unas 415 líneas) con closures `candidates`, `facts` y `offers` y un `ReplyComposer`. |
| `plugins/bsc-chat/messages/es_CO/gift.md` | Fuente de textos con secciones `@@ options`, `one`, `closest`, `ask_budget`, `ask_occasion` y `none`. Sigue el patrón de `points.md`. |
| `plugins/bsc-chat/tests/integration/NEG07.php` | 14 escenarios en dos pasadas (directa e invertida). |

No hay diff de archivos existentes. Toda la entrega son archivos nuevos y no se tocó ningún archivo de otro ticket.

### Marcadores para el coordinador

- Plantilla `gift` en `MarkdownReplies::MARKERS` y en `tools/build-bsc-chat-copy.cjs`: `'gift' => array( 'occasion', 'options' )`.
- Unión de marcadores del archivo: `occasion`, `options`. `ask_budget`, `ask_occasion` y `none` no llevan marcadores. `GiftFinder` pasa siempre ambos valores (los vacíos como cadena vacía) y extrae la sección con `@@ nombre`, como `PointsTool`.
- Mientras `MARKERS` no traiga `gift`, la prueba usa la réplica `Neg07Mirror` y lo avisa por pantalla. Una vez registrada, usa `MarkdownReplies` real sin cambios.

## Comandos y resultados

```
bash tools/chat-test.sh NEG07            (sin GiftFinder.php, a propósito)  → Failed opening required ... GiftFinder.php; Pasaron 0 de 1
bash tools/chat-test.sh NEG07            → Pasaron 1 de 1 (14 escenarios en dos pasadas)
bash tools/chat-test.sh NEG07 F03        → Pasaron 2 de 2
bash tools/chat-test.sh                  → Pasaron 98 de 98
bash tools/chat-test.sh --php -l <2 PHP> → No syntax errors detected (ambos)
phpcs --standard=phpcs.xml.dist <2 PHP>  → sin errores ni avisos (tras phpcbf solo sobre GiftFinder.php)
phpstan analyse -c phpstan.neon GiftFinder.php → [OK] No errors
LF: 0 retornos de carro en los 3 archivos
```

La prueba se escribió primero y falló por la falta de la clase. Después se implementó. En el camino se encontraron tres puntos del guardia (abajo) que cambiaron la redacción, y los ajustes salieron de ese ensayo real.

## Criterios de aceptación

- **Un presupuesto y una ocasión devuelven dos opciones dentro del monto.** «camino normal»: con $80.000 salen $70.000 y $50.000, ambas disponibles y dentro del monto. También cubre el límite inclusivo, el prefijo de referencias y `GroundingGuard::check` sin violaciones. Un caso de una sola opción está en «una sola opción».
- **Sin opciones dentro del presupuesto lo dice y ofrece la más cercana.** «sin opciones dentro del monto»: con $20.000 dice «Con ese presupuesto no tengo…» y ofrece la de $30.000. También cubre el borde de un centavo y el caso en que todo está agotado (`handoff`, sin «más cercana»).
- **Camino adverso y repetición.** Cubierto por «presupuesto inválido» (18 entradas), «ocasión desconocida» (14 entradas hostiles más las 8 válidas), «sin stock, sin ficha y sin precio», «empates» (14 órdenes de candidatos), «variante», «nada de tratamiento ni de piel», «nombres inseguros», «lecturas que fallan», «texto sin promesas ni suposiciones de piel» y «repetición sin residuos ni dependencia del orden». Cada escenario parte de un mundo nuevo y la suite corre directa e invertida.

## Hallazgos de la integración con `GroundingGuard`

1. La palabra «regalo» cae en la regla `policy` del guardia (`regal\w*`, para impedir «te lo regalo»). Por eso las frases de ocasión y los textos no la usan: «para un cumpleaños», «para una amiga», «para mamá», «para tu pareja» y «para sorprender». Si el negocio quiere «regalo» en el texto, hay que decidir con IA14 si estas plantillas del servidor pasan por el guardia. Si pasan, hay que añadir una excepción.
2. Una frase que empieza con «Dentro de…» marca `product` (palabra inicial con mayúscula desconocida). Los textos empiezan con «Con…».
3. Pedir el presupuesto con «en pesos» marca `price`. El texto dice «la cifra que tienes en mente». Es un texto del servidor sin marcadores y la prueba lo comprueba contra el guardia.

## Lo que no se probó

- **No hay adaptadores reales.** `candidates`, `facts` y `offers` son dobles. La lista de candidatos de regalo por ocasión (curada por Growth o por una categoría) no existe aún. Ver dependencias.
- **No se ejecutó el turno completo** con `ComposeReply`, `ToolRegistry` ni el guardia sobre texto ya sustituido.
- **WordPress, WooCommerce y MySQL** no intervienen. La prueba no los usa.

## Riesgo y reversión

- **Riesgo bajo.** Código nuevo y no conectado. Nada lo invoca hasta que el coordinador lo monte.
- **Presupuesto en centavos.** El llamador convierte los pesos que dice la clienta (×100). Si pasara pesos, el monto quedaría 100 veces más bajo y casi siempre saldría «la más cercana». Está documentado en el docblock de `suggest`.
- **Filtro de tratamiento.** Es una lista de ingredientes y avisos, no un criterio clínico. Conviene que Growth cure la lista de candidatos y que ese filtro sea solo la segunda barrera. Excluye por precaución a los productos con datos incompletos.
- **Deuda.** `safe_label` repite el filtro de NEG01 y NEG02, con unas palabras más (garantía, cura, oferta, descuento, envío). Hay que unificarlo.
- **Reversión.** Borrar los tres archivos y esta evidencia. No hay migración, interruptor ni cambios en archivos compartidos.

## Dependencias y conexión (coordinador)

1. **Textos.** Registrar `gift` (`occasion`, `options`) en `MarkdownReplies::MARKERS` y en el compilador. Regenerar `generated/copy.php`.
2. **Candidatos.** Cablear `candidates( string $occasion ): array` con una lista de productos aptos para regalo. Debe ser una lista curada por Growth (por categoría o etiqueta) y no depender de la piel de nadie. Recibe solo la clave cerrada de `OCCASIONS`.
3. **`facts` y `offers`.** `ProductFacts::for_product` y `Catalog` (CAT03), como en NEG01 y NEG02.
4. **Turno.** Convertir el presupuesto a centavos antes de llamar, con el parser de presupuesto existente (`RoutineQuestion`/`SaleState`). Agregar `options` a los resultados del turno antes de que `ComposeReply` sustituya `[[name:]]` y `[[price:]]`.
5. **Enrutado.** Detectar la intención «regalo» y mapear la destinataria a la lista cerrada. Una frase fuera de la lista debe llegar como `null` o texto no listado, no como texto libre al modelo. Si la clienta pide el regalo para otra persona con piel sensible, no se usa ni se pregunta nada de ello.
6. **CRM03.** `GiftSelection` (enlaces de regalo compartibles) es independiente y no se usa aquí. Si se quiere ofrecer compartir las dos ideas, es una integración posterior. `GiftFinder` solo propone.

## Ronda 2 (revisión CORREGIR)

Los casos del ataque se llevaron a `NEG07.php` y se ajustaron las pruebas antes del código. Escenarios: 15 (se añadió «todas las secciones pasan por el GroundingGuard real»).

| # | Hallazgo | Cambio | Prueba |
|---|---|---|---|
| 1 | Productos sin ingredientes | `gift_facts` exige `complete === true`, `missing` como lista sin `ingredients` e `ingredients` no vacío. | «nada de tratamiento…»: `complete=false` o ausente, `missing` con `ingredients` o ausente, e ingredientes `[]` quedan fuera |
| 2 | `none` y el guardia | `none` ahora dice «Para esa ocasión prefiero que una asesora te ayude a elegir.», sin hablar de disponibilidad. | Cada sección (`options`, `one`, `closest`, `ask_budget`, `ask_occasion`, `none`) pasa por `GroundingGuard` real en las cinco ocasiones. Sigue la réplica `Neg07Mirror` hasta que `MARKERS` traiga `gift` |
| 3 | Presupuesto como `Money` | `suggest( mixed $budget, … )` solo acepta `Money` en COP de 1 a `MAX_BUDGET_CENTS`. Un entero, texto, otra moneda o cero autorizado piden el presupuesto. `Money` sirve: rechaza negativos y cero sin autorización. El llamador convierte con `new Money( pesos * 100, 'COP' )`. | Caso de contrato: 80000 como entero se rechaza, `new Money( 8000000, 'COP' )` da 8000000 centavos; `USD`, cero autorizado y sobre el tope se rechazan |
| 4 | Ocasión | Se recorta, se pasa a NFC y a minúsculas con `mb_strtolower` antes de compararla. Sin `intl` (como en este PHP) se componen a mano las vocales con tilde y la eñe. UTF-8 inválido se rechaza. | «MAMA», «CUMPLEAÑOS», «  Amiga », «mamá» y «cumpleaños» en forma descompuesta valen; `"mam\xE1"`, `"ma\0ma"` y `'sin  especificar'` no |
| 5 | Activos | Se añadieron `alpha/beta hydroxy`, `salicylate`, `tranexamic`, y `aha`/`bha` con límites de palabra. `azelaic` e `hydroquinon` ya estaban. | Todos excluidos. Sin falsos positivos con Lactobacillus Ferment, Lactose, Lecithin, Sodium Lactate, Betaine y Pahlia |

**Efecto sobre el catálogo.** Con el punto 1, mientras no se cargue el INCI en las fichas (ADM04), muchos productos quedan fuera de regalo, y el efecto puede ser grande. Por eso `candidates()` debe venir de una curación de Growth, y la dependencia 2 sigue vigente. Conviene medir cuántos candidatos sobreviven antes de abrir el modo regalo.

**Cambio de contrato para el llamador.** El primer parámetro de `suggest` es ahora `Money`, no un entero (dependencia 4: pasar `Money`).

### Comandos (ronda 2)

```
bash tools/chat-test.sh NEG07 F03        → Pasaron 2 de 2
bash tools/chat-test.sh --php -l <2 PHP> → sin errores de sintaxis
phpcs (tras phpcbf sobre GiftFinder)     → sin errores; phpstan GiftFinder.php → [OK] No errors
LF en los 3 archivos
```

## Integración del coordinador

**Revisión estándar**
- Ronda 1 dio CORREGIR:
  - Los productos sin INCI pasaban el filtro.
  - La sección `none` no pasaba el guardia.
  - El presupuesto llegaba como entero sin unidad.
  - La ocasión distinguía mayúsculas.
  - Faltaban algunos activos.
- Ronda 2 aplicó todos los puntos como se pidieron. No quedan hallazgos medios ni altos, así que el coordinador cierra sin otra ronda y lo registra aquí.

**Integración**
- Registré `gift` (`occasion`, `options`) en `MarkdownReplies::MARKERS` y en `build-bsc-chat-copy.cjs`.
- `NEG07 NEG06 NEG05 F03` pasa 4 de 4 con la plantilla registrada.

**Decisiones**
- Los textos no usan la palabra «regalo», porque `GroundingGuard` la lee como promesa de algo gratis. Si negocio la quiere, se ajusta IA14.
- Exigir el INCI completo puede reducir el catálogo de regalos. Depende de la curación de Growth en `candidates()`.

**Deuda**
- Unificar `safe_label` con los filtros de NEG01 y NEG02.
- Pendiente de conexión:
  - el adaptador `candidates(ocasión)`;
  - el llamador que construya `Money` en COP.
