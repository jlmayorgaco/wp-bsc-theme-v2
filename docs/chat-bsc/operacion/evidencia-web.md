# Evidencia del canal web

El checklist usa fechas de dos hechos del canal real. La entrada se registra después de que el endpoint valide la sesión y confirme la escritura del evento. La salida se registra cuando `WebChannel::send` confirma la publicación en la bandeja de la sesión. La publicación no demuestra que el navegador haya leído la respuesta.

`WebEvidence` guarda únicamente las fechas UTC en una opción de WordPress. La función de habilitación debe exigir el modo supervisado y el canal web operativo. En simulación la lectura y escritura quedan deshabilitadas. Los avisos de pausa y los intentos fallidos no acreditan una salida.

El módulo inyecta el servicio en `WebChannel` y `WebChatController` y usa sus fechas en `ChannelChecklist`. Los registros están separados por URL del sitio y caducan al cabo de 24 horas. La verificación de cobertura de pausa se suministra desde el módulo. El almacenamiento usa un bloqueo para combinar fechas concurrentes. Un fallo al guardar evidencia deja el paso pendiente y no interrumpe la atención.

`php plugins/bsc-chat/tests/run.php IA94` comprueba con dobles los modos, la aceptación, la ausencia de identificadores y el rechazo de fechas futuras. La evidencia de un sitio concreto requiere una entrada y una publicación reales en modo supervisado.
