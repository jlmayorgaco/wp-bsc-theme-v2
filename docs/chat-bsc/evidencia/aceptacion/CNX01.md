# CNX01 · Evidencia local

MVP2, PHP 8.2.29. Se usaron fuentes de contacto y agenda en memoria, reloj fijo y datos ficticios.

## Resultados

- `php plugins/bsc-chat/tests/run.php CNX01` pasó. Repetir el evento conserva una tarea. Una baja posterior bloquea una tarea retenida. Una compra posterior bloquea otra tarea. Una lectura caducada, un ámbito ajeno y la ausencia de autorización impiden el contacto.
- `php plugins/bsc-chat/tests/run.php OUT02` pasó como regresión. `php -l` pasó para los tres PHP tocados.
- ContactFactsAdapter compone evidencia vinculada a cuenta, equipo, canal, hilo y finalidad. Exige fechas de lectura vigentes y devuelve una caducidad explícita. ScheduleFollowup puede exigirla con su cuarto argumento.

## Montaje y límites

Module conecta ContactFactsAdapter con CommercialContactFacts, las compras, la pertenencia del hilo, la ventana automática y el horario comercial. La fecha de programación procede del servidor y se conserva al repetir. La agenda de campañas y talleres exige datos de menos de 60 segundos. Los cupos conservan el lector de solicitudes expresas. En modo simulación el lector comercial no consulta clientas reales.

OUT04 pasó para el identificador original y rechazó un carrito de otra versión u otro hilo. CNX01 y OUT02 pasaron con dobles. La entrega de promociones sigue bloqueada cuando falta el origen, el stock, la cuenta, la ventana o el permiso. Los trabajos de reposición sin artículos vinculados no tienen evidencia completa. No se activó ningún transporte comercial.

El ticket continúa pendiente por la vinculación de artículos de recompra, cumpleaños mínimo, carrera SQL al dar de baja y comprobación inmediatamente anterior al transporte. El arreglo permite reevaluar los hechos disponibles, sin dar por aceptados esos escenarios.

## Reversión

Retirar el montaje del adaptador y restaurar el componente anterior tras revisión. Conservar las claves de deduplicación, las bajas y los datos confirmados.
