# META03 · Adaptador de WhatsApp

P1 · Canales · ola 4 · revisión estándar · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de META03 acredita su alcance original. Para continuar «Adaptador de WhatsApp» revisar [CAN01](CAN01.md) (Conectar WhatsApp mediante transporte inyectado), [LAN04](LAN04.md) (Ampliar Web y atender WhatsApp supervisado). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Evento repetido crea un turno y una salida. Acuses enviados, entregados y leídos fuera de orden no retroceden.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Leer todos los mensajes y estados por cuenta, referencia de anuncio cuando exista e identificador de usuario admitido incluso sin teléfono. Convertir texto autorizado en petición de salida a transporte inyectado.

Usar fixtures sin identificadores reales, doble de transporte y reloj fijo. Separar cuentas. Registrar códigos de error permitidos, nunca cuerpos o tokens.

## Entradas

- [META02](META02.md) Contrato de canal y transporte de prueba
- [ARQUITECTURA](../../ARQUITECTURA.md), §5–6, recepción y entrega. [Webhooks y salidas](../../API.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Infrastructure/Meta/WhatsApp.php`
- `plugins/bsc-chat/tests/fixtures/wa/text.json`
- `plugins/bsc-chat/tests/fixtures/wa/status.json`
- `plugins/bsc-chat/tests/unit/META03.php`
- `plugins/bsc-chat/src/Application/Data/ChannelEvent.php`
- `plugins/bsc-chat/src/Ports/BatchAdapter.php`
- `plugins/bsc-chat/src/Application/Data/InboundEvent.php`
- `plugins/bsc-chat/src/Infrastructure/Meta/Transport.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Lote con dos clientes y un estado produce tres hechos. Un clic de anuncio sin ctwa_clid conserva la fuente demostrable.
- [ ] Evento repetido mantiene clave, adjunto sin soporte pasa a revisión, acuse leído no dispara un turno de ventas.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php META03` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [META05](META05.md).
