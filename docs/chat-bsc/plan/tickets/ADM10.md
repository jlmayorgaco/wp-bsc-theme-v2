# ADM10 · Vínculo entre Pedidos BSC y el chat

P2 · Compra · ola 11 · revisión estándar · trabajo local · hito H5

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de ADM10 acredita su alcance original. Para continuar «Vínculo entre Pedidos BSC y el chat» revisar [UX13](UX13.md) (Buscar pedidos, productos y clientas con teclado), [CRM04](CRM04.md) (Ficha verificada, preferencias y notas internas). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Abrir un pedido verificado y volver al mismo borrador. Esc devuelve foco al disparador.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Desde un pedido se abre su conversación y desde la conversación su pedido. Botón «escribir a la clienta» en el pedido.

El botón respeta ventana del canal, autorización y estado del hilo. Si no se puede escribir, dice por qué y ofrece el correo.

## Entradas

- [SALE04](SALE04.md) Vincular checkout y pedido con reservas existentes
- [IN04](IN04.md) Respuesta de asesora y nota privada
- [Roadmap](../ROADMAP.md), hito H5. [Panel de Chat BSC](../PANEL.md) y [contrato visual](../INTERFAZ.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Admin/OrderLink.php`
- `plugins/bsc-chat/src/Application/Inbox/StartFromOrder.php`
- `admin/bsc-orders-page.php`
- `plugins/bsc-chat/tests/integration/ADM10.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Un pedido originado en chat enlaza a su hilo. Escribir desde el pedido crea el mensaje en ese hilo.
- [ ] Fuera de ventana y sin plantilla el botón queda deshabilitado con el motivo.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php ADM10`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
