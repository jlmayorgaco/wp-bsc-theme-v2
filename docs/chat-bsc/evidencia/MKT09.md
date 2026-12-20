# MKT09 · Redacción asistida y plantillas de Meta

Estado: entregado para revisión especializada. No está marcado como aprobado. Ejecutor: sonnet-MKT09. Rama `MVP2`, sin Git que cambie estado, sin red, sin IA real ni Meta real. **No se conectó en `Module.php`. `CON01` queda en rojo hasta que el coordinador registre `prompts/campaign-copy.md` (ver abajo).**

## Qué hace

Tres piezas, todas nuevas, sin tocar ningún archivo existente:

1. **`DraftCopy`** propone el texto con variables, valida y sella la aprobación.
   - El modelo (un `Closure( $prompt, $input ): string` inyectado) solo devuelve `{"body":…,"variables":[…]}`, dos claves y nada más. Otra forma, un modelo que lanza o la ausencia de modelo dan `unavailable` y no hay borrador. Una persona puede escribirlo a mano con `manual()`, con las mismas reglas.
   - El texto lleva marcadores `[[name]]`, `[[product]]`, `[[recommendation]]`, `[[code]]`, `[[expires]]`, `[[url]]` (conjunto cerrado). Cada variable se usa una vez, el texto no empieza ni termina con una y dos no van pegadas. Solo se admiten las variables que el servidor dice que sabe rellenar para ese encargo.
   - **Sin salud ni urgencia falsa.** Léxico rechazado (curar, tratar, eliminar, acné, garantizado, «últimas unidades», «solo hoy», «se agota»…), comparado sin tildes. **Sin cifras escritas**: ningún dígito, `$` ni `%` (los importes, porcentajes y fechas solo salen con variables). **Sin beneficios sin respaldo**: «descuento», «gratis», «regalo», «oferta»… solo si el borrador declara `[[code]]`. Sin enlaces, correos ni teléfonos escritos. Exige la forma de darse de baja (`BAJA`, igual que `Campaign`).
   - **Aprobación sellada.** `approve()` exige una persona (id > 0), vuelve a validar el texto y firma con HMAC-SHA256 `id|objetivo|texto|variables|aprobador|instante`. Cualquier cambio posterior invalida el sello (`verified()`). Un pendiente cuyo texto se alteró no se aprueba.
   - **Relleno en el servidor.** `render()` solo funciona con un borrador verificado. Cada valor viene de un resolvedor del servidor y se valida por variable (nombre solo letras, cupón `BSC-` + 12 hex, URL `https` sin credenciales, largos máximos). Un valor ausente o con forma extraña impide el envío a esa persona.
2. **`SubmitTemplate`** registra el borrador aprobado como plantilla.
   - Exige `verified()`. Nombre determinista `bsc_<objetivo>_<12 hex del borrador>`, idioma `es_CO`, categoría `MARKETING` o `UTILITY` (una promoción con `code`, `expires` o `recommendation` no puede declararse `UTILITY`).
   - Arma el payload (`BODY` con `{{1}}…` y un ejemplo por parámetro, con ejemplos fijos, sin datos reales) y lo entrega a un **transporte inyectable**: `Closure( array $payload ): array{id,status,category?}`. No hay Graph API, ni credenciales, ni red en este archivo.
   - Orden: reservar nombre → transporte → anotar respuesta. Si el transporte lanza o responde fuera de contrato, la plantilla queda `submit_failed` y se puede reintentar con el mismo nombre. Repetir el envío de un borrador ya registrado devuelve `exists` sin llamar a Meta.
3. **`TemplateRegistry`** lleva por nombre el estado que dice Meta.
   - Estados: `submitting`, `submit_failed`, `pending_meta`, `approved`, `rejected`, `paused`, `disabled` (final). **Solo `approved` se puede usar** (denegar por omisión).
   - `apply_meta_status()` recibe el evento ya autenticado por otra capa. Ignora: estado desconocido (jamás se interpreta como aprobado), evento más viejo o igual al último, identificador de Meta distinto, plantilla que Meta nunca recibió y plantilla deshabilitada.
   - `link_campaign()` vincula una campaña a una sola plantilla. **`gate_campaign()`** dice si sale: una plantilla rechazada, pausada o deshabilitada **bloquea todas las campañas que la usan** con el código (`template_rejected`, `template_paused`, `template_disabled`) y el motivo que dio Meta (una línea, 200 caracteres). `notices()` lista los bloqueos para el equipo.
   - `approved_names( 'marketing'|'service'|'order' )` entrega los nombres que alimentan `templates` de `ChannelPolicy` (META06).
   - Persistencia opcional por `$persist( $rows )`: si lanza, el cambio se revierte y la operación falla (`unavailable`).
4. **`prompts/campaign-copy.md`** (22 líneas): reglas fijas, variables, objetivos y dos ejemplos. No usa `{{x}}` ni `}}` (los ejemplos de JSON terminan en `"] }`), usa `[[x]]`, como `reply.md`.

## Diff por archivo (todos nuevos)

| Archivo | Líneas |
|---|---|
| `plugins/bsc-chat/src/Application/Outreach/DraftCopy.php` | 550 |
| `plugins/bsc-chat/src/Application/Outreach/SubmitTemplate.php` | 159 |
| `plugins/bsc-chat/src/Infrastructure/Meta/TemplateRegistry.php` | 400 |
| `plugins/bsc-chat/prompts/campaign-copy.md` | 22 |
| `plugins/bsc-chat/tests/integration/MKT09.php` | 609 |

Ningún archivo existente se modificó (`git status` muestra solo estos como nuevos entre los de esta ficha).

## Criterios de aceptación

- [x] Un borrador propuesto queda pendiente y, aprobado, se registra como plantilla en espera de Meta. Prueba `camino_normal`: pendiente no se verifica, no genera texto para Meta, no se envía ni se registra; aprobado y sellado se registra `pending_meta`, y no habilita el envío hasta que Meta aprueba.
- [x] Una plantilla rechazada o pausada por Meta bloquea las campañas que la usan y lo informa. Pruebas `meta_decide` y `rechazo_de_meta`, incluido `ChannelPolicy` real (META06): con la plantilla pausada niega `template_not_approved`, y al reactivarla vuelve a permitir.
- [x] Camino normal y adverso con datos sintéticos; la suite se repite en orden normal, inverso, mezclado (semilla fija) y normal, cada caso con su propio estado, y espías de `do_action`, `wp_remote_*`, `wp_mail` y programación de eventos comprueban cero efectos externos.

## Comandos y resultados

```
bash tools/chat-test.sh MKT09 MKT13 MKT01 IA14 META06      -> Pasaron 5 de 5.
bash tools/chat-test.sh --php plugins/bsc-chat/tests/integration/MKT09.php   -> MKT09 OK
bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist <4 archivos de src>   -> sin hallazgos
bash tools/chat-test.sh --php -l <cada archivo>            -> No syntax errors detected (7 archivos)
bash tools/chat-test.sh CON01                              -> FALLA (esperado): «Cada plantilla existente está en sources y viceversa: prompts/campaign-copy.md»
```

`phpcs.xml.dist` excluye `/tests/*`, así que las pruebas no pasan por PHPCS (solo `php -l`). Dos `json_encode` llevan `phpcs:ignore` con el mismo criterio que `RebuildWindow`.

## Fallos provocados a propósito (la prueba los detecta)

Se hicieron sobre **copias** de `src/` y del prompt fuera del repositorio, con `BSC_MKT09_SRC` y `BSC_MKT09_PROMPT`. Los archivos del módulo no se editaron. 18 de 18 detectados:

| # | Mutación | Resultado |
|---|---|---|
| M1 | Sin rechazo de salud | `FALLA: adverso: afirmación de salud (curar) no debe producir borrador` |
| M2 | Sin rechazo de urgencia | `FALLA: adverso: urgencia falsa (últimas unidades)…` |
| M3 | Se aceptan cifras escritas | `FALLA: adverso: cifra escrita (porcentaje)…` |
| M4 | El sello no se comprueba | `FALLA: aprobación: otra persona aprobadora no verifica` |
| M5 | Aprueba cualquiera (persona 0) | `FALLA: aprobación: sin persona: debía rechazarse` |
| M6 | `meta_text` sin verificar aprobación | `FALLA: normal: pendiente no genera texto para Meta` |
| M7 | Estado desconocido de Meta = aprobada | `FALLA: rechazo: estado desconocido ignorado` |
| M8 | La campaña sale con plantilla sin aprobar | `FALLA: meta: en espera no sale` |
| M9 | Eventos viejos de Meta se aplican | `FALLA: rechazo: evento viejo ignorado` |
| M10 | La lista de la política incluye pendientes | `FALLA: normal: en espera no habilita el envío` |
| M11 | Un fallo de transporte se da por enviado | `FALLA: fallo: transporte caído` |
| M12 | El modelo puede añadir claves | `FALLA: adverso: clave de más…` |
| M13 | El prompt pierde una variable | `FALLA: prompt: nombra la variable url` |
| M14 | El prompt trae llaves dobles | `FALLA: prompt: sin llaves dobles…` |
| M15 | Variables fuera del encargo se aceptan | `FALLA: adverso: variable no permitida…` |
| M16 | Repetir el envío no es idempotente | `FALLA: idempotencia: repetir no duplica` |
| M17 | El relleno no valida los valores | `FALLA: relleno: invalid:name no se envía` |
| M18 | Los bloqueos no se informan | `FALLA: meta: aviso para el equipo` |

## Entrada que el coordinador debe añadir (no es archivo de esta ficha)

En `tools/build-bsc-chat-copy.cjs`, dentro de `sources`, exactamente:

```js
  'prompts/campaign-copy.md': [],
```

Y regenerar con `node tools/build-bsc-chat-copy.cjs` para que `generated/copy.php` traiga el texto y la huella. **No** va en `MarkdownReplies::MARKERS` (es un prompt, no un mensaje de `messages/es_CO/`). Marcadores `[]`: el prompt no usa `{{x}}` y la prueba lo comprueba.

**Plantillas nuevas: ninguna fuente nueva.** El texto de cada plantilla de Meta es el del borrador que una persona aprobó; es un dato (fila del registro), no un archivo Markdown, y no entra en `sources`. Si el negocio decide plantillas fijas de catálogo (por ejemplo recompra o puntos por vencer), cada una sería `messages/es_CO/<nombre>.md` con su entrada `'messages/es_CO/<nombre>.md': ['name', 'product', …]` y su alta en `MARKERS`.

## Plan de conexión (nada se conectó en `Module.php`)

1. **Registrar el prompt** (arriba) y regenerar `generated/copy.php`.
2. **Tabla del registro.** Una tabla (por ejemplo `bsc_chat_meta_templates`, clave `name`) con las columnas de la fila: `category`, `language`, `draft_id`, `text`, `variables`, `status`, `meta_id`, `reason`, `category_changed`, `last_event_at`, `campaigns`. Un adaptador implementa `$persist( array $rows )` y carga las filas al construir `TemplateRegistry`. Los borradores necesitan otra tabla (o JSON) con su arreglo completo (`id`, `goal`, `body`, `variables`, `source`, `status`, `created_at`, `approved_by`, `approved_at`, `seal`).
3. **Modelo.** Un adaptador en `Infrastructure/AI` con la firma `fn( string $prompt, string $input ): string`: lee el prompt del catálogo, llama a `deepseek-flash` con `response_format: json_object` y `max_tokens` bajo (el mismo transporte de `DeepSeekClassifier`), reserva presupuesto antes y concilia después (IA05). **Sin presupuesto o credencial debe lanzar**; `DraftCopy` ya lo trata como «sin modelo».
4. **Transporte de Meta.** Un adaptador en `Infrastructure/Meta` con `fn( array $payload ): array`: `POST /{waba}/message_templates` con el payload tal cual. Respuesta `{id, status, category}`. Debe lanzar en errores HTTP y de duplicado.
5. **Eventos de Meta.** El webhook (con `Signature`) recibe `message_template_status_update` y llama a `apply_meta_status( $name, $id, $status, $reason, $category, $timestamp )`. Mientras no exista, el estado se puede consultar a Meta con un trabajo programado que haga lo mismo.
6. **Política de salida.** Construir `ChannelPolicy` con `approved_names( 'marketing' )` en `templates['marketing']` (hoy es una lista fija).
7. **Compuerta de campaña.** Llamar a `gate_campaign( $campaign_id )` antes de `ScheduleCampaign::schedule()` y dentro de `advance()`, y no enviar si `send` es falso. Al crear la campaña, `link_campaign()`.
8. **Rutas del panel.** `POST /outreach/drafts` (propone), `POST /outreach/drafts/{id}/approve` (capacidad de gestión de campañas; **la ruta debe ser quien comprueba que `approver` es una persona del equipo**, el sello no sustituye eso), `POST /outreach/drafts/{id}/submit`, `GET /outreach/templates/notices` (bloqueos). Interfaz: mostrar `notices()` en la campaña.
9. **Envío por persona.** El resolvedor de `render()` lee nombre, producto comprado, recomendación según perfil, cupón (MKT12) y vigencia **del servidor**; devolver `null` ante cualquier duda.

## Decisiones pendientes

- **Categoría.** ¿Toda campaña es `MARKETING`? `UTILITY` solo aplica a mensajes transaccionales; Meta puede reclasificar y el registro lo anota (`category_changed`), pero el costo por conversación cambia.
- **Nombre faltante.** Si no se conoce el nombre de la persona, `render()` no envía. ¿Mejor una plantilla sin nombre o un saludo genérico?
- **Léxico.** La lista de salud y urgencia es conservadora (rechaza «se trata de», «oferta», «clínico»). Puede dejar fuera frases legítimas; la persona escribe a mano y aprueba, pero el texto sigue pasando por las mismas reglas. Conviene revisarla con la marca.
- **Quién aprueba.** Una persona con capacidad de campañas, o dos para ofertas con cupón.
- **Idioma.** `es_CO` fijo; confirmar que la cuenta lo tiene habilitado.
- **Apelación.** `IN_APPEAL` se trata como `pending_meta`. No hay operación para apelar desde aquí.

## Riesgos y lo que no funcionó

- **Error propio durante el desarrollo:** la expresión de URL usaba `~` como delimitador y también dentro de la clase de caracteres; PHP la rechazaba (`Unknown modifier '%'`) y `valid_value( 'url', … )` devolvía siempre falso. Lo detecté por las advertencias al ejecutar, no por una comprobación; se cambió el delimitador y se añadió una comprobación de una URL válida.
- **El orden del léxico importaba:** «mira https://…/oferta» se rechazaba como `banned_offer` y no como `banned_contact`. Se reordenó para que el enlace se informe primero.
- **Reintento tras éxito en Meta:** si el transporte tiene éxito pero guardar la respuesta falla, la plantilla queda `submit_failed` aunque Meta ya la tiene; el reintento enviará el mismo nombre y Meta responderá duplicado. Hace falta que el adaptador trate el duplicado como éxito leyendo la plantilla existente. No se probó (no hay Meta).
- **Sin pruebas con MySQL** ni con el webhook real; solo el contrato en memoria.
- El sello HMAC protege contra cambios del texto, no contra quien tenga el secreto del servidor ni contra una ruta que llame a `approve()` sin comprobar permisos.
- `META06` pasó con las demás (5 de 5, su suite está en `tests/unit`). La compatibilidad con `ChannelPolicy` se probó además dentro de `MKT09`.

## Reversión

Borrar los cinco archivos nuevos. Nada más depende de ellos.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. Registré el prompt campaign-copy. Antes de producción: la revisión especializada; el adaptador real de Meta debe tratar un nombre duplicado como éxito. Pendiente: la conexión.

## Corrección posterior: puerto `TemplateStore` (F03)

La prueba de arquitectura F03 falló porque `SubmitTemplate` (Application) importaba `TemplateRegistry` (Infrastructure). Se creó `plugins/bsc-chat/src/Ports/TemplateStore.php` (constante `CATEGORIES` y los métodos `reserve`, `submitted` y `submit_failed`). `TemplateRegistry` lo implementa y `SubmitTemplate` depende del puerto. `MKT09.php` no cambió: construye el registro concreto y lo entrega al puerto. `DraftCopy` y `CampaignContext` no tenían el problema. Verificación: `bash tools/chat-test.sh F03 MKT09 MKT13 CON01` pasa 4 de 4, y PHPCS sin hallazgos en los tres archivos.

Archivos sin confirmar: `src/Application/Outreach/SubmitTemplate.php` (M), `src/Infrastructure/Meta/TemplateRegistry.php` (M), `src/Ports/TemplateStore.php` (nuevo) y este documento.
