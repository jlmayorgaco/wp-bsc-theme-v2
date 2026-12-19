# Cómo repartir el trabajo entre agentes

Un responsable coordina el tablero y la integración en `MVP2`. Cada ejecutor recibe una ficha, trabaja en su ámbito y entrega un diff verificable. Un segundo responsable revisa. Usar un modelo económico para tareas acotadas. Reservar revisión especializada para dinero, concurrencia, identidad, privacidad, infraestructura e integraciones. No hace falta que un agente costoso reescriba todo.

## Preparación y aislamiento

1. Respetar el `AGENTS.md` del tema. Las únicas ramas autorizadas son `MVP2` para el trabajo habitual, `MVP1` histórica y `main` para producción. Conservar cambios ajenos, revisar `git status --short --branch` y anotar el SHA base. No mezclar otros trabajos, publicar ni fusionar.
2. El plan generado inicialmente está en el directorio de trabajo. Un worktree solo recibe archivos ya incluidos en el commit elegido. Antes de repartir, el coordinador debe disponer de una base integrada que contenga plan, referencia y dependencias, o facilitar esos materiales de solo lectura con el ZIP. El ZIP incluye documentos y referencia, no una copia completa del tema. Si hay cambios locales imprescindibles aún sin integrar, no iniciar un ejecutor sobre una base incompleta.
3. Aislar trabajos paralelos mediante `git worktree add --detach ../bsc-chat-F02 <SHA-integrado>` con una carpeta nueva por ID. Nunca usar `-b` ni crear ramas adicionales. Un worktree del tema no incluye una instancia independiente de WordPress o MySQL. Para integración usar sitio de pruebas por trabajador o serializar las pruebas sobre una copia desechable. Separar también colas, outputs y puertos. Nunca usar la base compartida para pruebas destructivas.
4. El coordinador revisa el patch y lo aplica solo sobre una base compatible. Un diff de archivos rastreados puede omitir los nuevos. Comprobar `git status --short`, archivos nuevos y `git diff --check`. Incluir nuevos archivos en la entrega explícitamente. Una aprobación del tablero no ejecuta comandos Git.

## Operación del tablero

Desde la raíz, usar Node de desarrollo. `check` valida los archivos y simula todas las olas en memoria. `plan` imprime el orden completo. `next` propone una tanda sin solapamientos y `json` devuelve esa misma tanda para herramientas. `show ID` imprime una ficha y `status` explica dependencias o reservas. El tablero no inicia agentes.

```powershell
node docs/chat-bsc/plan/tablero.cjs claim F02 luna-01
node docs/chat-bsc/plan/tablero.cjs show F02
node docs/chat-bsc/plan/tablero.cjs review F02 luna-01 informe-F02
node docs/chat-bsc/plan/tablero.cjs done F02 revisor-01 sha-integrado
node docs/chat-bsc/plan/tablero.cjs next
```

Los últimos dos argumentos de review y done son alias del responsable y referencia breve. Sustituir las referencias de ejemplo por un identificador real de evidencia y el SHA integrado. El programa comprueba la secuencia y que los alias difieran. La comprobación de identidad, evidencia, pruebas y SHA corresponde al coordinador. Nunca usar una clave ni texto de cliente como referencia. Si falla la revisión, el propietario libera con `release F02 luna-01` y vuelve a reservar antes de corregir. Liberar conserva archivos locales. Prohibido marcar done antes de integrar las dependencias en la base que verá el siguiente agente.

El estado vive en `bsc-chat-local/board.json` dentro del directorio Git común. El comando de escritura usa reserva exclusiva y reemplazo atómico. Los worktrees del mismo clon lo comparten. En varios clones, designar un solo coordinador con un único tablero para todas las reservas. En caso de cierre abrupto comprobar PID y alcance del bloqueo antes de recuperar el archivo de estado. No eliminar reservas vivas ni duplicarlas. Tras una reversión, congelar reparto y contrastar el registro con los commits antes de reabrir dependientes.

Las pruebas externas se excluyen de la lista normal. Solo el coordinador que ya cuenta con los accesos y autorización necesarios usa `next --external` y `claim IA10 revisor-ia --external`. La opción hace visible la ficha. No concede permisos, no llama a proveedores y no usa créditos.

## Prompt de ejecución para Sonnet, Luna u otro agente

> Trabaja únicamente en el ticket {ID}, ya reservado por {ALIAS}, sobre {SHA_BASE}. Lee las instrucciones de ramas del tema, ejecuta node docs/chat-bsc/plan/tablero.cjs show {ID} y abre solo las secciones y contratos necesarios. Comprueba que existan los resultados de las dependencias. Enumera los archivos propios. Escribe primero un caso normal y uno adverso que fallen por la conducta faltante. Implementa el cambio mínimo con tipos y pruebas. No cambies archivos ajenos, contratos públicos, ramas, secretos ni configuración de producción. Si una dependencia falta o el contrato contradice el código, indica función, archivo, impacto y ajuste mínimo al coordinador. No simules como real una prueba omitida. Entrega resumen, lista de archivos nuevos y modificados, pruebas con salida, límites, riesgo y reversión. No marques tu propia tarea como aprobada.

## Prompt de revisión

> Revisa {ID} frente a sus criterios y al diff desde {SHA_BASE}. Verifica la lista de archivos y los cambios previos. Reproduce al menos un caso adverso y el principal. Comprueba permisos, estado, duplicados, privacidad, errores y efecto sobre el checkout cuando apliquen. En UI revisa teclado, móvil y capturas. En IA revisa qué campos salen y cómo se valida la respuesta. Devuelve APTO, CORREGIR o BLOQUEADO con hallazgo, archivo y evidencia. Solo tras una integración verificada registra el SHA.

**Entrega pequeña.** Si una ficha requiere dividirse, el coordinador crea subtareas con alcance disjunto, deja la tarjeta madre sin cerrar y revisa las interfaces antes de mezclar cambios. Las integraciones OPS03, OPS04 y OPS05 modifican deliberadamente los mismos puntos de montaje en secuencia. Los demás agentes no agregan sus propias rutas ni scripts en esos archivos.

## Ejecución con Claude Code y agentes Sonnet

Esta sección aplica desde la ampliación del [roadmap](ROADMAP.md) y tiene precedencia sobre lo anterior cuando difieran. El tablero ahora reparte por hito.

### Papeles

| Papel | Quién | Qué hace |
|---|---|---|
| Coordinador | La sesión principal de Claude Code | Consulta el tablero, reserva, lanza agentes, corre las comprobaciones, integra y registra. Es el único que escribe en el tablero y en Git |
| Ejecutor | Un agente Sonnet por ticket | Implementa una ficha dentro de sus archivos propios y entrega un informe |
| Revisor | Otro agente, con contexto nuevo | Contrasta el diff con los criterios. Sonnet para `revisión estándar`. Para `revisión especializada` (dinero, concurrencia, identidad, privacidad, envíos a clientas) revisa el modelo más capaz disponible o el coordinador |

Los tickets marcados como prueba externa no se asignan a un agente sin autorización expresa del usuario.

### Antes de la primera tanda

1. La base tiene que estar en un commit de `MVP2`. Un agente que parte de archivos sin integrar trabaja sobre una base que nadie puede reproducir.
2. `bash tools/chat-test.sh` en verde. El script localiza el PHP 8.2 de Local, carga mbstring, mysqli y sodium, levanta un MySQL desechable en Docker y define las variables `BSC_CHAT_TEST_DB_*`. Con IDs ejecuta solo esas suites y con `--php` ejecuta PHP con la misma configuración (`bash tools/chat-test.sh --php -l archivo.php`). Donde una ficha diga `php plugins/bsc-chat/tests/run.php ID`, usar `bash tools/chat-test.sh ID`.
3. `node docs/chat-bsc/plan/tablero.cjs check` correcto.

### Ciclo de una tanda

```powershell
node docs/chat-bsc/plan/tablero.cjs hitos     # avance por hito
node docs/chat-bsc/plan/tablero.cjs next      # tanda libre, sin archivos compartidos, ordenada por hito
```

1. **Elegir.** Tomar de `next` solo tickets del hito abierto más bajo. Adelantar uno de un hito posterior únicamente si el hito actual no tiene nada libre. Máximo tres ejecutores a la vez.
2. **Reservar.** `claim ID sonnet-ID` por cada ticket elegido.
3. **Lanzar.** Un agente Sonnet por ticket con el prompt de ejecución de abajo. Los tickets de una misma tanda no comparten archivos, así que pueden trabajar sobre el mismo árbol. Si un ticket necesita aislamiento, usar `git worktree add --detach` sobre el commit base. No usar un aislamiento que cree ramas: `AGENTS.md` solo autoriza `main`, `MVP1` y `MVP2`.
4. **Recibir.** El ejecutor deja su informe en `docs/chat-bsc/evidencia/ID.md`. El coordinador verifica que el diff toca solo los archivos propios de la ficha y registra `review ID sonnet-ID evidencia/ID.md`.
5. **Revisar.** Lanzar el revisor con el prompt de revisión. Si devuelve CORREGIR, reenviar los hallazgos al mismo ejecutor. Tras dos rondas sin aprobar, detenerse y consultar al usuario. Si devuelve BLOQUEADO, `release` y registrar el motivo.
6. **Integrar.** Con APTO, el coordinador corre la verificación de la ficha, `php -l`, PHPCS y PHPStan en el alcance tocado, y `git diff --check`. Si la ficha agregó textos, regenera `generated/copy.php` con `node tools/build-bsc-chat-copy.cjs`. Un commit por ticket en `MVP2` con el mensaje `chat(ID): título`, solo si el usuario autorizó los commits de la sesión.
7. **Cerrar.** `done ID revisor-ID <sha>` y `node docs/chat-bsc/plan/tablero.cjs export > docs/chat-bsc/plan/estado.json` para que el avance viaje con el repositorio.

Al terminar cada hito, el coordinador demuestra el criterio «Listo cuando» del roadmap antes de abrir el siguiente.

### Archivos que el ejecutor no toca

- `generated/copy.php`, `docs/chat-bsc/openapi.yaml`, `backlog.json`, `estado.json` y el tablero.
- `src/Http/Routes.php`, `src/Admin/Menu.php` y `src/Admin/Assets.php`, salvo que la ficha los liste. Desde F09, rutas y pantallas se declaran con un descriptor propio.
- Cualquier archivo fuera de la lista de la ficha. Si hace falta, se detiene y lo informa.

### Prompt de ejecución

> Eres el ejecutor del ticket {ID} del módulo BSC Chat, en el tema de WordPress de este repositorio. Trabaja únicamente en ese ticket.
>
> 1. Lee `AGENTS.md` en la raíz del tema y ejecuta `node docs/chat-bsc/plan/tablero.cjs show {ID}`. La ficha manda: resultado, límites, archivos propios, criterios y verificación.
> 2. Lee `docs/chat-bsc/plan/CALIDAD.md` y solo las secciones de los documentos enlazados que la ficha necesite. Si el ticket tiene interfaz, lee también `docs/chat-bsc/plan/PANEL.md` e `INTERFAZ.md`.
> 3. Comprueba que existe en el árbol lo que entregan las dependencias de la ficha. Lee el código vecino y sigue sus convenciones: capas Domain, Application, Ports, Infrastructure y Http, tipos estrictos, PHP 8.2, comentarios en español.
> 4. Escribe primero la prueba de la ficha con un caso normal y uno adverso que fallen por la conducta que falta. Después implementa el cambio mínimo que los hace pasar.
> 5. Modifica solo los archivos propios. No toques `generated/copy.php`, `openapi.yaml`, `backlog.json` ni el tablero. No edites `Routes.php`, `Menu.php` ni `Assets.php` salvo que la ficha los liste.
> 6. No ejecutes comandos de Git que cambien estado: nada de commit, rama, stash, checkout ni reset. No uses red, credenciales ni configuración de producción. Las pruebas usan transporte simulado y la base desechable.
> 7. Ejecuta la verificación de la ficha y `php -l` sobre cada PHP que tocaste. Si una prueba no se puede ejecutar en este entorno, dilo con el motivo exacto. No la des por aprobada.
> 8. Si una dependencia falta o el contrato contradice el código, detente e informa archivo, función, impacto y ajuste mínimo. No lo resuelvas editando archivos ajenos.
> 9. Escribe `docs/chat-bsc/evidencia/{ID}.md` con: resumen, archivos nuevos y modificados, comandos con su salida, cada criterio de aceptación con cómo quedó demostrado, lo que no se pudo probar, riesgos y reversión. No marques tu propia tarea como aprobada.
>
> Tu respuesta final es ese informe resumido en pocas líneas, con la lista de archivos y el resultado de las pruebas.

### Prompt de revisión

> Eres el revisor del ticket {ID} del módulo BSC Chat. No lo implementaste. Ejecuta `node docs/chat-bsc/plan/tablero.cjs show {ID}`, lee `docs/chat-bsc/evidencia/{ID}.md` y revisa con `git diff` y `git status --short` los archivos que la ficha lista como propios.
>
> Comprueba: que el diff toca solo archivos propios; que cada criterio de aceptación está demostrado por una prueba que tú mismo vuelves a ejecutar; al menos un caso adverso adicional que no esté en las pruebas; permisos, duplicados, estado concurrente, privacidad y manejo de errores cuando apliquen; que ningún precio, permiso o decisión de contacto depende del modelo; en interfaz, teclado, móvil y los estados obligatorios de PANEL.
>
> No corrijas el código. Devuelve APTO, CORREGIR o BLOQUEADO, y por cada hallazgo: archivo, línea, qué falla y cómo reproducirlo.
