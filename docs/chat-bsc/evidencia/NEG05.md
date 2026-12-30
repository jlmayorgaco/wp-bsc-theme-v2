# NEG05 · Bubble Points en el chat

Ejecutor: sonnet-NEG05. Rama `MVP2`. Sin Git que cambie estado, sin red. No se marca aprobada: queda para revisión especializada (identidad y fidelización).

## Resumen

Una herramienta de lectura para IA14 que, con identidad verificada, da saldo, equivalencia en pesos, próximos vencimientos y el tramo de canje; sin identidad solo explica el programa y ofrece iniciar sesión.

- **Reglas leídas del tema, no inventadas** (`plugins/bubble-points/`):
  - Saldo: `bsc_bp_get_balance( $user_id )` (meta `bsc_bubble_points`, entero; el libro mayor puede dejarlo negativo por reembolsos).
  - Equivalencia: `points_to_currency()` en `ajax/redeem.php` = `(int) round( puntos * 75000 / 1000 )` pesos (1.000 puntos = $75.000).
  - Canje: tramos de `config/coupons.php` (p. ej. 1.470 puntos → cupón de $110.000). `bsc_redeem_points` crea un cupón de WooCommerce de un solo uso que vence a los **60 días** y descuenta los puntos; el cupón se aplica en el checkout.
  - Vencimientos: **los puntos no vencen** (la pantalla de ajustes del plugin dice «expiry» como futuro). Lo que vence es el cupón de canje. Por eso `vencimientos` = cupones de canje activos con su valor en pesos y fecha.
- **Identidad:** `PointsTool` no acepta argumentos (`tool_args` si llega alguno). La clienta llega de una función `customer()` que el montaje conecta a `LinkThreads::recognise( $thread )` (identidad verificada de IA12 o sesión web con nonce de WEB03). Un vínculo por código devuelve `null` en `recognise`, así que cae en la respuesta de visitante (CX04). Cualquier valor que no sea un entero ≥ 1 (cero, negativo, `'7'`, `7.0`, `true`, excepción) equivale a no verificada: falla cerrada.
- **Sin verificar:** respuesta constante (ítem `l1`, sección `login`). No lee saldo, vencimientos, tramos ni enlace antes de verificar (la prueba cuenta las lecturas), así que con y sin puntos es idéntica (`===`).
- **Centavos enteros:** `PointsValue::cents()` usa aritmética entera y `FreeShippingGap::to_cents()` (medio centavo hacia arriba por dígitos). Admite una función inyectada `to_pesos` (el montaje pasa `points_to_currency`); si no hay, aplica la misma regla. Saldo fuera de 0–1.000.000.000, o conversión inválida, = sin equivalencia confiable = resultado vacío (traspaso), nunca una cifra a medias.
- **Montos solo por plantilla:** los importes, puntos y fechas se arman con `FreeShippingGap::format`, `PointsValue::format_points` y `d/m/Y` en hora de Bogotá, y entran por marcadores de `points.md`. El código no escribe ningún importe.
- **No descuenta nada:** no hay ninguna función de escritura entre los puertos del constructor. El canje real sigue en `bsc_redeem_points` + checkout.
- **Fallos:** saldo que lanza o no es entero → vacío (`empty:true`, confianza 0); los mensajes de error nunca viajan. Vencimientos, tramos o enlace que fallan o vienen manipulados se ignoran y el saldo sigue. Plantilla rota → vacío.

### Decisión: una sola fuente con secciones

La ficha da un solo archivo de textos (`points.md`). Para no pedir cinco plantillas, el archivo tiene cinco secciones (`@@ login`, `@@ verified`, `@@ zero`, `@@ expiry`, `@@ redeem`). `PointsTool` renderiza `points` con los cinco marcadores (los que no usa la sección van vacíos) y toma el trozo de la sección. Si el coordinador prefiere cinco archivos, es un cambio mecánico en `section()`.

## Archivos (todos nuevos; ninguno ajeno tocado)

| Archivo | Líneas | Qué es |
|---|---|---|
| `plugins/bsc-chat/src/Application/Assistant/Tools/PointsTool.php` | 308 | Herramienta de lectura, forma de ítem de IA14 |
| `plugins/bsc-chat/src/Application/Loyalty/PointsValue.php` | 120 | Regla puntos→centavos, tramos, mejor tramo |
| `plugins/bsc-chat/messages/es_CO/points.md` | 10 | Textos, 5 secciones |
| `plugins/bsc-chat/tests/integration/NEG05.php` | 639 | 13 escenarios, dos pasadas (la segunda invertida) |
| `docs/chat-bsc/evidencia/NEG05.md` | — | Este informe |

(`tests/e2e/smoke/bsc-chat-adm14.spec.js` en `git status` es de ADM14, no mío.)

## Marcadores para el coordinador

`messages/es_CO/points.md` → `['points', 'value', 'date', 'redeem_points', 'redeem_value', 'rest', 'missing']` (versión de la ronda 2), en dos sitios:

- `tools/build-bsc-chat-copy.cjs`, objeto `sources`: `'messages/es_CO/points.md': ['points', 'value', 'date', 'redeem_points', 'redeem_value', 'rest', 'missing'],`
- `MarkdownReplies::MARKERS`: `'points' => array( 'points', 'value', 'date', 'redeem_points', 'redeem_value', 'rest', 'missing' ),`

Luego `node tools/build-bsc-chat-copy.cjs`. Hasta entonces la prueba usa la réplica `Neg05Mirror` (como NEG02) y lo avisa por pantalla; con `MARKERS` conectado usa el `MarkdownReplies` real sin cambios.

## Comandos y resultados

```
bash tools/chat-test.sh --php plugins/bsc-chat/tests/integration/NEG05.php → NEG05 OK ... 13 escenarios en dos pasadas.
bash tools/chat-test.sh NEG05 IA14 F03                                     → Pasaron 3 de 3.
bash tools/chat-test.sh                                                    → Pasaron 93 de 93.
bash tools/chat-test.sh --php -l <3 PHP>                                   → sin errores de sintaxis
php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist <2 src>           → sin errores ni avisos (tras phpcbf sobre mis dos archivos)
php tools/php-vendor/bin/phpstan.phar analyse -c phpstan.neon <2 src>      → [OK] No errors
grep -c $'\r' <4 archivos>                                                 → 0 (LF)
git diff --check                                                           → sin salida
```

PHPCS no revisa `tests/` (excluido por `phpcs.xml.dist`).

**Orden:** la prueba se escribió primero y falló (`PointsValue.php` inexistente). Luego se implementó y salió en verde. Mutaciones temporales (restauradas, suite en verde al final), cada una detectada:

1. Identidad `>= 0` en vez de `>= 1` → «identidad no válida: integer».
2. Sin `max( 0, $saldo )` → «saldo negativo igual que cero».
3. Vencimiento ya pasado aceptado → «el más próximo primero».
4. Sin redondeo ni tope de puntos → «negativo y enorme».
5. Argumentos aceptados → «argumentos ajenos aceptados».

## Criterios de aceptación

| Criterio | Cómo quedó demostrado |
|---|---|
| Clienta verificada ve su saldo y su valor en pesos | «verificada con saldo»: 1.470 puntos → 11.025.000 centavos, texto con `1.470` y `$110.250`; tramo `$110.000` y enlace; «saldo que no alcanza ningún tramo» (999 → $74.925, sin canje) |
| Sin verificación solo se explica el programa | «sin verificar: igual con y sin puntos» (`===`, cero lecturas de datos, sin cifras ni enlaces, menciona iniciar sesión); «identidad inválida equivale a no verificada» (9 valores); «vínculo solo por código» |
| Camino normal y adverso, sin residuos ni orden | 13 escenarios con dobles, dos pasadas (la segunda invertida), sin base ni red |

Casos pedidos: saldo 0 y deuda negativa; vencimientos (orden, tope de 3, vencido fuera, fecha en Bogotá, entero o fecha); fallo del sistema de puntos (8 formas); redondeo (igual que `points_to_currency` en 12 saldos; delegado con `1234.5`, `0.005`, `249999.995`, texto, inválidos, excepción); saldo enorme (`PHP_INT_MAX`, `10**15`, tope exacto 1.000.000.000 = `$75.000.000.000`); datos manipulados (vencimientos, tramos, enlace con `javascript:`, http, saltos, marcado, largo).

## Lo que no se pudo probar

- **WordPress y el plugin reales.** `bsc_bp_get_balance`, `points_to_currency` y `config/coupons.php` se reproducen con dobles; la prueba compara contra la fórmula copiada, no contra el archivo del plugin. No existe aún el adaptador de Infrastructure que lee los cupones activos de WooCommerce.
- **`LinkThreads` real.** El doble de `customer()` modela lo que `recognise()` devuelve; la identidad verificada y el nonce ya los cubren CX04 y WEB03.
- **Con la salida de `ComposeReply` y `GroundingGuard`.** No se ejecutó el turno completo con esta herramienta (ver conexión).

## Plan de conexión (lo hace el coordinador)

1. **Textos:** registrar `points` en el compilador y en `MarkdownReplies::MARKERS` (arriba) y regenerar `generated/copy.php`.
2. **`ToolRegistry`:** hoy su constructor tiene tres herramientas y `ARGS`. Hay que añadir `PointsTool` como cuarto parámetro, `PointsTool::NAME => array()` en `ARGS` y la rama en el `match` de `run()`. Como `PointsTool` no acepta argumentos y el registro rechaza cualquier clave fuera de `ARGS`, el modelo no puede pasar identidad. La referencia sale como `t{n}b1`, `t{n}r1`, `t{n}e1`, `t{n}l1`.
3. **`Module`:** construir `PointsTool` **por turno** (la clienta depende del hilo):
   - `customer`: `fn() => $link_threads->recognise( $thread )`.
   - `balance`: `bsc_bp_get_balance`.
   - `tiers`: `require get_template_directory() . '/plugins/bubble-points/config/coupons.php'`.
   - `expiries`: cupones `shop_coupon` publicados con `_bsc_bp_user_id` = clienta, `usage_count` 0, fecha de expiración futura → `{owner, amount, expires_at}`, con `owner` = `_bsc_bp_user_id` entero.
   - `redeem_url`: `wc_get_account_endpoint_url( 'bubble-points' )` (el mismo que `LoyaltyReader::balance`).
   - `new PointsValue( 'points_to_currency' )` cuando la función exista (acepta cierre o nombre de función invocable); sin argumento si no.
4. **IA14, ítems `kind = 'points'`:** `ComposeReply` solo sustituye `[[price:REF]]` para `kind=product`, y `GroundingGuard` trata «puntos» como política que exige fuente. Dos opciones, a decidir con IA14: (a) que el `text` ya renderizado de los ítems `points` se use como respuesta directa del servidor (como la política de envío), o (b) ampliar `ComposeReply` para `[[price:REF]]` y la política de `GroundingGuard` a `kind=points`. Mientras no se haga una de las dos, no registrar la herramienta en producción.
5. **Canje en el enlace de compra:** la herramienta entrega el tramo (`r1`: puntos, valor y `url` de la cuenta). El canje sigue siendo `bsc_redeem_points` (POST con nonce y `request_id`, crea el cupón de 60 días) y el cupón se aplica al pagar. Conectarlo al enlace de compra (`PreparedLink`/`RedeemableLink`) es trabajo de esa pieza: el enlace llevaría a la cuenta o al checkout autenticado, no descuenta nada por sí mismo.

## Riesgo y reversión

- **Riesgo medio (identidad y fidelización).** El mayor es la conexión: si `customer()` se cableara a algo distinto de `recognise()`, se revelaría el saldo a una persona no verificada. La prueba fija el contrato (solo entero ≥ 1) y que sin él no hay lecturas.
- La equivalencia ($75 por punto) y el canje por tramos no coinciden exactamente: 1.470 puntos valen $110.250 por la tasa lineal pero el cupón es de $110.000. Ambas cifras se dicen tal cual; el texto no promete que el cupón valga la equivalencia.
- Si el plugin cambia de tasa y el montaje no pasa `points_to_currency`, el respaldo local diría otra cifra. Mitigación: pasarla siempre que exista.
- `NAME = 'points'` y la sección `login` explican el programa («sumas puntos con tus compras… cupón para una próxima compra»): texto aprobado, sin cifras ni plazos. Revisar el tono con negocio.
- **Reversión:** borrar los cuatro archivos y esta evidencia. Nada está conectado, así que sin cambios en `ToolRegistry`/`Module` no pasa nada. No hay migración ni interruptor.

## Ronda 2 (revisión CORREGIR)

Primero se incorporaron a `NEG05.php` los casos del script del revisor (equivalencia local contra la función real del plugin, tipos de saldo, fronteras de horizonte y de fecha en Bogotá, cupón ajeno) y los tramos pedidos; la prueba falló («saldo y canje viajan en el mismo ítem»). Después se corrigió.

| # | Hallazgo | Cambio | Prueba |
|---|---|---|---|
| 1 | Texto por tramos, no por equivalencia | Saldo y canje en **un solo ítem** `b1`. `redeem` («Puedes canjearlos por un cupón de $X (usa P puntos); los R restantes siguen en tu cuenta»), `exact` (R = 0, sin la parte final), `short` («Te faltan K para tu primer cupón de $Y», con el tramo mínimo leído de los tramos), `plain` (sin tramos legibles: solo el saldo), `zero` (explica cómo se ganan puntos, sin cifras). La equivalencia ×75 ya no se muestra. `price_cents` del ítem = valor del cupón del tramo (o `null`); `url` solo si hay canje. Se conserva la comprobación de que la regla de conversión es confiable: si falla, vacío. Marcadores nuevos: `rest`, `missing`. Secciones nuevas: `short`, `exact`, `plain`; se quitó `verified`. | «texto por tramos»: 999, 1.000, 1.469, 1.470 y 9.060 con texto exacto, importe, enlace y sin `$74.925`/`$110.175`/`$110.250`/`$679.500`; mínimo de otros tramos; «saldo enorme» (999.990.940 restantes) |
| 2 | Constructor de `PointsValue` | `Closure|string|null` validado con `is_callable`; una cadena no invocable lanza `invalid_rule`. Se guarda como cierre (`Closure::fromCallable`). Corregido el paso 3 de conexión. | `new PointsValue( 'points_to_currency' )` con la función extraída del archivo real del plugin: igual que la regla local en 6 saldos; `'no_existe_neg05'`, `''` y `'Clase::noExiste'` rechazadas |
| 3 | Cupones de otra clienta | Cada vencimiento trae `owner` (entero) y `upcoming()` descarta los que no coinciden (también `'7'`, `null` o ausente). El adaptador debe filtrar por `_bsc_bp_user_id`, publicado, `usage_count` 0 y fecha futura; el descarte de la herramienta es la segunda barrera. | «cupones de otra clienta»: dueña 99, `'7'`, `null`, ausente y propia; otra clienta verificada ve solo los suyos |
| 4 | Horizonte | 62 días (`5356800` s). | «horizonte de vencimientos»: 60 d y 62 d dentro; 62 d + 1 s, ahora y cinco años fuera; +1 s dentro |
| 5 | Dependencias de conexión | Ver abajo. | — |
| 6 | Un solo archivo de textos | Se mantiene. | «textos fuente y capas»: cada sección usa exactamente sus marcadores (`login` y `zero` ninguno; `short`: missing, points, redeem_value; `redeem`: points, redeem_points, redeem_value, rest; `exact`: sin rest; `plain`: points; `expiry`: date, value) y la unión coincide con la lista del compilador |

### Dependencias para la conexión (hallazgo 5)

- **Enlace de canje:** el `url` del ítem `b1` (cuenta, sección Bubble Points) no pasa hoy por `[[url:REF]]`, que solo sirve para productos. Lo resuelve quien conecte: o `[[url:]]` acepta `kind=points`, o el enlace se anexa por el servidor al texto ya renderizado.
- **IA14, decisión del coordinador:** opción (b) mínima. Aceptar `points` solo en `[[kb:REF]]` (`ComposeReply.php:448` y `GroundingGuard.php:208`), sin ampliar la regex de política ni `[[price:]]`. Lo hará quien conecte. Con esto el texto del ítem (`text`) es lo que cita el redactor.

### Comandos y resultados (ronda 2)

```
bash tools/chat-test.sh NEG05 IA14 F03   → Pasaron 3 de 3.
bash tools/chat-test.sh                  → Pasaron 94 de 94.
bash tools/chat-test.sh --php -l <3 PHP> → sin errores de sintaxis
phpcs --standard=phpcs.xml.dist <2 src>  → sin errores ni avisos
phpstan analyse -c phpstan.neon <2 src>  → [OK] No errors
NEG05: 15 escenarios en dos pasadas; LF en todos los archivos; git diff --check sin salida
```

Una ejecución intermedia de la suite completa dio 24 fallos por `mysqli_report`/`curl`/`crypto` no cargados: otras fichas corrían `chat-test.sh` en paralelo y reescriben el `php.ini` compartido. Al repetirla, 94 de 94. El script del revisor (`atk.php`) corre sin diferencias de equivalencia (`diffs=0`).

## Integración del coordinador

**Revisión estándar**
- Ronda 1: CORREGIR. Hallazgos:
  - la equivalencia contradecía el cupón;
  - el plan de conexión lanzaba un TypeError;
  - los cupones no se filtraban por dueña;
  - el horizonte era de 5 años.
- Ronda 2: se aplicaron los puntos tal como se pidieron. Sin hallazgos abiertos de gravedad media o alta, el coordinador cierra sin otra ronda y lo deja registrado aquí.

**Decisión del coordinador.** El texto muestra solo lo canjeable por tramos, nunca la equivalencia ×75.

**Textos registrados.** `points` (`points`, `value`, `date`, `redeem_points`, `redeem_value`, `rest`, `missing`).

**Pendiente de conexión**
- Registrar `PointsTool` en `ToolRegistry`.
- IA14, opción (b) mínima: `points` solo en `[[kb:REF]]`.
- Enlace de canje: `[[url:]]` hoy solo sirve para productos.
- Adaptador real de cupones: filtrar por `_bsc_bp_user_id`, publicado, `usage_count` 0 y fecha futura.
