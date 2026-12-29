# Práctica de venta y estado de entrega

[Entrar al panel local](https://bsc.local/wp-admin/admin.php?page=bsc-chat#/conversaciones) · [Guion de clienta](../../PROBAR-LOCAL.md#prueba-como-clienta-con-deepseek) · [Consumo de la prueba](IA10.md) · [Tablero](../../plan/README.md)

## Qué puede probar la tienda

1. Abrir **Datos demo → Abrir tienda demo → Practicar → WhatsApp → Clienta**. La historia de Instagram y la del chat web se conservan por separado.
2. Elegir **Comprar como invitada**. Activar **Usar DeepSeek** solo para probar la clasificación. Escribir «Busco un protector solar bonito y barato» y aceptar la oferta concreta. La respuesta usa el catálogo ficticio.
3. Añadir la espuma, aplicar DEMO10 y cotizar. Dos artículos por $80.000, descuento de $8.000 y envío de $12.000 a Medellín dan $84.000 COP. El total del ejercicio no es una oferta de la tienda real.
4. Confirmar el pedido y pasar a **Supervisión** para simular Wompi y despacho. Un acuse duplicado no repite el asiento. Volver a **Clienta** y escribir «Ya lo recibí». La comprobación REST en WordPress local recorrió 17 turnos e hizo limpieza de su propia ejecución.
5. Para probar una interrupción, escribir «Quiero hablar con una asesora sobre el protector». Tomar el caso como **Asesora**, añadir una nota y reanudar. La nota no debe aparecer en la vista de la clienta. Para probar una incidencia de entrega, escribir «No me llegó» antes de marcar el recibido.

La aplicación usa WordPress local en simulación. El único servicio consultado con saldo fue DeepSeek, una vez. La repetición técnica de la venta completa utilizó un doble HTTP. En modo práctica no hay clientes, pedidos, cobros ni mensajes externos reales.

## Aceptación

El tablero queda en 262 de 322 fichas aceptadas. Quedan 36 locales y 24 con validación externa. Comprobar el estado actualizado con `node docs/chat-bsc/plan/tablero.cjs resumen`.

| Ficha revisada | Resultado |
| --- | --- |
| [SIM05](SIM05.md) | Cotización, rechazo, aprobación, despacho, recibido y devolución en la historia local. |
| [UX13](UX13.md) | Buscar y volver al borrador. Pedido exacto de un hilo verificado, hasta 20 pedidos por búsqueda. |
| [OPS09](OPS09.md) | Recuperación de reservas vencidas ensayada en MySQL desechable. El programador local estaba registrado y activo. |
| [OPS13](OPS13.md) | Diagnóstico por canal y verificación manual de lectura de modelos. Los permisos efectivos de Meta deben validarse con sus cuentas. |
| [IA28](IA28.md) | Comparar una propuesta con la versión activa, bloquear revisiones obsoletas y confirmar antes de publicar. |
| [IA29](IA29.md) | Solicitud explícita de ayuda, traspaso, borrador privado y descarte de sugerencias antiguas. |

## Límites y próximos trabajos

- **Capturas y accesibilidad.** [IA33](IA33.md) admite interpretaciones sintéticas y envía comprobantes a revisión. Falta el lector aprobado y una vista protegida con caducidad. [ACC01](ACC01.md) tiene cobertura de teclado, reflujo y errores, con pruebas manuales pendientes de lector de pantalla y zoom real.
- **Atención y seguimiento.** Completar [OPS10](../../plan/tickets/OPS10.md) antes de operar con varios equipos. En [CNX01](CNX01.md) se conectaron los controles de vigencia y compra. Hay que terminar la vinculación de reposiciones, el dato mínimo de cumpleaños y el ensayo de cancelación justo antes de despachar. Mantener las campañas desactivadas hasta validar consentimiento y exclusiones.
- **Datos y operación.** Faltan pruebas de extremo a extremo de atribución, privacidad, recuperación, carga y continuidad en alojamiento equivalente. Los datos ficticios no permiten concluir que esas funciones estén listas en producción.
- **Integraciones y salida.** [IA10](IA10.md) tiene evidencia parcial local. Quedan el entorno de ensayo saneado, cuentas y permisos de Meta, recepción y respuesta con cuentas de prueba, plantillas, Wompi de pruebas, conciliación, transportadora y facturación de invitada. Conservar la supervisión hasta aprobar los recorridos por canal.
- **Distribución.** Los archivos se conservan en el árbol local de MVP2. Hay fuentes y pruebas nuevas sin seguimiento en Git. Revisar el conjunto completo antes de empaquetar o desplegar. Excluir claves, registros y opciones locales.

## Verificación repetible

**Resultado integrado.** Las 233 suites PHP pasaron tras una corrección y repetición. En la pasada general, 232 pasaron y CNX03 todavía buscaba en el código el montaje anterior de la agenda. Se actualizó esa comprobación para exigir el origen de datos de talleres y la vigencia tanto en talleres como en campañas. Se repitieron CNX03, CNX01, OUT04, OUT02, OPS13 e IA29 con éxito, incluidas cinco rondas de pagos simultáneos por el último cupo con dos conexiones. F09 omitió su caso de enlaces simbólicos por la configuración del equipo.

Los 28 ensayos sin red, las 105 comprobaciones de conciliación de Wompi, el tablero, la sincronización del paquete y los 28 contratos pasaron. El verificador de recursos se ejecutó con `--allow-untracked` y avisó sobre los archivos nuevos y los cambios locales aún sin confirmar.

Ejecutar las suites unitarias y de integración con MySQL desechable según [la guía local](../../PROBAR-LOCAL.md). El programa `php plugins/bsc-chat/tests/mocks.php` agrupa 28 ensayos sin red. La prueba de Wompi se ejecuta con `php tests/wompi-reconciliation.php`. La matriz QA07 comprueba 137 filas y 107 rutas montadas en su configuración de simulación.

Playwright cubrió una tanda de 117 casos de bandeja, práctica, publicación, permisos, accesibilidad y widget. Otra tanda de 34 casos revisó ajustes y el interruptor de IA. Tras los cambios de traspaso se repitieron 29 casos de práctica y asistencia. Las tandas tienen casos en común. El proveedor se interceptó en el navegador.
