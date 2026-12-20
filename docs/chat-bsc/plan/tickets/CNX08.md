# CNX08 · Conciliar plantillas de Meta en cuenta de ensayo

R4 · Validación y entornos · ola 44 · revisión especializada · entorno externo con autorización específica

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Conectar TemplateStore a cuenta autorizada de ensayo. Comparar nombre, idioma, categoría, contenido y versión. Actualizar estado con lectura verificada.

## Entradas

- [QA02](QA02.md) Ensayo de Meta con cuentas de prueba
- [MKT16](MKT16.md) Ofertas, contexto de respuesta y plantillas simuladas
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [MKT09](MKT09.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Infrastructure/Meta/TemplateStoreAdapter.php`
- `docs/chat-bsc/pruebas/plantillas-meta.md`
- `docs/chat-bsc/evidencia/aceptacion/CNX08.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Infrastructure/Meta/TemplateRegistry.php` y `plugins/bsc-chat/src/Application/Outreach/DraftCopy.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh MKT09`

## Secuencia de trabajo

1. Validar primero bloqueo sin cuenta y con dobles. Registrar entorno, titular, autorización, presupuesto, responsable de parada y alcance antes de usar cualquier servicio.
2. Limitarse a los destinos autorizados y documentar cada efecto. No habilitar producción por el mero hecho de reservar.
3. Documentar el resultado observable para [LAN05](LAN05.md).

## Criterios de aceptación

- [ ] Repetición idéntica enlaza una plantilla. Rechazo o cambio de contenido impide programar y expone motivo útil.
- [ ] Salir al faltar autorización o límite. No enviar a base comercial ni activar canal real.
- [ ] Registrar los límites ensayados, los resultados por entorno y la desactivación o reversión verificada. Ningún caso simulado cuenta como evidencia real.

## Verificación y entrega

- Seguir el protocolo de [pruebas con autorización](../CALIDAD.md). Verificar primero denegación sin acceso. No ejecutar en CI ordinaria.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/CNX08.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Restituir las banderas y permisos del ensayo, reconciliar efectos antes de repetir.
