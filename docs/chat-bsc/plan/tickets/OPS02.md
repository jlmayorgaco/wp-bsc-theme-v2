# OPS02 · Exportación, borrado y política de conservación

P1 · Operación · ola 6 · revisión estándar · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de OPS02 acredita su alcance original. Para continuar «Exportación, borrado y política de conservación» revisar [DAT01](DAT01.md) (Retirar vínculos, exportar y borrar por finalidad). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Borrado reanudable interrumpido dos veces no restaura etiquetas ni campañas. Verificar trazabilidad por ID opaco.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Implementar paginación de privacidad WordPress y bsc_chat_retention con verificación de identidad y permisos. Separar información operativa privada, solicitudes de titular y retención contable.

Conectar mediante inyección y registro explícito. Comprobar que apagar la función mantiene la tienda y permite conciliar. Documentar reversión sin borrar datos.

## Entradas

- [OUT01](OUT01.md) Permisos, retiro y supresión por finalidad
- [F05](F05.md) Cifrado, seudónimos y redacción
- [DB04](DB04.md) Historial y cambios incrementales
- [ARQUITECTURA](../../ARQUITECTURA.md), §5 y §9, arranque, integración y recuperación. [Contratos](../../API.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Admin/PrivacyExporter.php`
- `plugins/bsc-chat/src/Admin/PrivacyEraser.php`
- `plugins/bsc-chat/src/Application/Operations/Retention.php`
- `plugins/bsc-chat/tests/integration/OPS02.php`
- `plugins/bsc-chat/src/Ports/PrivacyStore.php`
- `plugins/bsc-chat/src/Infrastructure/Db/PrivacyStore.php`
- `plugins/bsc-chat/src/Infrastructure/Db/ChatStore.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Dos páginas exportadas sin duplicación, segunda purga inocua, identificación compactada según política y orden contable intacta.
- [ ] No exponer datos de otras identidades en el mismo correo sin prueba, conversaciones ajenas o secretos. Una baja pendiente sigue efectiva tras borrar perfil.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php OPS02` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [OPS03](OPS03.md).
