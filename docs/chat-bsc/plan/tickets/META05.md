# META05 · Ingreso confirmado y procesamiento ordenado

P1 · Canales · ola 6 · revisión especializada · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de META05 acredita su alcance original. Para continuar «Ingreso confirmado y procesamiento ordenado» revisar [CAN01](CAN01.md) (Conectar WhatsApp mediante transporte inyectado). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Evento repetido crea un turno y una salida. Acuses enviados, entregados y leídos fuera de orden no retroceden.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Persistir antes del 2xx, procesar en segundo plano, agrupar ráfagas del mismo hilo y registrar cambios de entrega. Poner los casos no interpretables de tienda en revisión. Sin IA dentro del webhook.

Usar fixtures sin identificadores reales, doble de transporte y reloj fijo. Separar cuentas. Registrar códigos de error permitidos, nunca cuerpos o tokens.

## Entradas

- [META01](META01.md) Verificación de webhooks y reto literal
- [META03](META03.md) Adaptador de WhatsApp
- [META04](META04.md) Adaptador de Instagram
- [DB03](DB03.md) Cola duradera y reservas de trabajo
- [DB04](DB04.md) Historial y cambios incrementales
- [IN02](IN02.md) Toma, traspaso, asignación y cierre
- [OUT01](OUT01.md) Permisos, retiro y supresión por finalidad
- [ARQUITECTURA](../../ARQUITECTURA.md), §5–6, recepción y entrega. [Webhooks y salidas](../../API.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Contrato asignado

- `POST /webhooks/whatsapp` · Cuerpo original firmado, WABA y número de negocio configurados · 200 tras persistir, incluido duplicado · `Meta_ingest_whatsapp` → `Application/Inbox/IngestBatch::handle`
- `POST /webhooks/instagram` · Firma y cuenta profesional permitida · 200 tras persistir, incluido duplicado · `Meta_ingest_instagram` → `Application/Inbox/IngestBatch::handle`

## Archivos propios

- `plugins/bsc-chat/src/Application/Inbox/IngestBatch.php`
- `plugins/bsc-chat/src/Application/Inbox/ProcessEvent.php`
- `plugins/bsc-chat/tests/integration/META05.php`
- `plugins/bsc-chat/src/Infrastructure/Db/EventStore.php`
- `plugins/bsc-chat/src/Infrastructure/Meta/EventCodec.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Simular panel cerrado, lote repetido y dos mensajes seguidos. Historial completo, un turno vigente y cero respuestas a estados.
- [ ] Fallo antes del commit no confirma. Reapertura con mensaje antiguo no cambia el responsable. Política de baja se procesa incluso con el bot apagado.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php META05` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. El revisor comprueba el límite de confianza o concurrencia afectado antes de integrar. Desbloquea [META07](META07.md), [BI03](BI03.md).
