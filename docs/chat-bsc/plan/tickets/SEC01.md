# SEC01 · Autorizar la bolsa en cada lectura y escritura

R0 · Atención y protección · ola 21 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Aplicar bsc_chat_sell y acceso al hilo antes de resolver la bolsa. Comprobar el rechazo en servidor si cambia el equipo. La retirada visual corresponde a SEC04.

Resolver [QA07-H04](../../evidencia/QA07.md) en el descriptor de Sales_quote. Verificar transición a sell con nonce, propiedad y alcance activos.

## Entradas

- [HTTP02](HTTP02.md) Controladores REST de la bandeja
- [SALE01](SALE01.md) Carrito asociado y consultas de venta
- [QA07](QA07.md) Control de permisos y aislamiento de datos
- [APP06](APP06.md) Bolsa y enlace de pago en Conversaciones
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [F04](F04.md), [HTTP01](HTTP01.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/tests/integration/QA07.php`
- `plugins/bsc-chat/src/Http/Routes.php`
- `plugins/bsc-chat/src/Http/InboxController.php`
- `plugins/bsc-chat/tests/integration/SEC01.php`
- `docs/chat-bsc/evidencia/aceptacion/SEC01.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Http/NotesController.php` y `plugins/bsc-chat/src/Application/Inbox/InboxQueries.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh QA07`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app06.spec.js --project=desktop --workers=1 --retries=0`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [SEC03](SEC03.md), [VENTA05](VENTA05.md).

## Criterios de aceptación

- [ ] Con acceso de lectura únicamente se puede abrir el hilo pero no consultar la bolsa, incluso al llamar directamente a la ruta.
- [ ] Solo lectura y un identificador ajeno dan denegación sin líneas, importe ni diferencia de existencia.
- [ ] Vendedora asignada lee su hilo. Revocar durante una carga descarta respuesta y caché.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- Repetir `bash tools/chat-test.sh QA07` y actualizar solo la aserción de caracterización del hallazgo corregido, manteniendo el resto de la matriz.
- `bash tools/chat-test.sh SEC01`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/SEC01.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.
