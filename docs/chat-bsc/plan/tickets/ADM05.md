# ADM05 · Personalidad, horario y vista previa por canal

P1 · Experiencia · ola 10 · revisión estándar · trabajo local · hito H3

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de ADM05 acredita su alcance original. Para continuar «Personalidad, horario y vista previa por canal» revisar [IA27](IA27.md) (Fuentes aprobadas y guiones Markdown por intención). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Un cambio de tono deja precio y stock en herramientas de lectura. Comparar versión, fuentes y vista previa y poder revertir.

Hay rutas históricas retiradas o ausentes. No recrearlas. El alcance de edición y las pruebas vigentes están en las fichas anteriores. La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Ampliar la pantalla del asistente con tono, saludo, uso de emojis, horario de atención y mensaje fuera de horario. Vista previa del mismo mensaje como WhatsApp, Instagram y chat web.

Conserva borrador, comparación y publicación por versión de IA07. El horario usa America/Bogota.

## Entradas

- [UI07](UI07.md) Editar y comparar instrucciones del bot
- [ADM01](ADM01.md) Centro de control y navegación del módulo
- [Roadmap](../ROADMAP.md), hito H3. [Panel de Chat BSC](../PANEL.md) y [contrato visual](../INTERFAZ.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/views/assistant.php`
- `plugins/bsc-chat/assets/js/assistant.js`
- `sass/plugins/bsc-chat/assets/css/assistant.scss`
- `plugins/bsc-chat/assets/css/assistant.css`
- `plugins/bsc-chat/assets/css/assistant.css.map`
- `plugins/bsc-chat/src/Application/Assistant/BusinessHours.php`
- `tests/e2e/smoke/bsc-chat-adm05.spec.js`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Editar Sass y regenerar CSS y mapa solo de los archivos propios.

## Criterios de aceptación

- [ ] Cambiar el saludo en borrador se ve en la vista previa de los tres canales y no afecta lo publicado.
- [ ] Un horario inválido o solapado se rechaza con mensaje claro.
- [ ] Cubrir carga, vacío, error recuperable, éxito y permiso retirado. Teclado y foco correctos. Adjuntar captura de escritorio y móvil sin datos reales.

## Verificación y entrega

`npx --no-install playwright test tests/e2e/smoke/bsc-chat-adm05.spec.js --workers=1` con datos locales de ensayo.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
