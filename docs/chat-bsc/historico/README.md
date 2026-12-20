# Archivo de Chat BSC

Estas referencias explican decisiones anteriores. Para construir y probar usa [el plan activo](../plan/README.md) y [el diseño dentro de WordPress](../DESIGN.md).

- [Propuesta inicial de conversaciones](plan-conversaciones-bsc.md)
- [Revisión de arquitectura de la primera base](REVISION.md)
- [Hitos originales y supuestos de negocio](ROADMAP.md)
- [Medición previa al diseño de wp-admin](DIAGNOSTICO-UX.md)
- [Informe recibido de Claude](AUDITORIA-CLAUDE.md) y [resolución de hallazgos](../plan/ENTREGA.md)

## Bocetos anteriores al panel integrado

**Propuesta de diseño y arquitectura · Diciembre de 2026.** Diez vistas de ejemplo. Sin conexión con cuentas reales, pagos o mensajes externos. Los nombres, perfiles, tiempos, precios y pedidos son ilustrativos. Las miniaturas y retratos de muestra proceden de las imágenes comerciales disponibles localmente. No representan conversaciones de clientes.

## Recorrido

1. Una persona pregunta por dos productos en WhatsApp. El subtotal excede su presupuesto y pide ayuda. La conversación sube a **Por revisar**.
2. La asesora toma el chat. El editor se activa y el bot queda en pausa. Se puede modificar el carrito antes de preparar un enlace.
3. Otro caso ilustra una compra por Instagram. Wompi confirmó el pago y la clienta pide cambiar la dirección. El equipo debe revisar el despacho.

![Bandeja de WhatsApp](../diseno/01-escritorio.png)

![Lista, conversación y carrito en móvil](../diseno/movil.png)

| Vista | PNG |
|---|---|
| Escritorio · 1536 × 960 | [En espera](../diseno/01-escritorio.png) · [Atención humana](../diseno/02-escritorio-atencion.png) · [Instagram y pedido](../diseno/09-escritorio-instagram.png) |
| Administración · 1536 × 960 | [Configuración y simulador](../diseno/03-escritorio-asistente.png) · [Seguimiento](../diseno/10-escritorio-seguimiento.png) |
| Tableta · 1024 × 890 | [Lista y detalle](../diseno/08-tableta.png) |
| Móvil · 412 × 915 a doble resolución | [Bandeja](../diseno/04-movil-bandeja.png) · [Traspaso](../diseno/05-movil-chat.png) · [Respuesta](../diseno/06-movil-respuesta.png) · [Carrito](../diseno/07-movil-carrito.png) |
