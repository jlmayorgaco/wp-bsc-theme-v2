# ADM06 · Campo de pruebas con explicación

P1 · Experiencia · ola 11 · revisión estándar · trabajo local · hito H3

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de ADM06 acredita su alcance original. Para continuar «Campo de pruebas con explicación» revisar [SIM02](SIM02.md) (Exponer escenarios y comandos de simulación), [SIM06](SIM06.md) (Ensayar caídas de proveedor y traspaso). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Repetir evento con igual clave y versión produce la misma secuencia. Otro actor, firma vieja o reloj regresivo se rechazan.

Hay rutas históricas retiradas o ausentes. No recrearlas. El alcance de edición y las pruebas vigentes están en las fichas anteriores. La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Chatear con el asistente como si fuera una clienta y ver al lado por qué decidió: intención, nivel de autonomía, herramientas usadas, fuente, guardias aplicados y costo. Guardar la conversación como caso del corpus.

No crea hilos, clientes, pedidos ni envíos reales. Usa el borrador o la versión publicada, a elección.

## Entradas

- [IA14](IA14.md) Respuesta redactada con herramientas de lectura
- [IA21](IA21.md) Puerta de publicación con corpus
- [ADM01](ADM01.md) Centro de control y navegación del módulo
- [Roadmap](../ROADMAP.md), hito H3. [Panel de Chat BSC](../PANEL.md) y [contrato visual](../INTERFAZ.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/views/playground.php`
- `plugins/bsc-chat/assets/js/playground.js`
- `sass/plugins/bsc-chat/assets/css/playground.scss`
- `plugins/bsc-chat/assets/css/playground.css`
- `plugins/bsc-chat/assets/css/playground.css.map`
- `plugins/bsc-chat/screens/playground.php`
- `tests/e2e/smoke/bsc-chat-adm06.spec.js`
- `plugins/bsc-chat/src/Application/Assistant/ExplainTurn.php`
- `plugins/bsc-chat/routes/playground.php`
- `docs/chat-bsc/contratos/ADM06.yaml`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Las rutas se declaran en el descriptor propio de F09 y su contrato en `docs/chat-bsc/contratos/`. No editar `openapi.yaml` ni `Routes.php`. La pantalla se registra con su descriptor de F09 y aparece en la navegación de PANEL. No editar `Menu.php` ni `Assets.php`. Editar Sass y regenerar CSS y mapa solo de los archivos propios.

## Criterios de aceptación

- [ ] Una conversación de prueba no deja filas en las tablas de chat. Guardarla agrega un caso al corpus.
- [ ] Una respuesta rechazada por el guardia muestra el motivo y el texto descartado.
- [ ] Cubrir carga, vacío, error recuperable, éxito y permiso retirado. Teclado y foco correctos. Adjuntar captura de escritorio y móvil sin datos reales.

## Verificación y entrega

`npx --no-install playwright test tests/e2e/smoke/bsc-chat-adm06.spec.js --workers=1` con datos locales de ensayo.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
