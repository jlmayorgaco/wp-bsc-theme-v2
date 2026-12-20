# ADM21 · Sección única «Chat BSC» en BSC Admin

P3 · Interfaz · ola 17 · revisión especializada · trabajo local · hito H4

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de ADM21 acredita su alcance original. Para continuar «Sección única «Chat BSC» en BSC Admin» revisar [PERF01](PERF01.md) (Comprobar dependencias de WordPress por pantalla), [UX06](UX06.md) (Una entrada en BSC y navegación por tareas). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Medir peso y peticiones en frío y caliente, cero scripts de chat en otra pantalla y cero errores de consola.

Hay rutas históricas retiradas o ausentes. No recrearlas. El alcance de edición y las pruebas vigentes están en las fichas anteriores. La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Hoy cada pantalla del chat se registra como un submenú suelto bajo BSC. Eso deja más de doce entradas mezcladas con Pedidos, Productos, Cupones y demás. El panel sigue [PANEL.md](../PANEL.md) §2: una sola entrada «Chat BSC» bajo BSC y, dentro, una navegación propia.

- **Menú lateral de WordPress**
  - Una sola entrada visible: «Chat BSC». Abre Inicio, o Conversaciones si la persona no puede ver Inicio.
  - Las demás pantallas siguen registradas con el mismo slug, la misma capacidad y la misma URL, pero ocultas del lateral.
  - Al abrir cualquiera, el lateral resalta BSC → Chat BSC (`parent_file` y `submenu_file`).
  - Los enlaces y marcadores existentes siguen funcionando.
  - El menú «BSC Dashboard» del tema no se toca.
- **Navegación interna, en dos niveles**
  - **Primer nivel:** las secciones de `views/partials/nav.php` (Inicio, Conversaciones, Campañas, Automatizaciones, Asistente, Informes, Equipo y Ajustes). Solo aparecen las que tienen al menos una pantalla permitida.
  - **Segundo nivel:** las pestañas de la sección activa. Por ejemplo, Asistente muestra Personalidad, Conocimiento, Guías de venta, Autonomía y Campo de pruebas; Ajustes muestra Canales, Proveedores y Auditoría y privacidad.
  - La pestaña activa lleva `aria-current="page"`.
  - En móvil, cada nivel es un selector.
- **Cabecera común en todas las pantallas del módulo**
  - Incluye la bandeja (`inbox.php`), el asistente (`assistant.php`) y el seguimiento (`followups.php`), que hoy tienen su propia barra.
  - Lleva marca, la píldora de modo con texto y la salida «WordPress».
  - Sigue [DESIGN.md](../../DESIGN.md) y [PANEL.md](../PANEL.md): franja rosa `#F7C0CD`, subrayado oscuro en la sección activa, foco visible de 2 px y objetivos táctiles de 44 px.
  - En la bandeja, la vista amplia de tres paneles se conserva intacta.
- **Orden y nombres**
  - Etiquetas cortas en español de Colombia, sin duplicados ni nombres técnicos.
  - «Acciones internas» va en Automatizaciones y «Horarios y asignación» en Equipo.
  - El orden se toma del campo `order` del descriptor.
- **Lo que no se hace aquí:** pantallas nuevas, cambios de datos o rutas REST, y bibliotecas de interfaz. Tampoco estilos en línea.

## Entradas

- [ADM01](ADM01.md) Centro de control y barra común
- [F09](F09.md) Registro de pantallas por descriptor
- [ADM20](ADM20.md) Claves de proveedores desde wp-admin
- [PANEL](../PANEL.md) §2 y §5, [DESIGN](../../DESIGN.md) y [capturas de diseño](../../diseno/). [Contrato visual](../INTERFAZ.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Admin/Menu.php`
- `plugins/bsc-chat/src/Admin/Screens.php`
- `plugins/bsc-chat/src/Admin/Capabilities.php`
- `plugins/bsc-chat/src/Admin/Assets.php`
- `plugins/bsc-chat/views/partials/nav.php`
- `plugins/bsc-chat/views/inbox.php`
- `plugins/bsc-chat/views/assistant.php`
- `plugins/bsc-chat/views/followups.php`
- `plugins/bsc-chat/views/home.php`
- `plugins/bsc-chat/views/knowledge.php`
- `plugins/bsc-chat/views/playbook.php`
- `plugins/bsc-chat/views/playground.php`
- `plugins/bsc-chat/views/autonomy.php`
- `plugins/bsc-chat/views/channels.php`
- `plugins/bsc-chat/views/providers.php`
- `plugins/bsc-chat/views/privacy.php`
- `plugins/bsc-chat/views/team.php`
- `plugins/bsc-chat/views/extensions.php`
- `plugins/bsc-chat/screens/home.php`
- `plugins/bsc-chat/screens/knowledge.php`
- `plugins/bsc-chat/screens/playbook.php`
- `plugins/bsc-chat/screens/playground.php`
- `plugins/bsc-chat/screens/autonomy.php`
- `plugins/bsc-chat/screens/channels.php`
- `plugins/bsc-chat/screens/providers.php`
- `plugins/bsc-chat/screens/privacy.php`
- `plugins/bsc-chat/screens/team.php`
- `plugins/bsc-chat/screens/extensions.php`
- `sass/plugins/bsc-chat/assets/css/nav.scss`
- `sass/plugins/bsc-chat/assets/css/home.scss`
- `sass/plugins/bsc-chat/assets/css/inbox.scss`
- `sass/plugins/bsc-chat/assets/css/assistant.scss`
- `sass/plugins/bsc-chat/assets/css/followups.scss`
- `plugins/bsc-chat/assets/css/nav.css`
- `plugins/bsc-chat/assets/css/home.css`
- `plugins/bsc-chat/assets/css/inbox.css`
- `plugins/bsc-chat/assets/css/assistant.css`
- `plugins/bsc-chat/assets/css/followups.css`
- `plugins/bsc-chat/assets/css/nav.css.map`
- `plugins/bsc-chat/assets/css/home.css.map`
- `plugins/bsc-chat/assets/css/inbox.css.map`
- `plugins/bsc-chat/assets/css/assistant.css.map`
- `plugins/bsc-chat/assets/css/followups.css.map`
- `plugins/bsc-chat/assets/js/nav.js`
- `plugins/bsc-chat/tests/integration/ADM21.php`
- `plugins/bsc-chat/tests/integration/F09.php`
- `plugins/bsc-chat/tests/integration/ADM01.php`
- `tests/e2e/smoke/bsc-chat-adm21.spec.js`
- `tests/e2e/smoke/admin-dashboard.spec.js`
- `tests/e2e/smoke/admin-roles.spec.js`

Las vistas y los descriptores se tocan solo para usar la cabecera y la navegación comunes, y en los descriptores solo `label` y `order`. Los demás archivos se consultan en modo lectura. Si falta un contrato o hace falta editar otro archivo, registra la dependencia con el coordinador.

## Criterios de aceptación

- [ ] Con el módulo encendido, el lateral de BSC muestra una sola entrada del chat. Todas las URL anteriores (`admin.php?page=…`) abren su pantalla con el mismo permiso y resaltan Chat BSC.
- [ ] Cada pantalla del módulo muestra la misma cabecera y la navegación de dos niveles. Una persona sin un permiso no ve esa sección ni esa pestaña, y abrir la URL directa sigue negando el acceso.
- [ ] Hay capturas de escritorio de 1440 px y de móvil de 390 px de Inicio, Conversaciones, Asistente → Conocimiento y Ajustes → Proveedores, para un administrador y para una asesora con solo `bsc_chat_read`. No hay desbordes ni foco invisible, y se puede navegar con teclado.
- [ ] Con el módulo apagado no aparece ninguna entrada. Se ejecutan el camino normal y el adverso con datos sintéticos, y se repite la suite sin residuos ni dependencia del orden.

## Verificación y entrega

- `bash tools/chat-test.sh ADM21 F09 ADM01 ADM19 ADM20 OPS03` y la suite completa.
- Playwright ADM21 y los dos smoke de administración.
- PHPCS, lint de JS y SCSS, `--php -l`.
- Evidencia en `docs/chat-bsc/evidencia/ADM21.md`, con capturas en `ADM21-capturas/`.
