# NEG01 · Sustituto para producto agotado

Ejecutor: sonnet-NEG01. Rama `MVP2`. Sin Git que cambie estado, sin red. No se marca aprobada: queda para revisión.

## Resumen

`SuggestSubstitute::suggest( $product_id, ?SkinProfile )` decide sin modelo. Estados: `in_stock`, `substitutes`, `restock_offer`, `handoff`.

1. Lee la oferta pública del producto pedido (CAT03, sin caché). Sin oferta o con nombre inseguro → asesora. Con stock → `in_stock`, sin texto.
2. Toma los sustitutos curados de su ficha (ADM04), saneados: enteros positivos, sin repetir, sin el propio producto, en el orden curado, máximo 3.
3. Cada sustituto debe tener ficha publicada (la lectura devuelve `null` si no), oferta pública del mismo producto, stock hoy y nombre seguro. Con perfil (IA18) se excluye si `SkinProfile::conflicts()` es verdadero; una lista de ingredientes vacía cuenta como conflicto si la clienta evita algo.
4. Sin ninguno válido no se inventa nada: `restock_offer` si el aviso de reposición está conectado (parámetro `$restock_notice`), si no `handoff` (plantilla `handoff` existente).
5. Cualquier excepción de lectura o plantilla → `handoff`.

Precio y nombre salen de la oferta de ese momento. El resultado trae `options` (`product_id`, `name`, `price_cents`) para que IA14 los cite con marcadores. El texto solo dice «Alternativa sugerida por el equipo»; la prueba rechaza igual, mismo, idéntico, equivalente, reemplaza, sustituye y lo mismo en la fuente y en cada salida.

## Archivos (todos nuevos, LF)

| Archivo | Líneas |
|---|---|
| `plugins/bsc-chat/src/Application/Actions/SuggestSubstitute.php` | 242 |
| `plugins/bsc-chat/messages/es_CO/substitute.md` | 5 |
| `plugins/bsc-chat/tests/unit/NEG01.php` | 328 |

No hay diff de archivos existentes. `Application` solo importa `Domain`, `Ports` y `ToolRegistry` (Application): lecturas por `Closure`, F03 en verde.

## Comandos y resultados

```
bash tools/chat-test.sh NEG01            (antes de implementar) → Class SuggestSubstitute not found. Pasaron 0 de 1.
bash tools/chat-test.sh NEG01 F03 ADM04 CAT03 → Pasaron 4 de 4.
bash tools/chat-test.sh                  → Pasaron 81 de 83. Fallan IA20 y WEB05 (trabajo en curso ajeno)
bash tools/chat-test.sh --php -l <PHP>   → sin errores de sintaxis (acción y prueba)
phpcs --standard=phpcs.xml.dist SuggestSubstitute.php → sin errores (tras phpcbf de alineación)
phpstan analyse -c phpstan.neon SuggestSubstitute.php → sin errores
LF: grep -c $'\r' en los 3 archivos → 0
```
Mutaciones temporales (revertidas, `cmp` idéntico): quitar la comprobación de stock del sustituto → falla «sustituto agotado omitido»; quitar el conflicto de perfil → falla «conflicto y lista vacía excluidos». Quitar la exclusión del propio producto no falla, porque el original siempre está agotado y ya se descarta por stock: es defensa redundante.

## Criterios

| Criterio | Demostración |
|---|---|
| Agotado con sustituto disponible lo ofrece con precio | Escenario 1: orden 21, 22, 23, precios `$69.900`, `$42.000`, `$125.050` y `$1.250,50` (centavos) |
| Sin sustituto, aviso de reposición | Escenario 6: con aviso `restock_offer`; sin aviso asesora; también si todos están agotados, despublicados, sin oferta o en conflicto |
| Normal y adverso, sin residuos ni orden | Mundo sintético reiniciado por escenario, sin base ni red. Nota: corre una sola pasada, no hay segunda en orden inverso |

Adversos: sustituto agotado, sin ficha, ficha u oferta de otro producto, conflicto de perfil, perfil sin restricciones, precio y stock que cambian entre llamadas (sin caché), id 0, negativo y `PHP_INT_MIN` (no consulta), ocho etiquetas hostiles (instrucciones, HTML, `{{options}}`, salto de línea, «es igual», «el mismo efecto», 129 caracteres, `[[price:1]]`), original hostil, lista curada con basura, repetidos, el propio producto y más de tres, tipos ajenos, lista que no es lista, y lectores que lanzan.

## Pendiente para el coordinador (no edité estos archivos)

1. `tools/build-bsc-chat-copy.cjs`, en `sources`: `'messages/es_CO/substitute.md': ['product', 'options'],`
2. `MarkdownReplies::MARKERS`: `'substitute' => array( 'product', 'options' ),`
3. Regenerar `generated/copy.php`.
4. Opcional: la frase del aviso de reposición vive como constante en la acción (`RESTOCK`), como hizo IA20 con sus frases. La ficha solo me da un `.md`; para llevarla a fuente hay que ampliar archivos propios con `substitute-restock.md` (marcador `product`).

## Plan de conexión

- **CAT:** no existe un lector de oferta por ID de producto. `Catalog::find( $id )` lo cubre para productos simples; en variables sin variación lanza `InvalidArgumentException` o devuelve `null` y la acción lo trata como «sin oferta» (omite el sustituto o pasa a asesora). Cableado: `static fn( int $id ): ?ProductOffer => $catalog->find( $id )`. Límite: para un producto variable agotado no se puede afirmar nada sin elegir variante; decisión de CAT03/CAT04.
- **Fichas:** `$facts = static fn( int $id ): ?array => ProductFacts::for_product( $id )` (ADM04), que ya filtra sustitutos despublicados. La acción vuelve a leer la ficha de cada sustituto.
- **Aviso de reposición:** `WatchVariant` exige ámbito, identidad, hilo, UUID, `expires_at` y constancia de permiso, y trabaja por variante. Pasar `$restock_notice = true` solo cuando el turno tenga ese flujo y permiso de contacto; el texto ofrece el aviso pero no lo registra. Hasta entonces, `false` pasa a una asesora.
- **IA14:** el turno llama a `suggest()` cuando la herramienta de catálogo informa agotado. Texto determinista listo para enviar (`text`), sin pasar por el modelo; si IA14 prefiere redactar, `options` trae nombre y centavos para `[[name:]]` y `[[price:]]`, y la fuente sería `ProductFacts::SOURCE`. El perfil sale de IA18 con el mismo `SkinProfile`.
- **Sin Module:** nada invoca todavía la clase.

## No probado

- Contra WooCommerce real: dobles en memoria. El comportamiento de `Catalog::find` con variables y de `ProductFacts::for_product` con sustitutos despublicados se apoya en la evidencia y pruebas de CAT03 y ADM04.
- La plantilla corre con un compositor de prueba que imita las reglas de `MarkdownReplies` (marcadores permitidos, sin `<` `>`); `MarkdownReplies` real no la acepta hasta añadir `MARKERS`.
- Sin Playwright (no hay interfaz).

## Riesgo y reversión

Riesgo bajo: todo nuevo, sin conexión. Riesgo de comportamiento al conectar: un sustituto con ingredientes sin cargar se excluye ante perfil que evita algo (decisión de IA18), y sin ficha del original no hay sustitutos. Reversión: borrar los tres archivos y, si ya se integró, quitar las dos entradas de arriba.

---

## Ronda 2 (CORREGIR de la revisión)

Esta sección sustituye a la anterior donde difieran. Archivo propio añadido: `plugins/bsc-chat/messages/es_CO/substitute-restock.md`. Los casos de `atk.php` y `guard.php` del revisor quedaron como aserciones.

| # | Hallazgo | Cambio | Prueba |
|---|---|---|---|
| 1 | Guardia | El texto cita `[[name:REF]]` y `[[price:REF]]`; nada a mano. `suggest( $id, $profile, $ref_prefix = '' )` devuelve `original` y `options` con la forma de herramienta (`ref`, `kind`, `label`, `price_cents`, `available`, `text`, `source`, `url`, `entry_id`, más `product_id`). Referencias `p1` (original), `p2`..`p4`, con prefijo opcional validado (`^[a-z0-9]{0,8}$`). Ajusté los textos hasta que `GroundingGuard::check` los aceptara: «disponibilidad» y una frase que abría con mayúscula daban `stock` y `product`; el « COP» tras el marcador daba `price` | «guardia»: salida con 1, 2 y 3 sustitutos y la del aviso pasan; prefijo `t1`/`t2`; prefijos inválidos; un precio escrito a mano lo rechaza |
| 2 | Plantilla real | La prueba usa `MarkdownReplies` real con un catálogo construido desde los `.md`. Como `MARKERS` aún no trae las entradas, y no se puede subclasificar (`final`), usa `Neg01Mirror` (misma regla) solo para las dos plantillas pendientes y avisa por pantalla. Con las entradas añadidas pasa a usar el real sin tocar la prueba | `ReflectionClassConstant` lee `MARKERS`; `$wired` decide |
| 3 | Aviso de reposición | Frase movida a `substitute-restock.md`: «…¿Quieres que te avisemos cuando vuelva?». No promete aviso. `$restock_notice` sigue indicando si se puede ofrecer | «sin sustitutos» y «textos fuente» rechazan «te aviso», «te avisaremos», «te avisamos» |
| 4 | Filtro de nombres | Una sola regla: `ToolRegistry::normalize` (NFKC si hay intl, ancho completo, confundibles cirílicos, invisibles, letras sueltas unidas) + `RoutineQuestion::fold`, y lista `PROMISE`: igual, mismo/a, idéntico, equivalente, réplica, clon, gemelo, dupe, sustituye/sustituto, reemplaza, exacto, similar, idem, copia, imitación, versión económica, más las de instrucciones. Aplica igual al original y a cada sustituto | 27 nombres hostiles (incluye `ｉｇｕａｌ`, `i g u a l`, `о` cirílica, `igualito`, `identico`) omitidos y, como original, derivan; 4 legítimos se conservan |
| 5 | Precio 0 | Un sustituto con `price->cents < 1` se descarta | «precio cero», y todos a 0 → asesora |
| 6 | Excepciones | `option()` envuelve todo en `Throwable`: falla de oferta, de ficha o `TypeError` descarta solo ese sustituto | «fallos de lectura» con `RuntimeException`, `InvalidArgumentException`, `TypeError` y una ficha que lanza |
| 7 | Orden | Los 12 escenarios son cierres que se ejecutan dos veces, la segunda invertida, con el mundo reiniciado en cada uno | final de `NEG01.php` |

### Comandos y resultados

```
bash tools/chat-test.sh NEG01 F03 ADM04 CAT03 IA14 → Pasaron 5 de 5.
bash tools/chat-test.sh                           → Pasaron 84 de 84.
bash tools/chat-test.sh --php -l <acción y prueba> → sin errores de sintaxis
phpcs --standard=phpcs.xml.dist SuggestSubstitute.php (tras phpcbf) → sin errores
phpstan analyse -c phpstan.neon SuggestSubstitute.php → sin errores
LF en los cinco archivos (grep -c $'\r' = 0)
```
Mutaciones (revertidas, `cmp` idéntico): quitar `price < 1` → falla «precio 0 descartado»; capturar solo `InvalidArgumentException` en `option()` → falla «una excepción descarta solo ese sustituto». Otras dos mutaciones que intenté no se aplicaron (la cadena no coincidía): no cuentan como demostradas.

Orden de trabajo: el cambio de código y de textos se hizo mientras ajustaba contra `GroundingGuard`, y la prueba se reescribió después; no se vio en rojo antes del cambio como en la ronda 1. Cada escenario nuevo sí se contrastó contra el comportamiento anterior en las mutaciones de arriba.

### Marcadores finales para el coordinador

- `tools/build-bsc-chat-copy.cjs`, `sources`:
  - `'messages/es_CO/substitute.md': ['product', 'options'],`
  - `'messages/es_CO/substitute-restock.md': ['product'],`
- `MarkdownReplies::MARKERS`:
  - `'substitute'         => array( 'product', 'options' ),`
  - `'substitute-restock' => array( 'product' ),`
- Regenerar `generated/copy.php`.
- Las variables llegan como marcadores del guardia: `product` = `[[name:REF]]` y `options` = líneas `- [[name:REF]]: [[price:REF]]`. Ninguna lleva `<` ni `>`.

### Conexión actualizada

El turno añade `original` y `options` a los resultados de herramienta, pasa `text` por `GroundingGuard::check` y sustituye marcadores solo si aprueba (como `ComposeReply`). Usar `$ref_prefix` con el prefijo de la llamada (`t3`) para no chocar con las referencias del catálogo.

### Límites

- Con `MARKERS` sin actualizar, la prueba usa la réplica y lo avisa; el visto bueno final depende de ejecutarla tras la integración.
- `PROMISE` busca subcadenas: un nombre legítimo que contenga «clon» o «copia» se descarta (más seguro; cuesta un sustituto).
- Los marcadores de precio dependen del formato de `ComposeReply` (`$69.900`); no se comprobó contra él, solo con un sustituidor propio de la prueba.

## Integración del coordinador

**Revisión estándar**
- Ronda 1: CORREGIR. Había nombres e importes escritos a mano, incompatibles con `GroundingGuard`, y la plantilla no estaba registrada. Además:
  - el aviso de reposición estaba en PHP y prometía avisar;
  - el filtro de nombres era incoherente;
  - se aceptaba precio 0;
  - una excepción descartaba todos los sustitutos.
- Ronda 2: APTO, con un ajuste menor.

**Ajuste del coordinador**
- `PROMISE` ahora busca palabras completas, no subcadenas.
- Salieron de la lista `sistema` y `secret`, porque `is_injected` ya cubre `system` e `instructions`.
- La comparación sin espacios se aplica solo cuando hay letras sueltas.
- La prueba añade nombres legítimos que antes se bloqueaban: Secret Key Mist, Sistema de Limpieza, Igualdad Cream, Copiapó Gel y Aclonidina Gel.

**Registro de textos**
- `substitute` (`product`, `options`) y `substitute-restock` (`product`) quedan en `tools/build-bsc-chat-copy.cjs` y en `MarkdownReplies::MARKERS`.
- `substitute-restock.md` se añade a los archivos propios.

**Deuda**
- Si `MARKERS` pierde las entradas, la prueba cae en silencio a la réplica `Neg01Mirror`; debería fallar.
- `generated/copy.php` sigue sin regenerar, igual que el resto de fuentes.

**Pendiente de integración**
- Conectar con `CatalogTool` de IA14 y con `ProductFacts`.
- `$restock_notice` va en `false` hasta tener el flujo de `WatchVariant`.
