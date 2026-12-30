# OUT01 · Permisos, retiro y supresión por finalidad

P1 · Seguimiento · ola 5 · revisión especializada · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de OUT01 acredita su alcance original. Para continuar «Permisos, retiro y supresión por finalidad» revisar [BAJA01](BAJA01.md) (Dar prioridad al retiro de permiso), [CNX01](CNX01.md) (Resolver hechos reales y programar contactos). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** «Porfa no me escriban más», «No me vuelvan a escribir, por favor» y «No me manden más promos» suprimen promoción incluso ya programada.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Registrar persona seudónima, versión, finalidad, canal, texto, fuente, fecha y evidencia cifrada. Consultas restringidas y retirada idempotente. Aplicar baja sin llamar IA aunque el hilo esté en humano.

Ausencia de autorización efectiva implica bloqueo comercial. Antes de salir revisar nuevamente compra, baja, incidencia y reserva de contacto entre canales.

## Entradas

- [HTTP01](HTTP01.md) Frontera REST segura y repetición de comandos
- [DB04](DB04.md) Historial y cambios incrementales
- [AUTOMATIZACIONES](../../AUTOMATIZACIONES.md), agenda única y reglas de contacto. [Reglas del canal](../../ARQUITECTURA.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Contrato asignado

- `GET /threads/{thread_id}/consents` · `Privacy_list` · `privacy` · — · 200 ConsentPage · `Outreach/OutreachQueries::consents`
- `POST /threads/{thread_id}/withdraw` · `Privacy_withdraw` · `privacy` · Withdrawal · 200 Consent · `Outreach/WithdrawConsent::handle`

## Archivos propios

- `plugins/bsc-chat/src/Domain/Outreach/Consent.php`
- `plugins/bsc-chat/src/Application/Outreach/RecordConsent.php`
- `plugins/bsc-chat/src/Application/Outreach/WithdrawConsent.php`
- `plugins/bsc-chat/src/Infrastructure/Db/ConsentStore.php`
- `plugins/bsc-chat/src/Ports/ConsentStore.php`
- `plugins/bsc-chat/src/Http/PrivacyController.php`
- `plugins/bsc-chat/tests/integration/OUT01.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Alta voluntaria y baja dejan historial auditable. El retiro invalida los trabajos comerciales aún no entregados.
- [ ] Compra, comentario y permiso de correo no habilitan campañas en WA. No almacenar prueba en logs ni permitir retirar a otra cuenta.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php OUT01` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. El revisor comprueba el límite de confianza o concurrencia afectado antes de integrar. Desbloquea [META05](META05.md), [OPS02](OPS02.md), [OUT02](OUT02.md), [BI05](BI05.md), [BI09](BI09.md).
