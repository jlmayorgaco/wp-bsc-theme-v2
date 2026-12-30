# Verificación manual de DeepSeek

Para probar como clienta usa [Practicar](../../../../docs/chat-bsc/PROBAR-LOCAL.md#prueba-como-clienta-con-deepseek). No hace falta repetir la consulta de aceptación.

`deepseek.php` queda fuera de CI y de la batería sin red. Solo admite WP-CLI en WordPress local con Chat BSC en simulación, una persona administradora autorizada, clave configurada y cupo. Solicita una clasificación real de hasta 96 tokens de salida. No utiliza el historial ni toma un texto por argumentos. Desactiva el correo durante la prueba y limita la petición a la URL del clasificador. Elimina la ejecución propia en la salida normal y ante error controlado.

Para una verificación expresamente autorizada, desde el shell de Local y la raíz del tema, define `BSC_CHAT_ALLOW_ONE_PAID_PRACTICE=yes` únicamente en el proceso que ejecute `wp --user=<administrador-local> eval-file plugins/bsc-chat/tests/live/deepseek.php`. Retira la variable de inmediato. La cuenta debe tener permiso de configuración, simulación y gestión de claves. Usa un entorno sin depuración de peticiones ni tareas externas. No incluyas la clave en argumentos, archivos del tema o informes.

Ante error de transporte, límite, respuesta incompleta o etiqueta incorrecta, detén la prueba. Consulta el consumo en el proveedor antes de repetirla. La reserva de la instalación permanece consumida por precaución. Para pruebas ordinarias ejecuta `php plugins/bsc-chat/tests/integration/PracticeAdvice.php` con el transporte falso.
