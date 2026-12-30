# LAN05 · Activar seguimiento por finalidad y canal

R5 · Piloto y aceptación · ola 52 · revisión especializada · entorno externo con autorización específica

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Habilitar solo flujos con política firmada, uno a la vez. Revisar abandono, entrega, recompra, reposición, cumpleaños, recordatorio de taller y baja.

## Entradas

- [LAN07](LAN07.md) Habilitar Instagram de forma independiente
- [CNX08](CNX08.md) Conciliar plantillas de Meta en cuenta de ensayo
- [POS06](POS06.md) Preparación, despacho y transportadora conectada en pruebas
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [OUT02](OUT02.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `docs/chat-bsc/operacion/seguimiento.md`
- `docs/chat-bsc/evidencia/aceptacion/LAN05.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Domain/Outreach/ContactPolicy.php` y `plugins/bsc-chat/src/Application/Outreach/ScheduleFollowup.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh OUT02`

## Secuencia de trabajo

1. Validar primero bloqueo sin cuenta y con dobles. Registrar entorno, titular, autorización, presupuesto, responsable de parada y alcance antes de usar cualquier servicio.
2. Limitarse a los destinos autorizados y documentar cada efecto. No habilitar producción por el mero hecho de reservar.
3. Documentar el resultado observable para [LAN06](LAN06.md).

## Criterios de aceptación

- [ ] Por flujo medir contactos únicos, quejas y bajas con denominador. Umbral propuesto menor al 1 % de bajas y cero duplicados.
- [ ] Al exceder umbral o detectar contacto tras retiro pausar finalidad y cancelar pendientes verificando cola.
- [ ] Registrar los límites ensayados, los resultados por entorno y la desactivación o reversión verificada. Ningún caso simulado cuenta como evidencia real.

## Verificación y entrega

- Seguir el protocolo de [pruebas con autorización](../CALIDAD.md). Verificar primero denegación sin acceso. No ejecutar en CI ordinaria.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/LAN05.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Restituir las banderas y permisos del ensayo, reconciliar efectos antes de repetir.
