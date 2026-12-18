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
