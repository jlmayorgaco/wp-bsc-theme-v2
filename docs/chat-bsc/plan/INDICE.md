# Tickets por orden de dependencia

[Plan](README.md) · [Ejecución](AGENTES.md) · [Calidad](CALIDAD.md) · [Datos del tablero](backlog.json)

La ola indica la primera ronda teórica. Usar el tablero para comprobar la disponibilidad real. El asterisco indica una prueba que necesita acceso externo o autorización operativa.

## Ola 1

| Ticket | Entrega | Fase | Requiere |
|---|---|---|---|
| [F01](tickets/F01.md) | Arranque inerte y límites de configuración | P0 | Libre |
| [F02](tickets/F02.md) | Banco de pruebas aislado y reloj controlable | P0 | Libre |
| [F03](tickets/F03.md) | Contratos mínimos del núcleo y mapa de dependencias | P0 | Libre |
| [F07](tickets/F07.md) | Inventario de capacidades y módulos instalados | P0 | Libre |
| [F08](tickets/F08.md) | Contrato de vistas y datos simulados del panel | P0 | Libre |

## Ola 2

| Ticket | Entrega | Fase | Requiere |
|---|---|---|---|
| [DB01](tickets/DB01.md) | Migración reanudable del chat | P0 | F01, F02 |
| [F04](tickets/F04.md) | Acceso por capacidad y equipo | P0 | F03 |
| [F05](tickets/F05.md) | Cifrado, seudónimos y redacción | P0 | F01, F02 |
| [F06](tickets/F06.md) | Distribución de prompts Markdown sin exposición | P0 | F01 |
| [CAT01](tickets/CAT01.md) | Dinero, variante y oferta comercial | P1 | F02 |
| [IA01](tickets/IA01.md) | Contrato estricto de intención y decisión | P1 | F02 |
| [IN01](tickets/IN01.md) | Estado del hilo, mensajes y entrega | P1 | F02 |
| [BI01](tickets/BI01.md) | Conciliar métricas existentes y contratos de medición | P4 | F02 |

## Ola 3

| Ticket | Entrega | Fase | Requiere |
|---|---|---|---|
| [DB02](tickets/DB02.md) | Transacción y registro de entrada único | P0 | DB01, F03, F05 |
| [CAT02](tickets/CAT02.md) | Lectura de catálogo y stock dual BSC | P1 | CAT01 |
| [IA02](tickets/IA02.md) | Reglas locales de seguridad e intención | P1 | IA01 |
| [IA03](tickets/IA03.md) | Minimización del contexto y salida protegida | P1 | IA01, F05 |
| [IA06](tickets/IA06.md) | Mensajes aprobados y límites de tema | P1 | IA01, F06 |
| [META02](tickets/META02.md) | Contrato de canal y transporte de prueba | P1 | F03, IN01 |
| [UI01](tickets/UI01.md) | Base visual BSC y navegación del administrador | P1 | F08, F01, F04 |
| [TAL01](tickets/TAL01.md) | Consultar horario y cotizar grupo | P3 | CAT01 |
| [BI02](tickets/BI02.md) | Seis tablas de analítica y retención | P4 | BI01, DB01 |

## Ola 4

| Ticket | Entrega | Fase | Requiere |
|---|---|---|---|
| [DB03](tickets/DB03.md) | Cola duradera y reservas de trabajo | P0 | DB02 |
| [HTTP01](tickets/HTTP01.md) | Frontera REST segura y repetición de comandos | P0 | F04, DB02 |
| [CAT03](tickets/CAT03.md) | Precio, disponibilidad y aclaración | P1 | CAT02, IA06 |
| [CAT04](tickets/CAT04.md) | Políticas comerciales, envío y devoluciones | P1 | IA06 |
| [DB04](tickets/DB04.md) | Historial y cambios incrementales | P1 | DB02, IN01 |
| [IA04](tickets/IA04.md) | Cliente PHP de DeepSeek y simulador HTTP | P1 | IA01, IA03 |
| [META03](tickets/META03.md) | Adaptador de WhatsApp | P1 | META02 |
| [META04](tickets/META04.md) | Adaptador de Instagram | P1 | META02 |
| [META06](tickets/META06.md) | Política de salida y vencimiento del canal | P1 | META02 |
| [BI06](tickets/BI06.md) | Inversión publicitaria por CSV | P4 | BI02 |

## Ola 5

| Ticket | Entrega | Fase | Requiere |
|---|---|---|---|
| [CAT05](tickets/CAT05.md) | Venta consultiva y manejo de objeciones | P1 | CAT03, IA02 |
| [CAT06](tickets/CAT06.md) | Recomendación y combo dentro del presupuesto | P1 | CAT03, IA03 |
| [IA05](tickets/IA05.md) | Límites por conversación y presupuesto | P1 | IA04, DB02 |
| [IA07](tickets/IA07.md) | Configuración versionada y simulación sin efectos | P1 | IA04, IA06, HTTP01, DB02 |
| [IN02](tickets/IN02.md) | Toma, traspaso, asignación y cierre | P1 | DB04, F04, DB03 |
| [IN03](tickets/IN03.md) | Listas, historial, agentes y lecturas | P1 | DB04, F04 |
| [META01](tickets/META01.md) | Verificación de webhooks y reto literal | P1 | HTTP01 |
| [OUT01](tickets/OUT01.md) | Permisos, retiro y supresión por finalidad | P1 | HTTP01, DB04 |
| [UI02](tickets/UI02.md) | Cliente REST, estado y sincronización | P1 | HTTP01 |
| [SALE01](tickets/SALE01.md) | Carrito asociado y consultas de venta | P2 | CAT02, DB04, HTTP01 |
| [BI07](tickets/BI07.md) | Lector de Ads Insights con paginación | P4 | BI06, F05 |

## Ola 6

| Ticket | Entrega | Fase | Requiere |
|---|---|---|---|
| [IN04](tickets/IN04.md) | Respuesta de asesora y nota privada | P1 | IN02 |
| [META05](tickets/META05.md) | Ingreso confirmado y procesamiento ordenado | P1 | META01, META03, META04, DB03, DB04, IN02, OUT01 |
| [OPS02](tickets/OPS02.md) | Exportación, borrado y política de conservación | P1 | OUT01, F05, DB04 |
| [OUT02](tickets/OUT02.md) | Motor de contacto y agenda cancelable | P1 | OUT01, META06, DB03 |
| [UI07](tickets/UI07.md) | Editar y comparar instrucciones del bot | P1 | UI01, UI02, IA07 |
| [SALE06](tickets/SALE06.md) | Identidad comprobada y perfil opcional | P2 | SALE01, HTTP01 |

## Ola 7

| Ticket | Entrega | Fase | Requiere |
|---|---|---|---|
| [HTTP02](tickets/HTTP02.md) | Controladores REST de la bandeja | P1 | HTTP01, IN03, IN04 |
| [META07](tickets/META07.md) | Entregar con protección de generación | P1 | META05, META06, IN04 |
| [CRM01](tickets/CRM01.md) | Ficha de cliente verificado y rutina voluntaria | P3 | SALE06, CAT06 |
| [CRM02](tickets/CRM02.md) | Bubble Points y encargos del showroom | P3 | SALE06 |
| [OUT05](tickets/OUT05.md) | Aviso de reposición por variante | P3 | OUT02, CAT02 |
| [OUT08](tickets/OUT08.md) | Panel de seguimiento y motivos de bloqueo | P3 | OUT02, UI02, UI01 |
| [BI03](tickets/BI03.md) | Interacciones, comentarios y tiempos de atención | P4 | BI02, META05, IN04 |

## Ola 8

| Ticket | Entrega | Fase | Requiere |
|---|---|---|---|
| [IA08](tickets/IA08.md) | Coordinador de turno supervisado | P1 | IA02, IA05, IA06, META07, IN02 |
| [OPS01](tickets/OPS01.md) | Observabilidad, pausa, reintento y recuperación | P1 | DB03, META07, HTTP01 |
| [UI03](tickets/UI03.md) | Cola de conversaciones y filtros | P1 | UI01, UI02, HTTP02 |
| [UI04](tickets/UI04.md) | Historial y continuidad de lectura | P1 | UI01, UI02, HTTP02 |
| [SALE02](tickets/SALE02.md) | Enlace temporal y envío confirmado | P2 | SALE01, META07 |
| [CRM03](tickets/CRM03.md) | Regalos, fidelización y recomendaciones compartibles | P3 | CRM01, OUT02 |

## Ola 9

| Ticket | Entrega | Fase | Requiere |
|---|---|---|---|
| [IA09](tickets/IA09.md) | Evaluación de ventas y seguridad en español | P1 | IA08 |
| [UI05](tickets/UI05.md) | Tomar chat, responder y guardar notas | P1 | UI03, UI04 |
| [SALE03](tickets/SALE03.md) | Canje seguro en el navegador de la tienda | P2 | SALE02 |

## Ola 10

| Ticket | Entrega | Fase | Requiere |
|---|---|---|---|
| [UI06](tickets/UI06.md) | Recorrido móvil y tableta | P1 | UI05 |
| [SALE04](tickets/SALE04.md) | Vincular checkout y pedido con reservas existentes | P2 | SALE03 |
| [IA10](tickets/IA10.md) * | Prueba de conectividad real de DeepSeek | P5 | IA04, IA05, IA09 |

## Ola 11

| Ticket | Entrega | Fase | Requiere |
|---|---|---|---|
| [OPS03](tickets/OPS03.md) | Conectar el módulo supervisado y sus hooks | P1 | F07, IA09, IA08, IA07, CAT04, CAT05, CAT06, OUT02, UI07, UI06, OPS01, OPS02 |
| [SALE05](tickets/SALE05.md) | Confirmación única del pago Wompi | P2 | SALE04, DB03 |
| [SALE07](tickets/SALE07.md) | Panel de compra, cotización y confirmación | P2 | UI06, SALE02, SALE06 |
| [OPS06](tickets/OPS06.md) | Acciones y pantallas adicionales con contrato explícito | P3 | IA07, UI06, SALE06, TAL01, OUT02 |
| [BI05](tickets/BI05.md) | Origen de compra por anuncio, sesión y episodio | P4 | BI03, SALE04, OUT01 |
| [IA11](tickets/IA11.md) * | Corpus de objeciones y evaluación supervisada | P5 | IA09, CAT05, CAT06, IA10 |

## Ola 12

| Ticket | Entrega | Fase | Requiere |
|---|---|---|---|
| [QA01](tickets/QA01.md) | Regresión visual y accesibilidad de bandeja | P1 | OPS03 |
| [SALE08](tickets/SALE08.md) | Cierre conversacional con aprobación explícita | P2 | SALE05, CAT05, CAT06, IA08 |
| [OUT03](tickets/OUT03.md) | Evitar duplicar contacto con correo | P3 | OUT02, SALE05 |
| [POS01](tickets/POS01.md) | Guía y avisos de despacho | P3 | SALE05 |
| [TAL02](tickets/TAL02.md) | Reserva por carrito y confirmación del taller | P3 | TAL01, SALE05 |
| [BI04](tickets/BI04.md) | Libro de cobros, devoluciones y líneas | P4 | BI02, SALE05 |

## Ola 13

| Ticket | Entrega | Fase | Requiere |
|---|---|---|---|
| [OUT04](tickets/OUT04.md) | Recuperar cotización, carrito o intento fallido | P3 | OUT03 |
| [OUT06](tickets/OUT06.md) | Cumpleaños y cupón anual | P3 | OUT03, SALE06 |
| [OUT07](tickets/OUT07.md) | Recompra parcial y reactivación | P3 | OUT03, SALE06, CAT02 |
| [POS02](tickets/POS02.md) | Confirmar recepción y resolver novedades | P3 | POS01, IN02 |
| [POS04](tickets/POS04.md) | Contrato de transportadora y piloto sin despachos | P3 | POS01 |
| [TAL03](tickets/TAL03.md) | Lista de espera y recordatorio de asistencia | P3 | TAL02, OUT02 |
| [TAL04](tickets/TAL04.md) | Asistencia por QR y kit de la sesión | P3 | TAL02, SALE08 |
| [BI08](tickets/BI08.md) | Atribución y retorno verificable | P4 | BI04, BI05, BI06 |
| [BI09](tickets/BI09.md) | Validar compra única Pixel, servidor y GA4 | P4 | BI04, OUT01 |
| [QA02](tickets/QA02.md) * | Ensayo de Meta con cuentas de prueba | P5 | QA01 |

## Ola 14

| Ticket | Entrega | Fase | Requiere |
|---|---|---|---|
| [POS03](tickets/POS03.md) | Guía de uso y reseña voluntaria | P3 | POS02, OUT02 |
| [POS05](tickets/POS05.md) | Unificar estado de entrega visible | P3 | POS02 |
| [BI10](tickets/BI10.md) | Consultas de reportes y exportación agregada | P4 | BI08, HTTP01 |

## Ola 15

| Ticket | Entrega | Fase | Requiere |
|---|---|---|---|
| [OPS04](tickets/OPS04.md) | Integrar compra, posventa, talleres y fidelización | P3 | OPS06, OPS03, SALE07, SALE08, POS03, POS04, POS05, TAL03, TAL04, OUT04, OUT05, OUT06, OUT07, OUT08, CRM02, CRM03 |
| [BI11](tickets/BI11.md) | Panel de campañas y experiencia de atención | P4 | BI10, UI02, UI01 |
| [BI12](tickets/BI12.md) | Recompra, cohortes, objeciones y pruebas de guion | P4 | BI10, CRM01, IA07 |
| [BI13](tickets/BI13.md) | Preguntas sobre datos y resumen operativo | P4 | BI10, IA05 |
| [POS06](tickets/POS06.md) * | Preparación, despacho y transportadora conectada en pruebas | P5 | POS04, POS05 |

## Ola 16

| Ticket | Entrega | Fase | Requiere |
|---|---|---|---|
| [QA03](tickets/QA03.md) | Compra y taller de extremo a extremo | P3 | OPS04 |
| [OPS05](tickets/OPS05.md) | Conectar medición y retiro de vínculos | P4 | OPS04, BI07, BI09, BI11, BI12, BI13 |

## Ola 17

| Ticket | Entrega | Fase | Requiere |
|---|---|---|---|
| [QA04](tickets/QA04.md) | Ensayo de carga y restauración | P4 | OPS05, QA03 |
| [QA07](tickets/QA07.md) | Control de permisos y aislamiento de datos | P4 | OPS05 |
| [QA06](tickets/QA06.md) * | Pagar en Wompi de pruebas y conciliar Meta | P5 | QA03, BI09 |

## Ola 18

| Ticket | Entrega | Fase | Requiere |
|---|---|---|---|
| [QA05](tickets/QA05.md) * | Auditoría de paquete y publicación gradual | P5 | QA04, QA01, IA11, QA02, QA06, QA07 |
