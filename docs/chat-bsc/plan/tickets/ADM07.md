# ADM07 · Campañas: lista y ciclo de vida

P3 · Seguimiento · ola 14 · revisión estándar · trabajo local · hito H6

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de ADM07 acredita su alcance original. Para continuar «Campañas: lista y ciclo de vida» revisar [CNX02](CNX02.md) (Completar ciclo y coste de campaña). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Duplicar no copia envíos ni aprobaciones. Pausar durante lote cancela pendientes y concilia en curso.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Lista de campañas con estado (borrador, en aprobación, programada, activa, pausada, terminada), canal, audiencia estimada y próxima salida. Acciones de duplicar, pausar, reanudar y archivar.

Pausar detiene los envíos pendientes de inmediato. Una campaña activa no se edita, se duplica.

## Entradas

- [MKT01](MKT01.md) Segmentos y campaña programable
- [ADM01](ADM01.md) Centro de control y navegación del módulo
- [Roadmap](../ROADMAP.md), hito H6. [Panel de Chat BSC](../PANEL.md) y [contrato visual](../INTERFAZ.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

Tras APP05 ya no hay vistas PHP. Esta pantalla es una sección de la aplicación (`#/…`), con el contrato de [APP.md](../APP.md): rutas REST existentes, estilos en `app.scss` y la redirección si había una `page=` antigua. Donde abajo se habla de descriptor de pantalla F09, `Menu.php` o `Assets.php`, aplica la navegación de la aplicación.


- `plugins/bsc-chat/app/src/sections/campaigns/Campaigns.jsx`
- `plugins/bsc-chat/app/src/index.jsx`
- `plugins/bsc-chat/assets/app/app.js`
- `plugins/bsc-chat/assets/app/app.js.map`
- `plugins/bsc-chat/assets/app/app.asset.php`
- `sass/plugins/bsc-chat/assets/css/app.scss`
- `plugins/bsc-chat/assets/css/app.css`
- `plugins/bsc-chat/assets/css/app.css.map`
- `tests/e2e/smoke/bsc-chat-adm07.spec.js`
- `plugins/bsc-chat/src/Admin/Screens.php`
- `plugins/bsc-chat/src/Admin/App.php`
- `plugins/bsc-chat/tests/integration/APP01.php`
- `plugins/bsc-chat/tests/integration/APP05.php`
- `plugins/bsc-chat/tests/integration/F09.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

La pantalla se registra con su descriptor de F09 y aparece en la navegación de PANEL. No editar `Menu.php` ni `Assets.php`. Editar Sass y regenerar CSS y mapa solo de los archivos propios.

## Criterios de aceptación

- [ ] Pausar una campaña programada evita su salida y el estado persiste tras recargar.
- [ ] Sin permiso de seguimiento la pantalla no se ofrece. Lista vacía con explicación y acceso al constructor.
- [ ] Cubrir carga, vacío, error recuperable, éxito y permiso retirado. Teclado y foco correctos. Adjuntar captura de escritorio y móvil sin datos reales.

## Verificación y entrega

`npx --no-install playwright test tests/e2e/smoke/bsc-chat-adm07.spec.js --workers=1` con datos locales de ensayo.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [ADM15](ADM15.md), [ADM16](ADM16.md), [ADM17](ADM17.md).
