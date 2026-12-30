# ADM03 · Conocimiento y preguntas sin respuesta

P1 · Experiencia · ola 10 · revisión estándar · trabajo local · hito H3

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de ADM03 acredita su alcance original. Para continuar «Conocimiento y preguntas sin respuesta» revisar [UX09](UX09.md) (Dividir ajustes largos en pasos recuperables), [IA27](IA27.md) (Fuentes aprobadas y guiones Markdown por intención). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** A 390 px se llega al primer control y a la acción de cada paso sin atravesar otros formularios.

Hay rutas históricas retiradas o ausentes. No recrearlas. El alcance de edición y las pruebas vigentes están en las fichas anteriores. La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Editor de respuestas con tema, fuente, vigencia y estado. Prueba «pregúntale» sobre el borrador. Bandeja de preguntas sin respuesta agrupadas, con acción para convertir una en entrada.

Publicar pasa por la puerta de IA21 cuando esté disponible. Las preguntas sin respuesta se muestran sin datos personales.

## Entradas

- [IA13](IA13.md) Base de conocimiento con fuente
- [ADM01](ADM01.md) Centro de control y navegación del módulo
- [Roadmap](../ROADMAP.md), hito H3. [Panel de Chat BSC](../PANEL.md) y [contrato visual](../INTERFAZ.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/views/knowledge.php`
- `plugins/bsc-chat/assets/js/knowledge.js`
- `sass/plugins/bsc-chat/assets/css/knowledge.scss`
- `plugins/bsc-chat/assets/css/knowledge.css`
- `plugins/bsc-chat/assets/css/knowledge.css.map`
- `plugins/bsc-chat/screens/knowledge.php`
- `tests/e2e/smoke/bsc-chat-adm03.spec.js`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

La pantalla se registra con su descriptor de F09 y aparece en la navegación de PANEL. No editar `Menu.php` ni `Assets.php`. Editar Sass y regenerar CSS y mapa solo de los archivos propios.

## Criterios de aceptación

- [ ] Convertir una pregunta sin respuesta en entrada publicada hace que la misma pregunta se resuelva sola.
- [ ] Dos personas editando la misma entrada reciben conflicto de versión sin perder su texto.
- [ ] Cubrir carga, vacío, error recuperable, éxito y permiso retirado. Teclado y foco correctos. Adjuntar captura de escritorio y móvil sin datos reales.

## Verificación y entrega

`npx --no-install playwright test tests/e2e/smoke/bsc-chat-adm03.spec.js --workers=1` con datos locales de ensayo.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
