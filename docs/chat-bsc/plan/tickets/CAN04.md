# CAN04 · Continuidad Web a WhatsApp con verificación

R2 · Canales y asistencia · ola 27 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Preparar traspaso voluntario con código de un uso, resumen mínimo y comprobación del destino. Respetar horarios y consentimiento.

## Entradas

- [CAN03](CAN03.md) Evitar envíos tardíos tras toma o pausa
- [WEB05](WEB05.md) Conectar el canal web al núcleo
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [WEB01](WEB01.md), [WEB04](WEB04.md), [CX04](CX04.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Web/ContinueOnWhatsApp.php`
- `plugins/bsc-chat/assets/js/widget.js`
- `plugins/bsc-chat/src/Infrastructure/Web/WooSessionCart.php`
- `plugins/bsc-chat/tests/integration/CAN04.php`
- `tests/e2e/smoke/bsc-chat-can04.spec.js`
- `docs/chat-bsc/evidencia/aceptacion/CAN04.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Application/Inbox/DeliverMessage.php` y `plugins/bsc-chat/src/Infrastructure/Db/MessageDeliveryStore.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh WEB05`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [CX09](CX09.md).

## Criterios de aceptación

- [ ] En móvil transferir conserva productos y asunto, sin notas, dirección o token de pago en enlace.
- [ ] Reuso, otra cuenta o vencimiento abren hilo independiente. Sin permiso no unir contactos por alias.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- `bash tools/chat-test.sh CAN04`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-can04.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/CAN04.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
