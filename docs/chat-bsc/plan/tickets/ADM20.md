# ADM20 · Claves de proveedores desde wp-admin

P3 · Integración · ola 16 · revisión especializada · trabajo local · hito H4

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de ADM20 acredita su alcance original. Para continuar «Claves de proveedores desde wp-admin» revisar [UX07](UX07.md) (Mensajes breves con acción siguiente), [SEC02](SEC02.md) (Secretos protegidos y rotación verificable). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Fallo al validar proveedor explica cómo reintentar o pedir acceso. Nunca muestra HTML crudo.

Hay rutas históricas retiradas o ausentes. No recrearlas. El alcance de edición y las pruebas vigentes están en las fichas anteriores. La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

El equipo de administración asigna las claves de los proveedores (DeepSeek, OpenAI, Anthropic, Gemini, transcripción de voz y Meta) desde wp-admin, en la pantalla Chat BSC → Proveedores. No hace falta editar `wp-config.php`.

Las claves quedan en un archivo de entorno del servidor, fuera de la raíz web y fuera del repositorio. Cada instalación tiene el suyo: Local con claves desechables y producción con las reales.

- `Secrets` lee las variables de entorno y luego el archivo, en ese orden.
  - Si una variable o constante del servidor está definida, tiene prioridad. La pantalla la muestra como «definida en el servidor (solo lectura)».
- El archivo:
  - La ruta sale de la constante `BSC_CHAT_ENV_FILE`. Por omisión es `dirname( ABSPATH ) . '/bsc-chat.env'`.
  - Se rechaza una ruta dentro de `ABSPATH` o de `WP_CONTENT_DIR`.
  - Se escribe de forma atómica (temporal y renombrado) con permisos 0600.
  - Solo admite los nombres de la lista cerrada de `Secrets`. Se ignoran las líneas desconocidas o mal formadas.
- La pantalla nunca devuelve una clave guardada. Muestra «configurada · termina en ••••1234», el origen y la fecha.
  - Acciones: guardar o reemplazar, y borrar.
  - Cada acción exige `manage_options` y `bsc_chat_configure`, un nonce y una clave de idempotencia.
  - Queda auditada con actor, proveedor y acción, nunca el valor.
- La clave de cifrado del módulo no se edita aquí. Se muestra su estado y la pantalla explica por qué: cambiarla deja ilegibles los datos cifrados. Si falta, se ofrece generar una de 32 bytes, una sola vez y con confirmación.
- Si el archivo no se puede escribir, la pantalla lo dice. Ofrece la línea exacta, sin el valor, para que la persona la agregue a mano.

Nada se activa solo. Cada proveedor sigue apagado hasta su configuración y su ficha de prueba real (IA10, IA11, IA24, QA02).

## Entradas

- [IA25](IA25.md) Conectar el asistente: voz, redacción y estilo
- [ADM14](ADM14.md) Activación guiada de canales
- [ADM19](ADM19.md) Conectar las pantallas del asistente y la privacidad del perfil
- [ARQUITECTURA](../../ARQUITECTURA.md), secretos y configuración. [Contrato visual](../INTERFAZ.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Infrastructure/Security/Secrets.php`
- `plugins/bsc-chat/src/Infrastructure/Security/EnvFile.php`
- `plugins/bsc-chat/src/Application/Operations/ProviderKeys.php`
- `plugins/bsc-chat/src/Http/ProviderKeysController.php`
- `plugins/bsc-chat/routes/providers.php`
- `plugins/bsc-chat/screens/providers.php`
- `plugins/bsc-chat/views/providers.php`
- `plugins/bsc-chat/assets/js/providers.js`
- `sass/plugins/bsc-chat/assets/css/providers.scss`
- `plugins/bsc-chat/assets/css/providers.css`
- `plugins/bsc-chat/assets/css/providers.css.map`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/tests/integration/OPS03.php`
- `plugins/bsc-chat/src/Admin/OrderLink.php`
- `plugins/bsc-chat/src/Admin/CustomerTab.php`
- `plugins/bsc-chat/tests/integration/ADM09.php`
- `plugins/bsc-chat/tests/integration/ADM10.php`
- `plugins/bsc-chat/tests/integration/ADM19.php`
- `plugins/bsc-chat/tests/integration/ADM20.php`
- `tests/e2e/smoke/bsc-chat-adm20.spec.js`
- `docs/chat-bsc/contratos/ADM20.yaml`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Esta ficha conecta su propia ruta y su pantalla en `Module` en el mismo cambio. Los cambios en `Module` son mínimos. Las suites que leen `Secrets` siguen pasando.

## Criterios de aceptación

- [ ] Una clave guardada desde la pantalla queda en el archivo con 0600, fuera de la raíz web. La lee `Secrets::get()` en la petición siguiente y nunca vuelve al navegador. Una variable del servidor tiene prioridad y se muestra como solo lectura.
- [ ] Sin permiso, sin nonce, con una ruta del archivo dentro de la raíz web o con un nombre fuera de la lista no se escribe nada. Dos guardados simultáneos no corrompen el archivo. El cambio queda auditado sin el valor.
- [ ] Cubrir carga, vacío, error recuperable, éxito y permiso retirado. Adjuntar captura de escritorio y de móvil sin claves reales. Ejecutar el camino normal y el adverso con datos sintéticos.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php ADM20`, la suite completa y `npx --no-install playwright test tests/e2e/smoke/bsc-chat-adm20.spec.js --workers=1`. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, los comandos y resultados, el riesgo, la reversión y cualquier prueba sin ejecutar. El revisor comprueba el manejo del secreto y los permisos antes de integrar.
