# Panel privado de Bubbles

El archivo local `%LOCALAPPDATA%\BSC\panel\Bubbles.html` contiene importes, inventario e indicadores comerciales. Se puede abrir sin conexión. Mantén el archivo fuera de WordPress, de Git y de carpetas compartidas. Si lo dejas abierto, vuelve a cargarlo para ver el último corte.

## Cómo funciona

El servidor oficial [Google Analytics MCP](https://developers.google.com/analytics/devguides/MCP) se ejecuta localmente mediante stdio. Solo acepta las consultas de informes, tiempo real y embudo para la propiedad de Bubbles. Cada consulta recibe en memoria un permiso de lectura del perfil de Windows. El cliente del panel comprueba que el servidor no anuncie herramientas de escritura. La tienda usa su propio acceso de lectura a BSC. Los datos comerciales y de stock se unen aquí en el equipo. Las cifras de WooCommerce no se suben a Analytics.

El instalador copia una versión fija del código en `%LOCALAPPDATA%\BSC\panel\runtime`. Los cambios futuros del tema no se ejecutan automáticamente en la tarea. La tarea de Windows **BSC - Panel de Google** se ejecuta a las 08:00 y a las 17:00 en Colombia y al iniciar sesión. Omite un corte de menos de dos horas. Se necesita conexión y una sesión del usuario en este equipo. Los fallos permiten dos reintentos con 15 minutos de separación. El monitor independiente de Apps Script sigue activo en Google.

## Lectura del tablero

- **Ventas** muestra el importe bruto menos devoluciones y los pagos web por fecha de cobro. El ticket usa el bruto. El resumen del día es provisional.
- **Embudo** usa usuarios activos de la secuencia cerrada de GA4 que empieza en `view_item`. El guion indica ausencia de datos o de base para el cálculo. Las acciones de BSC admiten repeticiones. La tabla de dispositivos separa los pedidos web por fecha de creación y cuántos se pagaron. La tabla de Wompi incluye todos los canales con esa pasarela y muestra su estado actual. Una cancelación por sí sola no permite saber si el cliente desistió.
- **SEO** compara dos cortes de igual duración, sin mezclar clics de Search Console y sesiones de Google Analytics. Los dos últimos días completos se dejan para procesamiento. Search Console usa el horario del Pacífico.
- **Redes sociales** separa la fuente de sesión de GA4 del origen de los pedidos web. Los dos últimos campos corresponden a pedidos creados durante el intervalo y a los que ya tienen pago en esa cohorte. Los enlaces UTM identifican la pieza de la campaña `bsc_catalogo`. Nunca se usan para navegar dentro de la web.
- **Productos** usa las páginas del embudo y del inventario de BSC, con unión por producto. Las ofertas del catálogo público pueden corresponder a presentaciones diferentes. El cruce de marcas busca posibles errores. La aprobación de cada oferta se confirma en Merchant Center.
- **Observabilidad** registra dos comprobaciones públicas de HTML al generar el archivo, además de los errores y las etapas medidos por GA4. El tiempo de descarga local es distinto de una medición en PageSpeed. El monitor en Google tiene su propio registro de ejecuciones.
- **Diagnóstico** señala discrepancias, descensos y oportunidades para que se puedan investigar. No modifica la tienda ni inicia campañas.

## Conciliación de compras

En **Observabilidad → Del pago a Google Analytics** compara los pagos web verificados por fecha de cobro con el estado del envío y con `purchase`. BSC MCP ofrece el informe de entrega desde la versión 1.3.0. Para todos los desgloses de esta guía instala el complemento independiente BSC MCP 1.4.0 y actualiza el tema. Los pedidos anteriores al cambio pueden carecer de motivo.

1. En una visita con permiso de analítica comprueba la secuencia de ficha, carrito, inicio del pago y envío. Al aceptar el formulario, `checkout_accepted` y `add_payment_info` describen el paso hacia Wompi. Una apertura del widget no acredita un cobro.
2. WooCommerce conserva los identificadores permitidos. Si falta el del navegador, la página de pago o la confirmación de Wompi pueden recuperarlo durante 30 minutos con el mismo comprobante de permiso y la clave del pedido. Un cambio de permiso cancela la recuperación.
3. Al verificar el cobro, el servidor programa `purchase` incluso si se cierra el navegador. La referencia estable es `transaction_id`. El valor de productos descuenta promociones y separa impuestos y envío. Compara estos componentes con el desglose del pedido antes de contrastarlos con el total pagado.
4. En el primer pago real con permiso, revisa [BSC → Conversión](https://bubblesskincare.com/wp-admin/admin.php?page=bsc-conversion&range=today) y las acciones `bsc_ga4_deliver_order_event`. Confirma una única transacción en COP en GA4 tras el procesamiento. Una respuesta HTTP 2xx por sí sola es insuficiente. Si falta, revisa las credenciales del flujo, la cola y el registro técnico `bsc-ga4` sin copiar claves.
5. Conserva WooCommerce como registro de los ingresos. No reconstruyas compras sin permiso, no inventes identificadores y no cambies fechas de pagos antiguos para subirlos a Google. Consulta [Measurement Protocol](https://developers.google.com/analytics/devguides/collection/protocol/ga4/reference) y [deduplicación de transacciones](https://support.google.com/analytics/answer/12313109?hl=es).

## Dónde se detiene una compra

En **Embudo** compara los usuarios de GA4 en secuencia, las acciones de la bolsa y los pedidos de Wompi por separado. Sin cobertura, el panel omite el desglose o muestra un guion. El historial marcado como convertido antes de la corrección queda fuera de los pagos verificados.

| Si observas este patrón | Qué comprobar primero |
| --- | --- |
| El producto entra a la bolsa y aparece `quantity_only` | Reproduce la ficha en el mismo ancho de pantalla. Verifica si se ve el botón de pago o queda cubierto. |
| Hay clics en pagar y pocas aperturas del formulario | Compara los usuarios que avanzan en el embudo y comprueba si se perdió la sesión al cambiar de navegador. Los clics repetidos no equivalen a compradores distintos. |
| Se repiten errores de destino o de tarifa | Reproduce la selección de departamento y ciudad y comprueba el tiempo de cotización. Una salida posterior a ver el coste no demuestra que el precio fuera la causa. |
| Wompi aparece preparado y falta la referencia | Contrasta carga, cierre y retorno en el mismo período. Si falta evidencia del proveedor, conserva la causa como desconocida. |
| Hay cobro confirmado y falta `purchase` | Revisa permiso, captura de identificadores, cola y entrega. Confirma la transacción en Google antes de considerar un reenvío. |

Las ventanas de 30 minutos, 24 horas y 7 días empiezan en la última actualización de una captura con permiso. Solo incluyen registros conservados que ya cumplieron el plazo. Las capturas pertenecen a cuentas con autorización de recordatorio. Los visitantes sin captura quedan fuera. Los pagos posteriores se muestran también en su propia columna. El total puede cambiar por caducidad o actualización de la bolsa. Las ventanas describen el estado registrado y no equivalen a tiempo exacto de inactividad.

En **Observabilidad** las siguientes señales complementan los eventos de comercio. Usan las dimensiones de evento `placement` y `bsc_detail`. Los estados de pago existentes usan `checkout_stage`. Los valores se limitan al diccionario de [interacciones](../js/analytics-journey.js). No se graban sesiones ni se envían valores de formularios, pulsaciones individuales, cupones o claves de pago en estas señales.

| Pregunta | Eventos en GA4 | Cómo interpretarlos |
| --- | --- | --- |
| ¿Se veía el botón y qué pasó después? | `cta_visible`, `cta_click`, `cart_feedback`, `ui_friction` | Se comprueba al menos la mitad del área y el centro libre al inicio y tras un segundo, o al activar el control. Se deduplica por acción y estado en la página. Tres activaciones en dos segundos indican posible fricción. |
| ¿Qué partes se consultaron? | `nav_select`, `section_visible`, `product_details_open`, `cart_quantity_change` | Contrasta secciones visibles y abiertas con cambios confirmados. La visibilidad solo estima exposición. |
| ¿Fallan las sugerencias o tarda la tienda? | `search_submit`, `search_response`, `action_timing`, `step_duration`, `web_vital` | Las duraciones se agrupan en intervalos. El tiempo activo excluye pestañas ocultas y pausas de más de 30 segundos. El tiempo hasta Wompi usa una marca temporal de la misma pestaña válida dos minutos. LCP, INP y CLS usan [web-vitals de Google](https://github.com/GoogleChrome/web-vitals) 6.2.3 alojado en el tema. |
| ¿Hay problemas con contacto, dirección o envío? | `checkout_section`, `shipping_quote`, `checkout_field_error`, `checkout_retry` | Compara inicio, validación, tarifas, fallos y reintentos por bloque. Nunca se pide completar un campo por motivos de medición. |
| ¿Se pudo iniciar el pago? | `wompi_load`, `wompi_action`, `checkout_resume` | Contrasta carga, apertura solicitada, consulta y regreso con la conciliación. Un regreso a la pestaña no prueba un pago. |

Al revisar, verifica consentimiento aceptado y rechazado, navegador interno y externo, carga bloqueada, regreso, notificación tardía y repetida. Comprueba una compra real autorizada después del despliegue. No marques señales de navegación como ventas. No se envía un evento de abandono al salir de una página.

## Mantenimiento

Desde la carpeta del tema y con los permisos locales de BSC y GA4 ya configurados, usa Windows PowerShell para instalar o actualizar después de revisar el código. Para una primera instalación indica un Python 3.10 o posterior con el parámetro `-Python`. La versión comprobada usa Python 3.12 y Node 25.

```powershell
.\tools\google\install.ps1
Start-ScheduledTask -TaskName 'BSC - Panel de Google'
Get-ScheduledTaskInfo -TaskName 'BSC - Panel de Google'
Get-Content "$env:LOCALAPPDATA\BSC\panel\estado.json"
```

Para actualizar a mano sin esperar dos horas, ejecuta `node tools/google/update.cjs`. Evita la repetición inmediata para respetar la cuota de la tienda. Para pausar la tarea, usa `Disable-ScheduledTask -TaskName 'BSC - Panel de Google'`. Para reanudarla, usa `Enable-ScheduledTask` con el mismo nombre. Se conserva el último informe válido si falla una fuente principal. Un corte parcial señala expresamente los datos que no pudieron verificarse. Si hay problemas de autorización, revisa la conexión de lectura de GA4 y el emparejamiento del MCP de BSC. No guardes tokens en el archivo HTML, la configuración ni el repositorio.

Para Codex se usa la entrada local `bsc_google_analytics` de `.codex/config.toml`, con el intérprete del entorno privado y los argumentos `-I -X utf8`, la ruta absoluta a `runtime\google\analytics_mcp_stdio.py` y la ruta absoluta a Node. El proceso programado es independiente de la aplicación Codex.

## Señales nuevas en la tienda

El panel lee estos eventos una vez que la versión del tema que los emite llega a producción. Un cero anterior a ese momento no permite inferir falta de interés. Validar con consentimiento en una propiedad de prueba y comprobar después la primera compra real consentida. Mantener el flujo de revisión de [DEPLOYMENT.md](../DEPLOYMENT.md).

| Acción | Evento | Interpretación |
| --- | --- | --- |
| Portada | `view_promotion`, `select_promotion` | Visibilidad desde el 50 % de un banner y clic en su botón |
| Búsqueda | `search_no_results`, `back_in_stock_request` | Sin coincidencias o reposición por WhatsApp. El clic mide intención y puede coincidir con `whatsapp_click` |
| Sugerencias | `search_result_select`, `search_suggestions_error` | Selección o error de carga |
| Catálogo | `catalog_filter_apply`, `catalog_sort_change`, `catalog_no_results`, `catalog_load_error` | Filtros, orden, resultados vacíos y fallos |
| Ficha y bolsa | `product_option_select`, `product_option_required`, `cart_add_error` | Elección de opción, opción pendiente y rechazo de la adición |
| Cupones | `coupon_result` | Aplicado, rechazado o error de red |

Las dimensiones de evento son `bsc_detail`, `placement` y `checkout_stage`. El panel acepta categorías cerradas. No incorpora el texto de búsquedas, códigos de cupón, direcciones de clientes ni identificadores de transacciones.
