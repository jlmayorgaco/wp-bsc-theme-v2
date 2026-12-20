# CAN02 · Conectar Instagram con identidad propia

R2 · Canales y asistencia · ola 25 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Distinguir entrada, eco, adjunto y reacción. Conservar ID de cuenta y remitente por canal. Hidratar ventana a partir del evento válido.

Consultar el [contrato de esta entrega](../CANALES.md) y conservar los flujos ya probados.

## Entradas

- [CAN01](CAN01.md) Conectar WhatsApp mediante transporte inyectado
- [META04](META04.md) Adaptador de Instagram
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [IA16](IA16.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Infrastructure/Meta/Instagram.php`
- `plugins/bsc-chat/src/Infrastructure/Meta/EventCodec.php`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/tests/integration/CAN02.php`
- `plugins/bsc-chat/src/Http/MetaEndpoints.php`
- `plugins/bsc-chat/src/Http/WebhookController.php`
- `plugins/bsc-chat/src/Infrastructure/Meta/GraphHttp.php`
- `plugins/bsc-chat/src/Infrastructure/Meta/Transport.php`
- `docs/chat-bsc/evidencia/aceptacion/CAN02.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Infrastructure/Meta/WhatsApp.php` y `plugins/bsc-chat/src/Infrastructure/Meta/Transport.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh META04`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [CAN03](CAN03.md), [CAN06](CAN06.md), [IA31](IA31.md).

## Criterios de aceptación

- [ ] Confirmar modalidad de Instagram Login, callback, suscripción y permiso de cuenta profesional mediante dobles. Destinatario IGSID acotado a la cuenta. Probar comentario, respuesta privada elegible, cierre de ventana y eco de la aplicación nativa.
- [ ] Dos cuentas con mismo alias nunca comparten hilo. Eco no genera respuesta y reintento no duplica.
- [ ] Adjunto no compatible pide revisión sin abrir URL arbitraria. Ventana vencida conserva nota y bloquea salida indebida.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `bash tools/chat-test.sh CAN02`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/CAN02.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.
