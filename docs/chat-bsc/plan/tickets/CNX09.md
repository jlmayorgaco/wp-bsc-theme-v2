# CNX09 · Conciliar inversión y conversiones de prueba

R4 · Validación y entornos · ola 45 · revisión especializada · entorno externo con autorización específica

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Con autorización de destinos de prueba contrastar eventos de GA4 y Meta con libro Woo y gasto de cuenta de ensayo. Sin identificadores personales.

## Entradas

- [QA06](QA06.md) Pagar en Wompi de pruebas y conciliar Meta
- [BI15](BI15.md) Ensayar Pixel, CAPI, GA4 e inversión
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [BI09](BI09.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `docs/chat-bsc/pruebas/atribucion-sandbox.md`
- `plugins/bsc-chat/src/Infrastructure/Analytics/TestDestination.php`
- `docs/chat-bsc/evidencia/aceptacion/CNX09.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Application/Analytics/SyncCampaigns.php` y `plugins/bsc-chat/src/Infrastructure/Analytics/MetaInsightsReader.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh BI09`

## Secuencia de trabajo

1. Validar primero bloqueo sin cuenta y con dobles. Registrar entorno, titular, autorización, presupuesto, responsable de parada y alcance antes de usar cualquier servicio.
2. Limitarse a los destinos autorizados y documentar cada efecto. No habilitar producción por el mero hecho de reservar.
3. Documentar el resultado observable para [LAN06](LAN06.md).

## Criterios de aceptación

- [ ] Un pago, recarga y devolución concilian en cada destino con ventana y moneda anotadas. Documentar diferencias de atribución.
- [ ] Sin acceso a un destino dejar su validación pendiente. No imputar retorno a un grupo sin datos.
- [ ] Registrar los límites ensayados, los resultados por entorno y la desactivación o reversión verificada. Ningún caso simulado cuenta como evidencia real.

## Verificación y entrega

- Seguir el protocolo de [pruebas con autorización](../CALIDAD.md). Verificar primero denegación sin acceso. No ejecutar en CI ordinaria.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/CNX09.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Restituir las banderas y permisos del ensayo, reconciliar efectos antes de repetir.
