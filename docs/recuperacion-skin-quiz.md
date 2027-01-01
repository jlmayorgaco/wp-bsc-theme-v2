# Recuperación de las imágenes de Skin Quiz

El [almacén de rutinas](../plugins/bsc-growth/classes/class-bsc-growth-skin-quiz-store.php) procesa hasta 50 filas por lote. El evento de WordPress `bsc_skin_quiz_migrate_images` reanuda el trabajo. Antes de intervenir, verifica la copia de seguridad y la fecha de caducidad de la rutina. Mantén los archivos fuera de la raíz pública y evita incluir imágenes, respuestas, rutas privadas o enlaces de acceso en tickets.

## Si deja de avanzar la migración

1. Consulta en privado `bsc_skin_quiz_migration_error`, `bsc_skin_quiz_migration_cursor` y la existencia de `bsc_skin_quiz_migration_pending_unlink`. El cursor identifica la última fila terminada. El estado pendiente indica que aún falta confirmar la retirada del original.
2. Si falla el directorio, comprueba la ruta de `BSC_SKIN_QUIZ_PRIVATE_DIR`, espacio libre y permisos del usuario de PHP. En Linux comprueba el directorio privado con modo 0700 y las copias migradas con 0600. Las nuevas subidas usan 0640. El directorio de carga anterior debe seguir bloqueado para el acceso público.
3. Si falta el original de una rutina vigente, verifica el identificador y recupera exclusivamente su archivo desde un respaldo autorizado en la ubicación protegida esperada. Si la rutina caducó o se solicitó el borrado, respeta esa decisión y utiliza el flujo de eliminación de la rutina. Si no hay respaldo ni autorización para eliminar, deja el registro detenido y remítelo al responsable de la tienda.
4. Deja que se ejecute la tarea programada. Verifica que se actualiza el cursor, que la ruta apunta a la copia privada íntegra y que desaparecen el archivo anterior y la marca pendiente. Una nueva ejecución no debe generar otra copia. Al finalizar, `bsc_skin_quiz_private_migration_2_done` vale 1 y se limpia el error. No adelantes el cursor a mano.
5. Comprueba la tarea diaria `bsc_skin_quiz_cleanup`. El plazo de las nuevas rutinas se limita a entre 1 y 90 días. Una rutina vencida pierde su registro y foto. Una ruta fuera de las carpetas permitidas requiere revisión y no se debe borrar automáticamente.

## Cómo repetir el ensayo

En la base desechable de [checkout](../tests/ci/checkout.sh), [la prueba de migración](../tests/skin-quiz-image-migration.php) genera imágenes sintéticas. Simula una interrupción tras copiar, un fallo al eliminar el original, una solicitud de borrado durante la migración y la restauración de una foto ausente. También verifica caducidad, rutas externas, repetición y disponibilidad de JPEG, PNG y WebP en GD.

En Windows se comprueban los archivos y la separación de rutas. El trabajo de Linux en GitHub comprueba además los modos POSIX. La prueba no lee imágenes de clientes, no implica una subida HTTP real y no certifica los permisos del servidor de producción.
