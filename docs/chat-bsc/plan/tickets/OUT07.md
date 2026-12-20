# OUT07 · Recompra parcial y reactivación

P3 · Seguimiento · ola 13 · revisión estándar · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de OUT07 acredita su alcance original. Para continuar «Recompra parcial y reactivación» revisar [SEG01](SEG01.md) (Recuperar compra y recompra sin duplicar). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Compra completada el mismo minuto cancela ambos seguimientos. Recompra parcial actualiza solo su variante.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Usar Growth y seguimientos existentes para estimar próxima compra por producto. Repetir solo las líneas elegidas y dejar que la persona aplace el aviso. Diferenciar inactividad de reposición.

Ausencia de autorización efectiva implica bloqueo comercial. Antes de salir revisar nuevamente compra, baja, incidencia y reserva de contacto entre canales.

## Entradas

- [OUT03](OUT03.md) Evitar duplicar contacto con correo
- [SALE06](SALE06.md) Identidad comprobada y perfil opcional
- [CAT02](CAT02.md) Lectura de catálogo y stock dual BSC
- [AUTOMATIZACIONES](../../AUTOMATIZACIONES.md), agenda única y reglas de contacto. [Reglas del canal](../../ARQUITECTURA.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Outreach/PlanReorder.php`
- `plugins/bsc-chat/src/Application/Outreach/PlanReactivation.php`
- `plugins/bsc-chat/src/Infrastructure/Store/Repurchase.php`
- `plugins/bsc-chat/messages/es_CO/reorder.md`
- `plugins/bsc-chat/messages/es_CO/reactivation.md`
- `tools/build-bsc-chat-copy.cjs`
- `plugins/bsc-chat/src/Infrastructure/AI/MarkdownReplies.php`
- `plugins/bsc-chat/generated/copy.php`
- `plugins/bsc-chat/tests/integration/CON01.php`
- `plugins/bsc-chat/tests/integration/OUT07.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Repetir sin el tónico elimina esa línea y recalcula en Woo. Todavía me queda mueve la preferencia autorizada.
- [ ] Nueva compra, baja o reclamo cancelan tareas. Mostrar fecha estimada sin afirmar que ya se agotó el producto.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php OUT07` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [OPS04](OPS04.md).
