# BSC Chat · Roadmap

> Archivo histórico. Para decidir qué ejecutar, consultar la [guía de continuidad](../CLAUDE.md).

**Para continuar, abrir el [orden de ejecución vigente](../plan/ROADMAP-PRODUCCION.md#11-orden-de-ejecución-recalibrado) y la [auditoría de bandeja y venta](../evidencia/REVISION-BANDEJA-VENTA.md).** Este archivo conserva la evolución del plan de hitos. Los apartados 3 a 6 documentan la planificación anterior.

[Panel de administración](../plan/PANEL.md) · [Índice de tickets](../plan/INDICE.md) · [Ejecución con agentes](../plan/AGENTES.md) · [Calidad](../plan/CALIDAD.md) · [Estado exportado](../plan/estado.json)

```powershell
node docs/chat-bsc/plan/tablero.cjs hitos    # avance por hito
node docs/chat-bsc/plan/tablero.cjs next     # siguiente tanda
```

## 1. Qué construimos

Un asistente que opera la tienda por chat web, WhatsApp e Instagram: atiende, asesora, vende, hace seguimiento y lanza campañas, con una asesora siempre a un mensaje de distancia y todo controlado desde BSC Admin.

La diferencia que buscamos: **la asesora que se acuerda de cada clienta**. Sabe qué piel tiene, qué compró y cuándo se le acaba, y cierra la venta en el mismo chat.

Tres reglas que no cambian:

1. **El modelo propone, PHP valida.** Precios, stock, totales, permisos y decisiones de contacto salen del servidor.
2. **Una persona siempre disponible.** Salud, reclamos y dudas sin fuente van a una asesora.
3. **La tienda no depende del chat.** Si se apaga el módulo, el checkout, Wompi y el inventario siguen igual.

## 2. Corte de planificación

La [hoja de ruta operativa](../plan/ROADMAP-PRODUCCION.md) contiene las seis etapas R0–R5 y el alcance completo. Se conservan 181 fichas históricas y se planifican 88 tareas locales y 22 de entorno autorizado. Toda asignación se hace por [tablero](../plan/AGENTES.md). Las antiguas fases H0–H8 describen cómo se llegó a la base, sin autorizar nuevas actividades.

## 3. Qué cambia frente al plan original

| Cambio | Motivo |
|---|---|
| Orden por hitos con demostración | El plan ordenaba por dependencia. Había 56 piezas probadas por separado y ningún recorrido real |
| Chat web como primer canal real | No depende de Meta y conoce producto, carrito y sesión |
| Asistente con memoria, conocimiento y redacción vigilada | Sin eso casi toda pregunta de skincare termina en traspaso |
| Panel completo en BSC Admin | Activar un canal, cambiar un tope o subir la autonomía no debe requerir código |
| Campañas y remarketing automáticos | Temporada, recompra, «no compraste» y demás, dentro de las reglas de Meta |
| Rutas y pantallas por descriptor (F09) | Permite que varios agentes trabajen a la vez sin pelear por los mismos archivos |
| Trámites de Meta desde ya | Tardan semanas y estaban al final |
| Un commit por ticket y evidencia en el repositorio | El proceso anterior dejó trabajo sin commit e informes fuera del repositorio |

## 4. Hitos

Cada hito termina en una demostración. No se abre el siguiente canal ni el siguiente nivel de autonomía sin cerrar el anterior.

### H0 · Asentar lo hecho

Sin tickets en el tablero. Es la condición para repartir.

- Revisar e integrar en un commit de `MVP2` lo que dejó Codex y este plan.
- Dejar `php` en el PATH con sodium y el MySQL desechable. Las suites del módulo deben correr con un solo comando y pasar.
- Diagnosticar HTTP02, IA07 e IN03.
- Recuperar los informes de las olas 3 a 8 o volver a verificar esos tickets.
- **Fuera del código:** iniciar verificación del negocio en Meta, definir el número de WhatsApp y pedir acceso a Instagram.

**Listo cuando:** árbol limpio, suites en verde y trámites de Meta iniciados.

### H1 · Bandeja viva en simulación · 14 tickets

| Originales | Nuevos |
|---|---|
| IA09 UI05 UI06 OPS03 QA01 | F09 ADM01 ADM11 ADM12 CX05 CX06 CX07 OPS07 UI08 |

**Listo cuando:** en wp-admin entra un mensaje simulado, llega el aviso al celular, la asesora ve resumen y sugerencia, toma el chat y responde. Otra sesión no puede quitárselo. El Centro de control muestra el estado y la pausa funciona.

### H2 · Chat web en la tienda · 8 tickets

| Originales | Nuevos |
|---|---|
| — | WEB01 WEB02 WEB03 WEB04 WEB05 CX01 CX02 CX03 |

**Listo cuando:** una visitante pregunta desde la ficha de un producto, la asesora lo ve con el producto y el carrito, y responde. El p95 del checkout no cambia.

### H3 · Asistente que conversa · 23 tickets

| Originales | Nuevos |
|---|---|
| IA10 IA11 | IA12 IA13 IA14 IA15 IA16 IA17 IA18 IA20 IA21 IA23 IA24 IA25 ADM02 ADM03 ADM04 ADM05 ADM06 ADM18 ADM19 NEG01 NEG02 |

IA10, IA11 e IA24 son pruebas con proveedor real y requieren autorización. Sin el corpus de IA11 no se sube ningún nivel de autonomía.

**Listo cuando:** una nota de voz simulada recibe respuesta en texto a partir de su transcripción; las guías de venta publicadas cambian cómo orienta el bot sin saltarse sus límites; en el chat web las preguntas frecuentes, de producto y de compatibilidad se resuelven solas con fuente comprobable; salud, reclamos y dudas sin fuente llegan a una asesora con resumen; y cada cambio de guion pasa el corpus antes de publicarse.

### H4 · WhatsApp real, supervisado · 6 tickets

| Originales | Nuevos |
|---|---|
| QA02 | IA19 ADM14 ADM20 CX04 MKT03 |

Después Instagram, con respuesta a comentarios y paso a mensaje directo.

**Listo cuando:** un mensaje real llega con el administrador cerrado, se guarda una vez y la respuesta sale por el canal correcto. Una semana en modo sombra antes de automatizar algo.

### H5 · Venta completa · 14 tickets

| Originales | Nuevos |
|---|---|
| SALE03 SALE04 SALE05 SALE07 SALE08 OUT03 OUT04 POS01 POS02 | ADM10 NEG03 NEG04 NEG05 NEG06 |

**Listo cuando:** de la conversación al pago en Wompi de pruebas hay un solo pedido y una sola confirmación ante doble apertura, cambio de stock y evento repetido.

### H6 · Seguimiento, campañas y marketing · 31 tickets

| Originales | Nuevos |
|---|---|
| OUT06 OUT07 POS03 POS04 POS05 TAL02 TAL03 TAL04 OPS06 OPS04 QA03 | MKT01 MKT02 MKT04–13 ADM07 ADM08 ADM09 ADM15 ADM16 ADM17 NEG07 NEG08 |

Orden interno: motor de campañas y convivencia (MKT01, MKT10), disparadores por comportamiento (MKT07), pantallas (ADM07, ADM08, ADM16, ADM17), calendario de temporada (MKT06, ADM15), y al final secuencias, redacción asistida y ofertas.

**Listo cuando:** una clienta recibe el recordatorio de recompra en la semana correcta y puede darse de baja en un mensaje. Desde BSC Admin se arma una campaña de temporada, se envía una prueba al número propio, se programa y sale sola, y su resultado se compara contra un grupo que no la recibió.

### H7 · Medición y salida · 16 tickets

| Originales | Nuevos |
|---|---|
| BI04 BI05 BI08 BI09 BI10 BI11 BI12 BI13 OPS05 QA04 QA06 QA07 QA05 | ADM13 CX08 NEG09 |

Números que deciden si el proyecto funciona: porcentaje de chats resueltos sin asesora, conversión de chat a compra, recompra a 60 y 90 días, y costo de IA por pedido pagado.

### H8 · Ampliación · 3 tickets

POS06 (transportadora conectada), IA22 (reconocer producto por foto) y NEG10 (apartado en showroom).

## 5. Tickets de la ampliación

Las 64 fichas están en `tickets/` y listadas en la sección Ampliación del [índice](../plan/INDICE.md).

| Grupo | Tickets | Qué cubre |
|---|---|---|
| Fundación | F09 | Rutas, pantallas y migraciones por descriptor |
| Canal web | WEB01–04 | Adaptador, widget, contexto de página y carrito, fuera de horario |
| Asistente | IA12–22 | Memoria, conocimiento, redacción con herramientas, autonomía por niveles, multimedia, rutina, perfil de piel, modo sombra, compatibilidad, puerta de publicación, foto |
| Panel | ADM01–17 | Las pantallas de [PANEL](../plan/PANEL.md) |
| Experiencia | CX01–08 | Tarjetas y botones, salida a asesora, proactividad con señal, continuidad entre canales, resumen, herramientas de bandeja, reloj de ventana, calificación |
| Marketing | MKT01–13 | Segmentos, recompra, origen por anuncio, reseña, interés, temporada, disparadores, secuencias, redacción, convivencia, correo, ofertas, contexto |
| Negocio | NEG01–10 | Sustitutos, completar rutina, autoservicio del pedido, contraentrega, puntos, encargos, regalo, cupón por regla, demanda perdida, showroom |

## 6. Campañas y remarketing

### Recetas del constructor

| Receta | Cuándo sale | Ejemplo de mensaje |
|---|---|---|
| Temporada | Fecha del calendario, con anticipación configurable | «Esta Navidad regala piel bonita. Armamos kits desde $X» |
| Recompra | Según la duración del producto comprado | «Hace un mes llevaste tu sérum. ¿Te envío otro antes de que se acabe?» |
| No compraste | Entre 20 y 23 horas después de preguntar o cotizar, dentro de la ventana | «Vimos que te interesó X. ¿Te podemos ayudar con alguna duda?» |
| Carrito o pago fallido | Horas después del intento | «Tu pedido quedó a un paso. Aquí está tu enlace» |
| Bienvenida | Después de la primera entrega | Guía de uso de lo que compró |
| Reactivación | N días sin comprar | Novedades según lo que compraba |
| Puntos por vencer | Días antes del vencimiento | «Tienes X puntos que equivalen a $Y» |
| Cumpleaños | Fecha registrada | Cupón anual |

### Qué permite cada canal

Reglas de Meta según lo conocido a diciembre de 2026. Confirmar contra la documentación vigente antes de abrir H6.

| Canal | Dentro de 24 horas desde el último mensaje de la clienta | Fuera de 24 horas |
|---|---|---|
| WhatsApp | Mensaje libre, sin plantilla | Solo plantilla de marketing aprobada, con permiso previo y cobro por mensaje. Meta limita cuántas promociones recibe cada persona y puede no entregar |
| Instagram | Mensaje libre, incluido el seguimiento automático | No se permite promoción. La etiqueta de agente humano (7 días) es solo para soporte atendido por una persona |
| Correo | Sin ventana | Sin ventana. Requiere autorización de datos y baja |

- Temporada, recompra, reactivación, puntos y cumpleaños salen por WhatsApp con plantilla o por correo. Instagram no se ofrece para esas recetas.
- En Instagram la campaña se hace al revés: publicación, historia o anuncio que invita a escribir, y el asistente atiende cuando la persona abre la conversación.
- Haber comprado no equivale a permiso de marketing. Se pide aparte y se guarda con fecha y origen.
- Un aviso de pedido no lleva promoción. Si la lleva, Meta lo reclasifica como marketing.
- Bloqueos y reportes bajan la calidad del número. Por eso el tope por clienta, el grupo de control y el arranque con audiencias pequeñas.
- Además de Meta aplican la Ley 1581 (autorización de datos) y la Ley 2300 de 2023 (horarios de contacto). El horario y el texto de autorización se validan con criterio legal antes de la primera campaña.

## 7. Alcance actual

La referencia para las ampliaciones, reglas de negocio y piloto es [el plan de producto completo](../plan/ROADMAP-PRODUCCION.md). Se mantiene la integración PHP, la asistencia humana y la marca de la tienda. Los trabajos de calidad, simulación, postventa, retención y atribución son parte de la aceptación.

## 8. Decisiones pendientes

Consultar [decisiones por responsable](../plan/ROADMAP-PRODUCCION.md#6-decisiones-que-debe-registrar-bsc). DeepSeek es el primer proveedor previsto. El acceso a credenciales y la aprobación de campañas son decisiones distintas.

## 9. Cómo continuar

Usar [el reparto por agentes](../plan/AGENTES.md) y comenzar por los casos prioritarios de [atención, privacidad y venta](../plan/PRUEBAS-ADVERSARIALES.md).
