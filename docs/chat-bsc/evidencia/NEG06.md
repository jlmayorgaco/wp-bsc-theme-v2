# NEG06 · Encargos estructurados

> La sección «Ronda 2» (al final) sustituye a lo que contradiga de arriba: filtro de nombres, clave de repetición, contrato del almacén, marcadores, decisión 5 y los comandos.

Ejecutor: sonnet-NEG06. Rama `MVP2`. Sin Git que cambie estado, sin red. No se marca aprobada: queda para revisión (identidad, privacidad y contacto con clientas).

## Resumen

`TakeSpecialOrder::handle( thread, team, input )` toma un encargo con producto, cantidad, contacto y abono requerido, lo deja como solicitud para el equipo, pone el hilo en espera con motivo `special_order` y avisa. Todo se decide sin modelo. Resultado: `taken`, `duplicate`, `needs` (con `missing`: `product`, `quantity`, `phone`, `consent` o `name`) o `rejected` (`no_thread`, `unavailable`, `busy`). El `message` es siempre un texto aprobado.

- **Sin promesas.** Los textos dicen que una asesora confirma el precio y la fecha de llegada y que el asistente no puede prometerlos. La única cifra que puede salir es el abono requerido, y solo si la regla lo define.
- **Producto.** Referencia de catálogo (entero, o dígitos exactos) o nombre libre.
  - La referencia se resuelve con la función `$product` (nombre de ese momento).
  - El nombre, de catálogo o libre, pasa por el mismo filtro que NEG01. La lista `PROMISE` es idéntica y una prueba lo comprueba por reflexión contra `SuggestSubstitute::PROMISE`.
  - Pasos del filtro: lista blanca de caracteres de NEG01 (`\p{L}\p{N} .,+()/%-`), sin dominios ni `www`, `ToolRegistry::is_injected`, normalización (ancho completo, confundibles, letras sueltas) y `PROMISE`.
  - Un producto que no se identifica no se guarda: se pide de nuevo (`needs`/`product`).
- **Cantidad.** Entero de 1 a 10 (`SpecialOrder::MAX_QUANTITY`). Acepta un entero o dígitos exactos (`'3'`, no `'03'`, no `' 2'`, no `2.0`, no `true`).
- **Contacto.**
  - Verificada: `$customer( thread )` (el montaje lo conecta a `LinkThreads::recognise`; un vínculo por código no identifica). Solo vale un entero ≥ 1; cualquier otra cosa o una excepción equivale a no verificada. Se guarda el `customer_id` y **no** se pide ni se guarda teléfono (si lo escribió, se ignora).
  - No verificada: hace falta un teléfono colombiano (`LeaveContact::normalize_phone`) y `consent === true` estricto. Se guarda como no verificado. La asesora lo ve rotulado («Contacto no verificado por la clienta») y el aviso al equipo lo dice. El nombre es opcional y de solo letras.
  - El dominio exige exactamente uno de los dos modos.
- **Abono requerido.** Lo da la función `$deposit( ref, cantidad )`. Solo cuenta un entero entre 1 y `MAX_DEPOSIT_CENTS`. Nulo, 0, negativo, decimal, texto, tope superado o excepción equivalen a «no definido». Entonces el texto usa `deposit_unknown` (sin cifra) y la fila guarda `NULL`.
- **Guardado.**
  - El encargo, la espera y el aviso van en una sola transacción. Si falla el almacén o el aviso no queda nada a medias; la respuesta es `busy` con texto aprobado y sin detalle.
  - Idempotencia: la clave es `hilo|ref:N` o `hilo|name:nombre-plegado|cantidad`. La decide la clave única del almacén, también entre dos conexiones (caso con la segunda conexión). La repetición no duplica fila ni aviso.
  - Un hilo que ya esperaba por otra causa conserva su motivo y el encargo nuevo avisa igual.
  - Producto libre, teléfono y nombre cifrados con el id de la fila como contexto; el teléfono se busca por huella.
  - Retención de 90 días (`RETENTION_DAYS`), declarada en el texto de autorización (`consent`).
  - Exportación (`export`) y borrado (`erase`) por clienta (entero) o por teléfono. Exigen actor ≥ 1 y quedan auditados sin datos personales. `purge()` borra lo vencido.
  - `requests_for_thread( thread, team )` da a la asesora las solicitudes del hilo; un equipo ajeno no ve nada.
- **Capas (F03).** `Domain\Loyalty\SpecialOrder` solo importa `Domain`. `Application\Loyalty\TakeSpecialOrder` usa Domain, Ports, otras clases de Application y `Clock`. Los almacenes llegan como arreglo de funciones (precedente WEB04) y las lecturas como `callable`.

## Archivos (todos nuevos; ningún archivo ajeno tocado)

| Archivo | Líneas | Qué es |
|---|---|---|
| `plugins/bsc-chat/src/Domain/Loyalty/SpecialOrder.php` | 167 | Valor inmutable: invariantes de producto, cantidad, abono, contacto, retención; `key()`; `clean_product`, `clean_contact_name`, `parse_quantity` |
| `plugins/bsc-chat/src/Application/Loyalty/TakeSpecialOrder.php` | 592 | Caso de uso, lectura para la asesora, exportación, borrado y purga |
| `plugins/bsc-chat/messages/es_CO/special-order.md` | 32 | 16 secciones `@@ nombre`; marcadores `product`, `quantity`, `deposit`, `days` |
| `plugins/bsc-chat/tests/integration/NEG06.php` | 913 | Reglas puras y 18 casos sobre MySQL desechable, en orden directo e inverso |

Finales de línea LF en los cuatro (0 `\r`).

## Marcadores para el coordinador

- `tools/build-bsc-chat-copy.cjs`, en `sources`: `'messages/es_CO/special-order.md': ['product', 'quantity', 'deposit', 'days'],`
- `MarkdownReplies::MARKERS`: `'special-order' => array( 'product', 'quantity', 'deposit', 'days' ),`
- Luego `node tools/build-bsc-chat-copy.cjs` para regenerar `generated/copy.php`.
- Hasta entonces la prueba usa la réplica `N6Mirror` (mismas reglas que `MarkdownReplies`) y lo avisa por pantalla. Con `MARKERS` conectado pasa al compositor real sin cambios.
- El código compone toda la plantilla con los cuatro marcadores (los que una sección no usa van vacíos) y separa por `@@ nombre`, como NEG05. Si falta una sección el encargo no se toma (`unavailable`).
- `days` siempre vale `90`. La sección `consent` y `CONSENT_VERSION` cambian juntas.

## Decisiones y desviaciones (para el coordinador)

1. **No hay regla de abono en el tema.** Se buscó en el tema (`includes/class-bsc-showroom-deposits.php`, `admin/bsc-showroom-page.php`, `docs/temas-cliente-2026-11-20.md`).
   - El abono de showroom lo escribe la vendedora por línea de Encargo: entero en pesos, medio de pago válido, mayor que cero y sin superar el total de la línea.
   - No existe porcentaje ni monto fijo.
   - Por eso `$deposit` es una función inyectada y la regla real es decisión de negocio. Mientras no se conecte devuelve `null` y el texto no menciona cifra.
   - Una opción es una configuración (monto fijo o porcentaje) leída por el montaje.
2. **CRM02 no tiene archivo de evidencia en el árbol.** La ficha y `GetDepositStatus`/`LoyaltyReader` sirven de referencia. Este caso de uso no toca `LoyaltyReader`: crea la solicitud, no consulta abonos.
3. **Retención de 90 días**, no 30 como WEB04: un encargo tarda más que una consulta fuera de horario. Es una constante (`RETENTION_DAYS`) y se declara en el texto; hay que validarla con negocio y con quien lleve la política de privacidad.
4. **Autorización no pasa por `ConsentStore`**, igual que WEB04 (limitación de OUT01). Vive en la fila: versión `special-order-1`. No guarda la huella del texto mostrado como WEB04, porque aquí no hay un widget que reenvíe el hash. El montaje debe mostrar `consent_text()` antes de pedir el teléfono.
5. **Filtro de nombres.** Mismo que NEG01, no más laxo: se descartan nombres como «L'Oréal» y «Dr.Jart&Co» por `'` y `&`. Si negocio los necesita, se amplía en NEG01 y aquí a la vez; la prueba de reflexión solo cubre `PROMISE`, no la lista blanca.
6. **Códigos de control en nombres.** Un NUL al final de «Sérum» pasaba porque `trim()` lo recorta. Se corrigió en `SpecialOrder::clean_product` y `clean_contact_name` (rechazo previo). Lo encontró la prueba.
7. **Un encargo repetido con el hilo ya en espera** no vuelve a cambiar el estado; un encargo nuevo sí avisa.

## Plan de conexión (lo hace el coordinador)

1. **Textos:** registrar `special-order` (arriba) y regenerar `generated/copy.php`.
2. **Migración** (propuesta, no creada). La misma que usa la prueba, con prefijo real:
```sql
CREATE TABLE {prefix}bsc_chat_special_orders (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  thread_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  order_fp BINARY(32) NOT NULL,
  customer_id BIGINT UNSIGNED NULL,
  phone_fp BINARY(32) NULL,
  cipher MEDIUMBLOB NOT NULL,
  product_ref BIGINT UNSIGNED NULL,
  quantity TINYINT UNSIGNED NOT NULL,
  deposit_cents BIGINT UNSIGNED NULL,
  consent_version VARCHAR(48) CHARACTER SET ascii NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  expires_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY one_per_order (order_fp),
  KEY by_thread (thread_id), KEY by_customer (customer_id), KEY by_phone (phone_fp), KEY by_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```
3. **Almacén** (Infrastructure, con la misma conexión que `UnitOfWork`). `N6Vault` en `NEG06.php` es la referencia de comportamiento:
   - `save`: inserta, captura solo el error 1062 de `one_per_order` como `duplicate`, y cifra `{product, phone, name}` con contexto `special_order:<id>`. Huellas con `Encryption::fingerprint( key(), 'special_order:key' )` y `( phone, 'special_order:phone' )`.
   - `for_thread`, `export`, `erase`, `purge` como en el docblock del constructor.
   - Hace falta una prueba de contrato del almacén real.
4. **Montaje por turno** (`Module` o el descriptor que corresponda). Construir `TakeSpecialOrder` con:
   - `customer`: `fn( string $thread ) => $link_threads->recognise( $thread )`.
   - `product`: nombre público de la referencia (CAT03 / `Catalog`); nulo si no existe.
   - `deposit`: la regla de abono (ver decisión 1).
   - `notify`: el mismo mecanismo que WEB04 (persiste el aviso dentro de la transacción).
   - `audit`: `AuditStore`, solo acción, actor y cantidad.
5. **Herramienta de IA14.** Un `OrderTool` o una acción de `ActionRegistry` que reciba `product`, `quantity` y, si no está verificada, `phone`, `consent` y `name`, y devuelva `message` como respuesta directa del servidor (sin pasar por el redactor, como la política de envío). No registrar en producción antes de fijar la regla de abono.
6. **Privacidad.** Conectar `export`/`erase`/`purge` a OPS02 (exportación y borrado por cuenta) y a la tarea periódica. Como en WEB04, la purga no debe depender de ningún interruptor del canal.
7. **Bandeja.** Mostrar `requests_for_thread()` a la asesora con el rótulo de no verificado cuando aplique.

## Comandos y resultados

Desde la raíz del tema, base desechable `bsc-chat-test-mysql` en 127.0.0.1:33406.

```
bash tools/chat-test.sh NEG06 F03                         → Pasaron 2 de 2.
bash tools/chat-test.sh                                    → Pasaron 95 de 95.
NEG06 con salida (mismo entorno aislado):
  NEG06 nota: MarkdownReplies::MARKERS aún no trae 'special-order'; se usó la réplica N6Mirror.
  NEG06 reglas: dominio y textos.
  NEG06 base: 36 casos en ambos órdenes.      (18 casos × orden directo e inverso)
  NEG06 OK
bash tools/chat-test.sh --php -l <3 PHP>                   → No syntax errors detected (3 de 3)
phpcs --standard=phpcs.xml.dist SpecialOrder.php TakeSpecialOrder.php → 0 errores, 0 avisos
phpstan analyse -c phpstan.neon SpecialOrder.php TakeSpecialOrder.php → [OK] No errors
grep -c $'\r' <4 archivos>                                 → 0 (LF)
git diff --check (alcance de la ficha)                     → sin salida
git status: solo los cuatro archivos propios aparecen como nuevos
```

PHPCS excluye `tests/` por configuración; `NEG06.php` solo pasó `php -l`. Sin residuos en la base (la prueba comprueba que no quedan tablas con su prefijo).

**Orden de trabajo, con franqueza.** Escribí la prueba completa antes que las clases, pero **no la ejecuté en rojo** antes de implementar: la primera ejecución fue ya con el código. La detección real de las pruebas se demuestra con mutaciones temporales (restauradas; `cmp` idéntico y suite en verde al final), cada una detectada:

1. Sin el filtro semántico del nombre → «Un nombre de catálogo con promesa tampoco pasa».
2. Identidad aceptada si es numérica (`'7'`) → «No se confía en string».
3. Abono aceptado si es numérico (0) → «Se toma igual: 0».
4. La repetición no se detecta (`created` siempre) → «La repetición avisa que ya está».
5. Tope de cantidad 50 → «Cantidad 11 rechazada».
6. Autorización con `empty()` en vez de `true` estricto → «La autorización exige true estricto».

Además la prueba encontró un fallo real antes de cerrar: «Sérum\0» se aceptaba como «Sérum» (decisión 6).

## Criterios de aceptación

| Criterio | Cómo quedó demostrado |
|---|---|
| Un encargo completo crea la solicitud con todos sus campos | «camino normal: clienta verificada» y «no verificada»: fila con hilo, producto cifrado, referencia, cantidad, abono, contacto, versión de autorización y vigencia; hilo en `waiting` con motivo `special_order`; un aviso; `requests_for_thread` la devuelve completa. «producto de catálogo por referencia» guarda la referencia |
| Sin producto identificable pide el dato o deriva | «producto ausente o malicioso»: 35 valores (vacío, marcado, `[[price:1]]`, `{{x}}`, `@@`, URL, correo, instrucciones, promesas de equivalencia con variantes de ancho completo y letras sueltas, SQL, `$()`, 200 caracteres, NUL, UTF-8 inválido, tipos ajenos, 0 y negativos) piden el producto; cero filas, cero avisos y el catálogo no se consulta con un nombre libre. Referencia desconocida o catálogo caído también piden el producto. Fallo del almacén o del aviso deriva con `busy` y sin cambiar nada |
| Camino normal y adverso, sin residuos ni orden | 18 casos en orden directo e inverso, tablas vaciadas entre casos, tablas propias borradas y verificadas al final |

Cobertura adicional pedida: repetición (misma fila, otra cantidad, otro hilo, entre dos conexiones reales); cantidad inválida (17 valores); abono sin definir (10 formas, sin `$` en el texto y fila con `NULL`); texto sin promesas de precio ni fecha (en todas las salidas, con y sin abono, verificada o no); exportación y borrado por clienta y por teléfono, con actor obligatorio y auditoría; retención y purga; hilo inexistente o de otro equipo.

## Lo que no se pudo probar

- **`MarkdownReplies` real con la plantilla.** Falta registrar `MARKERS`; la réplica reproduce sus reglas, no el código real.
- **WordPress, `wpdb` y WooCommerce reales.** La prueba usa el adaptador CLI de `wpdb` y el almacén de referencia `N6Vault`. El almacén de infraestructura aún no existe.
- **`LinkThreads::recognise`, el catálogo (CAT03) y la regla de abono reales.** Son dobles: `customer`, `product` y `deposit`.
- **Cifrado con claves reales y migración.** Se usó `Encryption` con claves de prueba y la tabla propuesta, sin la migración del módulo.
- **El filtro de nombres frente a catálogos reales.** Con la lista blanca de NEG01, nombres con apóstrofo o `&` no se pueden encargar por el chat (decisión 5).
- **Intl.** El PHP de la prueba no carga `intl`; la normalización cae al respaldo manual de `ToolRegistry::normalize`.

## Riesgo y reversión

- **Riesgo medio (identidad, contacto y privacidad).** Todo es nuevo y no está conectado: no hay efecto en producción hasta cablear la herramienta. Riesgos al conectar:
  - Si `customer` no se conecta a `recognise()`, se podría tratar como verificada a quien no lo es. La prueba fija que solo un entero ≥ 1 vale.
  - Retención y texto de autorización por validar (decisiones 3 y 4).
  - Mientras `deposit` devuelva `null`, ningún texto menciona abono.
- **Reversión:** borrar los cuatro archivos y esta evidencia. Si ya se integró, quitar la entrada de `MARKERS` y del compilador, la migración y el cableado. Sin cambios de esquema ni de datos hasta entonces.

## Ronda 2 (revisión CORREGIR)

Los casos del script `rev.php` del revisor se llevaron a `NEG06.php` (nombres, cantidades, contacto, identidades, abono, idempotencia, flood y catálogo con apóstrofo). Las pruebas nuevas se escribieron antes de cambiar el código, pero **no se ejecutaron en rojo**: la primera ejecución fue ya con el código. Su sensibilidad se demostró con mutaciones. El script del revisor tal cual ya no corre, porque el constructor tiene un argumento más y `save` cambió de contrato (abajo).

| # | Hallazgo | Cambio | Prueba |
|---|---|---|---|
| 1 | Apóstrofo y «&» | `NAME_CHARS` admite `'`, `’` y `&`. Siguen fuera `<`, `>`, `;`, `{`, `$`, `@`, `#` y corchetes. Un nombre por referencia se sanea con `SpecialOrder::clean_catalog_name`: sin controles, bidi ni marcado (`<…>`, `<>{}[]` pasan a espacio), NFKC, espacios simples y recorte a 80. No lleva la lista blanca. Se conserva el filtro de instrucciones y de equivalencia (NEG01) | «nombres con apóstrofo y «&»»: «L'Oréal Revitalift» y «Skin&Lab Sérum» por referencia y a mano, y son el mismo encargo; un nombre de catálogo sucio se toma saneado; los signos prohibidos siguen fuera. Dominio: catálogo vacío, ajeno, largo y con puntuación |
| 2 | Promesas en nombre libre | Se rechaza (pide el producto) si coincide con `ToolRegistry::MONEY` o con `PLAN`: «mil», «pesos», `$`, `%`, «mañana», «hoy», «días», «semana», «llega», «disponible», fechas numéricas, «2x1», «gratis», «descuento», etc. Solo el texto libre; no el nombre de catálogo | «promesas de precio, fecha o promoción…»: los 3 del revisor y 15 más rechazados, sin filas ni avisos ni lectura del catálogo; nombres legítimos pasan |
| 3 | Clave e idempotencia | Clave = hilo + nombre canónico plegado (la referencia 12 y «Mascarilla de arroz» son lo mismo). La cantidad y el contacto no entran. `save( order, max )` devuelve `{outcome,id}` con `created`, `updated`, `duplicate` o `limit`. Otra cantidad o contacto actualiza y avisa una vez («Encargo #id actualizado»); lo idéntico es `duplicate`. Un teléfono nuevo sigue sin verificar y el texto `updated_unverified` lo dice | «repetición y actualización», «otro teléfono actualiza el contacto, sin verificar», «repetición entre conexiones» |
| 4 | Límite | `MAX_PENDING = 3` por hilo, decidido de forma atómica en el almacén (bloqueo de las filas del hilo). Actualizar uno existente sigue permitido. Al pasar el tope no guarda: texto `limit` y el hilo pasa a espera **una sola vez** (aviso `team_note_limit`). Límite de tasa por hilo con `$allow`, como WEB04: cuenta también los intentos inválidos y, si el contador falla, se niega | «tope de pendientes…» (dos casos, con 200 nombres distintos), «límite de tasa por hilo» |
| 5 | Hilo resuelto | `Resolved` se reabre y se pone en espera con `special_order` (dos guardados con su versión) y un aviso. En espera o atendido conserva su estado | «hilo resuelto: se reabre a espera con aviso» |
| 6 | Unicode y notas | Validar con NFC y guardar con NFKC (con `intl`; sin ella, respaldo manual: tildes sueltas del español y ancho completo). `team_note*` no copian el texto libre: «Encargo nuevo #id». `export` y `erase` van por lotes de 50 y quien llama repite (documentado en el constructor) | «Unicode…» (ancho completo y tilde suelta, guardados normalizados y mismo encargo); «el texto no copia el producto» |

### Marcadores y secciones nuevas

- Marcadores de `special-order.md`: **`product`, `quantity`, `deposit`, `days`, `id`** (añadido `id`).
  - `tools/build-bsc-chat-copy.cjs`: `'messages/es_CO/special-order.md': ['product', 'quantity', 'deposit', 'days', 'id'],`
  - `MarkdownReplies::MARKERS`: `'special-order' => array( 'product', 'quantity', 'deposit', 'days', 'id' ),`
- Secciones nuevas: `updated`, `updated_unverified`, `limit`, `rate_limited`, `team_note_updated`, `team_note_limit`. `team_note` y `team_note_unverified` ahora usan `id`. Son 20 secciones, y sin cualquiera de ellas el encargo no se toma.

### Cambios de contrato para la conexión

- Constructor de `TakeSpecialOrder`: argumento nuevo **`$allow( thread ): bool`** (último). Propuesta: `VisitorSession::hit( 'order', thread, 5, 600 )` o el contador que use WEB04.
- Almacén `save( SpecialOrder, int $max_pending ): array{outcome,id}`; antes devolvía una cadena. `N6Vault` en `NEG06.php` es la referencia: `SELECT … FOR UPDATE` de la clave; si no existe, cuenta las filas del hilo con bloqueo y compara cantidad y contacto para decidir `duplicate`/`updated`. La tabla propuesta no cambia (la clave única `one_per_order` pasa a ser `hilo|nombre`).
- `$product( ref )` puede devolver el nombre de catálogo tal cual: el saneo es de esta capa.

### Comandos y resultados

```
bash tools/chat-test.sh NEG06 F03        → Pasaron 2 de 2.
bash tools/chat-test.sh                   → Pasaron 96 de 96.
NEG06 con salida (entorno aislado)        → NEG06 base: 52 casos en ambos órdenes. / NEG06 OK
bash tools/chat-test.sh --php -l <3 PHP>  → sin errores de sintaxis
phpcs --standard=phpcs.xml.dist (2 src)   → sin errores ni avisos (tras phpcbf)
phpstan analyse -c phpstan.neon (2 src)   → [OK] No errors
LF en los 4 archivos (grep -c $'\r' = 0)
```

Mutaciones temporales (restauradas, `cmp` idéntico), cada una detectada: tope de 30 pendientes; sin el filtro `PLAN`; sin reabrir un hilo resuelto; límite de tasa ignorado; cantidad dentro de la clave; sin `'` ni `&` en la lista blanca.

### Deuda y límites

- **NEG01 sigue sin admitir `'` ni `&`** en `safe_label`. Hay que ampliarlo de la misma forma; no se tocó su archivo. La prueba de reflexión solo compara `PROMISE`, no la lista blanca.
- Con `MONEY`, un nombre libre con tres o más cifras seguidas («Sérum 100 ml») se rechaza y se pide de nuevo; por referencia sí pasa.
- Las ramas con `intl` (NFC y NFKC reales) no se ejecutaron: este PHP no la carga y se probó el respaldo manual.
- `Human` (hilo atendido por una persona) no tiene caso propio: conserva su estado por la misma rama que `Waiting`.

## Integración del coordinador

**Revisión estándar**
- **Ronda 1: CORREGIR.** Hallazgos:
  - Los productos con apóstrofo o «&» no pasaban, ni siquiera por referencia.
  - El texto libre repetía precios y fechas.
  - La clave incluía la cantidad.
  - No había límite por hilo.
  - El hilo resuelto no se reabría.
  - Unicode y la nota de equipo copiaban el texto libre.
- **Ronda 2:** se aplicaron todos los puntos tal como se pidieron. No quedan hallazgos medios ni altos, así que el coordinador cierra sin otra ronda y lo registra aquí.

**Ajuste del coordinador**
- `N6Mirror` simula ahora el catálogo incompleto (`drop`) también cuando la plantilla ya está registrada. Sin ese cambio, la prueba fallaba al registrar `special-order`.

**Textos registrados**
- `special-order` (`product`, `quantity`, `deposit`, `days`, `id`).

**Decisiones**
- Sin regla de abono, no se menciona ninguna cifra.
- Retención de 90 días, pendiente de validar con negocio.
- Un nombre libre con tres o más cifras seguidas («Sérum 100 ml») se rechaza; por referencia sí pasa. Es una postura conservadora.

**Deuda**
- Ampliar `NAME_CHARS` de NEG01 con `'`, `’` y `&`.
- Pendiente de conexión: migración, almacén real con prueba de contrato y el cableado de `customer`, `product`, `deposit`, `notify`, `audit` y `allow`.
