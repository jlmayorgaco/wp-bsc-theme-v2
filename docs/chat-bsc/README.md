# BSC · Conversaciones y ventas

**Comenzar por el [plan de ejecución](plan/README.md)**. Incluye el [roadmap por hitos](plan/ROADMAP.md), el [panel de administración](plan/PANEL.md), [168 fichas por dependencia](plan/INDICE.md), [instrucciones para agentes](plan/AGENTES.md), [criterios de calidad](plan/CALIDAD.md) y [contrato visual](plan/INTERFAZ.md). El plan consolida las decisiones posteriores a los primeros bocetos.

**Propuesta de diseño y arquitectura · Diciembre de 2026.** Diez vistas de ejemplo. Sin conexión con cuentas reales, pagos o mensajes externos. Los nombres, perfiles, tiempos, precios y pedidos son ilustrativos. Las miniaturas y retratos de muestra proceden de las imágenes comerciales disponibles localmente. No representan conversaciones de clientes.

## Recorrido

1. Una persona pregunta por dos productos en WhatsApp. El subtotal excede su presupuesto y pide ayuda. La conversación sube a **Por revisar**.
2. La asesora toma el chat. El editor se activa y el bot queda en pausa. Se puede modificar el carrito antes de preparar un enlace.
3. Otro caso ilustra una compra por Instagram. Wompi confirmó el pago y la clienta pide cambiar la dirección. El equipo debe revisar el despacho.

![Bandeja de WhatsApp](diseno/01-escritorio.png)

![Lista, conversación y carrito en móvil](diseno/movil.png)

| Vista | PNG |
|---|---|
| Escritorio · 1536 × 960 | [En espera](diseno/01-escritorio.png) · [Atención humana](diseno/02-escritorio-atencion.png) · [Instagram y pedido](diseno/09-escritorio-instagram.png) |
| Administración · 1536 × 960 | [Configuración y simulador](diseno/03-escritorio-asistente.png) · [Seguimiento](diseno/10-escritorio-seguimiento.png) |
| Tableta · 1024 × 890 | [Lista y detalle](diseno/08-tableta.png) |
| Móvil · 412 × 915 a doble resolución | [Bandeja](diseno/04-movil-bandeja.png) · [Traspaso](diseno/05-movil-chat.png) · [Respuesta](diseno/06-movil-respuesta.png) · [Carrito](diseno/07-movil-carrito.png) |

## Documentación

- [Analítica de chats, comentarios, ventas y anuncios](ANALITICA.md) con métricas, atribución, controles de privacidad y una simulación PHP en el ZIP de analítica. [Seis tablas complementarias propuestas](analitica.sql).
- [Cómo vende BSC por WhatsApp e Instagram](VENTAS.md) con primeros mensajes, objeciones, cierres y el ejemplo de dos tamaños para dos prioridades distintas.
- [Talleres, posventa y fidelización](AUTOMATIZACIONES.md) con prioridades del piloto, flujos de atención y reglas para coordinar el chat con los correos de BSC.
- [Explorador de siete casos](capas.html) y [vista previa](capas.png) para seguir el recorrido de cada mensaje.
- [Domain y Application](CAPAS.md) con reglas, casos de uso y ejemplo PHP de toma de conversación.
- [DeepSeek y plantillas Markdown](DEEPSEEK.md) describe el paquete PHP de referencia incluido en el ZIP de arquitectura revisado.
- [Sistema visual y comportamiento](DESIGN.md) con criterios para adaptar la vista al espacio disponible.
- [Arquitectura completa](ARQUITECTURA.md) con árbol de archivos, clases, objetos de dominio, estados, hooks, colas, privacidad, pruebas y orden de entrega.
- [Mapa de endpoints](API.md) y [contrato OpenAPI 3.1](openapi.yaml) para las 39 operaciones propuestas.
- [Modelo MySQL](esquema.sql) con 13 tablas, claves e índices de referencia para revisión.
- [Diagrama de flujos en PNG](arquitectura.png).

![Cuatro flujos del sistema](arquitectura.png)

Los enlaces a código de BSC de la arquitectura son relativos al repositorio del tema. El ZIP incluye el diseño y los contratos. No contiene código de producción, credenciales ni bases de datos. Las rutas del chat y el esquema son propuestas y requieren implementación y pruebas.
