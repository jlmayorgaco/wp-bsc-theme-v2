# FIN01 · Cerrar el producto local con evidencia reproducible

R4 · Validación y entornos · ola 41 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Integrar todos los cortes locales en copia limpia, ejecutar verificación de activos, PHP, contratos, Playwright y matriz adversarial. Identificar funciones sujetas a cuentas.

Consultar el [contrato de esta entrega](../ENTREGA.md) y conservar los flujos ya probados.

## Entradas

- [REV01](REV01.md) Revisión independiente de cobros y concurrencia
- [REV02](REV02.md) Revisión independiente de privacidad y autonomía
- [OPS11](OPS11.md) Medir carga y recuperar el entorno local
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [MVP01](MVP01.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `docs/chat-bsc/evidencia/CORTE-LOCAL.md`
- `docs/chat-bsc/evidencia/aceptacion/FIN01.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Storefront/Widget.php` y `plugins/bsc-chat/src/Http/WebChatController.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app01.spec.js --project=desktop --workers=1 --retries=0`
- `bash tools/chat-test.sh CON04`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Contrastar fuentes, artefactos y evidencia desde una copia limpia. Identificar la primera diferencia y detener el cierre si persiste.
3. Documentar el resultado observable que recibirán [STG01](STG01.md).

## Criterios de aceptación

- [ ] Adjuntar la matriz de QA12 con cada capacidad exigida alcanzada desde su entrada, sin efectos externos. Ejecutar el paquete desde una instalación limpia y una actualización, con el administrador cerrado durante la prueba de cola.
- [ ] Cada recorrido tiene versión, semilla, comandos, resultado y enlace de revisión independiente. Cero bloqueos graves y ninguna prueba omitida declarada verde.
- [ ] Una instalación nueva ofrece Practicar sin clave ni gasto. Desactivar elimina recursos de la tienda y conserva datos recuperables.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `npm run check` y acta reproducible con mediciones y resultados por criterio.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/FIN01.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.
