# ADM18 · Guías de venta por tipo de pregunta

P1 · Experiencia · ola 11 · revisión especializada · trabajo local · hito H3

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de ADM18 acredita su alcance original. Para continuar «Guías de venta por tipo de pregunta» revisar [UX09](UX09.md) (Dividir ajustes largos en pasos recuperables), [IA27](IA27.md) (Fuentes aprobadas y guiones Markdown por intención). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** A 390 px se llega al primer control y a la acción de cada paso sin atravesar otros formularios.

Hay rutas históricas retiradas o ausentes. No recrearlas. El alcance de edición y las pruebas vigentes están en las fichas anteriores. La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

El equipo personaliza cómo vende el bot sin tocar código. Para cada tipo de pregunta (intención de IA15 o tema de IA13) se escribe una guía con:
- objetivo, por ejemplo recomendar una rutina o pedir el tipo de piel;
- contexto que debe tener presente;
- preguntas de seguimiento;
- productos o categorías a priorizar;
- frases a evitar;
- uno o dos ejemplos de respuesta.

Hay además reglas generales de vendedor: cierre suave, una pregunta por mensaje, cuándo ofrecer el carrito y cuándo pasar a una asesora. La pantalla se suma a la del asistente de UI07 y ADM05, con borrador, comparación, prueba y publicación por versión.

Las guías orientan la redacción de IA14 y nunca sustituyen sus límites fijos:
- precio, stock, plazos y políticas salen de herramientas o plantillas;
- sin salud ni diagnóstico;
- privacidad y baja.

Una guía que contradice un límite fijo se rechaza al publicar con un mensaje claro. El tono, el saludo y los emojis siguen en ADM05 y se aplican junto con la guía.

## Entradas

- [ADM05](ADM05.md) Personalidad, horario y vista previa por canal
- [IA14](IA14.md) Respuesta redactada con herramientas de lectura
- [IA15](IA15.md) Niveles de autonomía por intención
- [UI07](UI07.md) Editar y comparar instrucciones del bot
- [Panel](../PANEL.md) y [contrato visual](../INTERFAZ.md). [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Domain/Assistant/Playbook.php`
- `plugins/bsc-chat/src/Application/Assistant/ApplyPlaybook.php`
- `plugins/bsc-chat/src/Infrastructure/Db/PlaybookStore.php`
- `plugins/bsc-chat/migrations/013_playbook.php`
- `plugins/bsc-chat/routes/playbook.php`
- `plugins/bsc-chat/screens/playbook.php`
- `plugins/bsc-chat/views/playbook.php`
- `plugins/bsc-chat/assets/js/playbook.js`
- `sass/plugins/bsc-chat/assets/css/playbook.scss`
- `plugins/bsc-chat/assets/css/playbook.css`
- `plugins/bsc-chat/assets/css/playbook.css.map`
- `plugins/bsc-chat/tests/integration/ADM18.php`
- `tests/e2e/smoke/bsc-chat-adm18.spec.js`
- `docs/chat-bsc/contratos/ADM18.yaml`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Rutas y pantalla por descriptor de F09, con la capacidad `bsc_chat_configure`. La guía llega al redactor como bloque de instrucciones con longitud máxima y escapado, nunca como texto que pueda cambiar los límites del sistema. La conexión con `ComposeReply` queda descrita para la ficha de integración del hito.

## Criterios de aceptación

- [ ] Una guía publicada para «comparar tallas» cambia las preguntas de seguimiento en la prueba sin cambiar precios ni stock. Despublicarla vuelve a la versión anterior.
- [ ] Una guía que pide inventar descuentos, prometer resultados o diagnosticar se rechaza al publicar. Dos personas editando la misma guía reciben conflicto de versión sin perder su texto.
- [ ] Teclado, foco, nombres accesibles y móvil a 390 px. Ejecutar el camino normal y el adverso con datos sintéticos y sin red.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php ADM18` y `npx --no-install playwright test tests/e2e/smoke/bsc-chat-adm18.spec.js --workers=1`. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. El revisor comprueba el límite de confianza afectado antes de integrar.
