# ADM12 · Avisos al equipo y resumen diario

P1 · Operación · ola 10 · revisión estándar · trabajo local · hito H1

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de ADM12 acredita su alcance original. Para continuar «Avisos al equipo y resumen diario» revisar [CNX06](CNX06.md) (Avisos privados y resumen operativo), [UX14](UX14.md) (Bandeja instalable sin almacenar conversaciones). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Caso sin dueño supera umbral, llega un aviso simulado y se cancela al tomar. Resumen diario único en hora de tienda.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Avisar al celular o al navegador cuando alguien espera, con respaldo por correo. Resumen diario para la dueña: chats, esperas, ventas originadas en chat y preguntas sin respuesta.

El aviso no incluye texto de la clienta ni datos personales, solo canal y motivo. Cada persona activa o silencia sus avisos.

## Entradas

- [OPS01](OPS01.md) Observabilidad, pausa, reintento y recuperación
- [IN02](IN02.md) Toma, traspaso, asignación y cierre
- [ADM01](ADM01.md) Centro de control y navegación del módulo
- [Roadmap](../ROADMAP.md), hito H1. [Panel de Chat BSC](../PANEL.md) y [contrato visual](../INTERFAZ.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Operations/NotifyTeam.php`
- `plugins/bsc-chat/src/Application/Operations/DailyDigest.php`
- `plugins/bsc-chat/src/Infrastructure/Notify/WebPush.php`
- `plugins/bsc-chat/src/Infrastructure/Notify/Mail.php`
- `plugins/bsc-chat/assets/js/notify.js`
- `plugins/bsc-chat/assets/js/notify-worker.js`
- `plugins/bsc-chat/tests/integration/ADM12.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Una espera nueva genera un aviso a quien está en turno y no se repite por cada mensaje del mismo hilo.
- [ ] Con los avisos silenciados no sale nada. Un fallo del servicio de avisos no bloquea la atención.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php ADM12`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
