# PERF01 · Comprobar dependencias de WordPress por pantalla

R0 · Atención y protección · ola 21 · revisión estándar · trabajo local sin red externa

**Agente sugerido** Luna. Requiere una segunda persona o agente para cerrar.

## Resultado y alcance

Verificar 922ed33 en BSC y otro administrador. Limitar la descarga diferida al módulo y conservar dependencias de la barra WP.

## Entradas

- [BLD01](BLD01.md) Verificar una compilación reproducible de la interfaz
- [UX01](UX01.md) Verificar la carga integrada en el administrador
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [ADM21](ADM21.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Admin/Assets.php`
- `plugins/bsc-chat/tests/integration/PERF01.php`
- `docs/chat-bsc/evidencia/aceptacion/PERF01.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/app/src/shell/Shell.jsx` y `plugins/bsc-chat/app/src/shell/Header.jsx`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh ADM21`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app01.spec.js --project=desktop --workers=1 --retries=0`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [PERF02](PERF02.md).

## Criterios de aceptación

- [ ] Medir peso y peticiones en frío y caliente, cero scripts de chat en otra pantalla y cero errores de consola.
- [ ] Menú WP, editor ajeno, teclado y regreso por historial funcionan con y sin optimización.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `bash tools/chat-test.sh PERF01`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/PERF01.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.
