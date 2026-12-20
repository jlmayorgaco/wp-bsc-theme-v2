# LAN02 · Supervisar borradores en piloto interno

R5 · Piloto y aceptación · ola 47 · revisión especializada · entorno externo con autorización específica

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Con autorización específica observar una semana de sugerencias internas sin salida automática. Clasificar correcciones, coste y derivaciones. Mantener muestra seudonimizada.

## Entradas

- [LAN01](LAN01.md) Capacitar al equipo en Practicar
- [IA10](IA10.md) Prueba de conectividad real de DeepSeek
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [IA19](IA19.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `docs/chat-bsc/operacion/piloto-interno.md`
- `docs/chat-bsc/evidencia/aceptacion/LAN02.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/app/src/sections/home/Home.jsx` y `plugins/bsc-chat/src/Application/Assistant/ShadowRun.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh IA19`

## Secuencia de trabajo

1. Validar primero bloqueo sin cuenta y con dobles. Registrar entorno, titular, autorización, presupuesto, responsable de parada y alcance antes de usar cualquier servicio.
2. Limitarse a los destinos autorizados y documentar cada efecto. No habilitar producción por el mero hecho de reservar.
3. Documentar el resultado observable para [LAN03](LAN03.md), [IA11](IA11.md).

## Criterios de aceptación

- [ ] Proponer avance solo con más del 80 % aceptado sin cambio y cero fallos de precio, privacidad o intención. Registrar denominador y cobertura.
- [ ] Si falta muestra o se supera presupuesto continuar en borrador o apagar. Ninguna promoción automática.
- [ ] Registrar los límites ensayados, los resultados por entorno y la desactivación o reversión verificada. Ningún caso simulado cuenta como evidencia real.

## Verificación y entrega

- Seguir el protocolo de [pruebas con autorización](../CALIDAD.md). Verificar primero denegación sin acceso. No ejecutar en CI ordinaria.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/LAN02.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Restituir las banderas y permisos del ensayo, reconciliar efectos antes de repetir.
