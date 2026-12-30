# BLD01 · Verificar una compilación reproducible de la interfaz

R0 · Atención y protección · ola 19 · revisión estándar · trabajo local sin red externa

**Agente sugerido** Haiku. Requiere una segunda persona o agente para cerrar.

## Resultado y alcance

Revisar 2acb60f y 85139b1. Detectar artefactos JS, CSS, hash y mapas desincronizados desde fuentes sin sobrescribir cambios de otras personas.

Consultar el [contrato de esta entrega](../ENTREGA.md) y conservar los flujos ya probados.

## Entradas

- [APP01](APP01.md) Base de la aplicación de Chat BSC en wp-admin
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [F01](F01.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `tools/build-bsc-chat-app.cjs`
- `tools/check-chat-assets.cjs`
- `docs/chat-bsc/evidencia/aceptacion/BLD01.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/app/src/index.jsx` y `plugins/bsc-chat/app/src/router.js`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh APP01`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app01.spec.js --project=desktop --workers=1 --retries=0`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Contrastar fuentes, artefactos y evidencia desde una copia limpia. Identificar la primera diferencia y detener el cierre si persiste.
3. Documentar el resultado observable para [PERF01](PERF01.md).

## Criterios de aceptación

- [ ] Verificar desde una copia que incluya los cambios locales el archivo InboxControls.jsx y el parcial _workspace.scss, sus importaciones, mapas, versión y dependencias. Un archivo nuevo omitido debe hacer fallar la validación.
- [ ] Ejecutar APP01–06, verificar el estado de Git de las fuentes nuevas y contrastar los recursos servidos con los compilados del mismo paquete.
- [ ] Compilar dos veces en copia limpia deja los mismos bytes o se documenta y corrige el origen de la diferencia.
- [ ] Una fuente alterada con bundle viejo hace fallar la verificación. Correr npm run check y aislar fallos ajenos.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `npm run check` y acta reproducible con mediciones y resultados por criterio.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/BLD01.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.
