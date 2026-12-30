# Secretos de Chat BSC: dónde viven, cómo rotarlos, cómo respaldarlos y cómo verificarlos

Ficha SEC02. Este documento describe el procedimiento; **no opera ninguna rotación real**. Rotar claves reales de producción
es decisión y acción del titular de BSC (ver «Pendiente del titular»). Aquí nunca se escribe una clave, ni siquiera de ejemplo.

## 1. Qué es un secreto aquí

| Qué | Nombre técnico en el servidor | Para qué sirve |
| --- | --- | --- |
| DeepSeek, OpenAI, Anthropic, Gemini | `BSC_CHAT_DEEPSEEK_KEY`, `BSC_CHAT_OPENAI_KEY`, `BSC_CHAT_ANTHROPIC_KEY`, `BSC_CHAT_GEMINI_KEY` | Clave de cada proveedor de IA. Hoy solo DeepSeek tiene conexión en el chat; las otras quedan listas. |
| Transcripción de voz | `BSC_CHAT_TRANSCRIBER_KEY` | Notas de voz de las clientas. |
| Meta (WhatsApp e Instagram) | `BSC_CHAT_META_TOKEN`, `BSC_CHAT_META_APP_SECRET`, `BSC_CHAT_META_VERIFY_TOKEN` | Enviar y descargar mensajes, comprobar que los avisos de Meta son auténticos, confirmar la dirección de los avisos. |
| Clave de cifrado del módulo | `BSC_CHAT_ENCRYPTION_KEY` | Cifra los datos de las clientas que guarda el chat y deriva las huellas para buscarlas. **No es la clave de un proveedor: perderla o cambiarla deja ilegibles los datos.** |

La pantalla **Chat BSC → Ajustes → Proveedores** muestra para cada una un nombre en lenguaje común y, como detalle
secundario, el nombre técnico. Solo puede verla y cambiarla quien tiene `manage_options` (en multisitio, quien administra la red).

## 2. Dónde vive cada secreto

El módulo lee cada secreto de la **primera** fuente que tenga un valor no vacío, en este orden:

1. Variable de entorno del proceso (solo lectura desde la pantalla).
2. Constante de PHP con el mismo nombre, por ejemplo en `wp-config.php` (solo lectura desde la pantalla).
3. Archivo de entorno `bsc-chat.env` (lo que escribe la pantalla).

El archivo de entorno:

- Está **fuera de la raíz web**. Por omisión es `bsc-chat.env` en la carpeta madre de WordPress. Se puede mover con
  `BSC_CHAT_ENV_FILE`. El módulo **se niega a usar** una ruta dentro de `ABSPATH`, de `WP_CONTENT_DIR` o de `DOCUMENT_ROOT`
  (compara rutas resueltas, así que un enlace simbólico no la saca de ahí); la pantalla explica el motivo.
- Se escribe de forma **atómica y con permisos `0600`**: un temporal en la misma carpeta, sincronizado, renombrado sobre el
  archivo, bajo un cerrojo. Quien lee ve la versión anterior completa o la nueva completa, nunca una a medias. En Windows
  los permisos los decide la ACL de la carpeta.
- **No está en el repositorio ni en el paquete del tema.** El empaquetador (`tools/bundle-theme.js`) descarta todo archivo
  `*.env`, cualquier archivo que empiece por punto y los temporales; la prueba `SEC02` lo comprueba. El `.env` vacío que
  existe en la raíz del tema no contiene nada.
- La REST de proveedores devuelve por cada clave solo: si existe, de qué fuente viene, cuándo cambió y, si tiene 12
  caracteres o más, sus **últimos cuatro caracteres**. La clave de cifrado ni siquiera muestra terminación. La auditoría
  guarda quién y qué acción (`set.deepseek`, `delete.deepseek`), nunca el valor.
- La clave de cifrado guarda además un **testigo** en la opción `bsc_chat_key_witness`: una huella irreversible (HMAC), no la
  clave. Ata la instalación a su clave: otra clave distinta apaga el módulo en vez de escribir datos con una clave nueva.

## 3. Rotar la clave de un proveedor (DeepSeek, Meta, etc.)

Se puede hacer desde la pantalla sin cortar el servicio. Orden recomendado:

1. Genera la clave nueva **en el panel del proveedor**. No revoques la vieja todavía.
2. En Ajustes → Proveedores pega la nueva en «Reemplazar» y guarda. La respuesta muestra la terminación nueva
   (`termina en ••••xxxx`) y la fecha; es la confirmación de que el cambio se aplicó.
3. Si el guardado falla, el archivo **no cambia**: la pantalla lo dice («La clave anterior sigue vigente») y la terminación
   anterior sigue visible. Reintenta o agrega la línea a mano en el servidor (`NOMBRE=clave`).
4. Comprueba que el chat funciona (en el modo local, con la simulación; en producción, una conversación de prueba
   supervisada).
5. Solo entonces revoca la clave vieja en el panel del proveedor y guarda la nueva en el gestor de contraseñas.

**Volver al valor previo**: pega otra vez la clave anterior (si no se ha revocado en el proveedor). No existe «deshacer»
automático porque el módulo no conserva claves viejas; por eso el paso 5 va al final.

**Retirar una clave** («Borrar»): la quita del archivo. Revócala también en el panel del proveedor. Si la define el
servidor (variable de entorno o constante), se retira allí, no desde la pantalla.

## 4. La clave de cifrado del módulo: no se rota desde la pantalla

Estado actual del código, dicho sin adornos: el cifrado trabaja con **una sola versión (`v1`)** derivada de la clave
`BSC_CHAT_ENCRYPTION_KEY`. La clase de cifrado admite varias versiones (`Security/Encryption.php`), pero el módulo todavía no
las configura: no existe una «clave anterior» para descifrar lo viejo mientras se cifra con una nueva, ni una migración que
recifre los datos y recalcule las huellas. Por eso:

- La pantalla **no** permite reemplazar ni borrar esta clave, y el servidor lo rechaza (`400`); generar con una existente da
  `409`. Probado en `SEC02`.
- Cambiarla por fuera (editar el entorno) apaga el módulo y muestra «la clave de cifrado no coincide»; el testigo no se
  sobrescribe. Volver a poner la original lo reactiva sin pérdida.
- Una **rotación real** exige trabajo adicional que no pertenece a esta ficha: soportar versión activa más versiones
  anteriores, recifrar las columnas cifradas y las huellas, y un ensayo en copia. Hasta entonces la protección es el
  **respaldo** (sección 5) y la ausencia de cambios.

## 5. Respaldo

- **Clave de cifrado**: guárdala en el gestor de contraseñas de BSC, **separada** de las copias de la base de datos. Una
  restauración sin ella (o con otra) deja los datos cifrados ilegibles. Si la copia de la base llega a otro servidor (por
  ejemplo, a Local), trae el testigo: allí hay que usar la clave de producción o borrar la opción (ver sección 7).
- **Claves de proveedores**: también en el gestor. Si faltan, se vuelven a pegar desde la pantalla.
- **Archivo `bsc-chat.env`**: no lo copia UpdraftPlus por omisión (está fuera de `wp-content`). No agregues la carpeta madre
  en «Más archivos»: arrastraría todo lo que haya junto a WordPress. Si respaldas el archivo, guárdalo cifrado y fuera de
  las copias públicas.
- **Nunca** pegues una clave en un ticket, un correo, un chat, una captura o un commit. Los informes de este proyecto usan
  claves inventadas.

## 6. Verificar sin revelar valores

- **Pantalla**: Ajustes → Proveedores. Estado (`Configurada`/`Sin configurar`), origen, terminación y fecha.
- **REST** (con sesión de administrador): `GET /wp-json/bsc-chat/v1/providers` devuelve solo `configured`, `source`,
  `last4`, `updated_at`, `writable`, `connected`. Si aparece cualquier otro campo, es un defecto.
- **Permisos del archivo** (Linux): `stat -c '%a %U' /ruta/bsc-chat.env` debe dar `600` y el usuario del servidor web.
  Comprueba que la ruta no está bajo la carpeta pública.
- **Copia igual a la viva, sin imprimirla**: compara huellas, no valores. Por ejemplo, con la clave en el gestor copiada a
  una variable de la sesión (sin escribirla en el historial):
  `grep '^BSC_CHAT_DEEPSEEK_KEY=' bsc-chat.env | cut -d= -f2- | tr -d '\n' | sha256sum` y lo mismo sobre la copia; las dos
  líneas deben coincidir.
- **Clave de cifrado vigente**: en la pantalla no deben aparecer los avisos «no coincide con la de esta instalación» ni
  «faltan las claves de cifrado». Si no aparece ninguno, la clave presente coincide con el testigo.
- **Nada filtrado**: la prueba `bash tools/chat-test.sh SEC02` guarda claves centinela y las busca en respuestas, errores,
  auditoría, tablas, opciones y registro; `tests/e2e/smoke/bsc-chat-sec02.spec.js` lo repite en el navegador (DOM, atributos,
  almacenamiento) a 1366 × 768 y 390 × 844, con cero solicitudes fuera del sitio.

## 7. Qué hacer si algo sale mal

| Síntoma en la pantalla | Causa probable | Qué hacer |
| --- | --- | --- |
| «La clave anterior sigue vigente» tras guardar | El archivo no se pudo escribir (permisos, carpeta, cerrojo) o la base no registró la auditoría | Revisa permisos de la carpeta del archivo; reintenta. Nada cambió. |
| «Esa clave ya la define el servidor» | Hay variable de entorno o constante con ese nombre | Cámbiala o retírala allí. |
| «La clave de cifrado no coincide con la de esta instalación» | Se cargó otra clave distinta a la original | Restaura la original desde el gestor. No generes otra. |
| «Faltan las claves de cifrado de esta instalación» | Se perdió la clave pero hay testigo o datos cifrados | Restaura la original desde el gestor. Sin copia, los datos cifrados no se pueden recuperar. |
| Copia de producción en Local, con el testigo | El testigo viaja con la base | Usa la clave de producción en Local, o `wp option delete bsc_chat_key_witness` **solo si la clave presente es la correcta**. |

## 8. Pendiente del titular

Estas acciones no se hicieron ni se simularon contra producción. Requieren a quien administra BSC:

1. Confirmar que la clave de cifrado de producción está copiada en el gestor de contraseñas, separada de la base.
2. Rotar, cuando decida, las claves de proveedor siguiendo la sección 3 (la de DeepSeek y las de Meta tras cualquier
   sospecha de exposición).
3. Decidir si se financia la ficha de rotación real de la clave de cifrado (versión activa más anteriores, recifrado de
   columnas y huellas, ensayo en copia).
4. Revisar quién tiene `manage_options` en el sitio: es la única llave de esta pantalla.
