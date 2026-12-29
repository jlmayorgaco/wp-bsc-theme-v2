# Plan de migración, pruebas y reversión

[Índice](README.md) · [Reglas](dominio.md) · [Modelo](datos.md) · [Operación](operacion.md) · [Flujo de despliegue del repositorio](../../DEPLOYMENT.md)

Este documento propone trabajo futuro. Solo se han inventariado el código y la estructura local, y probado el modelo lógico. El corte, los accesos a producción y las pruebas con proveedores siguen pendientes.

## Primera entrega recomendada

Construir una ficha de producto de solo lectura con variantes, precio, imágenes, visibilidad y stock disponible. El dominio expone `GetProductPage(slug, context)`. Dos implementaciones de `ProductReader` resuelven los mismos casos, una por Woo y otra por la proyección SQL. Comparar sus respuestas normalizadas con un conjunto fijo de producto simple, matriz color/tamaño, oferta, agotado, agotado parcial, oculto, sin imagen y producto de taller. Renderizar la misma respuesta con Blade o Next. La compra sigue apuntando al checkout actual. Esta entrega permite medir equivalencia, esfuerzo de adaptación y latencia antes de tomar una decisión sobre Rust.

### Contrato de la primera ficha

`GET /api/v1/products/{slug}` resuelve una ficha pública. En la API de catálogo y el buscador, el contexto se fija en el servidor. Ejemplo ficticio simplificado de una opción disponible a 90.000 COP tras oferta.

```json
{
  "data": {
    "id": "p_demo",
    "slug": "limpiador-demo",
    "title": "Limpiador de prueba",
    "currency": "COP",
    "from_minor": 9000000,
    "options": [
      {
        "id": "v_demo",
        "label": "100 ml",
        "regular_minor": 10000000,
        "price_minor": 9000000,
        "available": true
      }
    ],
    "images": []
  },
  "meta": {"request_id": "demo-2", "version": 4}
}
```

| Capa | Laravel | Rust | Next.js de extremo a extremo |
|---|---|---|---|
| Entrada | ProductController.show y ProductResource | handler get_product de Axum y ProductResponse | app/api/v1/products/[slug]/route.ts con GET |
| Aplicación | GetProductPage.handle | get_product_page | getProductPage |
| Puertos | ProductReader, AvailabilityReader | traits ProductReader y AvailabilityReader | interfaces ProductReader y AvailabilityReader del servidor |
| Persistencia | Product hasMany Variant, belongsToMany Term por product_terms. Variant hasMany StockBalance | ProductRow, VariantRow, TermRow y StockRow con SQLx | repositorio SQL y ensamblado de ProductPageDto en servidor |
| Presentación | catalog/show.blade.php | cliente HTTP o plantilla de servidor | app/product/[slug]/page.tsx y selector de opción en cliente |

Si Next es solo el frontend, llama al backend elegido desde la página y omite el segundo repositorio. Para evitar consultas por variante, cargar términos, matriz, activos y saldos en lotes por IDs. No enviar costo interno de compra, datos de cliente o notas de operación a la vista.

1. `WooProductReader` usa la API de producto y [funciones del tema](../../inc/woocommerce.php). Para el listado exige publicación y ausencia de archivo. Catálogo permite visibilidad visible/catalog y búsqueda visible/search. Verificar aparte acceso directo por URL y tratamiento de artículos técnicos.
2. `SqlProductReader` traduce la clave antigua a `variants.id`. La clave de matriz depende de color y tamaño normalizados. Guardar el vínculo anterior si se renombran. En opciones propias mostrar las habilitadas con existencias positivas y aplicar oferta si existe. Para variación nativa comprobar compra permitida y disponibilidad, incluyendo cantidad no gestionada. Respetar impuestos de visualización y [menor precio disponible](../../inc/product-price.php).
3. Caso de aceptación propuesto con dos tamaños. El de 50 ml a 70.000 está agotado. El de 100 ml dispone de dos unidades en bodega y una en tienda y baja de 100.000 a 90.000. La tarjeta debe mostrar desde 90.000 y la ficha debe permitir elegir 100 ml. Tras reservar las tres unidades, invalidar la proyección y rechazar una cuarta. Ninguna lectura debe generar una venta o enviar una promoción.
4. Comparar el DTO con la ficha real por identidad de opción, precio, disponibilidad, orden de medios, enlace, texto alternativo y URL canónica. Antes de abrir tráfico real, probar que el adaptador de carrito traduce cada ID a la opción Woo correcta y recalcula. Si hay diferencias, volver a leer desde Woo y guardar únicamente diferencias técnicas sin PII.

## Secuencia y autoridad de escritura

| Fase | Entregable y dependencia | Dueño durante el ensayo | Condición para pasar |
|---|---|---|---|
| 0. Línea base | Congelar revisión del tema y plugins, flags, tareas, versiones, diccionario, roles, rutas, ejemplos y métricas | WP/Woo | Copia restaurable, conciliación inicial, datos de prueba anonimizados, acceso a los canales y objetivos de recuperación acordados |
| 1. Base técnica | Contratos, IDs de origen, importador reanudable, auditoría, permisos, outbox, secretos y almacenamiento | WP/Woo. Nuevo backend solo proyecta | Dos cargas iguales no aumentan conteos, las diferencias se explican y no sale ningún mensaje |
| 2. Catálogo y contenido | Ficha piloto, después portada, buscador, filtros, CMS, SEO, feed y medios | Woo conserva edición y precios | Paridad por producto y URL, enlaces al carrito vigente y reversión por ruta ensayada |
| 3. Cuenta y relación | Puente de identidad, cuenta de lectura, formularios, CRM, quiz y consentimiento | Un emisor de sesiones. Cada formulario cambia de escritor por separado | Sin acceso cruzado, derechos de invitado preservados, recuperación y bajas comprobadas |
| 4. Cotización | Carrito, promociones, dirección, impuestos, tarifas, bundles y entradas en comparación silenciosa | Woo sigue cerrando pedidos | Importes y reglas coinciden en casos límite. Nueva cotización obsoleta se rechaza |
| 5. Comercio transaccional | Reserva, pedido, caja, abonos, cupos, cobro, devolución, puntos, recuperaciones y emisión de eventos | Transferencia coordinada de todos los canales que consumen el mismo stock | Prueba de concurrencia, cobro tardío, caída, reconciliación, restauración y reversión completa |
| 6. Operaciones y mensajes | Panel, entregas, guías, PDF, correos, seguimiento y Chat por canal, comenzando por lectura y simulación | Un consumidor por efecto. Hasta portar cada uno, adaptador al existente | Sin doble mensaje, guía o canje. Pendientes y permisos reconciliados con envío de prueba aislado |
| 7. Analítica y retiro | Métricas, BI, costos, importaciones, DW, histórico, baja de puentes y tareas WP | Un publicador por dataset y un receptor por integración | Cierre financiero cuadrado, recuperación ensayada y ausencia de consumidores o enlaces vigentes sin puente |

Las fases indican cuándo transferir autoridad. Todos los consumidores críticos, incluso los que todavía residan en WP, deben entender los eventos antes de cambiar el escritor. Si web, showroom, WhatsApp y taller usan el mismo saldo, migrarlos como grupo o hacer que todos invoquen el mismo InventoryService. No dividir el stock mediante reparto aleatorio de tráfico. No activar compras piloto sobre existencias reales sin esa garantía.

## Preparación y extracción

1. En ensayo inventariar instalación, prefijo, plugin efectivo, HPOS y sincronización, estados personalizados, opciones generadas por filtros, páginas publicadas, URL canónicas, plugins obligatorios, medios privados, entornos Wompi/Meta y periodicidad del programador. Obtener matriz de permisos efectivos por rol, usuario excepcional y recurso. Comparar contra [la evidencia local](README.md). Adaptar los [controles HPOS](origen/controles-hpos.sql) a las tablas habilitadas y ejecutarlos en una copia de ensayo. Documentar la resolución de cada excepción y repetir al finalizar la carga.
2. Crear copia consistente de la base y objetos, verificar restauración y registrar instante de corte T0, revisión de código y catálogo de archivos con tamaño y huella. Mantener fuera de Git los volcados, credenciales y PII. Usar un entorno sin salida a pagos, publicidad, envíos ni chat.
3. Extraer por lotes con orden estable. Para filas versionadas usar `(updated_at,id)` y solapamiento con deduplicación. Para opciones, metas, borrados y estados sin reloj fiable utilizar diario de cambios o instantánea comparada por huella. Una fecha de modificación del pedido no acredita todas las modificaciones de metadatos. Si no hay captura de cambios fiable, planificar pausa de escritura y segunda comparación completa.
4. Cargar en orden de dependencias. Primero usuarios, roles y permisos en modo desactivado, medios, taxonomías, catálogos, talleres, sedes y tarifas. Después perfiles, direcciones y consentimiento, pedidos y líneas, documentos de pago y devolución, asignaciones y saldos de apertura, reservas, cupones, puntos, canjes, CRM y campañas. Completar puentes de conversación, trabajos vivos, registros de entrega, proyecciones y analítica al final. Resolver ciclos en segunda pasada.
5. Para cada fila validar esquema y unidad, resolver mapa de ID, comparar revisión, escribir agregado y correspondencia en transacción, registrar rechazo con motivo sin datos sensibles y persistir cursor solo al confirmar. No invocar lógica de nueva venta, bienvenida, descuento de inventario, campaña ni webhook en importación histórica.
6. Conservar en cada lote conteos leídos, insertados, actualizados, omitidos, rechazados y pendientes, sumas por moneda y fecha, vínculos huérfanos y huella de salida. Ejecutar el mismo lote dos veces y reanudar un fallo intermedio. La segunda carga estable debe producir cero nuevas operaciones comerciales.

## Controles de aceptación

Los umbrales de este apartado son propuestos. Cualquier diferencia monetaria, de stock, permisos, cupos o puntos sin explicación impide cambiar el escritor. Acordar aparte el tiempo máximo de pausa, pérdida tolerable, latencia y duración de observación con datos de tráfico reales.

| Control | Comparación exacta o escenario | Referencia para preparar pruebas |
|---|---|---|
| Catálogo | Conteo por estado y tipo, relaciones válidas, SKU y matriz, visibilidad, precios, activos y enlaces. Paridad de búsquedas y vacíos | [ubicaciones](../../tests/product-location-code.php), [imágenes](../../tests/product-card-responsive-image.php), [SEO](../../tests/storefront-seo-integration.php) |
| Identidad | Login, alta directa y de checkout, usuario existente, invitado, verificación repetida, restablecimiento expirado, rol equivocado y sesión revocada | [checkout](../../tests/checkout-account-integration.php), [invitados](../../tests/guest-order-recovery-integration.php), [roles](../../tests/e2e/smoke/admin-roles.spec.js) |
| Carrito | Diferencia entre delta y cantidad absoluta, dos variantes, cambio de zona, descuentos, envío a 299.999 y 300.000 COP, cupón gratis y carrito mixto | [límites](../../tests/cart-stock-limit.php), [totales](../../tests/checkout-summary-total.php), [E2E](../../tests/e2e/smoke/checkout-edge-cases.spec.js) |
| Pedidos y pagos | Agrupar por fecha, moneda, canal, método, estado y evidencia. Cuadrar subtotal, descuentos, flete, impuestos, cargos, cobros, depósitos, saldos y reembolsos. Repetir retorno y webhook en ambos órdenes, ID alterno, importe incorrecto y servicio caído | [conciliación](../../tests/wompi-reconciliation.php), [integración](../../tests/wompi-woocommerce-integration.php), [estados](../../tests/order-payment-status.php) |
| Inventario y caja | Disponible, reservado y físico por sede/variante. Dos compradores por la última unidad, cancelación concurrente, nueva reserva de línea, devolución parcial repetida, encargo mixto y cierre de saldo duplicado | [stock](../../tests/order-stock-reuse.php), [showroom](../../tests/showroom-integration.php), [concurrencia](../../tests/production-concurrency.php) |
| Fidelidad | Por cliente, apertura + suma de movimientos desde apertura = saldo. Verificar pasivo de cupones vivos, pagos no acreditados, vínculo tardío y canje concurrente | [regresiones](../../tests/bubble-points-regressions.php), [panel](../../tests/e2e/smoke/admin-bubble-points.spec.js) |
| Talleres | Cupos por turno, última plaza, lista de aviso sin ocupación, dos entradas con descuento, contraentrega excluida, vencimiento, confirmación, recordatorio, asistencia y kit único | [recibo](../../tests/workshop-receipt.php), [analítica](../../tests/workshop-analytics.js), [Chat](../../plugins/bsc-chat/tests/integration) |
| Comunicaciones y privacidad | Una entrega por evento y canal, cero envío histórico. Probar rebote y reintento, semana cruzada, baja previa al envío, foto vencida, exportación y borrado propagado | [panel de correo](../../tests/e2e/smoke/admin-emails.spec.js), [formularios](../../tests/e2e/smoke/public-forms.spec.js), [privacidad Chat](../../plugins/bsc-chat/tests/fixtures/privacy) |
| Conversaciones | Hilo ajeno, dos agentes tomando el mismo hilo, versión obsoleta, bot tras traspaso, evento repetido, mensaje incierto, sesión web rotada, pago ligado al carrito incorrecto, simulación sin IO | [contratos](../chat-bsc/contratos), [pruebas](../../plugins/bsc-chat/tests), [aceptación](../chat-bsc/evidencia/aceptacion) |
| Operación | Guía corregida, etiqueta legible, entrega sin evidencia, pedido archivado y restauración de venta perdida sin repetir efectos | [etiquetas](../../tests/order-labels.php), [recuperación](../../tests/sale-recovery-integration.php) |
| Analítica | Compra consentida, retiro antes de entrega, devolución parcial, conteo único por canal, igualdad de caja neta y cierre diario. Reproducir corte anterior | [GA4](../../tests/ga4-commerce-integration.php), [Meta](../../tests/meta-wompi-purchase.php), [BI](../../tests/business-analytics.php), [finanzas](../../tests/business-finance.php), [DW](../../tests/warehouse) |

Los enlaces son referencias para portar o ampliar escenarios. Ninguno acredita que ya se hayan ejecutado estas pruebas sobre el sistema nuevo. Revisar fixtures y dependencias antes de ejecutar cualquier suite de integración en un clon desechable.

## Corte de un módulo con escritura

1. Registrar plan de retorno, responsables, versión de adaptadores y frontera de IDs/tiempo. Activar observación de lecturas y comparar respuestas sin producir efectos. Documentar las discrepancias aceptadas.
2. Pausar **nuevos comandos** del módulo y capturar entradas de proveedores en un buzón duradero con destinatario y clave de deduplicación. Confirmar recepción solo si persiste. Drenar workers antiguos, registrar en vuelo, detener programadores para los efectos que cambian y bloquear escrituras rezagadas con una generación de autoridad.
3. Tomar el último delta hasta T1, cargarlo, conciliar y comprobar pendientes de stock, cupos, pagos, canjes, entregas y comunicaciones. Transferir estados y recibos. Si falla, mantener la autoridad anterior y reanudar allí tras vaciar el buzón.
4. Activar una única autoridad, apuntar UI y adaptadores internos, reanudar por orden de agregado y reconciliar callbacks recibidos en la pausa. Mantener alias de URLs y webhooks anteriores, sin duplicar procesadores. Validar el primer pedido por canal y verificar panel, correo, inventario y pago.
5. Observar fallos, latencia, antigüedad de colas y discrepancias. Conservar origen de solo lectura y respaldo probado hasta cerrar incidencias, pagos pendientes, ventanas de devolución y vigencia de enlaces. Retirar credenciales y cron antiguos solo tras confirmar que nadie los usa.

**Reversión.** Para vistas, devolver la ruta al renderer anterior manteniendo el escritor. Antes de la primera escritura nueva, reactivar origen con la cola retenida. Después de aceptar escrituras, pausar ambos lados, conservar entradas, exportar el diario T1–T2 del nuevo dueño y aplicar en origen con su mapa de IDs, recibos y estados sin repetir cobros ni notificaciones. Comparar saldos y pendientes antes de devolver tráfico. Si la operación nueva no tiene representación antigua o el delta inverso no fue ensayado, mantener el dueño nuevo, aislar la interfaz afectada y corregir hacia delante. Restaurar únicamente la instantánea T0 perdería ventas posteriores.

Los cambios de este repositorio permanecen en `MVP2`. Para trabajo aislado usar worktree con HEAD separado según [AGENTS](../../AGENTS.md). El flujo de producción de este tema sigue [DEPLOYMENT](../../DEPLOYMENT.md). El futuro backend necesitará su propio despliegue, migraciones compatibles hacia atrás, comprobación de salud y restauración ensayada.
