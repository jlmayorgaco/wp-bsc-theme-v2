# BSC Conversaciones · Revisión de la primera ola

**Apta para abrir la ola 2 en local.** 18 de diciembre de 2026. Cinco tickets revisados por coordinación y 21 archivos propios verificados sobre `MVP2`. El módulo permanece apagado por defecto. La bandeja y los proveedores aún no se han habilitado.

Se asignó un agente `gpt-6-luna` por ticket. Hubo hasta tres ejecutores simultáneos además de coordinación. Los cinco usaron directorios Git separados con HEAD desacoplado. La integración se probó en una copia conjunta y luego en el tema local.

| Ticket | Resultado revisado | Caso adverso comprobado |
|---|---|---|
| [F01](../plan/tickets/F01.md) | Una carga efectiva por petición en `after_setup_theme`, prioridad 30. Supervisión predeterminada al habilitar y simulación aislada. | Sin Woo queda apagado. Una clave ausente inhabilita al proveedor. Una opción de seguridad inválida bloquea el arranque. Diagnóstico sin valores de claves. |
| [F02](../plan/tickets/F02.md) | Ejecutor CLI por ID en proceso independiente, reloj UTC y transporte sintético. | Día comercial de Bogotá, red rechazada con mensaje fijo, suite fallida o ambigua y acceso por HTTP. |
| [F03](../plan/tickets/F03.md) | Actor, trabajo y cambio inmutables. Contratos de reloj, auditoría y unidad de trabajo. Inspección estática de las capas. | ID vacío, ámbito incorrecto, reversión en memoria, importaciones agrupadas, dependencias de Woo, WordPress, infraestructura y casos de uso desde los puertos. |
| [F07](entorno.md) | Versiones locales, HPOS, checkout, permisos, tareas, zona horaria y empaquetado contrastados con el tema. | Se distinguieron la página guardada y la plantilla que puede elegir WordPress. Se identificaron diferencias entre la copia local y el commit base. |
| [F08](contrato-ui.md) | Diez pantallas relacionadas con 26 operaciones y 14 ejemplos sintéticos validados contra OpenAPI. | La nota interna queda fuera del historial general. Se comprobaron cambio de responsable, versiones, conflicto 409, seguimiento bloqueado e importes del carrito. |

## Resultado de las pruebas

| Comprobación | Resultado |
|---|---|
| PHP 8.2.27 y 8.2.29 | Los 17 archivos pasaron `php -l` en ambas versiones. En cada una se ejecutaron las tres suites de forma directa y luego por ID en ambos órdenes. Las 18 ejecuciones pasaron. |
| Ejecutor en copia desechable | Un control positivo y nueve rechazos por versión. Sin argumento, ID desconocido, intento de ruta fuera de la suite, salto de línea en ID, argumento extra, suite exclusiva de red, duplicado, fallo del hijo y petición HTTP simulada. |
| WordPress local | Registro repetido con el sistema real de hooks de WordPress sin Woo cargado. En el sitio con Woo activo, las peticiones anónimas a `/`, `/checkout/` con carrito vacío y `/wp-json/` respondieron 200 antes y después. Ninguna ruta de chat detectada. El ejecutor por HTTP respondió 403 tras la integración. |
| Estándares del repositorio | PHPCS sin incidencias en los diez archivos de ejecución. PHPStan pasó con la configuración del proyecto y también en nivel 6 para el código de ejecución. Sin nuevas excepciones. |
| Contratos | Documento OpenAPI 3.1 válido. Esquemas Draft 2020-12 con verificación de formatos, IDs vinculados, versiones, subtotales y vigencia del enlace. |
| Regresiones | 54 comprobaciones de la referencia, transporte simulado de DeepSeek, demostración de analítica y 63 comprobaciones de estados de pago correctas. |
| Integridad | `git diff --check` limpio para la ola. Tablero válido con 104 fichas, 18 olas y 39 operaciones. |

## Cómo reproducir desde la raíz del tema

Con PHP 8.2 y Node para las herramientas de desarrollo, ejecutar en PowerShell los siguientes comandos. Las pruebas de referencia usan transporte simulado.

```powershell
node docs/chat-bsc/plan/tablero.cjs check
foreach ($id in 'F01','F02','F03','F03','F02','F01') {
    php plugins/bsc-chat/tests/run.php $id
    if ($LASTEXITCODE) { throw $id }
}
php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist plugins/bsc-chat
php tools/php-vendor/bin/phpstan analyse -c phpstan.neon --level=6 plugins/bsc-chat/src plugins/bsc-chat/index.php plugins/bsc-chat/bootstrap.php
php tests/bsc-chat-reference/tests/run.php
php tests/bsc-chat-reference/tests/deepseek.php
php tests/bsc-chat-reference/analytics/demo.php
php tests/order-payment-status.php
```

El ZIP de coordinación incluye `revision/qa.py` para repetir el contraste de los 21 archivos, los ejemplos de interfaz y los casos aislados del ejecutor. Requiere el tema con el plan y WordPress local, Python con PyYAML, jsonschema con formatos y openapi-spec-validator, y las consolas PHP que se quieran comparar. Desde el tema de esta ola, ejecutar `python <ruta-a-qa.py> . <ruta-a-php.exe>`. La lista de archivos está cerrada para esta entrega y se debe verificar antes de agregar nuevos archivos al módulo.

## Base para el siguiente reparto

- Commit base del tema `f50d2459d4b0f8217242790f31ebd1ce3a331677`.
- SHA del árbol de Git con la base y los 21 archivos revisados `262c2945eddf20c6c11414eb20000145a26d0f67`. Se generó con un índice temporal, sin crear commits ni modificar el índice del usuario. El informe se guarda aparte para evitar una autorreferencia.
- Para un agente nuevo, partir del commit base en un worktree desacoplado. Facilitar el plan y la referencia de solo lectura como en la primera ola. Superponer únicamente los 21 archivos de `ola-1/` del ZIP antes de asignar tareas. Las carpetas `revision/` y `ola-1/` del paquete sirven para revisión y traslado. El ZIP no se instala en WordPress.
- El SHA identifica el contenido de la ola. Los archivos locales que aún no están en Git deben viajar con el reparto. Un árbol sin una referencia Git permanente puede ser eliminado por la recolección de objetos. Conservar el ZIP hasta integrar en la historia del repositorio.

## Límites y reversión

El equipo debe revisar el historial de fallos de Action Scheduler antes de activar envíos. DB01 requiere MySQL desechable para validar concurrencia y reanudación. F04 debe probar permisos por ámbito y F06 debe comprobar la distribución de prompts. La API de reportes, la guía de envío, la separación de notas y los estados aún ambiguos se detallan en [el contrato de interfaz](contrato-ui.md).

La reversión en memoria de F03 no garantiza atomicidad en MySQL. F08 comprueba datos de prueba y deja la interacción visual para la ola de interfaz. Quedan fuera de esta revisión la compra con productos, los pagos reales, las credenciales de Meta y las solicitudes facturables a DeepSeek. No se publicaron cambios ni se ejecutaron migraciones.

Para desactivar el módulo, retirar la activación de `BSC_CHAT_ENABLED` o fijarla en `0`. Para revertir los archivos, contrastar antes los cambios posteriores con el paquete y retirar solo los archivos propios de esta ola. Conservar los cambios ajenos y detener el reparto de tareas dependientes hasta reconciliar el tablero.
