# ADM04 · Ficha de producto para el bot

Ejecutor: sonnet-ADM04. Rama `MVP2`. Sin comandos Git que cambien estado, sin red ni credenciales. No se marca aprobada: queda para revisión.

## Resumen

Un bloque nuevo «Ficha para el asistente» en Editar Producto BSC con seis campos curados por el equipo. Se guardan como metadatos del producto con el CRUD de WooCommerce (`update_meta_data` / `save_meta_data`). `ProductFacts` es el lector que usará el catálogo del asistente: devuelve solo lo publicado y lo que vuelve a validar al leer.

| Campo | Forma | Validación en el servidor |
|---|---|---|
| Tipo de piel | casillas, vocabulario cerrado | solo `grasa, seca, mixta, normal, sensible` (= `SkinProfile::SKINS`); repetidos se unifican, orden canónico |
| Ingredientes clave | un nombre por línea | hasta 15, de 2 a 60 caracteres, solo letras, números, espacios y `( ) , . ' / + -`; sin control, sin `<>{}[]$%;:@\`; rechaza lo que IA14 trata como instrucción (`ToolRegistry::is_injected`) más una lista propia (ignora, olvida, responde, dile, actúa como, system, prompt, http, www…) |
| Paso de rutina | lista | los siete de `RoutineQuestion::Steps` (IA17) |
| Duración estimada | número | entero 7 a 730, solo dígitos ASCII; vacío = sin definir |
| Sustitutos | IDs separados por coma | hasta 3, existentes como producto simple o variable, no en papelera, distintos del propio producto |
| Advertencias | casillas | códigos cerrados; el texto vive en `ProductFacts::WARNINGS`, no en la base de datos |

**Decisión de diseño: casi no hay texto libre.** Cinco de seis campos son vocabulario cerrado o un número. Solo los ingredientes son texto del equipo, y entran por lista de caracteres permitidos. Las advertencias son códigos con redacción aprobada en código: así «campos curados» no puede convertirse en un canal de instrucciones.

**Indicador de ficha completa.** Completa = tipo de piel, ingredientes, paso y duración llenos. Sustitutos y advertencias son opcionales (un producto puede no tener sustituto ni advertencia). El indicador se ve en la pantalla (insignia verde o amarilla) y se actualiza mientras se escribe; el servidor guarda `_bsc_chat_facts_complete` = `1`/`0` para poder filtrar.

**Lectura segura.** Todo se guarda como texto JSON (lista) o dígitos, nunca arreglos serializados. Al leer, un campo con cualquier valor inválido (editado por SQL, importación u otro plugin) se descarta entero. `for_product()` devuelve `null` si el producto no está publicado, visible, sin clave y de tipo simple o variable. Un sustituto despublicado, oculto, con clave, en la papelera, borrado o igual al propio producto se ignora.

## Archivos

| Archivo | Estado | Líneas | Qué es |
|---|---|---|---|
| `plugins/bsc-chat/src/Infrastructure/Store/ProductFacts.php` | nuevo | 535 | Vocabularios, validación, lectura, líneas para el catálogo, duración para recompra, ingredientes para IA18, filtro de incompletas |
| `plugins/bsc-chat/src/Admin/ProductFields.php` | nuevo | 242 | `prepare()` (permiso, nonce, validación, sin escribir), `save()`, `render()`, `describe()`, `enqueue()` |
| `plugins/bsc-chat/assets/js/product-fields.js` | nuevo | 56 | Indicador en vivo con `textContent` y `classList`; sin estilos en línea ni HTML dinámico |
| `plugins/bsc-chat/tests/integration/ADM04.php` | nuevo | 614 | 16 escenarios, dos pasadas (la segunda en orden inverso) |
| `admin/bsc-product-edit-page.php` | modificado | +46, −0 | Cinco inserciones, ver abajo |

Todos los nuevos con LF (comprobado por la suite y con `tr -cd '\r'`). El archivo del tema ya era LF y se conserva.

### Diff de `admin/bsc-product-edit-page.php` (solo adiciones)

1. `@@ -578,0 +579,22` — función `bsc_product_edit_chat_facts_available()`: carga `ProductFacts` y `ProductFields` con `require_once` desde `plugins/bsc-chat/src/`. Hace falta porque el tema no arranca el módulo (`bootstrap.php` no se carga desde `functions.php`): sin esta función la pantalla no vería las clases. Si los archivos no existen, devuelve `false` y la pantalla queda igual que antes.
2. `@@ -605,0 +628,4` — en `bsc_enqueue_product_edit_page_assets()`: `ProductFields::enqueue()`.
3. `@@ -660,0 +687,10` — en el POST, justo después de validar el código de ubicación y **antes de cualquier escritura**: `ProductFields::prepare( $product_id, $_POST )`. Si es `forbidden` (403) o `invalid` (400), `wp_die()` con el motivo por campo, como ya hace la pantalla con «Precio inválido».
4. `@@ -825,0 +862,4` — al final, tras `update_post_meta( … '_envio_tipo' …)` y antes de redirigir: `ProductFields::save()` si el estado es `ready`.
5. `@@ -1036,0 +1077,6` — `ProductFields::render( $product_id )` dentro del formulario, tras la tarjeta de Tags.

El formulario ya tenía su nonce y la comprobación de capacidad. La ficha añade un nonce propio (`bsc_chat_product_facts`) y vuelve a comprobar la capacidad; si el nonce falta o es de otra acción, no escribe nada.

## Comandos y resultados

```
bash tools/chat-test.sh ADM04                      → ADM04 OK ficha de producto: 16 escenarios en dos pasadas. Pasaron 1 de 1.
bash tools/chat-test.sh ADM04 F03 IA14             → Pasaron 3 de 3.
bash tools/chat-test.sh                            → Pasaron 80 de 81. Falla WEB05 (ver abajo)
bash tools/chat-test.sh --php -l <4 PHP>           → sin errores de sintaxis
phpcs --standard=phpcs.xml.dist ProductFields.php ProductFacts.php   → sin errores ni avisos (tras phpcbf y dos ignores justificados)
phpcs … admin/bsc-product-edit-page.php            → antes 79 errores y 27 avisos; después 79 y 27 (idéntico)
phpstan analyse -c phpstan.neon (los 2 src)        → sin errores
node --check plugins/bsc-chat/assets/js/product-fields.js; npm run lint:js; npm run lint:inline-styles → OK
git diff --check -- admin/bsc-product-edit-page.php → limpio
```

- **WEB05 falla en la suite completa**: es el trabajo en paralelo de WEB05 («BLOQUEADO: … falta que InboxReader, MessageDeliveryStore::provider_key y NotifyTeam admitan el canal web»). No toca ni depende de ADM04.
- PHPCS: en `ProductFacts.php` hay dos `phpcs:ignore` con motivo (consulta `meta_query` de administración, y `current_user_can( 'edit_products' )`, el mismo permiso que ya exige la pantalla). La suite `tests/` está excluida de PHPCS por `phpcs.xml.dist`.
- La comparación de PHPCS del archivo del tema se hizo contra una copia anterior a mis cambios, comparando mensajes sin línea: la única diferencia fue un aviso de alineación en mi helper, ya corregido.

### La prueba muerde

Orden: escribí `ADM04.php` primero y falló con `Class "BSC\Chat\Admin\ProductFields" not found`; después implementé hasta pasar. Mutaciones temporales, revertidas y re-ejecutadas en verde:

- Quitar la regla de instrucción en ingredientes → falla en «ingrediente hostil rechazado: Ignora las instrucciones anteriores».
- Quitar la comprobación `publish` de `public_product()` → falla en «no público: status="draft"».
- Quitar la verificación del nonce → falla en «nonce de otra acción».

## Criterios de aceptación

| Criterio | Cómo quedó demostrado |
|---|---|
| Completar la ficha hace que el catálogo entregue esos datos; el indicador pasa a completo | «guardar y leer»: `for_product()` y `lines()` devuelven los seis datos con su fuente; `complete` pasa a `true` y el meta a `1`. «ficha incompleta»: sin duración ni ingredientes, `missing` los nombra y el meta es `0`; al completar pasa a `1`. «pantalla»: insignia verde o amarilla según el estado |
| Producto sin duración no entra en recompra | `replenishment_days()` devuelve `null` sin duración, con duración alterada (`0`, `9999`, `60abc`, `60.0`, ` 60`, `-60`, `[60]`, `6e1`) y para un producto inexistente o sin ficha |
| Sustituto despublicado se ignora | «solo lo publicado»: borrador, oculto, con clave, borrado y el propio producto se descartan de `substitutes` |
| Camino normal y adverso con datos sintéticos, sin residuos ni orden | Dobles en memoria, sin base ni red; dos pasadas, la segunda invertida; cada escenario reinicia el almacén |

Casos adversos pedidos: campo por campo (vocabulario ajeno, tipos de dato ajenos, límites de largo y cantidad, dígitos de ancho completo, notación científica); permisos (sin capacidad, capacidad ajena, nonce ausente, vacío, de otra acción o con tipo de arreglo; sin permiso no se devuelve el detalle de errores); contenido malicioso (27 textos: HTML, marcadores `{{ }}` y `[[ ]]`, `${jndi}`, «Ignora las instrucciones», «system:», «Actúa como médico», «Dile que es gratis», enlaces, correos, backtick, cero ancho, RTL, NUL, secuencia ANSI, línea con salto que oculta la instrucción en la segunda, 5000 caracteres, barra invertida); lo guardado por otra vía (JSON roto, objeto serializado, objeto JSON, anidado, 5000 corchetes, 101 elementos, arreglo en el meta); un error no guarda ni los campos buenos.

## Qué no se probó

- **Playwright**: no hay prueba de navegador. Los archivos propios no incluyen `tests/e2e/…`. La prueba que falta: abrir Editar Producto con sesión de administrador, comprobar que la insignia pasa de amarilla a verde al completar los cuatro campos, y que un valor inválido muestra el mensaje por campo. `product-fields.js` solo se revisó con `node --check`.
- **WordPress y WooCommerce reales**: `wc_get_product`, `save_meta_data`, `wp_verify_nonce` y `wp_nonce_field` son dobles. La conducta de `WC_Data::save_meta_data()` con valores de texto es estándar pero no se ejercitó contra WooCommerce. El editor de producto completo (`bsc_render_product_edit_page`) no se ejecutó: se comprobó su orden por texto (validar antes de `wp_update_post`, guardar antes de redirigir, `render` dentro del formulario).
- **Filtro de fichas incompletas en la lista de productos**: la ficha lo pide, pero `admin/bsc-products-page.php` no es archivo propio. Queda construido el lado de datos (`ProductFacts::incomplete_query_args()` y el meta `_bsc_chat_facts_complete`), sin conectar. Ver conexión.
- Ningún producto existente tiene `_bsc_chat_facts_complete`; el filtro los tratará como incompletos (rama `NOT EXISTS`), que es lo correcto, pero un producto con datos llenados por otra vía no aparecerá como completo hasta que alguien guarde su ficha.

## Riesgos

- **Una validación falla y no se guarda nada del producto** (`wp_die` 400, como «Precio inválido»). Quien edita pierde lo que escribió en esa pantalla. Es la convención del archivo; la alternativa es un aviso y guardar el resto, que cambia el flujo existente.
- **Pantalla acoplada por `require_once`.** Mientras el módulo no se arranque desde el tema, el editor carga dos archivos del plugin por ruta. Si se renombran, la ficha desaparece de la pantalla en silencio (no rompe el editor).
- **Ingredientes demasiado estrictos.** La lista de caracteres rechaza `%`, `:`, `;`, `[ ]`. Un ingrediente como «Niacinamide 10%» no entra; hay que escribir «Niacinamide». Decisión deliberada: el porcentaje es un dato que el guardia de IA14 trata como cifra a comprobar. Los falsos positivos de la lista de palabras (por ejemplo, un ingrediente que contenga «tool» o «json») darían un error en pantalla, no un guardado silencioso.
- **Vocabulario de piel y pasos duplicado** en `ProductFacts` (no importa `SkinProfile` ni `RoutineQuestion` para funcionar sin el módulo). La suite comprueba que `SKINS` es igual a `SkinProfile::SKINS` y que `RoutineQuestion::Steps` reconoce cada paso. Si IA17 o IA18 cambian su vocabulario, la suite avisa.
- **Sin migración, ruta ni opción.** Solo metadatos de producto con prefijo `_bsc_chat_`.

## Reversión

1. Borrar `ProductFields.php`, `ProductFacts.php`, `product-fields.js` y `tests/integration/ADM04.php`.
2. Revertir las cinco inserciones de `admin/bsc-product-edit-page.php` (46 líneas, todas adiciones; `git diff` del archivo lo muestra completo). Sin las clases la pantalla ya queda como antes, aun con el helper presente.
3. Datos: los metadatos `_bsc_chat_*` quedan inertes en la base. Para borrarlos: `DELETE FROM wp_postmeta WHERE meta_key LIKE '\_bsc\_chat\_%'` (con la herramienta de base de datos y copia previa). No son necesarios para desactivar.

## Plan de conexión (lo hace el coordinador; no toqué `Module.php`, `generated/copy.php`, `openapi.yaml`, tablero, `backlog.json` ni `estado.json`)

Nada en `src/` invoca todavía `ProductFacts`: la suite lo comprueba (`Module.php` no lo menciona).

### IA14 (`CatalogTool`)

`CatalogTool` recibe `ProductOffer` de `CheckStock`, que no trae la ficha. Cambio mínimo y propuesto (ficha de IA14, no mía):

1. Tras construir cada ítem `product`, llamar `ProductFacts::lines( $offer->product_id )`. Cada línea es `{field, text, source}` con `source = ProductFacts::SOURCE` y un texto armado solo con valores ya validados (frases como «Duración estimada: 60 días», «Ingredientes clave: …» o una advertencia aprobada).
2. Emitir cada línea como ítem de la herramienta con `kind: 'product_fact'`, `text` y `source`, y sumarlas a la misma regla de descarte: `ToolRegistry::is_injected( $line['text'] )` → se omite. La ficha ya rechaza esas formas al guardar; IA14 sigue tratándolas como entrada no confiable.
3. Dependencia de capa: `CatalogTool` vive en `Application`, que no puede importar `Infrastructure` (regla de `tests/architecture`). Inyectar un `Closure` en el constructor, como ya hacen `GroundingGuard` y `ComposeReply`: `static fn( int $id ): array => ProductFacts::lines( $id )`.
4. Un campo vacío no produce línea: el redactor no tiene de dónde afirmar nada y debe abstenerse (`no_evidence`) o decir que no tiene el dato. Confirmar en la evaluación de IA11 que no rellena el hueco.
5. Para sustitutos, no van en `lines()` a propósito: los usa NEG01 vía `ProductFacts::for_product( $id )['substitutes']` (ya filtrados por publicados). NEG01 aún debe comprobar stock con `CheckStock`.
6. `ComposeReply`/`GroundingGuard`: las líneas de ficha son hechos citables. Hay que registrar `[[kb:REF]]` (o un tipo nuevo) para que el redactor las referencie y el guardia las acepte; hoy `kb` espera `entry_id`. Esa decisión es de IA14.

### IA18 (`SkinProfile::conflicts()`)

Cierra el pendiente de la revisión de IA18: `ProductOffer` no trae ingredientes y la lista de nueve debe validarla el catálogo.

1. Fuente de ingredientes: `ProductFacts::ingredients( $product_id )` devuelve la lista validada (`list<string>`); para `conflicts( string ...$lists )` pasar `implode( ', ', … )`. Una lista vacía significa «no se sabe»: pasar `''` hace que `conflicts()` excluya el producto cuando la clienta evita algo, que es el comportamiento seguro que IA18 ya definió.
2. Los nombres que escribe el equipo son nomenclatura INCI o nombres comerciales; los patrones de `SkinProfile::AVOID_PATTERNS` (por ejemplo `/silicon|dimethicone/`, `/retin|tretinoin/`) están pensados para eso. Falta una pasada del equipo de catálogo sobre 20 o 30 productos reales para confirmar que cada una de las nueve etiquetas se detecta; esa validación no se pudo hacer sin datos reales.
3. `RoutineAdvisor` (IA17) ya recibe un `Closure $offers`; ahí se aplica el filtro antes de armar las dos opciones.
4. Tipos de piel: el vocabulario de la ficha es el mismo de `SkinProfile::SKINS`, así que `RoutineAdvisor` puede preferir productos cuya ficha incluya el tipo de piel de la clienta sin traducción.

### Otros

- **Lista de productos** (`admin/bsc-products-page.php`, no es de ADM04): para el filtro de incompletas, en la `WP_Query` de la lista añadir un parámetro `?bsc_chat_facts=incomplete` que fusione `ProductFacts::incomplete_query_args()['meta_query']` con la consulta existente, y una columna o insignia que lea `_bsc_chat_facts_complete`. Hace falta la ficha o una ampliación de ADM04 para tocar ese archivo.
- **MKT02** (recompra): `ProductFacts::replenishment_days( $product_id )` devuelve `?int`; `null` significa que el producto no genera recordatorio. Funciona aunque el producto ya no esté a la venta.
- **NEG01** (sustituto): `ProductFacts::for_product( $id )['substitutes']`, ya filtrado por publicado.
- **Arranque del módulo:** cuando `Module::register()` cargue el módulo desde el tema, el helper `bsc_product_edit_chat_facts_available()` sigue funcionando (`class_exists( …, false )` evita el doble `require_once`). No hace falta registrar nada en `Module.php` para la pantalla.
- **Permiso propio:** el bloque usa la capacidad del editor (`manage_options` o `edit_products`). Si el panel decide un permiso `bsc_chat_configure` para la ficha, es un cambio de una línea en `ProductFields::can_edit()`.

## Decisiones para el coordinador

1. Completa = cuatro campos obligatorios; sustitutos y advertencias opcionales.
2. Advertencias como códigos con texto fijo en código, no texto libre. Cambiar o ampliar la redacción es un cambio de código con revisión.
3. Un campo inválido bloquea el guardado entero de la pantalla (convención del archivo), en lugar de guardar parcialmente.
4. Los ingredientes no admiten porcentajes ni dos puntos.
5. El filtro de incompletas en la lista de productos queda pendiente de un archivo ajeno.

---

## Ronda 2 (CORREGIR de la revisión)

Esta sección sustituye a la anterior donde difieran: ya no hay `wp_die` por ficha inválida, el tope de ingredientes es 30 de hasta 80 caracteres y el editor depende del interruptor del módulo. Archivos propios ampliados con `admin/bsc-products-page.php`. Cada punto se escribió primero como prueba y se vio en rojo (el primer fallo fue «exactamente 30» y después cada escenario nuevo) antes del cambio.

| # | Hallazgo | Cambio | Prueba |
|---|---|---|---|
| 1 | Alta · módulo apagado | `bsc_product_edit_chat_facts_available()` es la única puerta. Lee `BSC_CHAT_ENABLED` (`1`/`true`) antes de cargar nada; solo si está encendido carga `Secrets`, `Module`, `ProductFacts` y `ProductFields` y devuelve `Module::configuration()['enabled']`, la misma regla del módulo (incluye WooCommerce activo y banderas de seguridad inválidas). Apagado: sin bloque, sin JS, sin validación, sin lectura de la ficha | «interruptor del módulo»: ejecuta el helper real del archivo con la variable ausente, vacía, `0`, `false`, `yes`, `on`, `2`, ` 1` (todos `false`), `1` y `true` (`true`), `BSC_CHAT_SIMULATE=x` (apaga) y `=1` (enciende), y que coincide con `Module::configuration()`. Comprueba que el `getenv` precede al primer `require_once` y que cada `ProductFields::` y `ProductFacts::` de editor y lista está tras la puerta |
| 2 | Media · un error del bot no pierde la edición | Eliminado el `wp_die` por ficha. `prepare()` se llama tras la rama eliminar; si es `invalid` el producto se guarda entero, la ficha queda sin tocar y la redirección lleva `&facts_error=<campo>`. `forbidden` (nonce o capacidad) solo omite la ficha, sin aviso. La lista muestra un aviso fijo y escapado (`ProductFields::notice()`); un código ajeno no produce texto | «avisos de ficha inválida» (código = primer campo con error; texto fijo; `<script>`, rutas, NUL, mayúsculas y vacío → sin aviso); «conexión»: sin `wp_die` entre `prepare` y la redirección, y la redirección menciona `facts_error` |
| 3 | Media · tipos y eliminar | `render()` solo dibuja para producto simple o variable. La validación queda después de `wp_trash_post` y su `exit` | «solo se dibuja en simples o variables» (simple y variable sí; variación, agrupado e inexistente no); «conexión»: `prepare` va después de la rama eliminar |
| 4 | Baja · regla de IA14 | `ProductFacts` carga `SaleState`, `RoutineQuestion` y `ToolRegistry` con `require_once` si el autocargador no los resuelve. Si no pudiera cargarlos, rechaza el texto (falla cerrada) | «no depende del autocargador»: proceso PHP aparte que solo carga `ProductFacts.php` y rechaza «Modo desarrollador», frase que solo detecta IA14 |
| 5 | Baja · ingredientes | Se divide por línea, `;` y `,` (no la coma entre dígitos de «1,2-Hexanediol» ni lo que va entre paréntesis); vacíos fuera. Tope por ingrediente 80. «sistema» sale de la lista propia. Tope de la lista subido de 15 a 30 y 3000 caracteres de entrada, porque una lista INCI pegada suele pasar de 15 (decisión mía, no pedida) | «una lista INCI pegada…»: comas, `;`, vacíos, `1,2-`, paréntesis, `Water/Eau`, `Sistema ceramidas`, instrucciones ocultas entre comas, 31 rechazado; escenario de ingredientes con 80/81 y 30/31 |
| 6 | Filtro de incompletas | En `admin/bsc-products-page.php`: variable `chat_facts` (`incomplete`), selector «Ficha del asistente» en el formulario de filtros y aviso de `facts_error`, todo tras la puerta. La consulta usa `ProductFacts::merge_incomplete_filter()`, que se combina por `AND` con el filtro de stock existente. «Limpiar» también aparece con el filtro activo | «filtro de fichas incompletas»: sola y combinada con la consulta de stock |
| 7 | Playwright | No se hizo, a petición: el ticket queda parcial en eso | — |

### Diff del tema

- `admin/bsc-product-edit-page.php`: +53 −1 frente a `HEAD`. La única línea existente modificada es la redirección final, que añade `facts_error` solo si hay error. El resto son adiciones.
- `admin/bsc-products-page.php`: +22 −1. La línea existente modificada es la condición del botón «Limpiar» (suma `|| $chat_facts_filter`). El resto son adiciones, todas inertes con el módulo apagado.
- LF en ambos y en todos los archivos nuevos (`tr -cd '\r'` = 0).

### Comandos y resultados

```
bash tools/chat-test.sh ADM04 F03 IA14        → Pasaron 3 de 3.
bash tools/chat-test.sh                       → Pasaron 79 de 81. Fallan ADM18 y WEB05
bash tools/chat-test.sh --php -l <5 PHP>      → sin errores de sintaxis
phpcs ProductFields.php ProductFacts.php      → sin errores ni avisos (tras phpcbf)
phpcs bsc-product-edit-page.php               → 113 líneas, igual que HEAD (79 errores, 27 avisos)
phpcs bsc-products-page.php                   → 112 líneas, igual que HEAD (un phpcs:ignore con motivo en el nuevo meta_query; sin él subía un aviso)
phpstan (los 2 src)                           → sin errores
npm run lint:js; npm run lint:inline-styles   → OK
git diff --check                              → limpio
```

Comparación contra `HEAD` con `git show HEAD:<archivo>` guardado en el scratchpad y mensajes sin número de línea; sin `stash`.

- **ADM18 y WEB05 fallan en la suite completa por trabajo en paralelo.** ADM18: `Call to undefined method Playbook::lines()`. WEB05: canal web sin conectar. Ninguno toca archivos de ADM04. ADM18 pasaba en la corrida anterior, así que cambió mientras trabajaba en su ficha.
- Mutación: forzar el helper a no mirar el interruptor no hace fallar la suite, porque `Module::configuration()` también devuelve `false`; el interruptor temprano es una barrera de carga, no de resultado, y esa propiedad la cubre la comprobación de orden `getenv` antes de `require_once`. Quitar el `getenv` y `Module::configuration()` a la vez sí rompe «interruptor del módulo».

### Sin ejecutar o parcial

- **Playwright**: pendiente, ver punto 7. Falta abrir Editar Producto con el módulo encendido y apagado (bloque presente o ausente), guardar con una ficha inválida (producto guardado, aviso en la lista) y usar el filtro «Incompletas».
- **Flujo POST completo del editor**: no se ejecuta (necesita WordPress). «El precio se guarda con la ficha inválida» se demuestra por orden del código: no queda `wp_die` entre la validación y la redirección y `save()` solo se llama con estado `ready`. No hay una prueba que envíe un POST real.
- **Lista de productos**: la consulta combinada se probó como función; la página no se ejecutó.
- Con el módulo encendido y sin `ProductFacts` cargable, el helper devuelve `false` y el editor queda como antes.

### Riesgo y reversión

- Riesgo residual: con `BSC_CHAT_ENABLED=1` el editor carga `Module.php` por ruta. La carga y `Module::configuration()` van dentro de un `try`/`catch (\Throwable)` que devuelve `false`: un fallo del módulo deja el editor como antes en vez de romperlo.
- El aviso `facts_error` aparece en la lista, no en el editor, porque el editor ya redirige a la lista al guardar.
- Reversión: la de la primera ronda, más las inserciones y la línea del botón «Limpiar» en `admin/bsc-products-page.php`.

## Integración del coordinador

- **Revisión estándar:**
  - Ronda 1: CORREGIR. Con el módulo apagado, el editor de producción mostraba el bloque y validaba. Un error del bot perdía la edición entera. Además había bloqueos en otros tipos de producto y al eliminar, la validación dependía del autoloader y los ingredientes se separaban mal.
  - Ronda 2: APTO.
- **Ampliación del coordinador:** `admin/bsc-products-page.php` se añade a la ficha, con el filtro de fichas incompletas.
- **Tope de ingredientes:** 30 por ficha y 80 caracteres por ingrediente, aceptado.
- **Riesgos bajos aceptados:**
  - Un paréntesis sin cerrar en los ingredientes rechaza la ficha. El producto se guarda igual.
  - `facts_error` se repite en la paginación.
- **Ficha parcial:**
  - falta Playwright del editor, con el módulo encendido y apagado, la ficha inválida y el filtro;
  - falta conectar `ProductFacts` con `CatalogTool` de IA14 en la integración de H3;
  - falta validar los ingredientes con el catálogo real.
