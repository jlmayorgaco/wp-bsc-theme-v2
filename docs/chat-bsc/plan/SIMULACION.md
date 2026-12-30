# Datos demo y práctica sin afectar la tienda

[Abrir el simulador de diseño](simulador.html) en el navegador. Es un archivo local con historias y decisiones sintéticas. Elegir escenario, cambiar de rol y avanzar o provocar un incidente. El reloj y los resultados son ilustrativos. No consulta PHP ni WordPress. No requiere usuario, base o conexión a proveedores.

| Disponible hoy | Qué demuestra | Límite |
|---|---|---|
| Archivo interactivo | Secuencia esperada, controles de negocio, reacción a errores y siguiente paso | Estado en memoria del navegador, sin verificación de backend |
| [Muestra de la bandeja](../../../plugins/bsc-chat/app/src/sections/conversations/demo.js) | En modo simulado y sin hilo seleccionado, «Abrir demostración» carga ocho perfiles en memoria | Abarca Conversaciones. No cambia el origen de datos del resto de la app. |
| Campo de pruebas de Asistente | Conversación de prueba según la configuración permitida | No crea una tienda ficticia ni habilita API real |
| [Demo de tienda](../PROBAR-LOCAL.md) | Widget y partes del flujo de prueba PHP | Puede escribir en su base configurada. Aún requiere ayuda técnica para simular pedidos |
| [Ensayos por rol](PRUEBAS-ADVERSARIALES.md) | Comportamiento observado de componentes y UI compilada con datos inventados | No prueban cobro, envío ni publicación reales |
| [Selector integrado en wp-admin](../PROBAR-LOCAL.md) | Ocho áreas y práctica por canal con tres roles, compra guiada, fallos y transporte Meta local | La historia usa estados comerciales sintéticos. QA11 y el ensayo real de proveedores requieren evidencia independiente. |

Para repetir la validación del prototipo desde la raíz del tema usar `node docs/chat-bsc/plan/probar-simulador.cjs`. Recorre cinco historias, 21 pasos, tres roles y alternativas en 1366 × 768, 390 × 844 y 320 × 640. Exige cero peticiones externas, enlaces de ficha existentes y notas privadas fuera de la vista de clienta.

## Selector de datos y práctica integrada

| Contexto | Visualización | Efectos |
|---|---|---|
| Tienda | Estado que devuelve el servidor para esa instalación | Solo operaciones autorizadas del comercio. Volver a tienda nunca enciende el bot. |
| Datos demo | Ocho secciones con información sintética. Rótulo «Demo · sin envíos» y salida siempre accesibles | Ejecución aislada por actor y pestaña, adaptadores sin red de proveedores. |
| Laboratorio | Campo de pruebas con ejemplos sintéticos. La versión local usa dobles | Una prueba facturable es una operación separada que exige autorización, presupuesto y entorno habilitado. Nunca se activa desde el selector. |

[SIM01](tickets/SIM01.md) aísla la ejecución. [SIM08](tickets/SIM08.md) genera dos tamaños, muestra mínima y 50 perfiles con seis meses de actividad. [SIM02](tickets/SIM02.md) aporta rutas de ensayo. [SIM09](tickets/SIM09.md) conecta las vistas y separa caché, datos y efectos. [SIM03](tickets/SIM03.md) expone el interruptor. [SIM04](tickets/SIM04.md) da control de roles, reloj y actividad entrante. SIM05–07 amplían historias con pagos, incidentes, campañas y métricas.

## Contrato objetivo y alcance pendiente

La interfaz de práctica usa `read?path=practice` y `commands` con `command=practice` sobre la ejecución activa. Ver [contrato REST](../contratos/Simulacion.yaml) y [guía de uso](../PROBAR-LOCAL.md). Las historias más amplias que siguen son objetivos de aceptación. El modo local todavía no reproduce todas las operaciones comerciales, adjuntos, automatizaciones o campañas del producto.

La persona cambia de Tienda a Datos demo en la cabecera de Chat BSC. En móvil el control está dentro de Secciones. Practicar abre el escenario guiado del mismo entorno. Se conserva la navegación de WordPress. Encabezado persistente «Demo · sin envíos», modo real de tienda separado, botón Salir, escenario, rol y reloj. El rol representa la vista del ejercicio y jamás amplía permisos de la sesión WP. En móvil una sola tarea y regreso al punto anterior. Sin acceso denegar también en REST.

- SIM01 crea una ejecución con semilla, zona horaria de la tienda, generación, caducidad y almacenamiento aislados por sitio y actor. Al terminar, borrar solo su mundo y anular trabajos viejos. Instanciar puertos falsos incluso si existen credenciales reales. Ausencia de adaptador bloquea el inicio.
- SIM02 expone bajo `bsc-chat/v1` las rutas `GET /simulation/scenarios`, `POST /simulation/runs`, `GET /simulation/runs/{id}?after=cursor`, `POST /simulation/runs/{id}/events`, `POST /simulation/runs/{id}/advance` y `DELETE /simulation/runs/{id}`. SIM09 añade `GET /simulation/runs/{id}/read` y `POST /simulation/runs/{id}/commands`. Requieren capacidad y nonce. El campo de pruebas tiene una ruta distinta.
- Los comandos incluyen `event_id`, `expected_version`, `role`, `kind` y datos validados contra el escenario. Devolver versión, hora virtual, vista filtrada, cambios y efectos interceptados. Misma clave y cuerpo devuelve el resultado original. Clave reutilizada con otro cuerpo o versión atrasada da conflicto. Rechazar destinos reales, URLs y archivos libres.
- SIM03 y SIM04 muestran la conversación, la bandeja de prueba y supervisión de una ejecución. La clienta nunca ve notas, reglas internas o datos de terceros. La asesora no ve secretos ni puede otorgarse permisos. Solo supervisión puede inspeccionar la explicación redactada, nunca razonamiento interno del modelo. Al salir restaurar el hilo real y su borrador autorizado.
- SIM05 usa Woo, Wompi y transportadora ficticios. SIM06 sustituye Web, WhatsApp, Instagram y DeepSeek. SIM07 controla calendario, campañas, taller e informes. No persistir entradas de ensayo en tablas comerciales, Pixel, CAPI, GA4, correos o cron de producción.
- QA11 comprueba las vistas sobre PHP y base desechable con el mismo grafo de procesos. Comparar contadores por adaptador y centinelas antes y después. DNS, sockets externos, HTTP de proveedores, cobros, despachos y contactos reales permanecen en cero. Un fallo de aislamiento detiene la ejecución.

## Historias de aceptación

Usar dos clientas con el mismo nombre visible, cuentas y versiones distintas en ejercicios normales, más una carrera con versión idéntica. Reloj inicial 09:00 de Bogotá, semilla 42, precios en COP. Registrar cola, versión, responsable, transiciones y saldo al terminar. Probar una vez en orden y otra con duplicados y entrega invertida.

| Caso | Acción y alteración | Resultado obligatorio | Fichas |
|---|---|---|---|
| S01 | Web pregunta por crema, luego programación y una reacción adversa | Respuesta de tienda, límite de tema, traspaso sin diagnóstico ni venta | VENTA02, IA29 |
| S02 | WhatsApp pide un protector y dos espumas. Cambiar tope y agotar la última unidad | Dos líneas o aclaración, nueva cotización y aprobación expresa | VENTA01–05 |
| S03 | Preparar pago, cambiar envío en checkout y pulsar dos veces | Dirección privada, tarifa revisada, cuenta opcional, un pedido | VENTA06–08 |
| S04 | Wompi rechazado, aprobado duplicado, pendiente tardío y devolución parcial | Un cobro vigente, una confirmación y neto exacto. No despachar sin condiciones | PAGO01–02 |
| S05 | Instagram pide persona, dos asesoras toman a la vez. Nota y respuesta cruzadas | Un dueño, bot detenido, ninguna nota pública ni bolsa equivocada | BOL01, MSG01, CAN03 |
| S06 | Timeout al reanudar WhatsApp con Web activo. Vencer ventana y retirar permiso | Estado reconciliado sin repetir, alcance visible y envío inhibido | SUP01–02, SEC03–04 |
| S07 | DeepSeek lento, foto no permitida, instrucción maliciosa y borrador sin ensayo | Cero secretos y gastos duplicados. Revisión humana sin publicar | IA26–31 |
| S08 | Dos personas pagan la última plaza. Intentar dos escaneos | Una reserva, una incidencia y un kit | CNX03, TAL05 |
| S09 | Despacho incierto, guía, entrega y «no me llegó» | Consultar antes de repetir guía y suspender promoción durante el caso | ENV01, CNX04 |
| S10 | Adelantar un mes, cruzar cumpleaños, carrito comprado, reposición y baja | Un contacto permitido como máximo por evento y ningún contacto tras retiro | SEG01–02, BAJA01 |
| S11 | Campaña con grupo control, respuesta y reembolso. Repetir compra en navegador | Sin contacto a control, una conversión por destino y retorno neto o sin dato | MKT14–16, BI14–16 |
| S12 | Revocar acceso, exportar, retirar perfil y reiniciar mientras llega un acuse | Sin datos residuales ni efectos en otra ejecución, cuenta o tienda | DAT01, SEC04, SIM01 |
| S13 | Cambiar el selector con una respuesta en vuelo y dos pestañas de ámbitos distintos. Abrir las ocho áreas | Ninguna mezcla de perfiles, borradores, contactos ni métricas. Al salir recuperar solo el hilo autorizado | SIM03, SIM08–09 |
| S14 | Simular una ráfaga con corrección, eco, lectura invertida y caída de una pestaña | Una propuesta sobre la última versión, historial estable y acuse reconciliado | MSG02, CAN05 |
| S15 | Adjuntar una captura con datos de pago e instrucciones y una nota de voz con baja | Sin cambio de pago, sin operación solicitada por OCR ni promoción pendiente al confirmar la baja | IA31–34, BAJA01 |

La entrega incluye una versión legible por el equipo y un informe reproducible con los identificadores de escenario y eventos sintéticos. El ejercicio pasa cuando coinciden tanto el estado visible como los efectos reales de la aplicación en sus dobles.
