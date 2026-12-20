# OPS11 · Medir carga y recuperar el entorno local

R4 · Validación y entornos · ola 40 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Reproducir 30 chats por día, dos asesoras, ráfaga de 10 eventos, historia extensa y cron detenido. Medir cola, memoria, SQL, p50 y p95 y restaurar copia desechable.

## Entradas

- [QA11](QA11.md) Validar el simulador de extremo a extremo
- [OPS09](OPS09.md) Medir salud y recuperar cola estancada
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [QA04](QA04.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `docs/chat-bsc/pruebas/capacidad-local.md`
- `docs/chat-bsc/evidencia/aceptacion/OPS11.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Infrastructure/Db/CartStore.php` y `plugins/bsc-chat/src/Infrastructure/Db/Outbox.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh QA04`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Contrastar fuentes, artefactos y evidencia desde una copia limpia. Identificar la primera diferencia y detener el cierre si persiste.
3. Documentar el resultado observable para [FIN01](FIN01.md), [QA09](QA09.md).

## Criterios de aceptación

- [ ] Fijar umbral de acuse y latencia con datos del plan. Medir compra Woo con y sin módulo y distinguir medición local de staging.
- [ ] Sin proveedor la tienda permite pagar. Reanudar no duplica trabajos ni mezcla entornos.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `npm run check` y acta reproducible con mediciones y resultados por criterio.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/OPS11.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.
