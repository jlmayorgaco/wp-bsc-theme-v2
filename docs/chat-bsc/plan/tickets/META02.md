# META02 · Contrato de canal y transporte de prueba

P1 · Canales · ola 3 · revisión estándar · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de META02 acredita su alcance original. Para continuar «Contrato de canal y transporte de prueba» revisar [SIM01](SIM01.md) (Aislar un mundo de ensayo por ejecución), [CAN01](CAN01.md) (Conectar WhatsApp mediante transporte inyectado). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Dos sesiones con los mismos IDs de pedido y canal jamás comparten eventos. Reiniciar cambia generación y descarta callbacks viejos.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Definir normalización y salida con identificadores de cuenta, remitente, evento, mensaje y tiempo UTC. Transporte limitado por destino aprobado y versión configurable. Retornar entrega con resultado tipado.

Usar fixtures sin identificadores reales, doble de transporte y reloj fijo. Separar cuentas. Registrar códigos de error permitidos, nunca cuerpos o tokens.

## Entradas

- [F03](F03.md) Contratos mínimos del núcleo y mapa de dependencias
- [IN01](IN01.md) Estado del hilo, mensajes y entrega
- [ARQUITECTURA](../../ARQUITECTURA.md), §5–6, recepción y entrega. [Webhooks y salidas](../../API.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Ports/ChannelAdapter.php`
- `plugins/bsc-chat/src/Application/Data/DeliveryResult.php`
- `plugins/bsc-chat/src/Application/Data/InboundEvent.php`
- `plugins/bsc-chat/src/Infrastructure/Meta/Transport.php`
- `plugins/bsc-chat/tests/fixtures/channel-contract.json`
- `plugins/bsc-chat/tests/unit/META02.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Un transporte falso cubre éxito con ID remoto, rechazo definitivo, límite temporal y resultado incierto.
- [ ] Rechazar redirecciones, credencial ausente y contenido inesperado. Ningún campo del cliente puede elegir URL o token.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php META02` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [META03](META03.md), [META04](META04.md), [META06](META06.md).
