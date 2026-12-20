# REV02 · Revisión independiente de privacidad y autonomía

R4 · Validación y entornos · ola 40 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Recorrer equipo, suscripción, cambio de cuenta, revocación, límites de IA, borrado y compilado con valores centinela. Revisar cada contrato nuevo.

## Entradas

- [QA11](QA11.md) Validar el simulador de extremo a extremo
- [UX14](UX14.md) Bandeja instalable sin almacenar conversaciones
- [QA12](QA12.md) Demostrar conexión de cada capacidad desde el arranque real
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [QA07](QA07.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `docs/chat-bsc/pruebas/revision-privacidad.md`
- `docs/chat-bsc/evidencia/aceptacion/REV02.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Admin/Assets.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh QA07`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Contrastar fuentes, artefactos y evidencia desde una copia limpia. Identificar la primera diferencia y detener el cierre si persiste.
3. Documentar el resultado observable para [FIN01](FIN01.md).

## Criterios de aceptación

- [ ] Comparar acceso directo a REST y controles visibles, lectores, agentes y supervisor. Cero texto privado en trazas, prompts o exportaciones indebidas.
- [ ] Cualquier fuga o acción fuera de alcance bloquea el paso. Dejar solo IDs sintéticos en informe.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `npm run check` y acta reproducible con mediciones y resultados por criterio.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/REV02.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.
