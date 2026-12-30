# SEC02 · Secretos protegidos y rotación verificable

R1 · Venta y práctica · ola 17 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Comprobar almacenamiento fuera de rutas públicas, sustitución, revocación y vuelta a valor previo en entorno sintético. Redactar rutas, errores y respuestas.

## Entradas

- [F05](F05.md) Cifrado, seudónimos y redacción
- [ADM20](ADM20.md) Claves de proveedores desde wp-admin
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [F06](F06.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Operations/ProviderKeys.php`
- `plugins/bsc-chat/app/src/sections/settings/Providers.jsx`
- `docs/chat-bsc/operacion/secretos.md`
- `plugins/bsc-chat/tests/integration/SEC02.php`
- `tests/e2e/smoke/bsc-chat-sec02.spec.js`
- `docs/chat-bsc/evidencia/aceptacion/SEC02.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Infrastructure/Security/Encryption.php` y `plugins/bsc-chat/src/Infrastructure/Security/Redaction.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh F05`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [SEC05](SEC05.md), [CAN01](CAN01.md), [IA26](IA26.md), [OPS13](OPS13.md).

## Criterios de aceptación

- [ ] Clave centinela no aparece en JSON, HTML, mensajes, logs, mapas ni exportaciones. Confirmar que la configuración local queda excluida del paquete.
- [ ] Fallo de rotación mantiene versión válida sin exponerla. Documentar rotación real pendiente del titular, sin operarla.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- `bash tools/chat-test.sh SEC02`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-sec02.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/SEC02.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
