# Consentimiento y campañas

## Evidencia comercial

`CommercialContactFacts` consulta el historial del servidor por identidad, canal y cuenta del proveedor. Exige una cuenta de tienda verificada, correo coincidente, clave de persona del tema y una única fila candidata del equipo configurado. El permiso requerido es `marketing` y debe ser la última decisión con evidencia. Una baja posterior invalida el permiso. La identidad ambigua, el canal desconocido o la cuenta sin configurar bloquean el contacto.

`CommercialCommerce` consulta WooCommerce mediante su API CRUD para pedidos de la cuenta y pedidos con el correo de facturación. Comprueba el pago posterior al instante de origen y las marcas de incidencia de los pedidos. Una identidad de pedido contradictoria, una consulta incompleta o una fecha de pago ausente bloquean la reserva. El límite de 500 pedidos por consulta exige revisión si se supera.

El motor `ReserveContact` comprueba los hechos antes y después de tomar la reserva. Si llega una baja, una compra o una incidencia durante ese intervalo, libera la reserva. El llamador debe volver a comprobar el destinatario exacto y cerrar la reserva según el resultado. El sujeto de reserva no contiene el identificador del destinatario del proveedor. No habilitar transporte hasta vincularlo de forma verificable con la identidad autorizada.

`FollowupRecipient` reconstruye la identidad cifrada del hilo y comprueba las huellas de cuenta y destinatario, el equipo y el interruptor vigente. `FollowupStore` bloquea la evidencia si no dispone de ese resolutor. `CommercialDeliveryGuard` comprueba de nuevo la identidad efectiva y el último consentimiento comercial con prueba antes de reservar una salida. El módulo ya lo exige al autorizar una entrega comercial. Una prueba de consentimiento que no se pueda descifrar para esa identidad y versión bloquea la salida. La política del canal sigue comprobando la ventana y la finalidad. Los trabajos de seguimiento carecen de un trabajador de transporte propio y requieren conectar la misma comprobación en su futura salida.

## Plantillas

`WabaTemplateGate` recibe un lector local de instantáneas por WABA. Solo admite coincidencias de WABA, nombre, idioma, categoría y estado aprobado con identificador de Meta. Los estados pendientes, pausados o deshabilitados bloquean la salida. El lector debe proceder de una fuente autenticada y vigente por WABA. La configuración de nombres por sí sola no acredita aprobación. No se realizan solicitudes a Meta desde este control.

## Pruebas locales

Ejecutar `php plugins/bsc-chat/tests/run.php OUT99` desde la raíz. La prueba utiliza dobles de almacenamiento y el motor real de reserva. Comprueba bajas, compras e incidencias durante la reserva, ausencia de identidad y cambios de estado y WABA de plantillas. No requiere red ni credenciales.

Ejecutar también `php plugins/bsc-chat/tests/run.php OUT98` para comprobar destinatarios incorrectos, cambios de cuenta, pausas y bajas con identidades cifradas y el control de entrega.

La prueba no sustituye una verificación de integración con WooCommerce, la base de datos y los eventos autenticados de Meta. Mantener deshabilitados los envíos reales hasta validar esas conexiones y el destinatario.

## Inventario de Graph

`GraphTemplateReader` consulta mediante GET la colección de plantillas de una WABA. El transporte `GraphTemplateHttp` limita el host y la ruta, usa la cabecera de autorización y deshabilita redirecciones. El permiso requerido es `whatsapp_business_management`. La versión de Graph y la WABA proceden de la configuración del servidor. La lectura debe ejecutarse mediante un comando CLI explícito.

El lector acepta una lista de nombres, idiomas, categorías y, opcionalmente, identificadores esperados de Meta. Devuelve una instantánea sin credenciales con una vigencia de cinco minutos. Las páginas se solicitan mediante el cursor de Graph sobre la misma ruta fija. Una respuesta incompleta, un error o un cursor repetido invalida toda la lectura. La sincronización invalida la copia previa antes de solicitar otra.

Solo el aviso de cupo admite autorización automática. Requiere el nombre `workshop_seat_available`, categoría `UTILITY`, idioma `es_CO`, identificador de Meta fijado, estado aprobado y un único componente BODY con el texto exacto de `SeatTemplate::BODY` y formato de parámetros POSITIONAL. Los parámetros son taller y horario, en ese orden. Sin identificador fijado puede consultarse el estado para revisión, con autorización desactivada. Las demás plantillas se muestran únicamente como inventario.

El comando `wp bsc-chat sync-templates` consulta el aviso de cupo con `BSC_CHAT_SEAT_TEMPLATE_ID` y conserva una copia temporal durante cinco minutos, ligada a la cuenta, conexión, identificador y texto. El comando solo funciona en modo supervisado. Si se usan estos avisos, el operador debe programar la sincronización con un intervalo menor a cinco minutos. No se programa desde el módulo. El envío comprueba otra vez solicitud, baja, incidencia, pausa, identidad y autorización del canal.

Ejecute `php plugins/bsc-chat/tests/run.php OUT97` para probar el lector con respuestas simuladas. La prueba cubre paginación, credenciales, estado, texto, idioma de parámetros, categoría, identificador, caducidad y errores.

Referencia del contrato de Meta en [plantillas de cuenta de WhatsApp](https://developers.facebook.com/docs/graph-api/reference/whats-app-business-account/message_templates/) y [campos de plantilla](https://developers.facebook.com/docs/graph-api/reference/whats-app-business-hsm/).
