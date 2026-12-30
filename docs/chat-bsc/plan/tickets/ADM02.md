# ADM02 · Autonomía por intención y canal

P1 · Experiencia · ola 10 · revisión estándar · trabajo local · hito H3

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de ADM02 acredita su alcance original. Para continuar «Autonomía por intención y canal» revisar [IA28](IA28.md) (Ensayar, comparar y publicar con confirmación). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Corpus nulo, fallo de privacidad o revisión obsoleta impiden publicación en PHP y UI. La simulación nunca publica.

Hay rutas históricas retiradas o ausentes. No recrearlas. El alcance de edición y las pruebas vigentes están en las fichas anteriores. La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Tabla de intenciones por canal con nivel actual, tasa de aceptación, tamaño de muestra y acciones para subir o bajar. Historial de quién cambió cada nivel.

Subir de nivel pide confirmación y muestra tres ejemplos recientes. La pantalla no permite saltarse el umbral de IA15.

## Entradas

- [IA15](IA15.md) Niveles de autonomía por intención
- [ADM01](ADM01.md) Centro de control y navegación del módulo
- [Roadmap](../ROADMAP.md), hito H3. [Panel de Chat BSC](../PANEL.md) y [contrato visual](../INTERFAZ.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/views/autonomy.php`
- `plugins/bsc-chat/assets/js/autonomy.js`
- `sass/plugins/bsc-chat/assets/css/autonomy.scss`
- `plugins/bsc-chat/assets/css/autonomy.css`
- `plugins/bsc-chat/assets/css/autonomy.css.map`
- `plugins/bsc-chat/screens/autonomy.php`
- `tests/e2e/smoke/bsc-chat-adm02.spec.js`
- `plugins/bsc-chat/src/Http/AutonomyController.php`
- `plugins/bsc-chat/routes/autonomy.php`
- `docs/chat-bsc/contratos/ADM02.yaml`
- `plugins/bsc-chat/src/Application/Assistant/AutonomyPolicy.php`
- `plugins/bsc-chat/tests/integration/ADM02.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Las rutas se declaran en el descriptor propio de F09 y su contrato en `docs/chat-bsc/contratos/`. No editar `openapi.yaml` ni `Routes.php`. La pantalla se registra con su descriptor de F09 y aparece en la navegación de PANEL. No editar `Menu.php` ni `Assets.php`. Editar Sass y regenerar CSS y mapa solo de los archivos propios.

## Criterios de aceptación

- [ ] Bajar una intención a sugerencia surte efecto en el siguiente turno y queda en el historial.
- [ ] Una intención sin muestra suficiente muestra por qué no puede subir.
- [ ] Cubrir carga, vacío, error recuperable, éxito y permiso retirado. Teclado y foco correctos. Adjuntar captura de escritorio y móvil sin datos reales.

## Verificación y entrega

`npx --no-install playwright test tests/e2e/smoke/bsc-chat-adm02.spec.js --workers=1` con datos locales de ensayo.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
