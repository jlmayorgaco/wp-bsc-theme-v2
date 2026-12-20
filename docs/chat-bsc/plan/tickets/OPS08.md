# OPS08 · Ensayar respaldo, apagado y restauración

R4 · Validación y entornos · ola 43 · revisión especializada · entorno externo con autorización específica

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Medir tiempos de recuperación en staging. Probar bandera, pausa de workers, copia, rollback y drenaje ordenado sin sobrescribir tienda.

## Entradas

- [STG01](STG01.md) Preparar staging saneado y cerrado
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [OPS01](OPS01.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `docs/chat-bsc/operacion/restauracion.md`
- `docs/chat-bsc/evidencia/aceptacion/OPS08.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Application/Operations/HealthQueries.php` y `plugins/bsc-chat/src/Application/Operations/PauseChannel.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh OPS01`

## Secuencia de trabajo

1. Validar primero bloqueo sin cuenta y con dobles. Registrar entorno, titular, autorización, presupuesto, responsable de parada y alcance antes de usar cualquier servicio.
2. Limitarse a los destinos autorizados y documentar cada efecto. No habilitar producción por el mero hecho de reservar.
3. Documentar el resultado observable para [QA05](QA05.md).

## Criterios de aceptación

- [ ] Mientras se apaga chat finaliza una compra de prueba. Restaurar conserva última posición y pagos sin recontactar.
- [ ] Si integridad no cuadra mantener salidas cerradas. Registrar responsable, tiempo y pasos de conciliación.
- [ ] Registrar los límites ensayados, los resultados por entorno y la desactivación o reversión verificada. Ningún caso simulado cuenta como evidencia real.

## Verificación y entrega

- Seguir el protocolo de [pruebas con autorización](../CALIDAD.md). Verificar primero denegación sin acceso. No ejecutar en CI ordinaria.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/OPS08.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Restituir las banderas y permisos del ensayo, reconciliar efectos antes de repetir.
