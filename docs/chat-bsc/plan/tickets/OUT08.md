# OUT08 · Panel de seguimiento y motivos de bloqueo

P3 · Seguimiento · ola 7 · revisión estándar · trabajo local

## Resultado y alcance

Implementar referencia 10 con motivo, tipo de comunicación, zona, fecha, estado, destinatario oculto y motivo de bloqueo. Permitir cancelar y editar reglas por capacidad.

Ausencia de autorización efectiva implica bloqueo comercial. Antes de salir revisar nuevamente compra, baja, incidencia y reserva de contacto entre canales.

## Entradas

- [OUT02](OUT02.md) Motor de contacto y agenda cancelable
- [UI02](UI02.md) Cliente REST, estado y sincronización
- [UI01](UI01.md) Base visual BSC y navegación del administrador
- [AUTOMATIZACIONES](../../AUTOMATIZACIONES.md), agenda única y reglas de contacto. [Reglas del canal](../../ARQUITECTURA.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md). [Especificación de interfaz](../INTERFAZ.md).

## Archivos propios

- `plugins/bsc-chat/assets/js/followups.js`
- `plugins/bsc-chat/assets/css/followups.css`
- `plugins/bsc-chat/views/followups.php`
- `tests/e2e/smoke/bsc-chat-out08.spec.js`
- `plugins/bsc-chat/assets/css/followups.css.map`
- `plugins/bsc-chat/src/Admin/Menu.php`
- `plugins/bsc-chat/src/Admin/Assets.php`
- `plugins/bsc-chat/views/assistant.php`
- `sass/plugins/bsc-chat/assets/css/followups.scss`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración de la ola 7

Se registra la pantalla con bsc_chat_followup. Las reglas requieren además bsc_chat_configure. Mostrar referencias parciales, fechas en UTC y causas de bloqueo. El simulador no transmite mensajes. Editar Sass y regenerar CSS y mapa.

## Criterios de aceptación

- [ ] Tabla a escritorio y lista etiquetada en móvil. Cancelación visible tras refresco. Tratamiento visual distinto de servicio y promoción.
- [ ] No habilitar envío forzado que evite restricciones. Ante conflicto recuperar versión y conservar edición.
- [ ] Cubrir carga, vacío, error recuperable, éxito y permiso retirado. Adjuntar captura de escritorio y móvil sin datos reales.

## Verificación y entrega

`npx --no-install playwright test tests/e2e/smoke/bsc-chat-out08.spec.js --workers=1` con datos locales de ensayo.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [OPS04](OPS04.md).
