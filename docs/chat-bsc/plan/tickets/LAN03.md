# LAN03 · Evaluar acceso Web limitado

R5 · Piloto y aceptación · ola 49 · revisión especializada · entorno externo con autorización específica

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Preparar exposición estable al 10 % con grupo comparable, permiso de producción separado, límites y reversión. Conservar atención humana.

## Entradas

- [LAN02](LAN02.md) Supervisar borradores en piloto interno
- [IA11](IA11.md) Corpus de objeciones y evaluación supervisada
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [WEB05](WEB05.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `docs/chat-bsc/operacion/piloto-web.md`
- `docs/chat-bsc/evidencia/aceptacion/LAN03.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Application/Data/InboundEvent.php` y `plugins/bsc-chat/src/Domain/Inbox/Identity.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh WEB05`

## Secuencia de trabajo

1. Validar primero bloqueo sin cuenta y con dobles. Registrar entorno, titular, autorización, presupuesto, responsable de parada y alcance antes de usar cualquier servicio.
2. Limitarse a los destinos autorizados y documentar cada efecto. No habilitar producción por el mero hecho de reservar.
3. Documentar el resultado observable para [LAN04](LAN04.md).

## Criterios de aceptación

- [ ] Comparar conversión neta, errores, coste y tiempos con control y muestra definida antes de abrir.
- [ ] Queja por salud, precio o privacidad exige pausa inmediata y conciliación. Sin muestra no ampliar.
- [ ] Registrar los límites ensayados, los resultados por entorno y la desactivación o reversión verificada. Ningún caso simulado cuenta como evidencia real.

## Verificación y entrega

- Seguir el protocolo de [pruebas con autorización](../CALIDAD.md). Verificar primero denegación sin acceso. No ejecutar en CI ordinaria.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/LAN03.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Restituir las banderas y permisos del ensayo, reconciliar efectos antes de repetir.
