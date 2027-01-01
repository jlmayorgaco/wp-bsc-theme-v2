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

## Lote 11 · cambios posteriores

Los resultados de arriba son anteriores a estos cambios.

Versión: base `7c74ea58` más los cambios del lote sin confirmar.

`CNX01.php` carga `OUT04.php`, así que el control de la ficha incluye los casos de `RecoverCart` y falla si alguno falla. Resultado informado por el control externo y la revisión: `CNX01 OK` y `OUT04 OK` en la copia con los cambios.

| Criterio | Cambio | Prueba |
| --- | --- | --- |
| Baja o compra con worker en curso | `RecoverCart` vuelve a comprobar interruptor, origen, pedido y cobro, hechos y agenda después de componer y antes de entregar. Durante la redacción, si el carrito desaparece o vence, o cambia de versión (aunque esa versión ya esté pagada), se cancela el trabajo retenido; un pedido nuevo todavía cobrable aplaza el envío (`order_changed`) | `OUT04.php` (`change_while_composing`, `order_changes_while_composing`), cargada también por `CNX01.php` |
| La tarea refleja la respuesta del transporte | `ScheduleFollowup::settle` cierra la tarea retenida; antes un contacto enviado ocupaba el cupo semanal sin límite | `CNX01.php`, `OUT04.php` |
| Vinculación de artículos | `Module` enlaza un trabajo de reposición con su suscripción vigente (`NotifyRestock::linked_stock`) | `CNX01.php` |
| Cumpleaños mínimo | `CommercialContactFacts` admite la finalidad `birthday`; antes respondía siempre «retirado» | `SEG02.php` |

Siguen sin verificar: la carrera SQL entre la baja y el despacho con dos conexiones, el montaje de `Module` sobre WooCommerce real y los trabajos de la lista de interés, cuyo identificador no permite recuperar el producto y quedan bloqueados por evidencia incompleta. Ningún transporte comercial llama todavía a estos métodos.

Resolver antes de conectar el transporte:

- `RecoverCart::finished` no cierra la agenda si la reserva responde `not_held` (acuse tras el barrido, desde otro proceso, o aviso cerrado por una compra durante el envío). El trabajo puede seguir ocupando el cupo, o el contacto no contar para el límite semanal.
- Un trabajo `uncertain` no tiene salida: falta definir quién concilia y cómo.
- Tras un envío `failed` o `aborted` el trabajo queda `held`. Si antes del reintento el carrito desaparece, vence o cambia de versión, la lectura inicial de `before_send` o `schedule` no conoce ese trabajo y no lo cancela: sigue ocupando el cupo promocional.

### Regresiones

Informado por el lanzador y recogido en la revisión (PHP 8.2.29 CLI, sin salida adjunta): `CNX01`, `SEG02`, `MKT05`, `OUT02`, `OUT04`, `OUT05`, `OUT06`, `CRM03`, `SEG01` y `OUT99` en verde, con la primera corrección de `NotifyInterested` incluida.

Después se cambiaron `FollowupStore` (la fecha del cupo se renueva al enviar) y otra vez `NotifyInterested` (ver [SEG02](SEG02.md)). La revisión del lote recoge la repetición en verde de esos controles según el lanzador (sin salida adjunta). La integración posterior cambió `Module.php`: el coordinador debe repetirlos sobre la versión final.

El último informe del lanzador da en verde `MKT01` con MySQL temporal, que incluye el caso SQL de retención antigua con envío reciente (sin salida adjunta).

## Reversión

Revertir los cambios del lote devuelve el comportamiento anterior; las tareas ya marcadas `sent` o `uncertain` se conservan. Retirar el montaje del adaptador y restaurar el componente anterior tras revisión. Conservar las claves de deduplicación, las bajas y los datos confirmados.
