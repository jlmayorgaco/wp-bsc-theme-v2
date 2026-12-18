# Revisión de arquitectura y decisiones pendientes

Estas decisiones consolidan las propuestas anteriores. Las referencias a código describen el árbol local observado el 18 de diciembre de 2026. Volver a comprobar la base integrada con F07 y BI01. Otros cambios del tema seguían en curso durante la preparación del plan.

| Punto revisado | Decisión y riesgo que evita | Responsable |
|---|---|---|
| Carga del tema | `functions.php` ya incluye `plugins/*/index.php`. El nuevo módulo debe poder existir apagado sin tocar el autoloader global. Separar demo, pruebas CLI y servicio real | F01, OPS03 |
| Empaquetado | `tools/bundle-theme.js` excluye Markdown, SQL y tests. Conservar .md editables en desarrollo y compilar a PHP protegido con comprobación de desactualización en el paquete. Las migraciones serán PHP versionado. Verificar también el método de despliegue efectivo y que el servidor no publique los archivos fuente de prompts | F06, OPS03–05, QA05 |
| Límites del ejemplo | El código en tests utiliza propuestas simplificadas, ofertas ficticias y autoloader propio. La interfaz del producto se fija en Ports. No copiar toda la muestra en el módulo ni cargar ambos autoloaders a la vez | F03, IA01, CAT01 |
| Choque de demos | El demo del administrador admite Luna. La ruta nueva utiliza DeepSeek Flash como clasificador opcional. No trasladar credenciales ni mezclar la configuración de ambos | IA04, IA10 |
| Contratos REST | Las 39 operaciones originales están asignadas una vez. Los controladores adaptan a los casos de uso. El registro final queda en OPS. Reportes y acciones extra requieren contratos separados y pruebas antes de exponer rutas | HTTP01–02, OPS06, BI10 |
| Dependencias de pantallas | Desarrollar widgets con datos sintéticos y pasarela API inyectada. UI no espera a Meta ni añade lógica de negocio. El equipo de integración registra componentes y CSS en los puntos de extensión compartidos | F08, UI01–07, OPS03–05 |
| Stock, pagos e identidad | Checkout clásico como ruta inicial. Confirmar Store API, HPOS y plugins activos. Recoger destino y campos obligatorios antes del cobro cuando afectan total y logística. Alta de perfil opcional y verificada. Preservar stock dual y verificación existente de Wompi | SALE03–06, QA03, QA06 |
| Entrega | El panel agrupa estados de despacho y los correos pueden asumir entrega. Verificar el código integrado y separar recepción confirmada, guía y reclamo. No prometer recogida automática sin contrato | POS01–06 |
| Contacto | Un permiso es específico del propósito y canal. La compra no abre una campaña. Unificar reservas de mensajes con correos existentes. Bloquear promoción si falta prueba, hay novedad o el canal está fuera de regla | OUT01–08 |
| Analítica | Al inicio de la propuesta un contador se activaba al crear el pedido. El árbol de trabajo actual introduce `inc/analytics/orders.php`, métricas por fecha de pago y reembolso, y entrega de GA4 por servidor. Contrastar antes de tocar esos archivos. El informe de ventas mantiene un eje por creación. No duplicar GA4, Pixel o Purchase del servidor | BI01, BI04, BI09 |
| Capacidad y gasto | Aprovechar PHP, MySQL, Action Scheduler y actualizaciones incrementales. No hay prueba previa de capacidad. Primero medir lentitud del proveedor, número de trabajadores y efecto sobre caja | IA05, QA04 |
| Operación | El estado del tablero es local, no constituye un despliegue. La aprobación técnica y la autorización para actuar en producción se mantienen separadas. Respetar AGENTS.md y la versión vigente de DEPLOYMENT.md | QA05 |

## Parámetros de negocio para el piloto

- **Operaciones de BSC** confirma equipo, acceso, horarios, SLA, responsable de incidentes y cláusulas vigentes de talleres y envíos. Hasta entonces ensayar con fixtures y mantener revisión humana.
- **Comercio** valida catálogo, sustitutos, reglas de combinación de beneficios, política de precio y origen de inventario. Una alternativa con costo desconocido no pasa de sugerencia.
- **Privacidad y marketing** validan finalidades, autorizaciones, plantillas, tratamiento por proveedores, retención, exclusiones y baja. Los siete días de atribución, una promoción semanal y los 90 días de detalle son parámetros propuestos, no permisos ni requisitos legales. Comenzar con campañas desactivadas.
- **Responsable técnico** valida entorno, acceso de prueba a Meta y Wompi, clave de DeepSeek, límite de presupuesto y plan de reversión. Ningún secreto se incluye en fichas ni mensajes. Pruebas locales sin red independientes de esa configuración.

## Secuencia para integrar

Congelar una base revisada antes de abrir worktrees. Ejecutar primero el tablero local, luego la muestra CLI y finalmente las pruebas de la ficha. Integrar cada cambio pequeño revisando contratos en el mismo orden de dependencia. OPS03 monta atención supervisada. OPS04 monta compra y extensiones. OPS05 monta analítica y retiro. Al fallar una comprobación, mantener esa característica apagada y conservar el checkout y el histórico. La activación gradual sigue su propio proceso de revisión.
