# LAN06 · Medir primera campaña con control

R5 · Piloto y aceptación · ola 53 · revisión especializada · entorno externo con autorización específica

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Revisar audiencia elegible, exclusiones, control estable, plantilla, presupuesto y reglas de parada con titular antes de autorizar una campaña.

## Entradas

- [LAN05](LAN05.md) Activar seguimiento por finalidad y canal
- [CNX09](CNX09.md) Conciliar inversión y conversiones de prueba
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [MKT10](MKT10.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `docs/chat-bsc/operacion/campana.md`
- `docs/chat-bsc/evidencia/aceptacion/LAN06.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Domain/Outreach/FrequencyCap.php` y `plugins/bsc-chat/src/Domain/Outreach/ControlGroup.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh MKT10`

## Secuencia de trabajo

1. Validar primero bloqueo sin cuenta y con dobles. Registrar entorno, titular, autorización, presupuesto, responsable de parada y alcance antes de usar cualquier servicio.
2. Limitarse a los destinos autorizados y documentar cada efecto. No habilitar producción por el mero hecho de reservar.
3. Documentar el resultado observable para [FIN02](FIN02.md).

## Criterios de aceptación

- [ ] Medir diferencia neta de conversión, gasto, devoluciones y bajas por grupo. Grupos pequeños no se muestran.
- [ ] Sin autorización separada no enviar. Control contactado invalida evaluación y obliga a detener.
- [ ] Registrar los límites ensayados, los resultados por entorno y la desactivación o reversión verificada. Ningún caso simulado cuenta como evidencia real.

## Verificación y entrega

- Seguir el protocolo de [pruebas con autorización](../CALIDAD.md). Verificar primero denegación sin acceso. No ejecutar en CI ordinaria.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/LAN06.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Restituir las banderas y permisos del ensayo, reconciliar efectos antes de repetir.
