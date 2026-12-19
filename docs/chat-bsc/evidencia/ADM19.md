# ADM19 · Conectar las pantallas del asistente y la privacidad del perfil

Ejecutor: sonnet-ADM19. Rama `MVP2`, sin comandos Git que cambien estado. Sin red: MySQL desechable y WordPress simulado.

## Resumen

- Las 8 rutas de conocimiento (IA13), las 3 de autonomía (ADM02) y las 6 de guías (ADM18) quedan conectadas con `Routes::bind()` desde `Module::extend()`. Cada grupo se contiene por separado, igual que los anteriores.
- `AutonomyStore` ofrece `ledger()` (historial y versión por celda), `examples()` y `remember_example()`. El texto de un ejemplo pasa por `ContextMinimizer` antes de guardarse y la tabla nueva (`015`) solo recibe texto redactado.
- `PrivacyStore` exporta y borra el perfil de piel (IA18) y las comparaciones del modo sombra (IA19).
- La purga diaria de grupos (IA13) y la retención de 30 días del modo sombra (IA19) cuelgan de `periodic()`, una vez al día cada una.
- Con el módulo apagado no se registra ninguna ruta nueva y la privacidad no añade nada. Nada se activa por sí solo.
- Rutas: 40 → **57** (8 + 3 + 6). OPS03 actualizado. F09 no cambia (no cuenta rutas por descriptor).

## Diff por archivo

| Archivo | Cambio |
|---|---|
| `src/Module.php` (+429) | Importaciones. Constantes `AUTONOMY` (umbrales únicos) y `GAP_DAYS`. Servicios `autonomy_store`, `autonomy_policy` (compartida con `ProcessTurn`, mismos umbrales que la pantalla), `knowledge_read`, `knowledge_write`, `skin_store`, `shadow_store`, `playbook_store`. Tres grupos nuevos en `extend()`. `bind_playbook()`, `playbook_state()` y `playbook_summary()`. `daily()` y dos pasos en `periodic()`. `retention()` entrega perfil y sombra a `PrivacyStore`. `product_terms()` y `user_name()`. |
| `src/Infrastructure/Db/AutonomyStore.php` (+150) | Tercer argumento opcional `?ContextMinimizer`. `ledger( $limit, $names )`, `examples( $intent, $channel, $limit )`, `remember_example( $suggestion_id, $text, $at )`. Se conservan los tres más recientes por celda. |
| `src/Infrastructure/Db/PrivacyStore.php` (+112) | Argumentos opcionales `?SkinProfileStore` y `?ShadowStore`. Exportación: perfil y sombra al final, después de lo que ya exportaba. Borrado: `erase_customer()` una vez por solicitud, antes y fuera del bucle de identidades, sin condición. `erase_identity()` por cada identidad. |
| `src/Infrastructure/Db/PlaybookStore.php` (+7 −2) | `publish()` y `unpublish()` pasan de `run()` a `run_or_join()`. Sin eso fallaban con `nested_transaction` bajo la transacción que abre la guardia de las rutas. Sin otro cambio de comportamiento. `$terms` ya existía: se pasa desde `Module`. |
| `migrations/015_autonomy_examples.php` (nuevo) | Tabla `autonomy_examples`: `suggestion_id` único, intención, canal, desenlace y `body VARCHAR(300)` ya redactado. Sin hilo ni identidad. |
| `tests/integration/ADM19.php` (nuevo) | Ver abajo. |
| `tests/integration/OPS03.php` | Dos aserciones `40` → `57`, con el comentario del desglose. |

No se tocaron `ProcessTurn`, `ComposeReply`, `HandleMedia`, `generated/copy.php`, el tablero, `backlog.json`, `estado.json`, `Routes.php`, `Menu.php`, `Assets.php` ni `openapi.yaml`. Los descriptores `routes/knowledge.php`, `autonomy.php` y `playbook.php` quedaron igual: no hizo falta. Los tres usan `bind()` (los controladores de IA13 y ADM02 ya lo exigen) y un descriptor con `handler` no admite `bind()`.

### Rutas conectadas

| Operación | Método y ruta | Capacidad |
|---|---|---|
| `Knowledge_list`, `Knowledge_answer`, `Knowledge_gaps`, `Knowledge_get` | GET `/knowledge`, `/knowledge/answer`, `/knowledge/unanswered`, `/knowledge/{entry_id}` | `bsc_chat_read` |
| `Knowledge_create`, `Knowledge_update`, `Knowledge_delete`, `Knowledge_close` | POST `/knowledge`, POST y DELETE `/knowledge/{entry_id}`, POST `/knowledge/unanswered/{gap_id}` | `bsc_chat_configure` |
| `Autonomy_matrix`, `Autonomy_examples`, `Autonomy_change` | GET `/autonomy`, GET `/autonomy/examples`, POST `/autonomy/levels` | `bsc_chat_configure` |
| `Playbook_list`, `Playbook_get`, `Playbook_draft`, `Playbook_preview`, `Playbook_publish`, `Playbook_unpublish` | GET `/playbook`, GET `/playbook/{intent}`, POST `.../draft`, `.../preview`, `.../publish`, `.../unpublish` | `bsc_chat_configure` |

Contratos: `docs/chat-bsc/contratos/IA13.yaml`, `ADM02.yaml` y `ADM18.yaml`, sin cambios.

### Decisiones

- **Puerto `AutonomyStore` sin ampliar.** Los tres métodos nuevos viven solo en la clase de `Infrastructure`. El doble `ADM02Store` de `ADM02.php` implementa el puerto y dejaría de cargar si se añadieran métodos. El controlador recibe `$ledger` y `$examples` como cierres, así que no los necesita en el puerto.
- **Ejemplos.** Solo una sugerencia ya decidida como `accepted` puede ser ejemplo. Un texto de salud, medicación, embarazo o menores (`is_sensitive`), uno que queda solo en marcas de redacción (`has_content`) o cualquiera sin minimizador no se guarda.
- **Exportación.** Perfil y sombra se añaden al final de la última página, sin `UNION` nuevo. Se calcula el total de la consulta base (un `COUNT`, y solo si la página no llegó llena y no es la primera) para ubicar el resto con el mismo `LIMIT/OFFSET`. Una titular con perfil que no se puede descifrar hace fallar la solicitud: no se omite en silencio.
- **Borrado.** `Retention::erase()` devuelve el número de identidades. Si solo había perfil o sombra, `items_removed` sale falso aunque se haya borrado algo. No lo cambié: `Retention` y `PrivacyEraser` no son míos.

## Pruebas

`tests/integration/ADM19.php` arranca el `Module` real en simulación, instala el esquema en un prefijo propio y usa dos conexiones reales. Cada escenario vacía las tablas y no depende de otro. La suite corre en orden directo y en orden inverso, y al final comprueba cero filas y cero tablas residuales (las tablas del prefijo se eliminan en `finally`).

| Escenario | Qué demuestra |
|---|---|
| `apagado` | Con el módulo apagado: sin rutas y la privacidad no añade nada. Encendido: 57 rutas y las 17 nuevas existen. |
| `permisos` | Cada una de las 17: sin nonce y con nonce falso, 401; sin capacidad, 403; con solo lectura, 403 en las de configuración y acceso en las de lectura. |
| `conocimiento` | Pregunta sin respuesta → grupo abierto → entrada publicada creada con ese grupo → la pregunta se responde, el grupo queda resuelto, la versión vieja da 409 y un borrador no responde. |
| `purga_de_grupos` | A los 100 días el watchdog borra el grupo. El mismo día no vuelve a purgar. Al día siguiente sí. |
| `ejemplos` | Teléfono, correo, enlace, dirección y nombre anunciado no aparecen en ninguna columna de la tabla ni en la respuesta. El contenido comercial se conserva. Solo quedan tres por celda. Sin decidir o sin minimizador no se guarda nada. |
| `subir_de_nivel` | Sin `confirmed`, 400 y sin historial. Con muestra insuficiente, 409. Confirmada: efecto en el siguiente turno, historial con la persona y el motivo. Versión vieja, 409 sin escribir. Bajar no pide confirmación. Carrera con `expected_from` en dos conexiones reales: `level_changed` y no se escribe nada. |
| `guias` | Categoría inexistente, 400 y sin borrador. Borrador, 409 con versión vieja. La vista previa devuelve la marca en `withheld` y no pone su nombre en el bloque; la categoría sí viaja con nombre. Publicar, despublicar, 409 con número equivocado, 422 si la guía no pasa la revisión y no publica. Intención no admitida, 400. |
| `privacidad` | Exportación: perfil de piel una sola vez, mensaje, 61 comparaciones de sus dos canales y ninguna ajena, sin repetir elementos entre páginas. Borrado: perfil y sombra de ambas identidades, sin tocar a otra clienta. Perfil huérfano de identidades verificadas: se borra. Con un doble que cuenta llamadas: `erase_customer` una sola vez con tres identidades, también una con cero, y ninguna con un correo desconocido. |

Mutaciones comprobadas (probadas y restauradas): quitar `erase_customer`, quitar `erase_identity` y quitar la rama de exportación hacen fallar `ADM19` en el escenario correspondiente.

El primer arranque de la prueba falló por la conducta que faltaba (la migración 015 y las rutas), antes de implementar.

### Comandos y resultados

```
$ bash tools/chat-test.sh ADM19 IA13 ADM02 IA18 ADM18 IA19 OPS02 OPS03 F09 F03 IA25 IA15 DB01
Pasaron 13 de 13.

$ bash tools/chat-test.sh            (suite completa)
Pasaron 94 de 94.

$ bash tools/chat-test.sh --php -l <cada PHP tocado>      sin errores de sintaxis
$ git diff --check                                          sin salida
$ grep -c $'\r' <cada archivo tocado>                       0 (LF)

$ php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist <archivo>
  Module.php          36 errores, 57 advertencias  (antes 36 y 57: sin cambio)
  PrivacyStore.php, AutonomyStore.php, PlaybookStore.php, 015_autonomy_examples.php: limpios
```

Un primer barrido completo dio 25 fallos con «requiere MySQL desechable autorizado». Fue una caída momentánea de `docker` mientras corrían otros trabajos en paralelo; repetido, pasó 94 de 94. `ADM03` no es una suite PHP (es Playwright): `chat-test.sh ADM03` responde «Suite not found».

## Pruebas sin ejecutar

- **Playwright de ADM03 y ADM18.** No se ejecutó: no toqué JS, CSS, vistas ni descriptores, y esas pruebas simulan el servidor.
- **WordPress y WooCommerce reales.** `get_terms('product_cat')`, `get_userdata()`, los exportadores de privacidad y el menú se probaron con dobles. Falta una pasada manual en un sitio con WooCommerce: crear una categoría, guardar una guía con ella y confirmar que un ID inexistente se rechaza.
- **Concurrencia real entre dos procesos.** La carrera de `expected_from` usa dos conexiones MySQL reales, pero secuenciales dentro de un proceso PHP. Los bloqueos de fila de `AutonomyPolicy` ya los cubren ADM02 e IA15.
- **Un perfil con más de 50 elementos base** (mensajes y rutina) no se probó con páginas de mensajes llenas; sí con una base de un elemento y una cola de 62.

## Riesgo

- **Medio, privacidad.** Exportar y borrar ahora llegan a `skin_profile` y `shadow_runs`. Si la migración 014 o 016 no está instalada, la solicitud de privacidad falla (a propósito: no se omite en silencio). Hay que ejecutar `Module::install()` antes de exponer el módulo.
- **Bajo.** `publish()` y `unpublish()` usan `run_or_join()`. Dentro de una transacción ajena el bloqueo del borrador sigue tomándose antes de revisar y de escribir.
- **Bajo.** `process_turn()` usa ahora la política compartida, construida con los mismos valores por defecto de antes (20, 80, 5, 30, 5), sin aviso.
- **Bajo.** `periodic()` reclama una clave diaria en la tabla de avisos: un fallo la libera y reintenta en el siguiente barrido de un minuto.

## Reversión

Revertir `Module.php`, `PrivacyStore.php`, `AutonomyStore.php`, `PlaybookStore.php` y `OPS03.php`, y borrar `ADM19.php`. Las rutas vuelven a ser inertes y la privacidad deja de incluir perfil y sombra. La migración `015` es aditiva: si se retira el archivo, la tabla queda sin uso y no se borra nada. Los datos del módulo no se tocan al apagarlo.

## Dependencias y pendientes para el coordinador

1. **Nadie guarda ejemplos todavía.** Falta que `RecordSuggestionOutcome::record()` (o quien registre la aceptación en la bandeja) llame a `AutonomyStore::remember_example( $id, $texto_de_la_sugerencia, $ahora )` después de registrar `accepted`. `RecordSuggestionOutcome` no es mío y ningún código lo invoca aún (pendiente desde IA15). Hasta entonces la pantalla no tiene ejemplos y, por diseño, no deja confirmar una subida.
2. **Falta una clase `PlaybookController` en `src/Http/`.** No está entre mis archivos, así que las seis rutas se conectan con cierres en `Module::bind_playbook()` (unas 190 líneas). Conviene extraerlas a una clase propia en una ficha que la liste.
3. **`Errors.php` no tiene un código 422 propio.** El contrato de `Playbook_publish` pide 422 cuando la guía no pasa la revisión. Usé `offer_unavailable`, el único 422 existente: el estado es el correcto y la pantalla solo mira el estado, pero el código `bsc_chat_offer_unavailable` y su mensaje no corresponden. Ajuste mínimo: añadir `unprocessable` (422) a `Errors::MESSAGES` y cambiar una línea en `bind_playbook()`.
4. **El modo sombra sigue apagado.** Solo conecté su privacidad y su retención. Siguen pendientes (IA19): el gancho tras el envío de la asesora, el cierre `enabled` con su interruptor general y `ShadowRun` en `Module`. No encenderlo hasta entonces.
5. **`Retention::erase()`** cuenta identidades: `items_removed` es falso si solo se borró un perfil o sombra sin identidades verificadas.
6. **`openapi.yaml`.** No lo toqué. Las 17 rutas están en los contratos `IA13.yaml`, `ADM02.yaml` y `ADM18.yaml`; si el contrato base debe listarlas, es una ficha aparte.
7. **Fuera de alcance, de ADM03.** «Pregúntale» sobre borradores y la puerta de IA21 siguen sin resolverse.
8. **Vista previa de guías.** `Playbook_preview` no pasa `$discarded` (las preguntas libres de una guía anterior a 0.5.0), así que no emite ese aviso. Lo emitiría si la ruta leyera el borrador guardado.

## Integración del coordinador

**Revisión especializada, ronda 1: APTO.**

**Condiciones antes de conectar `remember_example()`.**
- `HistoryContext` debe redactar estas variantes:
  - nombres en minúscula;
  - correos con espacios;
  - correos escritos como `AT`/`DOT`;
  - usuarios `@`.
- Los casos están en `scratchpad/redact.php`. El ticket correspondiente debe incluir esos casos y `HistoryContext.php`.

**Deuda**
- `items_removed` falso cuando se borra solo un perfil o una sombra (`Retention::erase`).
- `SHADOW_LIMIT=1000` trunca la exportación sin avisar.
- Las páginas de exportación recalculan los extras.
- Carrera ABA en la versión de autonomía (`AutonomyController`, ADM02), con una ventana de microsegundos.
- Falta extraer `PlaybookController` de `Module::bind_playbook()`.
- `Errors` necesita `unprocessable`.
- Pendientes que no conecta este ticket:
  - la llamada a `remember_example()` desde `RecordSuggestionOutcome`;
  - el gancho del modo sombra.
- Las pruebas Playwright de ADM03 y ADM18 simulan el servidor y no ejercitan las rutas conectadas.
