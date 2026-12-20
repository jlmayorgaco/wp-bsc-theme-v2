# NEG09 · Demanda perdida y objeciones

Ejecutor: `sonnet-NEG09`. Rama `MVP2`, sin Git que cambie estado, sin red externa. No toqué `Module.php`, `Routes.php`, `Menu.php`, `Assets.php`, `Screens.php` ni `App.php`. No se marca como aprobada.

## Resumen

Dos lectores de solo agregados y una pantalla como subruta de Reportes (`#/reportes/demanda`):

- **`LostDemand`** lee el reporte `products` de BI10 (que ya cuenta chats distintos por producto: un chat que pidió tres veces el mismo producto agotado cuenta una). Lista los productos con `stock.missed`, ordenados por faltantes (empate por preguntas y luego por identificador), con participación en milésimas. Por período: `status` = `ok`, `none_missed` (cero real), `suppressed` (solo grupos pequeños), `no_data` (sin hechos).
  - Período sin hechos: `total: null`, nunca 0.
  - Productos que BI10 suprimió: no se nombran; se cuentan en `hidden` y el total pasa a ser un mínimo (`lower_bound`, la pantalla dice «46 o más»).
  - Muestra pequeña (`small`): menos de 30 chats (faltantes + preguntas visibles).
  - `periods()` parte un rango en períodos de N días (máximo 13) y cada uno se consulta por separado: un período sin datos no se mezcla con los demás.
- **`ObjectionReport`** lee el informe de guiones de BI12 (`ExperimentReport`: temas de lista cerrada `price, stock, shipping, payment, product, other`) y suma las versiones por tema. Si alguna versión llegó suprimida, el tema queda sin total (`null`, `hidden_versions`) y va al final; no se suma lo visible como si fuera todo. Las etiquetas fuera de la lista (p. ej. clínica) ya las descarta BI12 y aquí solo se informa cuántas (`rejected`). Estados: `ok`, `no_data` (sin episodios), `no_labels`, `suppressed`.
- **`routes/demand.php`** (sin manejador): `GET /demand/lost` (`from`, `until`, `days`, `channel`) y `GET /demand/objections` (`from`, `until`, `days`), ambas `bsc_chat_monitor`.
- **`Demand.jsx`**: filtros (desde, hasta, tamaño 7/14/28 días, canal solo para demanda perdida), tabla de períodos con «Ver», detalle de demanda perdida y de objeciones del período elegido (por defecto el último con datos). Cada parte falla por separado con «Reintentar» (404 → «todavía no tiene activa esta parte»); 401/403 → pantalla de permiso. Todo texto del servidor entra como texto de React.

Ninguna respuesta lleva texto de clientes, hilos ni episodios (la prueba lo comprueba).

## Archivos

| Archivo | Estado |
|---|---|
| `plugins/bsc-chat/src/Application/Analytics/LostDemand.php` | nuevo |
| `plugins/bsc-chat/src/Application/Analytics/ObjectionReport.php` | nuevo |
| `plugins/bsc-chat/routes/demand.php` | nuevo, sin manejador |
| `plugins/bsc-chat/app/src/sections/reports/Demand.jsx` | nuevo (`Demand`, `ReportsArea`) |
| `plugins/bsc-chat/app/src/index.jsx` | `'/reportes': ReportsArea` en lugar de `Reports` |
| `plugins/bsc-chat/app/src/sections/reports/Reports.jsx` | un enlace «Demanda perdida y objeciones» en la cabecera |
| `sass/plugins/bsc-chat/assets/css/app.scss` + `assets/css/app.css(.map)` | bloque `.bsc-dem*` |
| `plugins/bsc-chat/assets/app/app.js`, `.map`, `app.asset.php` | compilado |
| `plugins/bsc-chat/tests/integration/NEG09.php` | nuevo (17 escenarios, 3 pasadas) |
| `tests/e2e/smoke/bsc-chat-neg09.spec.js` | nuevo (15 pruebas × 3 proyectos) |
| `docs/chat-bsc/evidencia/NEG09.md`, `NEG09-capturas/` | esta evidencia |

## Comandos y resultados

```
bash tools/chat-test.sh NEG09 BI10 BI12 BI13 BI11 F09 APP01 APP05 HTTP01 HTTP02  → 9 de 10; falla F09 (ver abajo)
bash tools/chat-test.sh NEG09                                                    → Pasaron 1 de 1.
phpcs (phpcs.xml.dist) sobre LostDemand, ObjectionReport, demand.php             → sin hallazgos
php -l a los 4 PHP                                                               → sin errores
npm run build:app / lint:app-build / lint:scss / lint:stylelint / lint:inline-styles → verdes
playwright bsc-chat-neg09.spec.js (3 proyectos)                                  → 45 de 45
playwright bsc-chat-bi11 + bsc-chat-app05 (regresión)                            → 114 de 114
```

**F09 falla y no es de esta ficha:** `Routes::discover` rechaza `reports.php` («manejador no válido o sin resolvedor»; es el descriptor de BI10 que está sin seguimiento y con `ReportsController`). `demand.php` no aparece entre los rechazados (lo comprobé listando `rejected`). Lo dejo para quien conecte OPS05. No ejecuté la suite completa.

`lint:js` imprime líneas `OK`; una línea que contiene «error» es el nombre de `console-errors.spec.js`, no un fallo.

## Pruebas de integración (`NEG09.php`)

Con el `BuildReport` y el `ExperimentReport` reales sobre un almacén en memoria: varias consultas por un agotado agrupadas (6 chats aunque uno pidió 3 veces); orden estable; productos con 2 casos ocultos y total mínimo; producto solo preguntado no es faltante; filtro de canal; período sin datos → `no_data` y total `null`; cero real con hechos; solo suprimidos; muestra pequeña (con 40 chats ya no); series sin mezclar períodos; rangos/canales/respuestas fuera de contrato rechazados; objeciones por tema con pedidos (17 / 5 / 294 milésimas); tema con versión suprimida sin total; sin episodios vs. sin etiquetas; muestra pequeña de objeciones; sin texto ni identificadores; consultar no escribe; el descriptor pasa `Routes::discover(…, true)`. Corre directo, inverso y directo.

Hallazgo útil: BI10 oculta también el producto más pequeño visible cuando solo hay un grupo pequeño (`complement`), y BI12 oculta conversiones cuando el resto queda por debajo de 5. Los datos de prueba lo respetan a propósito.

## Capturas (`NEG09-capturas/`, revisadas con Read)

`neg09-1440-demanda`, `-objeciones`, `-error-404`, `-reportes-enlace`; `neg09-390-demanda`, `neg09-320-demanda`, `neg09-1536-demanda`; reales en bsc.local: `real-1440-demanda`, `real-390-demanda`. Sin desborde horizontal a 320, 390 y 1536. A 320 px los títulos de tabla (caption) quedan angostos pero legibles; cada celda apilada lleva su etiqueta (`data-label`).

**bsc.local (real):** la pantalla carga con el módulo actual; `GET demand/lost` y `demand/objections` dan 404 (esperado, sin conectar) y la pantalla muestra «Demanda perdida: El servidor todavía no tiene activa esta parte» con «Reintentar», sin desborde.

## Plan de conexión para OPS05

1. Crear los manejadores (por ejemplo `Http/DemandController` con `lost()` y `objections()`) y añadir `'handler' => array('class' => …, 'method' => …)` a cada entrada de `routes/demand.php`.
2. `lost`: validar `from`/`until`/`days`/`channel` y llamar a `new LostDemand( fn( $from, $until, $channels, $now ) => $build->build( 'products', $from, $until, $channels, $now ) )->periods( $from, $until, $days, $channel, $now )`. `objections`: `new ObjectionReport( fn( $from, $until, $now ) => $experiment->build( $from, $until, $now ) )->periods( … )`.
3. Responder `{ "periods": [ …salida de periods()… ] }` (la pantalla la exige: de 1 a 13 elementos, cada uno con `period.from`, `period.until`, `status` y `items` o `topics`). Los `InvalidArgumentException` → 400.
4. Ya existe la pestaña (`bsc-chat-reports`); no hay entrada nueva de menú. Si F09/APP01 cuentan rutas, suben en 2.

## Riesgos y lo no probado

- La pantalla se probó con un doble de servidor; el servidor real aún no responde estas rutas (404 verificado). Los lectores PHP se probaron con los reportes reales de BI10/BI12, pero no a través de HTTP.
- El reporte `products` identifica por `p{id}`/`v{id}`: la pantalla dice «Producto 100», sin nombre ni stock actual (no hay fuente aprobada en el contrato). Resolver nombres sería una mejora aparte.
- La demanda perdida cuenta chats que dijeron «sin existencias» según BI10; no distingue si el producto ya volvió a haber.
- Las objeciones solo incluyen conversaciones de compra con más de 7 días (madurez de BI12) y WhatsApp/Instagram; no filtran por canal.
- Sin contrato YAML propio (`contratos/NEG09.yaml`): la forma de la respuesta está en este documento.
- No ejecuté la suite completa ni Lighthouse/lectores de pantalla reales.

## Reversión

Borrar los archivos nuevos, restaurar `index.jsx` (`'/reportes': Reports`), quitar el enlace de `Reports.jsx` y el bloque `.bsc-dem*` de `app.scss`, y recompilar (`npm run build:app` y `sass … app.scss:app.css`).

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. La ficha se amplió con routes/demand.php (sin handler), el enlace en Reports.jsx y su spec. Pendiente para OPS05: los handlers de demand y la respuesta {periods}. Pendiente: los nombres de producto, porque el reporte solo trae identificadores.
