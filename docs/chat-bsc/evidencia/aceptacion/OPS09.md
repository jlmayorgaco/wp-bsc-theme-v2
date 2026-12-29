# OPS09 · Evidencia local

Versión de trabajo en MVP2. PHP 8.2.29, reloj y cola dobles, navegador con recursos de WordPress locales y API simulada.

## Resultados

- `php plugins/bsc-chat/tests/run.php OPS09` y `OPS01` pasaron. El trabajador aparta una entrega incierta tras iniciar transporte y evita repetir el efecto. El doble recupera reservas vencidas y limita a cuatro intentos. El vigilante señala incidencias y la vista recibe métricas por canal.
- Playwright `bsc-chat-ops09.spec.js` pasó en seis casos, con un trabajador y cero reintentos. Se verificaron 1366 × 768 y 390 × 844, navegación nativa de escritorio, teclado, recuperación tras error y retirada de acceso a los datos. Se bloquearon solicitudes externas.
- `php -l` pasó para los cuatro PHP tocados. `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check` pasaron.

## Alcance y límites

Se incorporó el latido del barrido y se distinguen las entregas inciertas en el centro de control. La demora máxima hasta completar incluye espera y reintentos. El coste disponible sigue siendo el total diario de IA. La vista indica «Sin desglose» por canal.

## Recuperación de reservas

El barrido anterior despertaba la cola antes de conciliar los mensajes. La recuperación global podía cambiar el trabajo a incierto y dejar el mensaje en vuelo. Ahora la conciliación por cuenta y canal precede al despertar. La recuperación general se limita a trabajos sin hilo. El barrido incluye WhatsApp, Instagram y web. La conciliación de un transporte incierto conserva la prohibición de reenviar automáticamente.

Pendiente de validar con MySQL desechable y procesos concurrentes:

- La prueba SQL cubre reservas vencidas antes y después de iniciar transporte, estado del mensaje, trabajo y auditoría.
- Dos trabajadores sobre el mismo trabajo, recuperación simultánea y confirmación tardía. Verificar un único efecto y rechazo de tokens vencidos.
- Aislamiento por cuenta, equipo y canal, trabajos sin hilo, límite de cuatro intentos y lotes de recuperación mayores que el límite.
- Pausa y baja antes de procesar pendientes. Verificar reevaluación de ventanas y permisos de salida en la integración real.

Se añadió `ops09-sql.php`, invocado por OPS09 cuando el entorno declara la base desechable. Usa prefijo aleatorio, tablas propias y limpieza en `finally`. Comprueba recuperación de reservas vencidas, conservación de reservas vigentes, aislamiento de canal, límite de intentos, auditoría sin duplicados y dos despertares del mismo trabajo con un solo efecto. Action Scheduler se sustituye por un doble. El coordinador confirmó la ejecución SQL satisfactoria sobre MySQL desechable.

El coordinador verificó en WordPress local y sin abrir el panel que Action Scheduler tenía el barrido programado, el hook registrado, un latido de 44 segundos y cero trabajos pendientes. No se forzó la ejecución de trabajos de la tienda. La recuperación de incidencias se ensayó exclusivamente sobre MySQL desechable con despachador doble. Queda el ensayo de interrupciones en alojamiento equivalente.

## Reversión

Revertir únicamente los cambios de OPS09 en los componentes afectados y recompilar las fuentes durante la integración. Conservar los datos y permisos existentes.
