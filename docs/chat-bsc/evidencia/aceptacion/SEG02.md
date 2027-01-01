# SEG02 · Evidencia local

Estado: **parcial**. No se activó nada.

Versión: base `7c74ea58` más los cambios del lote sin confirmar.

Resultados informados por el lanzador y recogidos en la revisión (PHP 8.2.29 CLI, sin salida adjunta):

- En verde `SEG02` (con los casos de baja o compra con el envío en curso), `MKT05` y las regresiones `OUT02`, `OUT04`, `OUT05`, `OUT06`, `CNX01`, `CRM03`, `SEG01` y `OUT99`.
- `MKT01`: no ejecutada en esa pasada; necesita MySQL aislado.

Después se hicieron dos correcciones (baja real que cancela el trabajo, y fecha del cupo al enviar). El último informe del lanzador, sobre el conjunto de los lotes 9 a 13, da en verde `SEG02`, `CNX01`, `MKT05`, `OUT02`, `OUT04`, `OUT05`, `OUT06`, `OUT99`, `CRM03`, `SEG01`, sintaxis y, con MySQL temporal, `MKT01` (sin salida adjunta). Después cambió `Module.php` solo en el estado de la visión del diagnóstico.

## Cambios

- `NotifyRestock` y `NotifyInterested` marcaban el aviso antes de la respuesta del proveedor y no tenían cierre: un rechazo perdía el aviso. Ahora `finished()` concilia el acuse; un fallo claro permite reintentar y una respuesta dudosa no se reenvía.
- En `NotifyInterested`, permitir el reintento reabría un interés si la baja o compra llegaba con el envío en curso: `close()` ignoraba la fila `notified`. Ahora guarda el primer motivo en `close_reason` (dentro de la fila cifrada, sin migración) sin cambiar el estado. Si `finished()` libera el envío, cancela el trabajo y cierra con ese motivo; con `sent` o respuesta dudosa sigue `notified`.
- `CommercialContactFacts` admite la finalidad `birthday`.
- `ScheduleFollowup::settle` cierra la tarea de la agenda.
- Una baja real cancela el trabajo en la agenda antes de que responda el proveedor. Con `failed` o `aborted` y un cierre anotado, `finished()` cierra ahora con ese motivo y un permiso nuevo puede reabrir. Con `sent` o respuesta dudosa queda anotado el acuse y un rechazo tardío no reabre.
- `FollowupStore` renueva `occurred_at` también al pasar a `done`: el cupo semanal se cuenta desde el envío, no desde la retención.

La ficha nombra `BirthdayOffer.php`; el equivalente existente es `PlanBirthday.php`.

## Criterio y prueba

| Criterio | Prueba en `tests/integration/SEG02.php` |
| --- | --- |
| Stock repetido: un contacto | Un trabajo, rechazo, reintento, acuse, acuse tardío y respuesta dudosa |
| Doble cron: un premio anual | Segundo proceso cede, rechazo sin marca, reintento y `already_sent` |
| Retiro de permiso y rechazo del proveedor | Baja durante la respuesta; permiso retirado antes del cumpleaños |
| Baja o compra con el envío de la lista de interés en curso | `purchase` y `withdrawal` por `failed`, `aborted`, `sent` y `ambiguous`, con el permiso simulado aún concedido: cierre con motivo, trabajo `cancelled` y sin reenvío; tras un permiso nuevo no se arrastra el cierre |
| Baja real con el trabajo ya cancelado | `failed`, `aborted`, `sent` y `ambiguous`: estado, sin reenvío y reapertura solo tras un rechazo |
| Cupo desde el envío | `FollowupStore` real sobre `wpdb` falso: `held → sent` renueva `occurred_at` y `held → cancelled` no. El SQL contra motor está en `MKT01`, en verde según el lanzador |
| 29 de febrero | 2027 y 2028 con las dos reglas |
| Sin política, pendiente con razón | `rule_disabled` en reposición; sin regla de febrero el módulo no se construye (`invalid_feb29_rule`) |

## Sin verificar o pendiente

- Estos casos de uso no están montados en `Module` y no hay transporte comercial.
- Negocio: elegir 28 de febrero o 1 de marzo y aprobar la política del premio anual.
- Sin probar contra motor: dos conexiones SQL simultáneas y conexión real.
- Si el rechazo llega después de que la baja cancele el trabajo pero antes de `close()`, la fila queda `notified`: no se reenvía, pero tampoco se reabre. Quien conecte la baja debe registrar ambos en la misma operación o conciliar esas filas.
- Antes de conectar un transporte: conciliar trabajos `uncertain`, cerrar la agenda tras `not_held` y resolver los trabajos retenidos cuando el carrito cambia antes del reintento (ver [CNX01](CNX01.md)).

## Reversión

Revertir los archivos citados conservando claves de deduplicación, bajas y marcas ya escritas.
