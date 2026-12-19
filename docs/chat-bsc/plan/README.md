# BSC Chat · Plan de ejecución

Revisión del 18 de diciembre de 2026. **Para continuar el proyecto empezar por el [roadmap](ROADMAP.md)**, que ordena el trabajo en hitos, y por el [panel de administración](PANEL.md). **174 tickets (104 originales y 70 de la ampliación), 18 olas de dependencia y 39 operaciones de la API base asignadas.** Siete tickets requieren una comprobación externa o de publicación. El resto se puede desarrollar localmente con dependencias completas y datos de ensayo. El volumen de partida es de 30 chats diarios. No hay medición del servidor de producción.

[Roadmap por hitos](ROADMAP.md) · [Panel de Chat BSC](PANEL.md) · [Índice de los 174 tickets](INDICE.md) · [Coordinación y prompts para agentes](AGENTES.md) · [Calidad y pruebas](CALIDAD.md) · [Contrato visual](INTERFAZ.md) · [Revisión de integración](REVISION.md) · [Backlog para herramientas](backlog.json)

## Producto y primera entrega

La primera entrega útil es una **bandeja supervisada**. Una asesora ve el canal, distingue una pregunta de compra de una incidencia, recibe una sugerencia con datos de la tienda y toma el chat sin que el bot vuelva a intervenir. Se demuestra sin credenciales reales. El comercio completo llega después. WordPress, WooCommerce, Wompi y Talleres siguen siendo las autoridades de sus datos. El asistente en PHP pertenece al tema. No hay servicio Node permanente.

| Fase | Tickets | Resultado que hay que demostrar |
|---|---:|---|
| P0 · Fundación | 12 | Módulo apagado por defecto, pruebas repetibles, persistencia, accesos y límites de confianza |
| P1 · Atención supervisada | 41 | Dos canales simulados, bandeja móvil y escritorio, conversaciones y notas separadas, traspaso concurrente, DeepSeek simulado, asesoría y control de salida. Integrar con [OPS03](tickets/OPS03.md) y validar con [QA01](tickets/QA01.md) |
| P2 · Venta en la tienda | 8 | De una selección confirmada al carrito Woo, checkout, verificación de identidad y pago único. [SALE08](tickets/SALE08.md) |
| P3 · Servicio y fidelización | 21 | Despacho, entrega, talleres y kit, campañas consentidas, cumpleaños, puntos, encargos y recompra. [OPS04](tickets/OPS04.md) y [QA03](tickets/QA03.md) |
| P4 · Medición y operación | 16 | Evidencia de origen, inversión, cobros y reportes. Privacidad, carga, recuperación y apagado. [OPS05](tickets/OPS05.md), [QA04](tickets/QA04.md) y [QA07](tickets/QA07.md) |
| P5 · Ensayos externos | 6 | Evaluar proveedor, canales y pasarelas en pruebas autorizadas. [QA05](tickets/QA05.md) audita el paquete y prepara el piloto. [POS06](tickets/POS06.md) habilita una transportadora solo con contrato probado |

Las fases indican entregas. Las olas indican qué se puede desarrollar al mismo tiempo. Iniciar BI01 y captura de hechos tan pronto estén disponibles sus dependencias. Los controles de permisos y privacidad preceden a cualquier contacto real. La integración externa de transportadora es independiente del piloto con guía manual. Abrir un canal por vez, primero con revisión de asesora y un límite de gasto. Ningún ticket autoriza operar en producción.

## Primer reparto

| Responsable sugerido | Ficha independiente | Entrega |
|---|---|---|
| Agente PHP | [F01](tickets/F01.md) | Carga sin efectos secundarios e interruptores |
| Agente de pruebas | [F02](tickets/F02.md) | Runner, transporte falso y reloj fijo |
| Agente de contratos | [F03](tickets/F03.md) | Tipos, puertos mínimos y prueba de capas |
| Agente de inventario | [F07](tickets/F07.md) | Qué está instalado, qué está pendiente y qué existe solo en el árbol local |
| Agente de interfaz | [F08](tickets/F08.md) | Matriz de pantallas y datos de ensayo |

Con dos agentes empezar por F02 y F03. El tercero toma F01. Los agentes no necesitan leer el proyecto completo. Cada ficha enlaza sus contratos, delimita archivos y exige evidencia. Después de integrar una ficha, consultar otra vez el tablero. La siguiente puede quedar libre antes de que termine la ola.

```powershell
node docs/chat-bsc/plan/tablero.cjs check
node docs/chat-bsc/plan/tablero.cjs next
node docs/chat-bsc/plan/tablero.cjs show F02
```

## Qué existe y qué queda pendiente

- El simulador de WordPress en `plugins/bsc-chat-demo/` sigue independiente. El módulo `plugins/bsc-chat/` es el objetivo pendiente. No activar el simulador en producción.
- La referencia PHP de pruebas se conserva en `tests/bsc-chat-reference/` del tema y en `BSC/referencia-php/` del ZIP. Permite comprobar localmente el clasificador, la venta, las reglas de traspaso y el informe sintético. No registrar su autoloader en WordPress. El nuevo ensayo de DeepSeek exige una activación explícita.
- [Contratos REST](../API.md), [OpenAPI](../openapi.yaml), [13 tablas de chat](../esquema.sql) y [6 tablas de medición](../analitica.sql) son propuestas para implementar y validar con migraciones. Ninguna tabla se crea al leer o verificar el plan.
- La [arquitectura](../ARQUITECTURA.md), [capas](../CAPAS.md), [ventas](../VENTAS.md), [seguimiento](../AUTOMATIZACIONES.md), [analítica](../ANALITICA.md) y [galería](../README.md) aportan detalle funcional. En caso de discrepancia aplicar [las decisiones de revisión](REVISION.md), registrar el cambio de contrato y actualizar su prueba antes de desarrollar consumidores.
