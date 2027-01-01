# Documentación de BSC

El [roadmap general de GitHub #219](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/219) centraliza los requisitos, las dependencias y los cierres. Consulta el [flujo de trabajo](../ROADMAP_BSC.md#cómo-registrar-y-cerrar-trabajo) antes de añadir una ficha.

## Migración de la aplicación

[Mapa funcional y plan para Laravel, Rust o Next.js](migracion/README.md) · [Modelo de datos](migracion/datos.md) · [Contratos HTTP](migracion/api.md) · [Vistas](migracion/vistas.md)

## Automatización y ventas

[Recuperación de ventas web y cuentas de medición](../ROADMAP_BSC.md#recuperación-de-ventas-web) · [Pago móvil, GA4 y Meta](../ROADMAP_BSC.md#fase-0--recuperación-de-la-venta-web) · [SEO, catálogo y compra](../ROADMAP_BSC.md#fase-3--captación-y-compra-autónoma)

[Correos de pedido, alertas de cola y prueba de entrega](correo-y-colas.md)

[Búsquedas en Google y acceso a Search Console](busquedas-google.md)

[Plan por fases, mercado e infraestructura](../ROADMAP_BSC.md#automatización-y-crecimiento-de-bsc) · [Tickets de implementación](../ROADMAP_BSC.md#tickets-de-implementación) · [Preparar el histórico privado de WhatsApp](../ROADMAP_BSC.md#historial-de-whatsapp)

Desde la raíz del tema, `node tools/bsc-plan.cjs next` muestra el trabajo disponible. El tablero de Chat BSC conserva sus propias dependencias y autorizaciones.

## Chat BSC

**[Continuar el proyecto con Claude Code](chat-bsc/CLAUDE.md)** · [Mapa de documentos](chat-bsc/README.md) · [Plan y tareas](chat-bsc/plan/README.md) · [Diseño aprobado como referencia](chat-bsc/DESIGN.md)

La aplicación vive en el tema, dentro de WordPress. El trabajo vigente se ejecuta desde la raíz de este repositorio en `MVP2`. Los bocetos y planes originales están en [el archivo histórico](chat-bsc/historico/README.md).

## Tienda y operación

| Tema | Guía |
|---|---|
| Ventas | [Respaldos y recuperación](sale-recovery.md) · [Simulación del umbral de envío gratis](envio-gratis-simulacion.md) |
| Recompra | [Segmentos de reposición y exclusiones (simulación)](recompra-simulacion.md) |
| Análisis comercial | [Panel diario, previsión y exportación histórica](analisis-comercial.md) |
| Margen adicional | [Prueba con control antes de subir presupuesto (RET-03)](incrementalidad.md) |
| Almacén comercial | [Infraestructura, pruebas, conciliación y recuperación](data-warehouse.md) |
| Tienda física y fidelización | [Showroom y Bubble Points](showroom-bubble-points-work-plan.md) |
| Solicitudes de negocio | [Registro del 20 de noviembre de 2026](temas-cliente-2026-11-20.md) |
| Publicación | [Ramas autorizadas](../AGENTS.md) · [Proceso de despliegue](../DEPLOYMENT.md) · [Verificación del webhook del VPS](verificar-webhook-vps.md) |

El webhook del VPS sirve para desplegar el tema. Para la mensajería de clientes, consulta [la integración de canales](chat-bsc/plan/CANALES.md).
