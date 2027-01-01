# BSC MCP

El servidor está en WordPress y ofrece ocho informes de producción. Para consultar la tienda desde este proyecto, usa las herramientas de `bsc_production`. Si una sesión anterior no las muestra, usa el cliente REST de PowerShell. Ambos funcionan sin navegar por el administrador.

## Consultas

| Herramienta | GET bajo `/wp-json/bsc-mcp/v1/` | Resultado |
|---|---|---|
| `bsc_status` | `status` | Hora de la tienda, zona, moneda, versión y funciones disponibles |
| `bsc_sales` | `sales?from=2026-12-01&to=2026-12-29` | Pagos verificados, devoluciones, neto y ticket promedio por día y canal. Cobertura de GA4 en pedidos web |
| `bsc_orders` | `orders?from=2026-12-01&to=2026-12-29` | Pedidos creados agrupados por estado actual, canal y estado de Wompi |
| `bsc_products` | `products?from=2026-12-01&to=2026-12-29&limit=10` | Productos publicados por unidades vendidas antes de devoluciones. Admite entre 1 y 50 |
| `bsc_inventory` | `inventory?state=low&page=1` | Catálogo publicado sin talleres. Incluye SKU, precio y existencias por ubicación cuando están disponibles |
| `bsc_carts` | `carts` | Conteos actuales de carritos conservados por BSC. Las categorías pueden solaparse |
| `bsc_funnel` | `funnel?from=2026-12-01&to=2026-12-29&page=1` | Actividad web agregada, pedidos web por origen, dispositivo y envío, unidades por producto y canal |
| `bsc_reconciliation` | `reconciliation?from=2026-12-01&to=2026-12-29&page=1` | Verificación agregada de transacciones conocidas en pedidos web Wompi por fecha de creación. Suma las páginas hasta que `next_page` sea nulo |

En `bsc_funnel` los eventos de navegación no son sesiones ni usuarios únicos. El inicio de checkout puede incluir una visita con carrito vacío. Los grupos de `web` cuentan pedidos por creación, con su estado de pago actual en la moneda de la tienda. Los importes sin verificar pueden incluir reintentos. No los sumes a la facturación. Las unidades pagadas en `items` siguen la fecha de pago. Las unidades añadidas son cantidades y pueden diferir del número de acciones de añadir. Sigue `next_page` y une los productos por ID con inventario. Los totales son del período completo y se repiten en cada página. El informe omite consultas de búsqueda individuales, identificadores de persona y eventos de compra sin verificación.

Para «hoy» o «ayer», consulta primero `bsc_status`. Usa fechas inclusivas en la zona de la tienda. Cada consulta admite hasta 93 días y 3000 registros por conjunto. Para períodos más largos, usa intervalos sin solapamiento y vuelve a calcular el ticket medio con los totales.

Los pagos se atribuyen a su fecha de cobro y las devoluciones a su propia fecha. El bruto incluye el total cobrado del pedido. El ticket medio divide el bruto por el número de pedidos pagados. El desglose de productos usa el importe de las líneas sin impuestos ni envío. Las ventas omiten otras monedas y pagos sin verificar. El informe de pedidos agrupa por fecha de creación, incluso cuando el pago fue posterior. Wompi requiere una aprobación registrada que coincida con la transacción. Se omiten los pedidos marcados como pruebas de Wompi.

En inventario, `counts` es global y `matched` corresponde al filtro. Sigue `next_page` hasta recibir `null`. Cada página contiene hasta 50 productos. Los estados son `out` (agotado), `low` (1 a 5 unidades), `available` (más de 5) y `untracked` (sin recuento). Usa `all` para incluirlos todos. Un valor nulo de bodega o tienda indica que no hay desglose disponible.

```powershell
.\tools\bsc-report.ps1 status
.\tools\bsc-report.ps1 sales -From 2026-12-01 -To 2026-12-29
.\tools\bsc-report.ps1 inventory -State low -Page 1
.\tools\bsc-report.ps1 funnel -From 2026-12-01 -To 2026-12-29 -Page 1
.\tools\bsc-report.ps1 reconciliation -From 2026-12-01 -To 2026-12-29 -Page 1
```

## Conciliación de Wompi

El informe utiliza el [seguimiento oficial de transacciones](https://docs.wompi.co/docs/colombia/seguimiento-de-transacciones/) desde el servidor. La credencial permanece en la pasarela. Solo se permite una consulta GET por identificador conocido. El cliente no puede elegir identificadores de transacción ni destinos. La consulta no invoca la conciliación que modifica WooCommerce.

Cada página incluye hasta cuatro pedidos web. Se prueban hasta tres identificadores distintos por pedido a partir de los campos de pago, la aprobación, el intento en espera y los mensajes internos del módulo. Se inspeccionan las últimas 51 notas internas. Una página con consultas fallidas o con historial truncado informa `incomplete`. El presupuesto de consultas al proveedor por página es de 15 segundos más la última petición. La caché temporal conserva solo el resultado agregado.

- `totals` cuenta pedidos una sola vez. `attempts` cuenta las transacciones consultadas y `retries` cuenta pedidos con varios identificadores. Los motivos de rechazo se agrupan en autenticación, rechazo del usuario y motivo sin precisar.
- `no_id` significa que WooCommerce no conserva un identificador consultable. No acredita que el cliente haya abandonado. `unknown` incluye los casos que requieren nueva consulta. Los enlaces independientes quedan fuera del conjunto. No se suman al canal web.
- Revisar `approved_not_recorded`, `multiple_approved`, `mismatch` y `voided` en el portal y la tienda antes de actuar. El informe nunca vuelve a cobrar, reembolsa, cambia estados ni envía mensajes.

## Cierre y alertas locales

En Windows, `node tools/bsc-daily-close.cjs` usa el último día completo de Colombia. Se puede pasar la fecha, una meta mensual en pesos y la ruta al JSON anterior del mismo día. Conservar estos archivos fuera del repositorio. Si se dispone del informe de `tools/bsc-ga4-daily.cjs`, indicar su ruta en `BSC_GA4_DAILY_FILE`. Se leen solo contadores conocidos. Sin este archivo, `ga4` queda en nulo.

El resultado separa pedidos creados de cobros web netos, compara el mismo día de la semana anterior e indica si el día está incompleto. Una conciliación ausente, inválida o de más de 40 páginas queda en nulo. No se infiere cero ventas de una consulta fallida.

Los umbrales iniciales sirven para investigar. Al cerrar el día se señalan 10 inicios sin pedido, 100 vistas de ficha sin adiciones o una caída de vistas superior al 70 % frente a una base de al menos 100. Con cinco pedidos de Wompi o más, se revisa un 60 % sin ID o un 50 % de rechazos y errores. Una aprobación sin reflejar justifica revisión por sí sola. Con GA4 se señalan cinco errores a partir de diez inicios o cinco aceptaciones sin señales del módulo. Estos conteos incluyen eventos repetidos y requieren contrastar el consentimiento.

El equipo de operación revisa las discrepancias de pago. El de tienda investiga interrupciones y falta de medición. El JSON agrupa avisos activos, nuevos y resueltos al repetir el corte. La herramienta no programa ejecuciones ni envía avisos externos.

Desde la versión 1.3.0, `sales.ga4_delivery` agrupa por separado el estado de los envíos de compras y devoluciones web. Depende de las funciones de cobertura del tema. Un valor nulo indica que el tema aún no proporciona esos totales. Los recuentos excluyen identificadores del navegador, del pedido y de la transacción. Los pedidos sin diagnóstico previo conservan el estado `no_context`. La respuesta HTTP favorable acredita la recepción del envío, sin garantizar su procesamiento en Google.

La versión 1.4.0 añade `reconciliation.no_id_stages` y `age_groups`. La etapa indica la última evidencia del servidor, con permiso. Preparar el módulo no demuestra que haya llegado al teléfono. Los grupos de pedidos con al menos 24 horas o siete días muestran su estado actual y se solapan. Suma las páginas de conciliación una sola vez.

### Repetir el corte del checkout

En el perfil de Windows autorizado, elige una fecha de Colombia. Deja pasar dos días completos después de esa fecha para comparar entregas. Estos comandos conservan el informe de GA4 y los dos cierres en una carpeta temporal privada. No subas los JSON al repositorio.

```powershell
$dia = '2026-12-27'
$dir = New-Item -ItemType Directory -Path (Join-Path $env:TEMP ([guid]::NewGuid().ToString('N')))
$anterior = $env:BSC_GA4_DAILY_FILE
try {
    $env:BSC_GA4_DAILY_FILE = Join-Path $dir.FullName 'ga4.json'
    node tools/bsc-ga4-daily.cjs $dia 1 --segments | Set-Content -Encoding utf8 $env:BSC_GA4_DAILY_FILE
    if ($LASTEXITCODE) { throw 'Falló la lectura de GA4' }
    node tools/bsc-daily-close.cjs $dia | Set-Content -Encoding utf8 "$dir/primero.json"
    if ($LASTEXITCODE) { throw 'Falló el primer cierre' }
    node tools/bsc-daily-close.cjs $dia - "$dir/primero.json" | Set-Content -Encoding utf8 "$dir/segundo.json"
    if ($LASTEXITCODE) { throw 'Falló el segundo cierre' }
    node tools/bsc-checkout-coverage.cjs $dia
} finally {
    $env:BSC_GA4_DAILY_FILE = $anterior
}
```

Compara los pagos web, los estados de Wompi y `alerts.new`. Si las fuentes siguen iguales, el segundo corte conserva los totales y no abre avisos repetidos. Una respuesta tardía del banco puede cambiar el resultado. La última consulta vuelve a leer GA4 y la tienda.

| Señal | Interpretación y revisión |
|---|---|
| `checkout_volume` | `low` indica menos de diez inicios en tienda. `unavailable` indica actividad ausente y `partial` corresponde al día en curso. |
| `analytics_incomplete` | GA4 sin filas, con recortes o con zona incompatible. Se omite la diferencia con WooCommerce. Los avisos anteriores sin evidencia suficiente se conservan en `alerts.unobserved`. |
| `no_form_validations` y `no_order_acceptances` | Investigar diez inicios sin validación local o cinco validaciones sin aceptación. Contrastar los códigos de error con la creación de pedidos. |
| `delivery_unverified` | Revisar envíos inciertos, configuración y contexto. `no_receipt` indica que faltó el comprobante de permiso y `no_client` que no se obtuvo el identificador de Google. Ambos pueden impedir el envío del servidor. `no_context` carece de diagnóstico. El rechazo o retiro del permiso por sí solo no activa el aviso. |
| `purchase_delivery_gap` | Después de dos días completos hay envíos HTTP aceptados y el total de compras observado difiere. Revisar también la emisión desde el navegador. La igualdad de totales no acredita una sesión individual. |
| `widget_stages` y `wompi.known_transactions` | La primera cifra desglosa acciones de navegador con permiso. La segunda cuenta intentos de referencia, importe y moneda coincidentes. Los reintentos no suman pedidos. Los enlaces independientes siguen fuera del cruce. |
| `attribution` | Revisar por separado dispositivo, navegador, fuente, canal de sesión, variantes de la campaña de Instagram y unidades por producto. Los grupos se solapan. Consultar `excluded_rows` y los estados de cobertura antes de interpretar un cero. |

En `funnel`, `cart_days` cuenta días con los nuevos contadores y `cart_windows` describe las capturas conservadas que ya cumplen cada plazo. El dato es global del período y se lee una sola vez, aunque haya varias páginas de productos. Consulta [el método y los límites del tablero](panel-google.md). El complemento se distribuye por separado del tema.

## Instalación y revocación

1. Empaqueta [plugins/bsc-mcp](../plugins/bsc-mcp) como carpeta raíz `bsc-mcp/` de un ZIP. Instálalo y actívalo como plugin independiente en WordPress. El tema solo carga módulos con `index.php`, por lo que actualizar el tema no activa ni actualiza este plugin.
2. En el perfil de Windows de confianza, ejecuta [tools/bsc-mcp-setup.ps1](../tools/bsc-mcp-setup.ps1). Conserva la credencial existente si ya está creada. El script muestra solo la huella pública. Mantén los archivos de `%LOCALAPPDATA%\BSC\mcp` fuera del repositorio. El token se cifra con DPAPI para ese usuario. Otros procesos que corran como ese usuario podrían utilizarlo.
3. En [Herramientas → BSC MCP](https://bubblesskincare.com/wp-admin/tools.php?page=bsc-mcp), registra la huella `sha256:…` y pulsa **Autorizar solo lectura**. Solo se admite una huella activa. **Revocar acceso** la borra inmediatamente. Desactivar el plugin también la borra.
4. Incorpora la sección generada en `%LOCALAPPDATA%\BSC\mcp\config.toml` al archivo local `.codex/config.toml` del proyecto de confianza. Conserva cualquier otra sección existente. Verifica con `codex mcp get bsc_production` y consulta `bsc_status` en una sesión nueva. Una ejecución en la nube requiere su propia configuración de acceso.
5. Para sustituir una credencial, revócala primero, mueve el archivo cifrado `production.dpapi` fuera de la carpeta y repite el alta. No ejecutes el asistente de cabeceras directamente en la consola porque su salida contiene la clave.

## Operación

El transporte MCP usa POST en `https://bubblesskincare.com/wp-json/bsc-mcp/v1/mcp`. Tanto REST como MCP exigen HTTPS y la cabecera `Authorization: Bearer …`. No se aceptan credenciales por URL, cookies de administrador ni solicitudes de navegador con `Origin`. Mantén las rutas fuera de la caché de página y asegúrate de que el servidor reenvía la cabecera de autorización. Las respuestas incluyen `Cache-Control: private, no-store`.

El plugin no modifica pedidos, precios, productos ni clientes. WordPress conserva la huella, una caché interna de informes de 60 segundos y un contador orientativo de 60 consultas por minuto. Cada consulta de informe autenticada registra el nombre, transporte y código de resultado en el registro de PHP. Los informes no incluyen fichas individuales de clientes, direcciones, notas ni identificadores de transacción. Trata los nombres y SKU como datos de catálogo.

Un 401 indica que falta autorización. Un 403 puede indicar que WordPress no reconoce HTTPS o que se recibió una cabecera de origen. Un 429 indica que se alcanzó el límite del minuto. Ante un fallo de informe no interpretes el resultado como cero.

Las pruebas locales usan una huella efímera y requieren la instalación `bsc.local` con WooCommerce y el tema BSC.

```powershell
$env:BSC_LOCAL_INTEGRATION = '1'
php tests/bsc-mcp-integration.php
```
