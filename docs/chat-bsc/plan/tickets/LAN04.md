# LAN04 · Ampliar Web y atender WhatsApp supervisado

R5 · Piloto y aceptación · ola 50 · revisión especializada · entorno externo con autorización específica

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Separar ampliación Web y activación WhatsApp con aprobación y reversión independientes. Confirmar turnos y respuesta humana.

## Entradas

- [LAN03](LAN03.md) Evaluar acceso Web limitado
- [QA02](QA02.md) Ensayo de Meta con cuentas de prueba
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [META03](META03.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `docs/chat-bsc/operacion/salida-whatsapp.md`
- `docs/chat-bsc/evidencia/aceptacion/LAN04.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Infrastructure/Meta/WhatsApp.php` y `plugins/bsc-chat/src/Application/Data/ChannelEvent.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh META03`

## Secuencia de trabajo

1. Validar primero bloqueo sin cuenta y con dobles. Registrar entorno, titular, autorización, presupuesto, responsable de parada y alcance antes de usar cualquier servicio.
2. Limitarse a los destinos autorizados y documentar cada efecto. No habilitar producción por el mero hecho de reservar.
3. Documentar el resultado observable para [LAN07](LAN07.md).

## Criterios de aceptación

- [ ] Mostrar primera respuesta p95 menor a un minuto en horario con muestra declarada y sin degradar compra.
- [ ] Interrumpir Meta y verificar que Woo funciona, quedan pendientes visibles y se puede pausar solo WhatsApp.
- [ ] Registrar los límites ensayados, los resultados por entorno y la desactivación o reversión verificada. Ningún caso simulado cuenta como evidencia real.

## Verificación y entrega

- Seguir el protocolo de [pruebas con autorización](../CALIDAD.md). Verificar primero denegación sin acceso. No ejecutar en CI ordinaria.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/LAN04.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Restituir las banderas y permisos del ensayo, reconciliar efectos antes de repetir.
