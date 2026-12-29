# FIN02 · Cerrar alcance completo y aceptar operación

R5 · Piloto y aceptación · ola 54 · revisión especializada · entorno externo con autorización específica

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Cruzar entregables técnicos y de operación con versiones desplegadas, responsables, permisos y ensayos reales autorizados. Confirmar restauración, rotación y guía de incidentes.

Consultar el [contrato de esta entrega](../ENTREGA.md) y conservar los flujos ya probados.

## Entradas

- [LAN06](LAN06.md) Medir primera campaña con control
- [IA22](IA22.md) Reconocer un producto por foto
- [IA24](IA24.md) Prueba real de transcripción de voz
- [QA05](QA05.md) Auditoría de paquete y publicación gradual
- [IA35](IA35.md) Validar OCR con un proveedor autorizado en ensayo
- [VT19](VT19.md) Validar facturación de invitada y correo del comercio
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `docs/chat-bsc/evidencia/ACEPTACION-FINAL.md`
- `docs/chat-bsc/evidencia/aceptacion/FIN02.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Storefront/Widget.php` y `plugins/bsc-chat/src/Http/WebChatController.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app01.spec.js --project=desktop --workers=1 --retries=0`
- `bash tools/chat-test.sh CON04`

## Secuencia de trabajo

1. Validar primero bloqueo sin cuenta y con dobles. Registrar entorno, titular, autorización, presupuesto, responsable de parada y alcance antes de usar cualquier servicio.
2. Limitarse a los destinos autorizados y documentar cada efecto. No habilitar producción por el mero hecho de reservar.
3. Entregar acta de cobertura y límites pendientes al responsable de operación.

## Criterios de aceptación

- [ ] Exigir aceptación separada de Web, WhatsApp e Instagram, prueba de OCR, sincronización, revocación, operación degradada y restauración. Documentar límites de la versión por canal y próxima revisión de políticas.
- [ ] Cada capacidad comprometida tiene evidencia, formación, presupuesto y estado observable. Verificar todas las dependencias y cero defectos graves abiertos.
- [ ] Si una integración sigue simulada, deshabilitada por falta de aprobación o sin evidencia, mantener abierta la aceptación completa.
- [ ] Registrar los límites ensayados, los resultados por entorno y la desactivación o reversión verificada. Ningún caso simulado cuenta como evidencia real.

## Verificación y entrega

- Seguir el protocolo de [pruebas con autorización](../CALIDAD.md). Verificar primero denegación sin acceso. No ejecutar en CI ordinaria.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/FIN02.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Restituir las banderas y permisos del ensayo, reconciliar efectos antes de repetir.
