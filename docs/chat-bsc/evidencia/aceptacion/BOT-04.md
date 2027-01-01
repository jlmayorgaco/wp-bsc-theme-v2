# BOT-04 · Subir autonomía solo en tareas validadas

Issue #187. **Estado: parcial. Ejecutado en local con dobles; el ensayo da `bloqueado`.** Bloqueado por BOT-03, OPS-01, LAN03 y LAN04. No sube ningún nivel ni abre tráfico.

## Criterios

| Criterio | Comprobación | Estado |
|---|---|---|
| Interruptor por capacidad ensayado | Por canal: `apagar_solo_una`, `bajada_por_descartes` sobre `AutonomyPolicy` | `ok` en los tres canales, con dobles. No cubre lo ya encolado |
| Solo tareas validadas | `defecto_sugerencia`, `intencion_bloqueada`, `sin_muestra_no_sube` | `ok` en los tres canales. Comprueba las guardias, no valida tareas con una muestra |
| Auditar 20 hilos por nivel y los incidentes | Requisito `auditoria_hilos` | Pendiente, requiere piloto |
| Web al 10 % y cohortes | Requisito `cohortes` | Pendiente, requiere LAN03 y LAN04 |
| p95 de checkout dentro del límite | Requisito `p95_checkout`. No hay límite acordado ni medición | Pendiente |
| Cierre neto frente a atención habitual | Requisito `cierre_neto` | Pendiente, requiere datos del piloto |

## Hallazgo que bloquea

`REV02-A1` ([revisión de privacidad](../../pruebas/revision-privacidad.md)): al enviar, un mensaje del bot no vuelve a comprobar el nivel de autonomía. Bajar una capacidad frena turnos nuevos, pero **no retira lo ya encolado**. La pausa del canal sí lo detiene. Mientras la sonda diga `CONFIRMADO`, el ensayo deja BOT-04 en «bloqueado». Corregirlo exige guardar la intención con el mensaje, en archivos compartidos del chat que este lote no toca.

El cierre de compra automático usa un nivel por banderas y no por este umbral (`REV02-A2`). El interruptor ensayado no lo cubre.

En los dos ensayos (sin DB y con DB desechable), `rev02:A1` quedó en `pendiente` y `rev02:guardias` en `ok`. Detalle en [FIN01](FIN01.md#resultados-observados).

## Límites y reversión

No hay muestra, piloto ni acceso externo: no se midieron p95, cierre neto ni cohortes, y los hilos no se auditaron. El nivel «encendido» de los casos existe solo en un almacén en memoria. Instagram necesita LAN07 por separado. Reversión: ver [FIN01](FIN01.md#reversión).
