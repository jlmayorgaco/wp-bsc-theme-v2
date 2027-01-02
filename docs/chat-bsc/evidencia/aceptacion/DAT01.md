# DAT01 · Retirar vínculos, exportar y borrar por finalidad

Base `babc0a9` (MVP2), rama `ticket/DAT01-finalidad-datos`. Datos sintéticos (`dat01-<n>@example.invalid`), MySQL desechable de Docker con prefijo aleatorio que se elimina al final, sin red, sin credenciales y sin servicios externos.

## Resultado inicial

- Ya existían un exportador y un borrador únicos `bsc-chat` (OPS02, `Retention` + `PrivacyStore`). El borrador es completo: compacta la identidad, borra mensajes y deja la identidad sin cuenta. No había forma de exportar ni de borrar una sola finalidad.
- WhatsApp ya permitía desvincular la cuenta desde el chat («desvincular mi cuenta», `WhatsAppIdentityStore::unlink`), pero solo para un hilo y sin retirar los vínculos entre canales (`thread_links`).
- El borrado completo dejaba el último permiso de marketing en `granted` sin evidencia. La audiencia de campañas ya lo excluía porque exige evidencia, pero no quedaba registrada ninguna baja.

## Cambio

| Archivo | Cambio |
|---|---|
| `src/Ports/PurposeStore.php` (nuevo) | Contrato con `export`, `erase` y `unlink` por finalidad. |
| `src/Application/Operations/PrivacyJobs.php` (nuevo) | Valida el correo, la finalidad (`venta`, `seguimiento`, `analitica`) y la página. Define las páginas de 50 y el texto de lo que se conserva en cada finalidad. |
| `src/Infrastructure/Db/PurposeStore.php` (nuevo) | Consultas por finalidad, limitadas a identidades con `verified_at` vigente. Cada borrado corre en una sola transacción. Nunca escribe en `orders` ni en tablas de WooCommerce. |
| `src/Admin/PrivacyPurposes.php` (nuevo) | Registra `bsc-chat-venta`, `bsc-chat-seguimiento` y `bsc-chat-analitica` en las herramientas de privacidad de WordPress y exige `manage_privacy_options`. |
| `src/Module.php` | Añade los exportadores y los borradores por finalidad. Los borradores se ejecutan **antes** que `bsc-chat`, porque ese borrador deja la identidad sin cuenta. Añade `Module::privacy_unlink( $email )`, con el mismo permiso, y la fábrica `privacy_jobs()`, que reutiliza `CampaignStore::release_identity` y `EraseSubject::unlink` de OPS05. |
| `tests/integration/DAT01.php` (nuevo) | Cuatro casos en memoria y ocho sobre MySQL desechable. |

### Qué hace cada finalidad

| Finalidad | Exporta | Borra o anonimiza | Conserva |
|---|---|---|---|
| Atención (`bsc-chat`, sin cambios) | Mensajes, rutina, perfil de piel y modo sombra | Todo lo de OPS02 | Huella seudónima, bajas y referencias contables |
| Venta | Pedidos creados en el chat, carritos, solicitudes de dirección y encargos | Carritos sin pedido y sus líneas, enlaces de pago, solicitudes de dirección y encargos sin anticipo | El pedido, su enlace con el chat, el carrito pagado y el encargo con anticipo (este último anonimizado: sin teléfono, sin texto y sin cuenta) |
| Seguimiento comercial | Permisos de marketing, campañas, avisos de reposición y seguimientos programados | Añade una decisión `withdrawn` (`privacy_erasure`, sin evidencia), borra la evidencia de marketing, cancela la campaña y el seguimiento comercial (y vacía su plan), y borra los avisos de reposición | La supresión mínima. Los avisos de pedido (`order_updates`) no cambian |
| Analítica | Episodios aún vinculados | Corta los vínculos de episodios, señales y toques (OPS05) | Cobros, créditos y episodios anónimos |

El retiro de vínculos deja `customer_id` y `verified_at` en NULL en las identidades de la cuenta. También invalida los desafíos `identity` y `wa_identity`, retira los `thread_links` (con `revoked_at` y sin cuenta) y suelta la identidad de las campañas. Pedidos y mensajes no cambian. El vínculo solo vuelve si la persona completa un desafío de verificación nuevo, porque `ChatStore::identity()` nunca asigna una cuenta.

## Criterios

| Criterio | Esperado | Observado (DAT01) |
|---|---|---|
| Cada finalidad tiene exportador y borrador | Registrados en WordPress | Claves `bsc-chat-venta`, `bsc-chat-seguimiento`, `bsc-chat-analitica` y después `bsc-chat`. Sin permiso responden `privacy_forbidden` y no consultan nada |
| Identidad sin verificar bloquea exportar | Nada de sus hilos | Ninguna finalidad exporta filas de identidad. Seguimiento y analítica no cambian nada, y venta no toca sus carritos ni su enlace de pago. Las solicitudes y los encargos con la cuenta de la titular sí se exportan, porque WordPress ya confirmó el correo |
| Separar contabilidad de marketing | El borrado comercial no toca la venta, y al revés | Tras borrar seguimiento siguen el pedido, los mensajes y los avisos de pedido. Tras borrar venta sigue la campaña. Otra persona sintética no cambia (huella sha256 igual) |
| Conservar supresión mínima | Baja sin evidencia | Versión 2 `withdrawn` sin evidencia. Repetir el borrado no duplica la baja |
| Borrado interrumpido dos veces | Sin estado a medias, sin restaurar campañas | Dos fallos simulados al soltar la campaña revierten todo (huella igual). El tercer intento termina, hay una sola baja y la campaña queda cancelada. Repetirlo no restaura nada. `last_reason='privacy_erasure'` permite seguir el trabajo por su ID opaco |
| Venta conserva lo legal | Pedido y anticipo conservados | `orders`, carrito pagado y sus líneas presentes. El carrito sin pedido se borró. Encargo con anticipo: `cipher=''`, `phone_fp` NULL, `customer_id` NULL |
| Retirar un vínculo | Desvincula sin borrar pedidos y deja de usarse | Dos identidades desvinculadas, desafío y `thread_links` retirados, pedido y mensajes presentes. Ninguna exportación de la cuenta devuelve filas del chat y la persona no entra en campañas |
| La baja sobrevive | Volver a escribir no recrea vínculo ni permiso | `ChatStore::identity()` con el mismo número devuelve la misma identidad sin cuenta. Tras la secuencia completa de WordPress (finalidades y después `bsc-chat`), la baja sigue en `withdrawn`. Aunque se forzara de nuevo la cuenta, la audiencia sigue sin incluirla |

## Comandos y resultados

- `php -l` de cada PHP tocado: sin errores. `git diff --check`: limpio. `node docs/chat-bsc/plan/tablero.cjs check`: validación correcta.
- `bash tools/chat-test.sh DAT01`: 12 de 12 casos (4 en memoria y 8 en MySQL), «DAT01 MySQL OK».
- `bash tools/chat-test.sh OPS02 OPS05 WEB05 OPS07 ADM13 ADM19 CAN04`: 7 de 7.
- Suite completa `bash tools/chat-test.sh`: 224 de 234. Las diez que fallan ya fallaban en un worktree limpio de `origin/MVP2` (`babc0a9`):
  - `APP01`–`APP05`: falta `esbuild` en el worktree.
  - `F01`: ganchos `bsc_routine_upload` de `ConsultationPdf`.
  - `BI09`: Pixel.
  - `MKT02`: agenda al comprar.
  - `NEG03`: falta `bsc_current_user_has_bsc_page_access`.
  - `QA03`: firma de pago.

  Ninguna toca los archivos de esta ficha.

## Límites sin verificar

- No hay interfaz. El retiro de vínculos por cuenta se expone como `Module::privacy_unlink()`, y `Privacy.jsx` y la prueba Playwright `bsc-chat-dat01.spec.js` (1366 × 768 y 390 × 844) quedan pendientes.
- La restauración de una copia se trata en la segunda entrega, al final de este documento. Lo que allí queda abierto sigue abierto.
- No se probó contra la base real ni contra WooCommerce real: el almacén no tiene sentencias sobre tablas de pedidos, lo que se comprueba por inspección en la prueba.
- Las solicitudes de dirección y los encargos se exportan con metadatos (pedido, producto, cantidad, anticipo y fecha), sin descifrar su texto.
- La conservación configurable (plazos por finalidad) y las excepciones autorizadas necesitan decisión del negocio.

## Reversión

Revertir el commit. No hay migraciones ni datos nuevos que deshacer. Las bajas `privacy_erasure` ya escritas son filas válidas de `consents` y deben quedarse.

## Segunda entrega: retirada y restauración sin reaparición

Base `1ccde6a`, Windows 11, PHP 8.2.29, MySQL 8.0.35 temporal en `127.0.0.1:39519`, WooCommerce 11.1.2. Datos sintéticos, sin red, sin `wp-config.php` y sin la base de la tienda. **La ficha queda parcial.**

### Resultado inicial

Con la suite anterior en verde (12 de 12), dos casos nuevos fallaron sobre el código de la base:

- Los eventos sin conversación (pendientes y acuses) conservaban su contenido después del borrado completo, y procesar el pendiente recreaba el mensaje.
- Una pestaña web antigua seguía leyendo la respuesta de la bandeja de salida después del borrado.

Además, nada fuera de la base recordaba una baja: al restaurar una copia volvían los datos y se podían exportar.

### Cambio

| Archivo | Cambio |
|---|---|
| `src/Infrastructure/Db/ErasureRegister.php` (nuevo) | Registro externo de solo anexar (una línea JSON por baja): identificador opaco, fecha UTC, finalidad, número de cuenta y huellas de canal. Sin correo, teléfono ni texto. Se escribe y sincroniza **antes** de borrar; si no se puede escribir, no se borra. Rechaza rutas relativas o dentro de la raíz web. |
| `src/Infrastructure/Db/PrivacyStore.php` | Anota, borra y deja en la base una marca `privacy.erasure` en la misma transacción. Exportar se niega mientras falte una marca. `reapply()` ejecuta las bajas pendientes sin tocar lo posterior a su fecha. Limpia los eventos sin conversación y la bandeja de las sesiones web. |
| `src/Infrastructure/Db/PurposeStore.php` | Lo mismo para `venta`, `seguimiento`, `analitica` y el retiro de vínculos. |
| `src/Infrastructure/Db/EventStore.php` | Un evento entrante fechado antes de un borrado completo se cierra sin contenido al reclamarlo, aunque la copia restaurada no conozca la identidad. |
| `ops/reapply-erasures.php` (nuevo) | Herramienta de operación: recorre los borradores de WordPress del chat, muestra sus avisos y comprueba que no quede nada pendiente. Está en el plugin porque el despliegue elimina `tools/`. Sin `declare(strict_types=1)`, porque `wp eval-file` evalúa el contenido y esa declaración termina en error fatal. |
| `src/Ports/ReportsUnreadable.php` (nuevo), `Retention.php`, `PrivacyEraser.php` | Cuentan y muestran los eventos que un borrado no pudo leer. |
| `tests/integration/DAT01.php` | Diez casos nuevos sobre MySQL. Los doce anteriores se conservan. |
| `tests/dat01-reapply-erasures-integration.php` (raíz del tema, nuevo) | Restauración con el módulo real y los ganchos de privacidad de WordPress. |

### Activación y procedimiento de restauración

El registro está **apagado por defecto**. Sin la constante no hay marcas, bloqueo de exportación ni filtro de reinyección (la limpieza de eventos sueltos y de la bandeja web sí aplica siempre).

1. En la configuración del sitio: `define( 'BSC_CHAT_ERASURE_REGISTER', '/ruta/fuera/de/la/web/bsc-bajas.jsonl' );`. La carpeta debe existir, ser escribible por PHP y respaldarse aparte de la base. **No crear el archivo de antemano:** lo crea la primera baja, y un archivo de 0 bytes cierra las lecturas e impide anotar.
2. Al restaurar una copia de la base, **no** restaurar una versión anterior del registro.
3. Antes de volver a atender: `wp --user=<administradora> eval-file wp-content/themes/<tema>/plugins/bsc-chat/ops/reapply-erasures.php`, con el chat encendido.
4. Desde la tercera entrega las lecturas quedan cerradas solas hasta ese momento, pero **la cola no**: dejar los canales en pausa y el programador detenido hasta terminar. Si la herramienta muestra «Sin revisar», hay eventos que no se pudieron leer.

### Registro mal configurado o ilegible

El registro se consulta al procesar un mensaje, no al recibirlo: **la recepción sigue guardando los mensajes, pero no se procesan**. Pasa con una ruta relativa o dentro de la raíz web (`privacy_register_path`), un archivo dañado (`privacy_register_corrupt`) o sin permiso de lectura (`privacy_register_unreadable`). Las herramientas de privacidad fallan con ese mismo código. Con la ruta inválida no borran ni exportan nada. Con una línea completa no válida no exportan, pero un borrado sí anota su baja y borra, y termina con el error al comprobar las anteriores: hay que repetirlo después de reparar. Con el archivo vacío o cortado (tercera entrega) no exportan, no anotan ni borran, y el archivo queda como está; los mensajes se siguen procesando con las líneas completas. Desde la tercera entrega, en cualquiera de estos estados las lecturas del chat quedan además cerradas.

Cada trabajo de ingreso se intenta cuatro veces (esperas de 30, 120 y 600 segundos, unos 12,5 minutos) y queda en `failed`. El mensaje cifrado sigue guardado. Para recuperar:

1. Corregir la constante, los permisos o la línea dañada del archivo. No vaciarlo ni reemplazarlo por una versión anterior: eso pierde bajas. Si está cortado o vacío, ver abajo.
2. Los trabajos que sigan en `pending` continúan solos.
3. Los que ya estén en `failed` **no se reencolan solos** y no hay un comando para hacerlo. No marcarlos como revisados. Con copia previa de la base, ejecutar (sustituyendo `<prefijo>` por el de las tablas):

```sql
UPDATE <prefijo>bsc_chat_jobs j INNER JOIN <prefijo>bsc_chat_events e ON e.id=j.ref_id
SET j.state='pending', j.attempts=0, j.due_at=UTC_TIMESTAMP(6), j.version=j.version+1
WHERE j.state='failed' AND j.kind IN ('meta_ingest_whatsapp','meta_ingest_instagram','web_ingest')
  AND e.state='pending' AND e.payload_cipher IS NOT NULL;
```

El barrido periódico del chat los vuelve a encolar. Reprocesar un ingreso no duplica mensajes.

### Archivo cortado o vacío

Un archivo sin salto de línea final, o de 0 bytes, puede haber perdido bajas (`privacy_register_corrupt`).

1. Dejar los canales en pausa y el programador detenido. Guardar una copia del archivo tal como está.
2. Recuperar el registro desde su respaldo y comprobar que incluye la última baja.
3. Solo si **consta que la baja cortada no llegó a ejecutarse**, quitar el fragmento y conservar las líneas completas con su salto final. Un archivo de 0 bytes solo se elimina si consta que nunca hubo una baja anotada.
4. Ejecutar la herramienta de reaplicación. Con el archivo todavía cortado aplica las líneas completas y termina con error: las lecturas siguen cerradas.

### Eventos que no se pueden leer

Un evento de ingreso sin conversación que no se descifra o no se interpreta puede ser de cualquier persona. El borrado **no se detiene**: el evento queda sin cambios, la respuesta de la herramienta de privacidad dice cuántos hay sin revisar y el registro de errores de PHP anota el conteo. No se dan por limpios. Repetir el borrado de la misma persona no los vuelve a revisar, porque ya no le quedan identidades.

### Criterios

| Criterio | Esperado | Observado | Estado |
|---|---|---|---|
| Reinyectar un evento procesado y recargar una pestaña antigua no hace reaparecer cuerpo, adjunto ni vínculo | Nada vuelve | Evento pendiente sin conversación, acuse, copia anterior al evento y copia anterior a la identidad: sin mensaje ni identidad recreados. La sesión web antigua queda revocada y sin bandeja. Fotos (tercera entrega): sin referencia ni pie tras reaplicar y reintentar. El PDF de rutina **no se borra** | Parcial |
| Restaurar una copia y reaplicar antes de habilitar lecturas | Lecturas bloqueadas hasta reaplicar | Segunda entrega: solo exportar. Tercera entrega: el control común cierra las lecturas del chat (ver abajo, con sus excepciones) | Cumplido en local para ese alcance |
| Borrado interrumpido dos veces, trazable por ID opaco | Sin restaurar etiquetas ni campañas | Caso anterior en verde. Nuevo: corte a mitad del borrado, la baja ya anotada y el resto se completa al reaplicar | Cumplido en local |
| Identidad sin verificar bloquea exportar; supresión mínima; contabilidad aparte | Igual que antes | Casos anteriores en verde | Cumplido en local |
| 1366 × 768 y 390 × 844, teclado y recuperación, sin proveedores reales | Prueba Playwright | No hay interfaz ni `bsc-chat-dat01.spec.js` | **Abierto** |

### Comandos y resultados

Requiere `BSC_WP_ROOT` (WordPress con WooCommerce y Wompi, solo lectura) para las pruebas `-Woo`.

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File tools/test-payment-lab.ps1 -Suites DAT01 -Full
powershell -NoProfile -ExecutionPolicy Bypass -File tools/test-payment-lab.ps1 -Woo tests/dat01-reapply-erasures-integration.php -Hpos 1
```

- `DAT01`: 4 casos en memoria y 18 sobre MySQL, todos en verde. `OPS02` y `OPS05`: en verde.
- Los casos de la primera ronda contra los almacenes de la base (con la clase del registro): 7 fallan y 8 pasan en MySQL.
- `dat01-reapply-erasures-integration`: 16 de 16 con HPOS y sin HPOS. En la misma orden, roles 55 de 55 y las pruebas de privacidad del tema y de cobros en verde, cada una sobre una base y una carpeta de contenido nuevas.
- Antes de las correcciones de revisión, los casos nuevos fallaban: el evento ilegible abortaba el borrado (`Syntax error`), el registro con ruta inválida impedía construir `EventStore`, y la herramienta cargada como `eval-file` terminaba con código 255 (`strict_types declaration must be the very first statement`).
- Batería completa del chat en el laboratorio (`-Suites` con los 248 identificadores de `tests/unit` y `tests/integration`): 243 en verde y 5 en rojo. `ADM18`, `MKT02`, `NEG03`, `QA04` y `WA13` fallan con el mismo mensaje en una copia limpia de la base. `QA04` exige Docker; `WA13` busca WooCommerce en una ruta relativa al sitio y pasa desde una copia colocada como tema.

### Límites sin verificar

- El bloqueo de bandeja, búsqueda e informes quedó para la tercera entrega, al final de este documento.
- Faltan `Privacy.jsx` y la prueba de navegador.
- Canal web: tras restaurar una copia anterior al evento, un reenvío idempotente desde una pestaña antigua llega sin fecha de origen (la de recepción) y podría aceptarse.
- Fuera del registro: contactos web y traspasos por teléfono, el perfil de WooCommerce creado desde el chat y la analítica no vinculada a identidades del chat.
- En una copia **sin marcas** (anterior a la primera baja) no se detecta un archivo eliminado con su carpeta presente ni uno cortado justo al final de una línea: las lecturas quedan abiertas, o se abren tras reaplicar solo lo que quede, y el filtro de reinyección no ve lo perdido. Con marcas en la base, las bajas que falten se detectan (`privacy_register_missing`).
- Los eventos con la misma marca de segundo que la baja se tratan como anteriores.
- Los eventos ilegibles quedan con su contenido cifrado. Si después se recupera la clave, uno pendiente anterior a la baja solo se descarta con el registro activado; sin registro podría procesarse y recrear el mensaje.
- La limpieza de eventos sin conversación descifra todos los pendientes de ingreso por lotes. Con 8000 acuses ajenos, la revisión independiente midió 0,13 s en una sola pasada local; no se midió con más volumen ni repetido. No se probó un borrado simultáneo con la recepción del mismo remitente (posible interbloqueo: la transacción no reintenta).
- El registro crece sin plazo y contiene identificadores seudónimos: su conservación debe decidirla el negocio, igual que los plazos por finalidad y las excepciones autorizadas.
- No se ejecutó `npm run check` ni se probó en un sitio real. Aquí no se ejecutó WP-CLI: la prueba evalúa el contenido del archivo como lo hace `eval-file` (`eval` tras un cierre de PHP), además de cargarlo con `require`.

### Reversión

Revertir los archivos de `src/`, la herramienta y las pruebas. No hay migraciones. Las marcas `privacy.erasure` son filas de eventos ya procesadas y el código anterior las ignora. Conservar el archivo del registro: lo ya borrado no vuelve y sirve para reaplicar si se recupera el cambio.

## Tercera entrega: lecturas cerradas tras restaurar una copia

Sobre la segunda entrega (`87f3da2`), Windows 11, PHP 8.2.29, MySQL 8.0.35 temporal en `127.0.0.1:39519`. Datos sintéticos, sin red, sin `wp-config.php` y sin la base de la tienda. **La ficha sigue parcial.**

### Control común

`ErasureRegister::reads_blocked()` responde «cerrado» mientras no pueda asegurar que la base tiene aplicadas todas las bajas: pendientes, registro con una línea no válida, vacío o sin salto de línea final (con o sin marcas), eliminado (con marcas en la base), ilegible, ruta inválida, carpeta inexistente o fallo de la base. El archivo se examina con candado compartido, para no tomar por cortada una anotación en curso. La recepción y el procesamiento de mensajes siguen ignorando la línea incompleta: con un archivo cortado, un mensaje anterior a la baja perdida podría volver a procesarse, así que los canales deben seguir en pausa. `append()` no escribe sobre un archivo cortado o vacío y, si falla su propia escritura, lo devuelve a su longitud anterior (o lo elimina si acababa de crearlo) para poder reintentar. Sin `BSC_CHAT_ERASURE_REGISTER` no consulta nada: **la configuración por defecto no cambia**. No se tocó `Module.php`, la aplicación, los compilados ni ningún archivo que modifique el PR #444.

### Alcance exacto

| Lectura | Con bajas sin aplicar |
|---|---|
| Rutas `bsc-chat/v1` privadas (bandeja, historial, notas, búsqueda de pedido, informes y su exportación, auditoría y sus exportaciones, campañas, demanda, conocimiento, ajustes y el resto) | 503 `bsc_chat_restore_pending`, después de autorizar: sin sesión o sin permiso se responde como siempre. También las escrituras, como responder un hilo. Una ruta nueva queda cerrada sin declararla |
| Chat web público: `/web/poll` y `/web/continue` | 503 |
| Ficha de clienta y panel del pedido (pantallas PHP), envío desde el pedido y lista de pedidos de un hilo | Aviso sin datos; no se envía |
| Descarga del PDF de rutina | 503 |
| Exportadores de privacidad de WordPress | Error `privacy_restore_pending` (ya desde la segunda entrega) |

**Siguen abiertas**, a propósito:

- Salud (`/health`), pausar canal (`/pause`) y claves de proveedor, para poder corregir.
- Herramienta de reaplicación, borradores de privacidad y WP-CLI.
- Recepción de mensajes: webhooks y `/web/sessions`, `/web/messages`, `/web/contact`.
- Carrito y pago: `/web/context`, `/web/cart/*`, `/web/nudge`, la revisión del carrito por enlace privado, el checkout y los webhooks de pago.

**No cubierto por el control:**

- **La cola sigue trabajando.** Respuestas encoladas, bot, seguimientos, campañas y avisos pueden salir con datos restaurados, y el asistente puede usar el historial restaurado como contexto. Hay que mantener los canales en pausa hasta reaplicar. La pausa se probó en REV02 con una respuesta encolada, no con campañas ni seguimientos.
- La revisión del carrito por enlace privado muestra el carrito a quien tiene el enlace: cerrarla frenaría el pago.
- Páginas de perfil de invitada, vínculo de WhatsApp y talleres (códigos y asistencia). No pasan por el control.
- Acceso directo a la base.
- La interfaz de la aplicación no se modificó ni se probó en navegador: no se sabe cómo presenta el 503.

### Efectos operativos

- Cada borrado anota la baja antes de confirmar: **mientras dura, las lecturas del chat quedan cerradas para todo el equipo**.
- Si un borrado falla a mitad, el chat queda cerrado hasta que se repite con éxito o se ejecuta la herramienta.
- Los ajustes también quedan cerrados durante ese tiempo.
- Coste: las marcas llevan ahora una caducidad fija en el año 9999 para hallarlas por el índice `retention`, sin migración. Con 500 000 eventos sintéticos y 200 bajas, el control pasó de 637 ms a 1,2 ms de mediana (siete medidas en una pasada local; con 10 000 eventos, 1,5 ms). Una marca sin esa fecha, escrita por la segunda entrega, se vería como pendiente hasta ejecutar la herramienta, que la completa; este paso no tiene prueba propia.

### Pruebas nuevas

| Prueba | Qué comprueba |
|---|---|
| `tests/dat01-restore-gate-integration.php` | Módulo real y WordPress conectado. Recorre las 47 rutas GET que registra el propio servidor, las pantallas PHP, el PDF, los exportadores, el chat web, pausa, recepción, pago de un pedido, reaplicación a medias y registro en mal estado. Con la copia sin marcas y antes de reaplicar: media primera línea, primera línea sin salto, 300 bytes nulos, 0 bytes y última línea cortada (la herramienta falla; con el archivo íntegro reaplica y abre). 82 de 82 |
| `DAT01`: datos sin fecha | Quien vuelve a escribir o a verificarse conserva reposición y rutina al reaplicar; quien no vuelve las pierde. También la baja de seguimiento |
| `DAT01`: archivo cortado o vacío | No se exporta, anota ni borra, y el archivo no cambia. Una escritura a medias no deja fragmento ni un archivo nuevo vacío, y el reintento entra. La prueba la provoca sustituyendo `fwrite` en el espacio de nombres (`tests/support/dat01-short-write.php`) |
| `DAT01`: adjuntos | La referencia y el pie de una foto, procesada o pendiente, no reaparecen tras restaurar, reaplicar y reintentar |

Se retiraron los controles uno por uno:

- Las dos protecciones de datos sin fecha (atención y seguimiento, la «sexta mutación»): la prueba nueva falla en ambas.
- Rutas REST, ficha, panel, envío desde el pedido, lista de pedidos, PDF, carpeta ausente y el cierre ante errores: las ocho fallan en la prueba del bloqueo.
- Comprobación de archivo completo al leer: falla la prueba del bloqueo. En `append()`, la negativa a escribir encima, el recorte y la eliminación del archivo recién creado: cada una hace fallar `DAT01`.

El candado compartido se comprobó una vez a mano, sin prueba permanente: con otro proceso anotando a medias durante 2 s, el lector esperó y respondió `privacy_restore_pending`, no archivo cortado.

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File tools/test-payment-lab.ps1 -Suites DAT01 -Full
powershell -NoProfile -ExecutionPolicy Bypass -File tools/test-payment-lab.ps1 -Woo tests/dat01-restore-gate-integration.php -Hpos 1
```

### Resultados sobre el código final

Aquí no había `pwsh`; se usó Windows PowerShell 5.1.

| Prueba | HPOS | Sin HPOS |
|---|---|---|
| Bloqueo tras restaurar | 82 de 82 | 82 de 82 |
| Restauración y reaplicación | 16 de 16 | 16 de 16 |
| Acceso por rol | 55 de 55 | 55 de 55 |
| Privacidad del tema | en verde | en verde |
| Pedido del chat | 21 de 21 | 21 de 21 |
| Concurrencia de cobros | 21 de 21 | 21 de 21 |

Tras la corrección del archivo cortado se repitieron `DAT01`, el bloqueo, la restauración y la batería. Acceso por rol, privacidad del tema, pedido del chat y concurrencia de cobros no se repitieron: sus cifras son de antes de ese cambio.

Batería del chat: 243 de 248. Fallan las mismas cinco de la segunda entrega (`ADM18`, `MKT02`, `NEG03`, `QA04`, `WA13`); en esta entrega no se volvieron a correr contra la base.

No se ejecutó `npm run check`, `phpcs` (no está instalado en esta copia) ni WP-CLI.

### Hallazgo abierto

**DAT01-PDF:** ningún borrado elimina el PDF de rutina guardado (un transitorio cifrado ligado al hilo). Quien tenga el enlace lo puede descargar hasta que caduca, como mucho 24 horas desde que se subió. El bloqueo lo retiene solo mientras haya bajas pendientes.

### Reversión

Revertir los cambios de esta entrega. No hay migraciones. Las marcas con caducidad en 9999 las ignora el código anterior y no se purgan.
