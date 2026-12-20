# LAN01 · Capacitar al equipo en Practicar

R5 · Piloto y aceptación · ola 46 · revisión especializada · entorno externo con autorización específica

**Agente sugerido** Haiku. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Entregar guía breve dentro de WP con rúbrica por rol y organizar práctica autorizada con fixtures reiniciables.

## Entradas

- [QA05](QA05.md) Auditoría de paquete y publicación gradual
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [APP02](APP02.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `docs/chat-bsc/operacion/capacitacion.md`
- `plugins/bsc-chat/app/src/sections/home/Training.jsx`
- `plugins/bsc-chat/app/src/sections/home/Home.jsx`
- `docs/chat-bsc/evidencia/aceptacion/LAN01.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/app/src/sections/conversations/Inbox.jsx` y `plugins/bsc-chat/app/src/sections/conversations/List.jsx`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh APP02`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app02.spec.js --project=desktop --workers=1 --retries=0`

## Secuencia de trabajo

1. Validar primero bloqueo sin cuenta y con dobles. Registrar entorno, titular, autorización, presupuesto, responsable de parada y alcance antes de usar cualquier servicio.
2. Limitarse a los destinos autorizados y documentar cada efecto. No habilitar producción por el mero hecho de reservar.
3. Documentar el resultado observable para [LAN02](LAN02.md).

## Criterios de aceptación

- [ ] Cada asesora localiza siguiente pendiente, toma, cambia combo, recupera borrador y concilia un enlace sin enviarlo de nuevo.
- [ ] Supervisión pausa una cuenta, distingue prueba y tienda y recupera el servicio sin usar datos de clientas.
- [ ] Registrar los límites ensayados, los resultados por entorno y la desactivación o reversión verificada. Ningún caso simulado cuenta como evidencia real.

## Verificación y entrega

- Seguir el protocolo de [pruebas con autorización](../CALIDAD.md). Verificar primero denegación sin acceso. No ejecutar en CI ordinaria.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/LAN01.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Restituir las banderas y permisos del ensayo, reconciliar efectos antes de repetir.
