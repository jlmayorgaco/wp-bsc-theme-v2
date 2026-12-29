# Activación de Meta en Chat BSC

Guía para el titular de las cuentas, la administración de Meta y el operador de WordPress.
La configuración por sí sola **no habilita los envíos supervisados**. Véase la
sección de activación antes de intentar activar un canal. No introducir claves reales
en Local, el repositorio, capturas, tickets ni conversaciones.

## 1. Preparar las cuentas

### WhatsApp

1. El titular prepara el portfolio empresarial, la aplicación Meta y la cuenta
   de WhatsApp Business (WABA). En API Setup identifica el número habilitado,
   su **Phone Number ID** y el **WhatsApp Business Account ID**. El número
   telefónico visible no sirve como Phone Number ID.
2. Un administrador autorizado asigna la aplicación y los activos de WhatsApp
   al usuario del sistema correspondiente. Genera un token con
   `whatsapp_business_messaging` para enviar y los permisos de gestión
   necesarios para administrar WABA y suscripciones, como
   `whatsapp_business_management`. Comprueba los activos asignados, la vigencia
   y las restricciones del token en Meta. La disponibilidad de tokens sin
   caducidad depende de la configuración de Meta.
3. Obtiene el secreto de la aplicación que firma los webhooks y genera un token
   de verificación propio, aleatorio y distinto del token de acceso.
4. Configura el webhook del objeto WhatsApp Business Account, suscribe
   `messages` y comprueba que la aplicación esté suscrita a la WABA.
   El reto GET debe devolver literalmente el desafío de Meta. Confirma la
   suscripción desde el panel o el recurso oficial `/{WABA-ID}/subscribed_apps`
   mediante herramientas seguras del administrador.

### Instagram

1. El titular prepara una cuenta profesional Business o Creator y una app
   compatible con **Instagram Login**. Este módulo envía a
   `graph.instagram.com`. No se debe sustituir sin cambios por un token de
   Facebook Login ni por el ID de una página.
2. El propietario autoriza la cuenta y obtiene un Instagram User access token
   con `instagram_business_basic` y `instagram_business_manage_messages`.
   Para comentarios, revisar también `instagram_business_manage_comments`.
   Obtener el ID profesional `user_id` mediante el flujo oficial de `/me`;
   debe coincidir con `entry.id` de los webhooks. Los IGSID de personas son
   identidades distintas de ese ID y de las de WhatsApp.
3. Obtiene el secreto de la app de Instagram que firma los eventos y genera
   su propio token de verificación. Planifica renovación del token de acceso
   según su caducidad. Configura y habilita la suscripción por cuenta a los
   campos disponibles para el flujo elegido. Para los hechos que reconoce el
   módulo, revisar `messages`, `messaging_postbacks`, `messaging_reactions`,
   `messaging_seen`, `messaging_referrals` y `comments` en el panel de Meta.
   La disponibilidad depende de permisos y producto.
4. Para pruebas de desarrollo, asignar roles de app y aceptar las invitaciones
   de prueba que requiera Meta. Para cuentas o personas ajenas a los roles,
   comprobar los requisitos de modo Live, App Review, acceso avanzado y
   verificación empresarial aplicables. No asumir acceso público por haber
   generado un token. El titular debe revisar también las condiciones de
   mensajería y la política de privacidad.

## 2. Configurar el servidor

Los nombres siguientes son los que lee el código. Usar el gestor de secretos
del servidor o **Chat BSC → Ajustes → Proveedores** cuando el archivo sea
escribible. Los secretos se resuelven en orden de entorno del proceso, constante
PHP y archivo externo. El archivo `bsc-chat.env` queda fuera de la raíz web,
con ruta configurable mediante `BSC_CHAT_ENV_FILE`. Una fuente de mayor
prioridad puede ocultar un cambio hecho en la pantalla.

| Ajuste | Valor o finalidad |
| --- | --- |
| `BSC_CHAT_ENABLED` | `1` para habilitar el módulo, con WooCommerce disponible |
| `BSC_CHAT_SIMULATE` | `0` para modo supervisado real |
| `BSC_CHAT_SUPERVISE` | `1` para supervisión humana |
| `BSC_CHAT_META_ENABLED` | `1` permite configurar los adaptadores Meta |
| `BSC_CHAT_META_GRAPH_VERSION` | Versión Graph soportada, fijada explícitamente con forma `vNN.N` |
| `BSC_CHAT_WHATSAPP_ACCOUNT` | Phone Number ID |
| `BSC_CHAT_WHATSAPP_WABA` | WABA ID |
| `BSC_CHAT_META_TOKEN` | Token de acceso de WhatsApp |
| `BSC_CHAT_META_APP_SECRET` | Secreto de la app de WhatsApp |
| `BSC_CHAT_META_VERIFY_TOKEN` | Token elegido para verificar el webhook de WhatsApp |
| `BSC_CHAT_INSTAGRAM_ACCOUNT` | ID numérico de cuenta profesional de Instagram |
| `BSC_CHAT_META_IG_TOKEN` | Token de acceso de Instagram Login |
| `BSC_CHAT_META_IG_APP_SECRET` | Secreto de la app de Instagram |
| `BSC_CHAT_META_IG_VERIFY_TOKEN` | Token elegido para verificar el webhook de Instagram |
| `BSC_CHAT_ENCRYPTION_KEY` | Clave maestra estable del módulo, base64 de al menos 32 bytes |
| `BSC_CHAT_INSTAGRAM_HUMAN_AGENT_DAYS` | Opcional, entero de 1 a 7. Ausente o inválido mantiene la ampliación apagada |

Configurar únicamente las cuentas que se vayan a conectar. La tríada de
Instagram debe estar completa y es independiente de WhatsApp. No cambiar la
clave de cifrado de una instalación existente. Consultar
[gestión de secretos](operacion/secretos.md). Las banderas aceptan `1`/`true`
y `0`/`false`. Valores inválidos o conflicto entre entorno y constante
desactivan la bandera. Comprobar también el estado de la base y Action Scheduler.

## 3. URLs públicas

Sustituir `https://DOMINIO-PUBLICO` por el origen HTTPS real de WordPress.

| Canal | Callback |
| --- | --- |
| WhatsApp | `https://DOMINIO-PUBLICO/wp-json/bsc-chat/v1/webhooks/whatsapp` |
| Instagram | `https://DOMINIO-PUBLICO/wp-json/bsc-chat/v1/webhooks/instagram` |

Si WordPress usa enlaces permanentes simples, comprobar la URL REST equivalente
con `?rest_route=/bsc-chat/v1/webhooks/whatsapp` o
`?rest_route=/bsc-chat/v1/webhooks/instagram`. El servidor debe permitir GET
y POST públicos sobre HTTPS con certificado válido y conservar
`X-Hub-Signature-256` y los bytes originales. Evitar cachés, redirecciones y
desafíos interactivos del firewall sobre estas rutas. Una URL de LocalWP
privada no es accesible desde Meta.

El controlador verifica el reto con el token y los POST con HMAC del cuerpo.
Comprueba además cuenta y objeto, y WABA para WhatsApp. Cuando hay algún canal
completo se registran ambas rutas. La ruta de un canal sin configurar responde
403. Una configuración incompleta puede dejar las rutas sin registrar.

## 4. Restricciones operativas

- El envío libre está limitado por la política de ventana del módulo a 24 h
  desde un mensaje entrante válido. Meta puede aplicar condiciones distintas
  según el origen del contacto. Fuera de ventana, WhatsApp exige plantillas
  aprobadas para los usos admitidos. El registro de plantillas de producción
  aún está vacío en el módulo.
- `HUMAN_AGENT` requiere elegibilidad y permisos aplicables en Meta. El módulo
  solo contempla la ampliación de Instagram para respuestas de una persona
  autorizada en servicio, antes del límite configurado y sin fines promocionales.
- Los canales Meta arrancan en pausa de salida. Los fallos 429 se tratan como
  pendientes, los 4xx definitivos como fallo y los timeouts/5xx como inciertos.
  Conciliar antes de repetir un envío incierto. Un eco de Instagram confirma
  aceptación y no lectura.
- Limitar las pruebas a destinatarios autorizados y al entorno acordado. Revisar
  consentimiento, costes, límites y políticas de Meta antes de habilitar tráfico.

## 5. Activación supervisada

El estado inicial de Meta es pausa. El controlador registra un reto con token
válido y una entrada privada de texto con firma, cuenta y objeto válidos,
después de que la ingestión termine correctamente. La evidencia se guarda
en opciones sin datos personales ni claves, bajo una huella HMAC que incluye
sitio, canal, cuenta, destino, versión y credenciales. La simulación no genera
esa evidencia. Cambiar la configuración invalida la evidencia anterior.

La sonda exige reto observado y entrada reciente de menos de 24 horas.
El reto permanece válido para la misma configuración porque Meta no lo repite
diariamente. La fecha de la entrada proviene del evento, por lo que repetir un
evento antiguo no renueva la evidencia. Un reto solo nunca habilita salidas.
La sonda comprueba evidencia local y forma de configuración, sin consultar
la vigencia del token ni el estado actual de la suscripción en Meta. La salida
se corta si falta evidencia reciente, aunque el canal estuviera reanudado.
Esto también limita las respuestas humanas tras 24 horas hasta recibir una
nueva entrada. Revisar esta limitación antes de usar `HUMAN_AGENT`.

La pausa de salida queda ligada a la configuración de cada canal supervisado. Una configuración nueva empieza pausada y requiere su propia verificación y reanudación. La vista Ajustes → Canales registra el reto verificado, la entrada reciente y la aceptación nativa de una salida por Graph. La recepción no acredita el envío y la aceptación no demuestra que se leyó. `wp bsc-chat preflight` consulta estas evidencias sin hacer peticiones. Las plantillas de producción están restringidas al [aviso de cupo comprobado](operacion/consentimiento-campanas.md). El modo supervisado exige verificación en la cuenta real.

1. Con la salida pausada, completar configuración y verificar el reto.
   Enviar desde una cuenta de prueba autorizada un mensaje entrante. Confirmar
   su ingestión y el estado de la sonda antes de reanudar.
2. Revisar cola, errores y conciliación. Reanudar mediante el control autorizado
   cuando la sonda y la conciliación lo permitan. Validar el primer envío a un
   destinatario de prueba autorizado y comprobar su acuse disponible.
3. Para acreditar salida **antes** de reanudar, diseñar una autorización excepcional
   de un solo envío a un destinatario de prueba aprobado, con caducidad,
   auditoría y control de concurrencia. Esa excepción aún no existe. La pausa
   bloquea el envío normal. Registrar aceptación o acuse real y conciliar
   resultados inciertos. La evidencia de conexión no certifica salida.
   Si la operación exige acreditar salida antes de activar, mantener la pausa
   hasta disponer de ese mecanismo.

### Qué ocurre después de reanudar

La pausa del transporte y el permiso del asistente para contestar automáticamente
son controles separados. En **Asistente → Autonomía**, cada intención y canal
nuevos empiezan en sugerencias. Una asesora revisa y responde desde la bandeja.
En esta versión solo se puede promover saludo, stock, exploración y comparación
de presentaciones. Para subir un nivel se requiere confirmación de una persona
autorizada y, por intención y canal, al menos 20 resultados evaluados con un 80 %
de aceptación en la ventana de 30 días. La práctica de la tienda demo no genera
aprobaciones para la tienda real. Son controles internos de Chat BSC, independientes
de los permisos de Meta.

En la primera prueba registra por separado la recepción, la aparición de una
sugerencia o derivación, la respuesta humana y el acuse real. Si hay entrada y
el operador ve una sugerencia, comprueba la política de autonomía antes de
diagnosticar un fallo del webhook. La compra y la aceptación de pago simulado
no acreditan la creación o el pago de un pedido WooCommerce.

## 6. Volver a simulación

Pausar primero las salidas y revisar trabajos pendientes o inciertos.
En el entorno aislado establecer `BSC_CHAT_SIMULATE=1` y
`BSC_CHAT_META_ENABLED=0`. Mantener `BSC_CHAT_ENABLED=1` si se requiere
simulación del módulo y `BSC_CHAT_SUPERVISE=1`. Las cuentas simuladas del
módulo son ficticias. No copiar conversaciones ni tokens reales al entorno.
Revisar que no se registren callbacks reales ni se produzca tráfico saliente.
El cambio de modo no borra mensajes ni revierte envíos efectuados. Separar las
bases de prueba y producción para evitar mezclar sus identidades y colas.

## Fuentes

- [WhatsApp Cloud API, inicio](https://developers.facebook.com/documentation/business-messaging/whatsapp/get-started)
- [WhatsApp, mensajes](https://developers.facebook.com/documentation/business-messaging/whatsapp/reference/whatsapp-business-phone-number/message-api)
- [WhatsApp, eventos de webhook](https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/reference/messages)
- [Usuarios del sistema y tokens](https://developers.facebook.com/docs/business-management-apis/system-users/install-apps-and-generate-tokens/)
- [Instagram Login, inicio](https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-instagram-login/get-started)
- [Instagram, envío de mensajes](https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-instagram-login/messaging-api)
- [Instagram, configuración de webhooks](https://developers.facebook.com/documentation/instagram-platform/webhooks/setup)
- [Instagram, campos y permisos](https://developers.facebook.com/documentation/instagram-platform/webhooks/fields)
- [Aceptación CAN01](evidencia/aceptacion/CAN01.md) y [CAN02](evidencia/aceptacion/CAN02.md). Sus notas históricas sobre respaldo de credenciales de Instagram pueden diferir del código actual.
