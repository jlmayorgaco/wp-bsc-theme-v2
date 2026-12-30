# ADM19 · Conectar las pantallas del asistente y la privacidad del perfil

P3 · Integración · ola 15 · revisión especializada · trabajo local · hito H3

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de ADM19 acredita su alcance original. Para continuar «Conectar las pantallas del asistente y la privacidad del perfil» revisar [CRM04](CRM04.md) (Ficha verificada, preferencias y notas internas). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Mostrar dos canales solo tras verificar identidad y permitir desvincular. Las notas nunca salen en chat, prompt o segmentación.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Conectar las pantallas y datos de H3 que quedaron parciales, para que el equipo pueda usarlas en una instalación real.

- Las ocho rutas de IA13 tienen `handler` y `Module` construye `KnowledgeController`. La purga diaria de grupos cuelga de `periodic()`.
- `AutonomyStore` ofrece `$ledger` (historial con versión por celda) y `$examples` (tres ejemplos recientes por intención y canal, ya redactados), con su migración. Las rutas de ADM02 tienen `handler`, y la pantalla puede subir niveles con confirmación.
- El perfil de piel de IA18 entra en la exportación y el borrado de OPS02. El borrado ocurre una vez por solicitud, fuera del bucle de identidades. La exportación delega en `export_customer()`.
- Las rutas de ADM18 (`routes/playbook.php`) tienen `handler` y `PlaybookStore` recibe `$terms` (categorías de producto). El modo sombra de IA19 entra en la exportación y el borrado de OPS02.
- OPS03 y F09 se actualizan con los nuevos conteos de rutas, si el cambio es legítimo.

Los ejemplos de autonomía no guardan texto de la clienta sin redactar. Nada se activa sin la configuración del módulo.

## Entradas

- [IA25](IA25.md) Conectar el asistente: voz, redacción y estilo
- [IA13](IA13.md) Base de conocimiento con fuente
- [ADM02](ADM02.md) Autonomía por intención y canal
- [ADM03](ADM03.md) Conocimiento y preguntas sin respuesta
- [IA18](IA18.md) Perfil de piel persistente
- Secciones de conexión de las evidencias de esas fichas. [Roadmap](../ROADMAP.md), hito H3.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/routes/knowledge.php`
- `plugins/bsc-chat/routes/autonomy.php`
- `plugins/bsc-chat/routes/playbook.php`
- `plugins/bsc-chat/src/Infrastructure/Db/PlaybookStore.php`
- `plugins/bsc-chat/src/Ports/AutonomyStore.php`
- `plugins/bsc-chat/src/Infrastructure/Db/AutonomyStore.php`
- `plugins/bsc-chat/migrations/015_autonomy_examples.php`
- `plugins/bsc-chat/src/Infrastructure/Db/PrivacyStore.php`
- `plugins/bsc-chat/tests/integration/OPS03.php`
- `plugins/bsc-chat/tests/integration/ADM19.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Cambios mínimos en `Module`. Las suites de IA13, IA15, ADM02, ADM03, IA18 y OPS02 siguen pasando. Las aserciones de otras suites que cuentan rutas se actualizan solo si el cambio es legítimo, y se dejan anotadas.

## Criterios de aceptación

- [ ] En simulación, una entrada de conocimiento creada desde una pregunta sin respuesta y publicada resuelve el grupo. Una subida de autonomía con tres ejemplos confirmada surte efecto en el siguiente turno y queda en el historial.
- [ ] Exportar a una clienta con perfil de piel lo incluye. Borrarla elimina el perfil aunque ya no tenga identidades verificadas. Ningún ejemplo guarda datos personales sin redactar.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos y dos conexiones reales en la base desechable. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php ADM19` y la suite completa. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, los comandos y resultados, el riesgo, la reversión y cualquier prueba sin ejecutar. El revisor comprueba el límite de privacidad o concurrencia afectado antes de integrar.
