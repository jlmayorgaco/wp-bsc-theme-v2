# Chat web de BSC en WordPress

## Qué funciona en esta instalación

El módulo vive en `plugins/bsc-chat` dentro del tema. El navegador usa la API REST del sitio, PHP procesa los mensajes y MySQL conserva conversaciones, estados y trabajos. WooCommerce aporta Action Scheduler. Firebase, Redis y un servidor de Node.js son innecesarios para este despliegue. Node.js se usa al compilar o probar la interfaz.

En la [bandeja local](https://bsc.local/wp-admin/admin.php?page=bsc-chat#/conversaciones), entra por **Datos demo → Abrir tienda demo → Practicar**. Cambia entre WhatsApp, Instagram y Chat web. El selector cambia la fuente de datos visible. El modo del servidor se consulta por separado con `wp bsc-chat status`. Sigue el [recorrido de práctica](../PROBAR-LOCAL.md) con datos ficticios.

El 21 de diciembre de 2026 se hizo copia de la base local antes de aplicar los descriptores 026 y 027. Se incorporaron las tablas de contacto web, traspaso, asistencia al taller y entrega del kit. Se comprobaron 56 tablas, nueve rutas web, la carga del widget y la ausencia de migraciones pendientes. La caché de disponibilidad ahora depende también de los nombres de los descriptores. Si se cambia un descriptor existente sin cambiar su nombre, ejecutar el diagnóstico en vivo.

## Cola sin visitas

La tarea de Windows **BSC Chat - LocalWP bsc** se ejecuta cada minuto con la sesión del usuario iniciada. Si Local está apagado, la tarea sale al comprobar el puerto de MySQL. Evita ejecuciones simultáneas y limita cada ejecución a tres minutos. Las rutas y el puerto son específicos de este equipo. Una mudanza de Local o un cambio de versión de PHP requiere actualizar la acción.

El [lanzador](../../../tools/bsc-chat-local-cron.ps1) ejecuta WP-CLI con una [guarda local](../../../tools/bsc-chat-local-guard.php). Comprueba entorno local, dominio y simulación, bloquea correo y peticiones HTTP de WordPress en ese proceso y selecciona únicamente los trabajos del grupo de chat. El complemento de desarrollo `wp-content/mu-plugins/bsc-chat-local.php`, fuera del repositorio, acelera la respuesta durante las peticiones con trabajos disponibles. Se guardó una copia anterior en el directorio privado de copias locales.

```powershell
Get-ScheduledTaskInfo -TaskName 'BSC Chat - LocalWP bsc'
Disable-ScheduledTask -TaskName 'BSC Chat - LocalWP bsc'
Enable-ScheduledTask -TaskName 'BSC Chat - LocalWP bsc'
```

Usa el primer comando para consultar el resultado. El segundo pausa la tarea y el tercero la reactiva. Con el sitio encendido, confirma también que van apareciendo barridos completados. Un código de salida 0 puede significar que Local estaba apagado.

### Servidor Linux

Programar en el hosting bajo el usuario del sitio, con rutas y permisos comprobados. Este ejemplo usa `flock` y un directorio de bloqueo privado y escribible, fuera de la raíz pública. Mantener el planificador habitual de WordPress y WooCommerce para las demás tareas. La ejecución por minuto es un respaldo para períodos sin tráfico. No garantiza una respuesta en segundos.

```cron
* * * * * cd /ruta/al/sitio && /usr/bin/flock -n /ruta/privada/bsc-chat.lock /usr/local/bin/wp action-scheduler run --group=bsc-chat --hooks=bsc_chat_job,bsc_chat_watchdog --batch-size=25 --batches=3 --quiet
```

Comprobar con el [manual de WP-CLI de Action Scheduler](https://actionscheduler.org/wp-cli/) que la versión instalada admite las opciones. Mantener los límites de concurrencia y revisar cuánto tarda la cola antes de aumentar los lotes.

## Diagnóstico y recuperación

```sh
wp bsc-chat status --check
wp bsc-chat status --check --format=json
wp action-scheduler action list --group=bsc-chat --fields=id,hook,status,scheduled_date --orderby=action_id --order=DESC
```

El diagnóstico en vivo devuelve un código distinto de cero si se detecta un bloqueo. Conectarlo al monitor del hosting y revisar **Herramientas → Salud del sitio**. Los avisos por correo o mensajería requieren un destino configurado en ese monitor.

| Señal | Qué hacer |
| --- | --- |
| Tabla ausente o versión pendiente | Guardar copia, verificar entorno y prefijo, aplicar la [instalación o migración](instalacion.md) y repetir el diagnóstico. Nunca ejecutar DDL en una petición del widget. |
| Clave ausente o incorrecta | Recuperar la original antes de volver a atender conversaciones cifradas. |
| Espera de 60 segundos | Revisar la última ejecución y su duración. Comprobar el tiempo del proveedor y los procesos PHP libres. |
| Espera de 5 minutos, barrido atrasado o reserva vencida | Revisar errores de la cola y el planificador. Ejecutar un lote del grupo con WP-CLI y comprobar si la espera baja. |
| Entrega incierta | Comparar el identificador del proveedor y los acuses antes de decidir un reenvío. El tiempo de espera agotado no demuestra que el envío haya fallado. |
| Trabajo fallido | Revisar `wp bsc-chat incidents`. Los trabajos agotados mantienen la alerta aunque no exista un hilo o la cola esté vacía. |
| Presupuesto bloqueado | Verificar ambos topes. El diagnóstico distingue `inactive`, `blocked` y `configured`. Este último solo valida topes, nunca credenciales ni saldo. |

### Revisión de un fallo definitivo

El comando de lectura muestra hasta 50 incidencias, las más antiguas primero. Incluye el canal cuando se puede identificar, la edad desde la creación en segundos, el tipo, los intentos y el motivo técnico. No imprime conversaciones ni teléfonos. Verificar primero si la clienta sigue esperando, si el proveedor aceptó algo o si una persona ya resolvió la gestión.

Para reconocer un fallo definitivo ya atendido, copiar el identificador y la versión de la fila. Sustituir también el entorno y el prefijo por los del sitio revisado.

```sh
wp bsc-chat incidents
wp bsc-chat incidents --ack=ID --version=VERSION --env=ENTORNO --prefix=PREFIJO --yes
wp bsc-chat status --check
```

La operación es individual y deja rastro en auditoría. Solo mueve de `failed` a `reviewed`, conserva los intentos y no vuelve a enviar nada. Rechaza entregas inciertas, versiones antiguas y reconocimientos repetidos. Una alerta activa requiere investigar las demás incidencias.

### Asistente y solicitudes web

En **Asistente → Personalidad → Canales** seleccionar los canales que atenderá el asistente, incluido el chat web. Guardar el borrador y revisar sus comprobaciones locales. La publicación repite las pruebas y respeta el nivel de autonomía del canal. Para volver a una versión anterior, recuperar su texto en **Versiones**, guardar un borrador nuevo, comprobarlo y publicar. Verificar en conversación nueva antes de ampliar el uso.

La oferta para dejar un teléfono depende del horario publicado. Fuera de horario, el widget permite solicitar una llamada o una respuesta por WhatsApp con autorización expresa. La solicitud aparece en la bandeja. Solo la responsable que toma el chat y puede responder accede al número no verificado. El control consulta la autorización al abrirse y oculta el dato al cabo de 30 segundos. Confirmar identidad antes de hablar de pedidos. La retirada borra el contacto y los códigos de continuidad de esa sesión. La autorización es para la consulta concreta, sin suscripción a campañas.

La instalación admite un único equipo operativo y la pertenencia es explícita: tener permisos del chat no basta. Sin asignación, la persona no ve conversaciones ni recibe chats o avisos, aunque administre el sitio.

Al actualizar una instalación existente, ejecutar `wp bsc-chat install --yes` (en producción, con `--env` y `--prefix`) o usar el botón del aviso de administración. Ese paso asigna una sola vez al equipo 1 a quien ya tiene permiso de lectura. Mientras falte, el administrador muestra el aviso, la salud del sitio queda en estado crítico y no se borran dispositivos de aviso por falta de equipo. Si nadie tiene todavía el permiso de lectura, concederlo antes.

Las altas y bajas posteriores se hacen en el perfil de usuario, con la casilla «Pertenece al equipo de Chat BSC». Por WP-CLI se usa la clave con el prefijo del sitio, que muestra `wp db prefix`. Con el prefijo `wp_`, `wp user meta update <id> wp_bsc_chat_team_id 1` da de alta y el valor `0` retira. Una asignación a otro equipo impide figurar como candidata y recibir el hilo. No habilitar una segunda operación independiente basándose solo en esta opción.

## Coste y protección de la tienda

- La visitante abre una sesión y el widget consulta mensajes nuevos por cursor. Se detiene sin red o con la pestaña oculta. Cerrado, deja de consultar tras diez minutos de inactividad. Abierto y sin actividad aumenta el intervalo hasta 30 segundos. Una lectura bloqueada caduca a los 15 segundos. Con HTTP 429 espera un minuto aunque se vuelva a abrir.
- El controlador del chat limita por IP a 240 peticiones por minuto y 10 aperturas cada diez minutos. Por sesión permite 12 mensajes y 60 consultas por minuto. La admisión de IA controla además consumos por visitante, contacto, cuenta y agregado.
- Para DeepSeek o transcripción de voz en modo supervisado, definir `BSC_CHAT_AI_DAILY_CAP_MICRO` y `BSC_CHAT_AI_MONTHLY_CAP_MICRO` en el entorno del servidor. Ambos deben ser enteros positivos de hasta 12 dígitos y cubrir una reserva de 10.000 microdólares. Un dólar equivale a 1.000.000 de microdólares. Revisar tarifas por modelo y configurar también los límites del proveedor. La simulación no requiere saldo.
- La [plantilla de Nginx](nginx-chat.conf.example) limita ráfagas de la web. Revisar primero la IP real detrás del proxy, los límites heredados y el prefijo REST. Empezar con [modo de observación](https://nginx.org/en/docs/http/ngx_http_limit_req_module.html#limit_req_dry_run) y medir clientes con IP compartida antes de bloquear. En otro servidor, implementar la regla equivalente en el hosting. Evitar caché de sesiones, respuestas privadas y rutas REST del chat.
- En un Nginx aislado en loopback se probaron las rutas limpias y `rest_route` normal y codificada. La ráfaga de 42 consultas tras el precalentamiento marcó 24 excesos en observación y dio 24 respuestas 429 con bloqueo. El checkout y la ruta de control fuera de `/web/` quedaron excluidos. Ninguna regla se aplicó al hosting.

## Prueba local de capacidad

Perfil corto de [QA04](../../../plugins/bsc-chat/tests/performance/pilot.php) con MySQL de prueba, cuatro trabajadores, dos bandejas, dos procesos de compra simulados y proveedor de 300 ms. Una repetición por nivel. El percentil 95 indica el tiempo que no superó el 95 % de las observaciones.

| Chats simultáneos | Mensajes entrantes | Recepción p95 | Respuesta p95 | Entrega simulada p95 | Pérdidas tras reintentos |
| ---: | ---: | ---: | ---: | ---: | ---: |
| 10 | 22 | 14,20 ms | 1,06 s | 1,07 s | 0 |
| 30 | 61 | 23,95 ms | 2,67 s | 2,82 s | 0 |
| 50 | 100 | 26,51 ms | 4,38 s | 5,38 s | 0 |

En la tanda de 50 hubo 98 respuestas del bot para 100 mensajes entrantes. La métrica de pérdida se calcula sobre respuestas pendientes de entrega. Se ensayaron recuperación del trabajador y fallo de proveedor sin residuos de tablas temporales. El ensayo cubre el núcleo PHP y la base. Faltan mediciones sostenidas con PHP-FPM, HTTP, caché, checkout de WooCommerce y proveedores del hosting de destino. No usar estos números como garantía del tiempo de atención real.

## Canales y transición a producción

La [política de WhatsApp](https://whatsappbusiness.com/policy/) vincula la ventana de servicio al mensaje entrante del cliente. Se admiten fotos y notas de voz privadas de WhatsApp además de texto para ese cálculo. Se vuelven a comprobar la cuenta, el permiso y la hora al enviar. En Instagram el bot queda fuera del plazo reservado a agentes humanos. Un nuevo «visto» con distinta hora y el resto idéntico conserva el primer acuse.

En la práctica, un fallo transitorio 502, 503 o 504 sin plazo de reintento admite un solo reintento con el mismo identificador, cuerpo y versión. Esta regla se aplica solo a la simulación. Los pagos y envíos reales requieren conciliación con el proveedor.

Antes de abrir al público completar [activación de Meta](../META-ACTIVACION.md), verificar credenciales y permisos por canal, validar los webhooks y los estados de entrega en cuentas autorizadas, probar el pago de prueba con la pasarela y comprobar los permisos y turnos del equipo. La regresión de asignación [QA07-H03](../evidencia/QA07.md) se corrigió para el equipo operativo. Una tienda con varias operaciones independientes necesita otra validación de extremo a extremo.
