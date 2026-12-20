# SEC05 · Privacidad de suscripciones y permisos de administración

R1 · Venta y práctica · ola 18 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Cerrar hallazgos de QA07 restantes. Comprobar permiso antes de existencia y validación de objeto. Cifrar endpoint y claves push con borrado por usuario.

Resolver [QA07-H01 y H02](../../evidencia/QA07.md). Revisar el orden en Routes::prepare y RequestGuard. Autorizar primero el permiso de ruta y después resolver el ámbito del objeto sin revelar si existe.

## Entradas

- [SEC02](SEC02.md) Secretos protegidos y rotación verificable
- [QA07](QA07.md) Control de permisos y aislamiento de datos
- [DB05](DB05.md) Migraciones pequeñas reanudables y compatibles
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [ADM13](ADM13.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/tests/integration/QA07.php`
- `plugins/bsc-chat/src/Http/Routes.php`
- `plugins/bsc-chat/src/Http/RequestGuard.php`
- `plugins/bsc-chat/src/Infrastructure/Db/NotifyStore.php`
- `plugins/bsc-chat/src/Http/NotifyController.php`
- `plugins/bsc-chat/src/Http/AssistantController.php`
- `plugins/bsc-chat/tests/integration/SEC05.php`
- `docs/chat-bsc/evidencia/aceptacion/SEC05.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Application/Operations/ProviderKeys.php` y `plugins/bsc-chat/app/src/sections/settings/Providers.jsx`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh QA07`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [CNX06](CNX06.md), [DAT01](DAT01.md).

## Criterios de aceptación

- [ ] Para una sesión sin capacidad, probar GET de objeto real e inexistente y POST de conocimiento con cuerpo válido e inválido. La denegación precede a validación y resolución.
- [ ] Un perfil sin acceso recibe la misma respuesta en objeto ausente y existente. Rotar sin perder suscripción propia.
- [ ] Suscripción revocada no vuelve por reintento. Verificar almacenamiento y logs con valores centinela.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- Repetir `bash tools/chat-test.sh QA07` y actualizar solo la aserción de caracterización del hallazgo corregido, manteniendo el resto de la matriz.
- `bash tools/chat-test.sh SEC05`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/SEC05.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.
