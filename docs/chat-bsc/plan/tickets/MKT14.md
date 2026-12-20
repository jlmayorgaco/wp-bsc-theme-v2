# MKT14 · Convivencia entre canales y grupo de control

R3 · Operación y fidelización · ola 32 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Compartir topes con correo del tema y asignar grupo estable por campaña y cliente. Revalidar control, consentimiento y supresión antes de cada paso.

## Entradas

- [CNX01](CNX01.md) Resolver hechos reales y programar contactos
- [SEG01](SEG01.md) Recuperar compra y recompra sin duplicar
- [SEG02](SEG02.md) Activar reposición y cumpleaños consentidos
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [OUT03](OUT03.md), [MKT10](MKT10.md), [MKT11](MKT11.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Outreach/ChooseChannel.php`
- `plugins/bsc-chat/src/Application/Outreach/ScheduleCampaign.php`
- `plugins/bsc-chat/src/Domain/Outreach/ContactPolicy.php`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/tests/integration/MKT14.php`
- `docs/chat-bsc/evidencia/aceptacion/MKT14.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Application/Outreach/ScheduleFollowup.php` y `plugins/bsc-chat/src/Application/Outreach/RecoverCart.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh OUT03`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [CNX02](CNX02.md), [BI15](BI15.md).

## Criterios de aceptación

- [ ] Control configurado al 20 % en fixture conserva integrantes tras reinicio y no recibe contacto ni correo alterno.
- [ ] WhatsApp incierto no lanza correo. Fallo definitivo requiere permiso de correo independiente, tope y política.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `bash tools/chat-test.sh MKT14`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/MKT14.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.
