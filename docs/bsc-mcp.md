# BSC MCP

El servidor está en WordPress y ofrece siete informes de producción. Para consultar la tienda desde este proyecto, usa las herramientas de `bsc_production`. Si una sesión anterior no las muestra, usa el cliente REST de PowerShell. Ambos funcionan sin navegar por el administrador.

## Consultas

| Herramienta | GET bajo `/wp-json/bsc-mcp/v1/` | Resultado |
|---|---|---|
| `bsc_status` | `status` | Hora de la tienda, zona, moneda, versión y funciones disponibles |
| `bsc_sales` | `sales?from=2026-12-01&to=2026-12-29` | Pagos verificados, devoluciones, neto y ticket promedio por día y canal |
| `bsc_orders` | `orders?from=2026-12-01&to=2026-12-29` | Pedidos creados agrupados por estado actual, canal y estado de Wompi |
| `bsc_products` | `products?from=2026-12-01&to=2026-12-29&limit=10` | Productos publicados por unidades vendidas antes de devoluciones. Admite entre 1 y 50 |
| `bsc_inventory` | `inventory?state=low&page=1` | Catálogo publicado sin talleres. Incluye SKU, precio y existencias por ubicación cuando están disponibles |
| `bsc_carts` | `carts` | Conteos actuales de carritos conservados por BSC. Las categorías pueden solaparse |
| `bsc_funnel` | `funnel?from=2026-12-01&to=2026-12-29&page=1` | Actividad web agregada, pedidos web por origen, dispositivo y envío, unidades por producto y canal |

En `bsc_funnel` los eventos de navegación no son sesiones ni usuarios únicos. El inicio de checkout puede incluir una visita con carrito vacío. Los grupos de `web` cuentan pedidos por creación, con su estado de pago actual en la moneda de la tienda. Los importes sin verificar pueden incluir reintentos. No los sumes a la facturación. Las unidades pagadas en `items` siguen la fecha de pago. Las unidades añadidas son cantidades y pueden diferir del número de acciones de añadir. Sigue `next_page` y une los productos por ID con inventario. Los totales son del período completo y se repiten en cada página. El informe omite consultas de búsqueda individuales, identificadores de persona y eventos de compra sin verificación.

Para «hoy» o «ayer», consulta primero `bsc_status`. Usa fechas inclusivas en la zona de la tienda. Cada consulta admite hasta 93 días y 3000 registros por conjunto. Para períodos más largos, usa intervalos sin solapamiento y vuelve a calcular el ticket medio con los totales.

Los pagos se atribuyen a su fecha de cobro y las devoluciones a su propia fecha. El bruto incluye el total cobrado del pedido. El ticket medio divide el bruto por el número de pedidos pagados. El desglose de productos usa el importe de las líneas sin impuestos ni envío. Las ventas omiten otras monedas y pagos sin verificar. El informe de pedidos agrupa por fecha de creación, incluso cuando el pago fue posterior. Wompi requiere una aprobación registrada que coincida con la transacción. Se omiten los pedidos marcados como pruebas de Wompi.

En inventario, `counts` es global y `matched` corresponde al filtro. Sigue `next_page` hasta recibir `null`. Cada página contiene hasta 50 productos. Los estados son `out` (agotado), `low` (1 a 5 unidades), `available` (más de 5) y `untracked` (sin recuento). Usa `all` para incluirlos todos. Un valor nulo de bodega o tienda indica que no hay desglose disponible.

```powershell
.\tools\bsc-report.ps1 status
.\tools\bsc-report.ps1 sales -From 2026-12-01 -To 2026-12-29
.\tools\bsc-report.ps1 inventory -State low -Page 1
.\tools\bsc-report.ps1 funnel -From 2026-12-01 -To 2026-12-29 -Page 1
```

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
