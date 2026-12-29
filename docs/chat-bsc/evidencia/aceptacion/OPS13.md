# OPS13 · Evidencia local

Base de trabajo MVP2, PHP 8.2.29 y datos ficticios. Se utilizó una huella HMAC de configuración, con reloj, lectura, escritura y proveedor dobles.

## Resultados

- `php plugins/bsc-chat/tests/run.php OPS13` pasó. Verifica cuenta incorrecta, permiso ausente, suscripción sin verificar, plantilla rechazada, cola detenida, caducidad, cambio de entorno y rotación. La falta de permiso o autorización impide invocar el doble remoto.
- `php -l` pasó para ConnectionCheck, ChannelSetupController, descriptor y prueba OPS13.
- Playwright `bsc-chat-ops13.spec.js --project=desktop --workers=1 --retries=0` pasó en 1366 × 768 y 390 × 844. Se verificaron confirmación, cancelación, retirada de la acción y bloqueo de red externa. El bundle se generó en memoria para la prueba.

## Límites y reversión

El módulo integra las señales del servidor y la comprobación manual de DeepSeek. En WordPress local se consultaron tres canales. Sin confirmación la comprobación recibió 403. Tras confirmar recibió 200 con el inventario de modelos interceptado y una sola consulta al doble. Al recargar conservó la evidencia vinculada a una configuración efímera y se retiró ese registro. El inventario de modelos solo confirma la credencial de lectura. La identidad y los permisos para generar respuestas siguen sin verificar y el estado de activación continúa en falso. El diagnóstico no activa tráfico de clientes. Para Meta se usan las señales disponibles del canal supervisado. La consulta remota de permisos, suscripción y titularidad de Meta sigue pendiente, sin botón para esas cuentas.

Para revertir, retirar el montaje de conexión y los cambios de OPS13, conservar la configuración y los datos existentes, y reconstruir el bundle durante la integración.
