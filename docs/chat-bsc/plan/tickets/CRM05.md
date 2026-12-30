# CRM05 · Puntos, regalos, encargos y apartado en tienda

R3 · Operación y fidelización · ola 30 · revisión estándar · trabajo local sin red externa

**Agente sugerido** Luna. Requiere una segunda persona o agente para cerrar.

## Resultado y alcance

Usar el saldo de la tienda, distinguir stock showroom y envío, expiración de apartado y encargo sin reserva. Ocultar precio al destinatario del regalo.

## Entradas

- [CRM04](CRM04.md) Ficha verificada, preferencias y notas internas
- [VENTA05](VENTA05.md) Validar y canjear la bolsa en WooCommerce
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [CRM02](CRM02.md), [CRM03](CRM03.md), [NEG05](NEG05.md), [NEG06](NEG06.md), [NEG07](NEG07.md), [NEG10](NEG10.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Loyalty/TakeSpecialOrder.php`
- `plugins/bsc-chat/src/Application/Loyalty/LoyaltyActions.php`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/tests/integration/CRM05.php`
- `docs/chat-bsc/evidencia/aceptacion/CRM05.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Admin/OrderLink.php` y `plugins/bsc-chat/app/src/sections/conversations/Thread.jsx`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh CRM02`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [SEG02](SEG02.md).

## Criterios de aceptación

- [ ] Dos peticiones para la última unidad obtienen un apartado. Expirar repone una vez. Mostrar saldo solo a titular.
- [ ] Encargo agotado no crea venta, regalo no comparte datos privados ni otorga puntos antes de pago.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `bash tools/chat-test.sh CRM05`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/CRM05.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.
