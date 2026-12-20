# SALE07 · Panel de compra, cotización y confirmación

P2 · Compra · ola 11 · revisión estándar · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de SALE07 acredita su alcance original. Para continuar «Panel de compra, cotización y confirmación» revisar [BOL01](BOL01.md) (Aislar la bolsa al cambiar de conversación). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Abrir A, B y A con ambas versiones 1. Invertir tres GET y un error. Cada cabecera conserva sus productos y subtotal.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Mostrar búsqueda, ficha, variante, cantidades, diferencia de precio y subtotal. Bloquear edición hasta la toma. Separar Preparar enlace y Enviar enlace con canal, destino enmascarado y caducidad.

Evitar duplicar reservas, órdenes, cobros o avisos. Las consultas no alteran inventario. Probar reintento de la misma acción y conflicto con una versión diferente.

## Entradas

- [UI06](UI06.md) Recorrido móvil y tableta
- [SALE02](SALE02.md) Enlace temporal y envío confirmado
- [SALE06](SALE06.md) Identidad comprobada y perfil opcional
- [ARQUITECTURA](../../ARQUITECTURA.md), §7, identidad, checkout y cobro. [Contrato de ventas](../../API.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md). [Especificación de interfaz](../INTERFAZ.md).

## Archivos propios

- `plugins/bsc-chat/assets/js/cart.js`
- `plugins/bsc-chat/assets/css/cart.css`
- `tests/e2e/smoke/bsc-chat-sale07.spec.js`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Comprobar pantallas 01, 02, 06, 07 y 09. Dos artículos, edición y cambio de canal mantienen contexto correcto y foco de retorno.
- [ ] Cambio de precio, permiso revocado y enlace expirado bloquean envío. Un estado de pago en revisión no se presenta como despacho.
- [ ] Cubrir carga, vacío, error recuperable, éxito y permiso retirado. Adjuntar captura de escritorio y móvil sin datos reales.

## Verificación y entrega

`npx --no-install playwright test tests/e2e/smoke/bsc-chat-sale07.spec.js --workers=1` con datos locales de ensayo.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [OPS04](OPS04.md).
