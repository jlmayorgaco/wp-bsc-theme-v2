# CRM03 · Regalos, fidelización y recomendaciones compartibles

P3 · Fidelización · ola 8 · revisión estándar · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de CRM03 acredita su alcance original. Para continuar «Regalos, fidelización y recomendaciones compartibles» revisar [CRM05](CRM05.md) (Puntos, regalos, encargos y apartado en tienda). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Dos peticiones para la última unidad obtienen un apartado. Expirar repone una vez. Mostrar saldo solo a titular.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Generar una selección pública mínima según presupuesto y fecha. Compartir mediante acción del comprador. Etiquetar referidos con origen opaco y beneficios VIP solo si existen reglas aprobadas.

Usar perfil verificado y finalidad permitida. No unir identidades por conjetura. Minimizar datos visibles y separar hechos de preferencias declaradas.

## Entradas

- [CRM01](CRM01.md) Ficha de cliente verificado y rutina voluntaria
- [OUT02](OUT02.md) Motor de contacto y agenda cancelable
- [AUTOMATIZACIONES](../../AUTOMATIZACIONES.md), rutinas, fidelización y showroom. [Consentimiento y privacidad](../../ANALITICA.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Loyalty/GiftSelection.php`
- `plugins/bsc-chat/src/Application/Loyalty/Referral.php`
- `plugins/bsc-chat/src/Application/Loyalty/SegmentEligibility.php`
- `plugins/bsc-chat/tests/integration/CRM03.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración de la ola 8

Los regalos son opciones individuales dentro del presupuesto. Cada apertura consulta catálogo y plazo. En el montaje se deben inyectar autorización, verificación de evidencia y persistencia atómica de la huella y clave por equipo e hilo. La persona comparte la selección. No hay contactos de terceros, campañas automáticas ni página pública en esta entrega.

## Criterios de aceptación

- [ ] Otra persona abre la selección y ve referencias disponibles, sin rastro del perfil de origen. Registrar atribución solo con evidencia permitida.
- [ ] No pedir contactos de terceros, prometer premios, enviar invitaciones sin permiso ni filtrar historial. Si no hay programa vigente ocultar incentivo.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php CRM03` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [OPS04](OPS04.md).
