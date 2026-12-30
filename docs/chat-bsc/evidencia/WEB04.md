# Evidencia WEB04 · Fuera de horario y continuidad a WhatsApp

Ejecutor: sonnet-WEB04. Rama `MVP2`. No se ejecutó ningún comando Git que cambie estado. Sin red ni credenciales. No se marca como aprobada.

## Estado

> La sección «Ronda 2» (al final) sustituye a lo que contradiga de aquí: decisiones 1, 6 (duplicado), 8, plan 8 y los comandos.

Hecho y probado dentro de los cuatro archivos propios. **Nada de esto se ve en el sitio todavía**: falta la conexión (tablas, almacenes, ruta, widget), que es de archivos ajenos. El plan está al final. Con el canal web apagado no se lee ni se escribe nada, y la capa no se invoca desde ningún sitio hasta que el coordinador la conecte.

## Archivos (los cuatro son nuevos; ningún archivo ajeno tocado)

| Archivo | Líneas | Contenido |
|---|---|---|
| `src/Application/Web/LeaveContact.php` | 528 | Dejar contacto fuera de horario, oferta del widget, retirar, lectura para la asesora, exportar, borrar y purgar. `normalize_phone()` público |
| `src/Application/Web/ContinueOnWhatsApp.php` | 336 | Enlace `wa.me`, código de un solo uso, canje, borrado por sesión y purga |
| `messages/es_CO/web-offline.md` | 63 | 20 secciones `##`. Un solo marcador: `code` |
| `tests/integration/WEB04.php` | 883 | Reglas puras (teléfonos y textos) y 18 casos sobre MySQL desechable, en orden directo e inverso |

Todos con finales LF (0 `\r`).

## Lo que hace

**LeaveContact::handle( sid, team, input )** aplica, en este orden: canal encendido → sesión viva (formato `[0-9a-f]{32}` + comprobación) → límite de tasa → fuera de horario → autorización → versión del texto → teléfono → nombre y preferencia. Cada rechazo devuelve `status`, `reason` estable y el texto aprobado.

- La autorización es `true` estricto (no vale `'true'`, `1`, `'on'`). Se guarda la versión (`web-offline-1`) y el sha256 del texto que se mostró.
- Teléfono colombiano: celular `3[0-5]x` o fijo `60[1-8]` con 7 dígitos, con o sin `+57`, `57` o `0057`. Se normaliza a `+57…`. Rechaza otro país, letras, diez dígitos iguales, restos como «ext 2» o SQL.
- Se escribe en una transacción: identidad web → hilo → contacto → `request_human('offline_contact')` → aviso al equipo. Si el aviso falla, no queda contacto huérfano ni cambio de hilo (resultado `busy`, sin detalle).
- Hilo ya en espera por otra causa: se guarda el contacto y se conserva el motivo original, sin aviso nuevo.
- Repetición: un contacto por sesión y por teléfono, decidido por claves únicas del almacén (también entre dos conexiones). Repetir devuelve `duplicate` sin segunda fila ni aviso. No sustituye en silencio: para cambiarlo se retira y se deja de nuevo.
- Retención 30 días (`RETENTION_DAYS`), el texto de autorización la declara y una prueba comprueba que coinciden.
- `offer()` da al widget la primera línea (inyectada: en la integración, `EscapeHatch::estimate( null )` de CX02), el texto de oferta, el texto y la versión de la autorización. Dentro de horario, sin horario configurado o con el canal apagado devuelve `offline: false` y todo vacío.
- `contact_for_thread( thread, team )` lee el contacto solo si el hilo es del equipo (`ConversationStore::get`).
- `withdraw( sid )` (la visitante retira lo suyo), `export( phone )`, `erase( phone )` y `purge()`.

**ContinueOnWhatsApp::link( sid, with_code )** devuelve `https://wa.me/57XXXXXXXXXX?text=<texto>`. Solo el número oficial (debe ser un celular colombiano válido; si falta o no lo es → `no_number`, sin URL y sin código) y el texto aprobado. Con `with_code` el texto lleva un código de 8 caracteres al azar (alfabeto sin `I L O 0 1`, siempre con letra y dígito, vence en 1 h, un código vivo por sesión). `redeem( texto )` reconoce hasta 3 candidatos en el mensaje entrante, es insensible a mayúsculas, y entrega la sesión una sola vez.

## Decisiones y desviaciones (para el coordinador)

1. **OUT01 no puede expresar esta autorización.** `Domain\Outreach\Consent` solo admite canales `whatsapp`/`instagram` y finalidades `marketing`/`order_updates`, y `ConsentStore` exige hilo e identidad de Meta. Editarlos no es mío. La autorización de esta ficha vive **en la fila del contacto** (finalidad `service_callback`, versión, huella del texto mostrado, fecha). Es lo que pide la ficha en esencia (explícita, por finalidad, sin marketing), pero **no pasa por `ConsentStore`**. Si se quiere unificar, hace falta una ficha que admita `web` y una finalidad de servicio en OUT01.
2. **Contratos de los almacenes como arreglos de funciones.** PHPCS rechaza dos estructuras por archivo (`Generic.Files.OneObjectStructurePerFile`) y las interfaces de `Ports/` no son mías. Sigo el precedente de `EscapeHatch` (la capa recibe funciones). El contrato (nombres y firmas) está en el docblock de cada constructor. Al integrar se puede sustituir cada arreglo por una interfaz en `Ports/` sin tocar el resto de la lógica.
3. **El número oficial lo entrega una función** (`callable():?string`). Falta decidir dónde se configura (ver plan).
4. **WhatsApp no depende del horario.** Seguir por WhatsApp vale a cualquier hora; solo dejar el contacto es fuera de horario. Una prueba lo fija.
5. **Exportar, borrar y purgar no dependen del interruptor.** Son deberes de privacidad: los datos dejados existen aunque se apague el canal. Todo lo demás (dejar, retirar, oferta, enlace) se apaga con el canal. Una prueba demuestra que apagado no se compone ningún texto ni se toca ninguna fila. **Pedir al coordinador** que la purga (`LeaveContact::purge`, `ContinueOnWhatsApp::purge`) corra también con la bandera apagada: WEB05 hoy solo purga con ella encendida.
6. **Límite de tasa**: lo consume cada intento (también los inválidos) y falla cerrado si el contador falla. La función la pone la integración (propuesta: `VisitorSession::hit( 'contact', sid, 5, 600 )` y `'wa'` con 10 por 600 s, además del límite por IP que ya aplica la ruta).
7. **Duplicado con sesión nueva** crea la identidad e hilo vacío de esa sesión (en estado `bot`) y no guarda nada más. Es inocuo y evita una carrera entre comprobar y escribir.
8. **Exportación y borrado son por teléfono**, no por correo: las visitantes son anónimas. Quien llame debe verificar antes que la solicitud es de la titular (OPS02 hoy verifica correo). Ver plan.

## Marcadores y registro del texto (para el coordinador)

- `tools/build-bsc-chat-copy.cjs`, en `sources`: `'messages/es_CO/web-offline.md': ['code'],`
- `src/Infrastructure/AI/MarkdownReplies.php`, en `MARKERS`: `'web-offline' => array( 'code' ),`
- Luego `node tools/build-bsc-chat-copy.cjs` para regenerar `generated/copy.php`. La prueba usa un doble con las mismas reglas que lee el `.md` fuente, así que no depende de ese archivo.
- `CX02` (`bot-disclosure`, `wait-estimate`) tampoco está registrado todavía en el script; no es de esta ficha.
- Cada texto es una sección `##`. El código compone todo el catálogo con `code` en blanco (o con el código real) y separa las secciones, igual que `EscapeHatch`.
- La sección `consent` y `LeaveContact::CONSENT_VERSION` cambian juntas. Una prueba exige que el texto mencione la publicidad y los 30 días.

## Comandos y resultados

Desde la raíz del tema, base desechable `bsc-chat-test-mysql` en 127.0.0.1:33406.

```
(rojo) bash tools/chat-test.sh WEB04  → Interface/Class not found (sin las clases)       [antes de implementar]
bash tools/chat-test.sh WEB04 WEB05 F03 OUT01
  → Pasaron 4 de 4.
bash tools/chat-test.sh WEB04 (con salida)
  → WEB04 reglas: teléfonos y textos.
    WEB04 base: 36 casos en ambos órdenes.      (18 casos × orden directo e inverso)
    WEB04 OK
bash tools/chat-test.sh        (suite completa)
  → Pasaron 85 de 86. Falla F09 («Las rutas declaradas del módulo real son válidas y conservan las iniciales», F09.php:189).
bash tools/chat-test.sh --php plugins/bsc-chat/tests/architecture/edges.php  → rc 0
bash tools/chat-test.sh --php -l <3 PHP propios>   → No syntax errors detected (3 de 3)
phpcs --standard=phpcs.xml.dist LeaveContact.php ContinueOnWhatsApp.php   → 0 errores, 0 avisos (tras phpcbf solo en estos dos)
grep -c $'\r' <4 archivos>   → 0
```

**F09 no es de esta ficha.** Falla por los descriptores de rutas nuevos que otros trabajos dejaron sin integrar en el árbol (`routes/web-cart.php` de WEB03 y `routes/playbook.php` de ADM18, ambos sin seguimiento). WEB04 no añade rutas ni toca `Routes.php`. WEB05 pasa. No lo investigué más allá de eso.

PHPCS excluye `tests/*` por configuración, así que `WEB04.php` solo pasó `php -l`.

Sin residuos: el `finally` borra las tablas con el prefijo propio y la prueba verifica en `information_schema` que no queda ninguna.

### Mutaciones (en el código, restauradas después; la prueba falla con cada una)

Quitar la comprobación de autorización; quitar la de horario; apagar el interruptor del canal; no pasar a espera con motivo; aceptar cualquier número de diez dígitos; avisar dos veces; añadir `&sid=` a la URL; aceptar enlace sin número oficial; quitar el tope de candidatos del canje; alargar el vencimiento del código a 10 años. **10 de 10 detectadas.** Tras restaurar, `WEB04` vuelve a pasar.

## Criterios de aceptación

| Criterio | Cómo queda demostrado |
|---|---|
| Dejar un contacto fuera de horario crea una espera con motivo y la asesora la ve | Caso «camino normal»: hilo `waiting` con motivo `offline_contact`, un aviso, y `contact_for_thread` devuelve teléfono, nombre y preferencia solo al equipo del hilo. **La bandeja misma (UI) no se probó**: depende de la conexión |
| Sin autorización marcada no se guarda el contacto | «sin autorización»: seis variantes de valor, campo ausente, y una con teléfono inválido (la autorización se evalúa antes). Cero filas, cero identidades, cero hilos, cero avisos |
| El enlace a WhatsApp no contiene datos personales | «el enlace no lleva datos personales»: forma exacta por expresión regular, sin `sid`, hilo, teléfono, nombre ni cuenta, ni crudos ni codificados; el texto decodificado tampoco |
| Camino normal y adverso con datos sintéticos, sin residuos ni dependencia del orden | 18 casos, orden directo e inverso, `DELETE` entre casos, tablas propias borradas y verificadas |

Cobertura pedida: camino normal; sin autorización; versión vieja; teléfono inválido y extranjero; repetición (misma sesión, otra sesión, otra conexión real); límite de tasa (y contador caído); dentro de horario y sin horario; número oficial ausente o inválido (nulo, vacío, corto, extranjero, fijo); enlace sin datos personales; código reutilizado, caducado, ajeno, reemplazado y con ruido; canal apagado; sesión vencida o mal formada; aviso caído (reversión); retirar, exportar, borrar y purgar a los 29 y 31 días.

## Plan de conexión (todo en archivos ajenos)

1. **Migración nueva** (la siguiente libre; las tablas son las de la prueba, `CREATE TABLE IF NOT EXISTS` como `006_web.php`):
   - `web_contacts`: `id`, `sid CHAR(32) ascii_bin`, `thread_id CHAR(36)`, `phone_fp BINARY(32)`, `contact_cipher MEDIUMBLOB`, `preference VARCHAR(12)`, `purpose VARCHAR(24)`, `consent_version VARCHAR(48)`, `consent_hash CHAR(64)`, `created_at`, `expires_at`; `UNIQUE (sid)`, `UNIQUE (phone_fp)`, índices por `thread_id` y `expires_at`. El DDL exacto está en `WEB04.php`.
   - `web_handoff`: `code_fp BINARY(32) PK`, `sid`, `expires_at`, `used_at NULL`; índices por `sid` y `expires_at`.
2. **Almacenes de infraestructura** (`Infrastructure/Web/…`): `W4ContactVault` y `W4CodeVault` de la prueba son la referencia de comportamiento. Cifrado con `Encryption::encrypt( json, 'web_contact' )`, huella con `Encryption::fingerprint( phone, 'web_contact:phone' )` y `…( code, 'web_handoff:code' )`. Insertar con la misma conexión que `UnitOfWork`. Canje con un `UPDATE … WHERE used_at IS NULL AND expires_at>now` y comprobar una fila afectada. Sustituir `INSERT IGNORE` por detección de error 1062 para no tragar otros fallos.
3. **Módulo**: construir `LeaveContact` y `ContinueOnWhatsApp` solo con `web_on()`, con:
   - `enabled` = `web_on`; `hours` = el horario de ADM11; `alive` = `web_session_alive`; `allow` = `VisitorSession::hit`; `notify` = el aviso que ya usa `notify_waiting` para `web`; `opening` = `fn() => $escape->estimate( null )`; `number` = la opción del número oficial.
   - Número oficial: ninguna opción existe hoy. Proponer una (`bsc_chat_whatsapp_number` o la constante `BSC_CHAT_WHATSAPP_NUMBER`) y documentarla en `entorno.md`. Sin ella el enlace queda en `no_number`.
4. **Rutas** (descriptor propio, como WEB03): `POST /web/offline-contact` (dejar), `DELETE /web/offline-contact` (retirar), `GET /web/offline-offer` y `POST /web/whatsapp-link`. Todas con el mismo control de origen, sesión y tamaño que las de WEB01, y apagadas con el canal. La respuesta devuelve `status`, `reason` y `message`, nunca el teléfono guardado. Añadir los contratos al `openapi.yaml`.
5. **Widget (WEB02)**: mostrar la oferta cuando `offline` sea verdadero: casilla de autorización con el texto y su versión (sin marcar por defecto), campos de teléfono, nombre opcional y preferencia, y el botón de WhatsApp. Un hilo sin mensajes previos queda creado por `handle` (no hace falta un mensaje antes).
6. **Bandeja**: mostrar el motivo `offline_contact` y, con permiso del equipo, `contact_for_thread` (teléfono y preferencia). El teléfono no debe aparecer en la lista, solo en el hilo abierto.
7. **WhatsApp entrante**: en la entrada de Meta, llamar a `ContinueOnWhatsApp::redeem( texto )` sobre el primer mensaje de una identidad nueva. Si devuelve una sesión, enlazar ese hilo web con la identidad de WhatsApp (decisión de producto de CX04, que esta ficha desbloquea; aquí solo se entrega el canje de un solo uso).
8. **Privacidad (OPS02)**: ampliar `PrivacyStore`/`Retention` para llamar a `LeaveContact::export( phone )` y `erase( phone )`. Los datos son anónimos y se identifican por teléfono, no por correo: hace falta decidir cómo se verifica que quien pide es la titular (por ejemplo un código por WhatsApp al mismo número) antes de exportar o borrar. **Sin esa verificación no se debe conectar la exportación por teléfono.**
9. **Tarea periódica**: llamar a `LeaveContact::purge()` y `ContinueOnWhatsApp::purge()` en el barrido de un minuto de WEB05, también con la bandera apagada, y `ContinueOnWhatsApp::erase_session( sid )` cuando `VisitorSession::purge()` borre una sesión.
10. **Textos**: registrar el marcador (sección anterior) y regenerar `generated/copy.php`.
11. **Pruebas de F09/OPS03**: contarán las rutas nuevas (4) cuando se integren.

## Riesgo y reversión

- **Riesgo hoy: nulo.** Nada llama a las clases ni al `.md`.
- **Una vez conectado:** (a) dato personal en una superficie pública: el teléfono entra por una ruta anónima, así que dependen de la integración el límite por IP, el origen y la no devolución del teléfono en las respuestas; (b) autorización cuyo texto cambia sin subir la versión: la huella del texto guardada lo delata, pero la versión es manual; (c) el número oficial mal configurado se rechaza, no se usa; (d) un celular ajeno escrito por error recibiría una llamada o un mensaje de servicio: por eso la autorización lo declara y se puede borrar por teléfono, sujeto a la verificación del punto 8.
- **Reversión:** borrar los cuatro archivos y esta evidencia. Si ya se aplicó la migración, las dos tablas quedan sin uso (no hay claves foráneas); se pueden dejar o eliminar con la retención ya cumplida. Para apagar sin revertir: `BSC_CHAT_WEB_ENABLED=0`.

## Pruebas sin ejecutar

- **Carrera real entre procesos** de dos envíos simultáneos del mismo contacto: la prueba usa una segunda conexión real que guarda primero y comprueba que la clave única decide, pero no lanza dos procesos a la vez.
- **Almacenes de producción** (cifrado en `Infrastructure`, `INSERT` con error 1062, canje atómico): lo probado son dobles de la prueba que cumplen el contrato. Las pruebas del almacén real se escriben con la conexión.
- **Rutas, origen, tamaño de cuerpo y widget en navegador**: no existen todavía.
- **Exportación y borrado vía OPS02 / WordPress**: solo se probó `LeaveContact::export`/`erase` con el almacén de la prueba, no el exportador de WordPress.
- **Verificación de titularidad por teléfono**: no diseñada ni probada (punto 8).
- **Contador de tasa real** (`VisitorSession::hit`): la prueba usa un contador en memoria.
- **PHPStan y `npm run lint`**: no se ejecutaron (no están en la lista de la ficha).
- **`tools/build-bsc-chat-copy.cjs`** con el marcador registrado: no ejecutado porque es archivo ajeno; la prueba lee el `.md` fuente con las reglas de `MarkdownReplies`.
- **Corrección ortográfica del texto en el widget real** (tildes, lectura en móvil): revisión de contenido pendiente.

## Ronda 2

Revisor: CORREGIR. Sus guiones `a1.php` y `a2.php` se llevaron a `WEB04.php` (primero en rojo: faltaban secciones y `ColombianHolidays`), más lo que decidió el coordinador. Sin Git que cambie estado ni red.

### Archivos de la ronda

- Nuevo `src/Application/Assistant/ColombianHolidays.php`: `is_holiday( DateTimeImmutable ): bool` estático y determinista (convierte a Bogotá), más `holidays( int )` y `easter( int )` públicos. Es el cálculo que estaba en `EscapeHatch`, movido sin cambios.
- `src/Application/Assistant/EscapeHatch.php`: usa `ColombianHolidays::is_holiday`. Conserva dos delegados privados de una línea, `holidays()` y `easter()`, **solo porque `CX02.php` los ejercita por reflexión** (`ReflectionMethod( EscapeHatch::class, 'holidays' )`). Sin ellos CX02 falla. Si el coordinador apunta CX02 a `ColombianHolidays`, se pueden borrar.
- `LeaveContact.php`, `ContinueOnWhatsApp.php` (sin cambios de conducta), `web-offline.md` y `WEB04.php`.

### Cambios por decisión

1. **Festivos.** `closed()` cuenta como cerrado un festivo. Prueba: el 25 de diciembre de 2026, 10:00 de Bogotá (viernes), da `offer().offline = true` y se puede dejar el contacto; el viernes 18 a las 10:00 sigue abierto. Prueba de `ColombianHolidays` (fijos, Reyes trasladado, Semana Santa, día medido en Bogotá aunque entre en UTC). `CX02` pasa.
2. **Teléfono sin verificar.**
   - Se guarda `verified=0`. `contact_for_thread()` devuelve `verified:false` y `notice` = «Número no verificado por la clienta» (sección `unverified`). **La bandeja debe mostrar ese rótulo junto al número.** La exportación dice «verificado: no».
   - Un teléfono ya registrado por **otra sesión** recibe exactamente el resultado de éxito genérico (`status saved`, sin `reason`), sin fila, sin aviso y sin tocar la fila ajena ni el hilo de quien lo envió. Una prueba compara el resultado byte a byte con un éxito.
   - La **misma sesión** con el mismo número ve «ya lo dejaste» (`duplicate`). Con otro número **actualiza la fila** (sin segundo aviso). Una titular que vuelve con una sesión nueva recibe éxito pero no refresca la fila vieja (no se puede distinguir de un tercero sin verificación): la fila vence a los 30 días.
   - El contrato del almacén ahora devuelve `created`, `updated`, `unchanged` o `taken`.
   - **El límite por IP lo aplica la integración** (la ruta), además del de sesión. Sin él, un atacante con muchas sesiones puede intentar muchos teléfonos; la respuesta genérica evita que averigüe cuáles existen, pero no el volumen.
3. **Exportar y borrar.** `export( phone, int actor_id )` y `erase( phone, int actor_id )`: con `actor_id < 1` lanzan `InvalidArgumentException('actor_required')` sin tocar el almacén ni auditar (prueba con espía sobre el almacén). Ambas llaman a la función de auditoría `( acción, actor, cantidad )`, sin el teléfono; si la auditoría falla en la exportación no se entrega nada. El actor es la asesora o administradora que verificó la identidad por su cuenta (OPS02). **Nunca tendrán una ruta pública**; el plan de conexión punto 8 queda así: solo el flujo de privacidad del panel, con capacidad `manage_privacy_options`. El constructor de `LeaveContact` recibe ahora `callable $audit` (después de `$opening`); la integración lo conecta a `AuditStore`. Las operaciones siguen sin depender del interruptor del canal.
4. **Huella del consentimiento.** `offer()` devuelve `consent_hash` (sha256 del texto). `handle` exige `consent_hash` de tipo texto y lo compara con `hash_equals` contra el vigente, además de la versión. Si no coincide, falta o no es texto: `consent_stale`, con `consent` y `consent_hash` vigentes en el resultado. Si falta la sección `consent` en el catálogo: `unavailable` y no se guarda nada (tampoco hay oferta). Se guarda la versión y la huella comparadas. La sección `consent_outdated` se renombró `consent_stale`.
5. **Código de WhatsApp (para CX04).** La entrada de Meta debe **limitar los canjes fallidos por remitente** al llamar a `ContinueOnWhatsApp::redeem()`. El código tiene 31^8 ≈ 8,5×10^11 combinaciones y `redeem` prueba como máximo 3 candidatos por mensaje, pero ese tope no frena a un remitente que envía muchos mensajes. El límite debe estar en la entrada, no aquí.
6. **Doble de prueba.** El cifrado usa el contexto `web_contact:<id de la fila>` (la fila se inserta y se completa en la misma operación para conocer el id) y una prueba comprueba que el contexto antiguo `web_contact` ya no descifra. `INSERT IGNORE` se sustituyó por `INSERT` capturando solo el error 1062 de `one_per_phone`; otro fallo se lanza (prueba con un prefijo inexistente). **El almacén real debe hacer lo mismo y tener una prueba de contrato** que repita estos casos contra su implementación (`created/updated/unchanged/taken`, contexto de cifrado, error distinto de 1062).
7. **Excepción de consentimiento fuera de OUT01.** Esta autorización vive en la fila del contacto y **no pasa por `ConsentStore`**. Consecuencia: un STOP o una baja por otro canal (WhatsApp, Instagram, panel de permisos) **no la revoca**. Solo se revoca con `withdraw( sid )` desde la propia sesión, con el borrado por una persona del equipo o a los 30 días. Hasta que OUT01 admita el canal `web` y una finalidad de servicio, es una excepción documentada.

### Hallazgos de a1/a2 y su resultado

- Teléfonos (a1): se mantiene la lista de la prueba y se añadieron casos; los dígitos de ancho completo y árabes se rechazan por la expresión solo ASCII.
- Consentimiento: ya no hay camino con `consent_hash` ignorado; antes un `consent_hash` arbitrario no afectaba nada.
- Sin la sección `consent`: antes llegaba a la transacción (a2); ahora rechaza.
- Con el canal apagado, `export`/`erase`/`purge` seguían ejecutándose sin ninguna prueba de autoridad: ahora exigen actor.
- Límite de tasa (a2): cada intento, también el inválido, cuenta; se mantiene y está probado. Duplicado de una sesión a otra se hacía visible; ahora no.

### Comandos y resultados

```
(rojo) bash tools/chat-test.sh WEB04  → «Falta la sección consent_stale» / ColombianHolidays inexistente
bash tools/chat-test.sh WEB04 CX02 WEB05 F03 OUT01  → Pasaron 5 de 5.
bash tools/chat-test.sh                              → Pasaron 87 de 87.
bash tools/chat-test.sh --php plugins/bsc-chat/tests/architecture/edges.php  → rc 0
phpcs --standard=phpcs.xml.dist LeaveContact.php ContinueOnWhatsApp.php ColombianHolidays.php EscapeHatch.php → 0 errores, 0 avisos
php -l (5 PHP) → sin errores; finales de línea LF (0 \r)
```

Mutaciones nuevas (restauradas): quitar el festivo; quitar la comparación de huella; ignorar la falta de la sección `consent`; revelar el duplicado ajeno; quitar el actor; quitar la auditoría; marcar `verified` como verdadero. **7 de 7 detectadas.** (Las 10 de la ronda 1 siguen detectadas.)

### Pruebas sin ejecutar (nuevas)

- Comparación en tiempo constante: se usa `hash_equals`; no se mide el tiempo.
- La auditoría real (`AuditStore`) y su fallo: la prueba usa una función en memoria.
- Prueba de contrato del almacén real: pendiente hasta que exista.
- Límite por IP y canjes fallidos por remitente: de la integración y de CX04.

## Ronda 3

Hallazgo medio: con `taken` el hilo se quedaba en `bot`, sin `offline_contact` y sin aviso. Eso revelaba que el número existía (la visitante no queda en espera) y dejaba sin atender a la titular que vuelve con una sesión nueva. Prueba primero en rojo (faltaba la sección `taken_notice`; el caso que esperaba `bot` se ajustó).

**Cambio (`LeaveContact::persist`).** El estado del hilo y el aviso ya no dependen de lo que devuelva `save`. Con `created`, `updated` y `taken`, un hilo en `bot` pasa a `waiting` con `offline_contact` y avisa al equipo; con `unchanged` (la misma sesión repite) no se toca. En `taken` no se crea otra fila de contacto.

- **Rótulo del aviso.** `$notify` recibe ahora un segundo argumento, el rótulo (`callable(Conversation,string):void`). Con `created`/`updated`: «Número no verificado por la clienta.» (`unverified`). Con `taken`: «Contacto no verificado; el número ya estaba registrado desde otra sesión.» (nueva sección `taken_notice`, solo para el equipo). La integración debe mostrar el rótulo en el aviso y en el hilo. Un cierre de un solo parámetro sigue funcionando (PHP ignora el argumento extra).
- **Qué ve la asesora.** Un hilo en espera con motivo `offline_contact` y sin contacto (`contact_for_thread` devuelve nulo), que puede atender por el chat mientras la sesión viva.
- **Indistinguible para la visitante.** Prueba nueva «created y taken son indistinguibles…»: la respuesta es idéntica y el aumento de filas en `changes`, `messages`, `identities` y `threads` es el mismo en ambos casos. Los estados de hilo (`waiting`/`offline_contact`) son iguales, con un aviso cada uno y una sola fila de contacto. Los casos «repetición» y «repetición entre conexiones» se ajustaron: antes esperaban `bot` y sin aviso.

**Comandos y resultados**

```
(rojo) bash tools/chat-test.sh WEB04 → «Falta la sección taken_notice»
bash tools/chat-test.sh WEB04 CX02 WEB05 F03 OUT01 → Pasaron 5 de 5.   (WEB04: 38 casos en ambos órdenes)
bash tools/chat-test.sh → Pasaron 87 de 87.
phpcs (LeaveContact.php, ContinueOnWhatsApp.php) → 0 errores, 0 avisos; php -l → sin errores; LF
```

Mutaciones: no pasar a espera con `taken`; no usar el rótulo propio de `taken`. 2 de 2 detectadas.

**Límite que queda.** Tras `taken` la asesora no tiene el teléfono de la visitante (no se guardó), así que solo puede atenderla por el chat. Es la consecuencia directa de no crear otra fila ni dar pistas. Sin ejecutar: el script `web04r2.php` del revisor tal cual (usa la firma anterior del aviso); sus casos equivalentes están en `WEB04.php`.

## Integración del coordinador

**Revisión estándar**
- Ronda 1, CORREGIR. Faltaban los festivos. El teléfono no estaba verificado y se podían enumerar duplicados. La exportación y el borrado no exigían titularidad, y el hash del consentimiento no se comparaba.
- Ronda 2, CORREGIR. Un duplicado se distinguía por el estado del hilo.
- Ronda 3, aplicada exactamente como la decidió el coordinador: el estado y el aviso ya no dependen del resultado de `save`. El revisor solo había dejado ese hallazgo abierto, así que el coordinador cierra la ficha sin otra ronda de revisión. Lo registra aquí.

**Ampliación de archivos:** `ColombianHolidays.php` y `EscapeHatch.php` (delega en `ColombianHolidays`).

**Textos registrados:** `web-offline` (`code`) en `tools/build-bsc-chat-copy.cjs` y en `MarkdownReplies::MARKERS`.

**Deuda para la integración**
- Almacenes reales con prueba de contrato. El contexto de cifrado es por fila y solo se captura el error 1062.
- `AuditStore` real.
- Límite por IP.
- Límite de canjes fallidos por remitente (CX04).
- Mostrar el rótulo del aviso en la bandeja.
- Que la purga de WEB05 funcione con la bandera apagada.
- Que CX02 apunte a `ColombianHolidays` y se eliminen los delegados privados.
- Excepción de OUT01: un STOP no revoca esta autorización.
