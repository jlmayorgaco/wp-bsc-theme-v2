# PERF03 · Paginar antes de leer y descifrar mensajes

R0 · Atención y protección · ola 23 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Aplicar equipo, estado y canal en la consulta, ordenar por espera e ID y usar cursor estable ligado al filtro. Buscar por campos públicos autorizados, sin indexar texto privado.

## Entradas

- [DB05](DB05.md) Migraciones pequeñas reanudables y compatibles
- [SEC03](SEC03.md) Entregar responsable y ventana reales por hilo
- [IN03](IN03.md) Listas, historial, agentes y lecturas
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [DB03](DB03.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Infrastructure/Db/InboxReader.php`
- `plugins/bsc-chat/src/Application/Inbox/InboxQueries.php`
- `docs/chat-bsc/contratos/InboxPage.yaml`
- `plugins/bsc-chat/tests/integration/PERF03.php`
- `docs/chat-bsc/evidencia/aceptacion/PERF03.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Infrastructure/Db/Schema.php` y `plugins/bsc-chat/src/Application/Inbox/WindowStatus.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh IN03`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [UX12](UX12.md), [PERF04](PERF04.md).

## Criterios de aceptación

- [ ] Sembrar 1.000 hilos y una coincidencia en posición 51. Consultar página de 50 descifra como máximo sus 50 vistas previas.
- [ ] Empates y altas concurrentes no duplican filas. Cursor de otro equipo se rechaza y recuento excluye notas.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `bash tools/chat-test.sh PERF03`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/PERF03.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.
