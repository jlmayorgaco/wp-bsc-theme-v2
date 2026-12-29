# Chat BSC · WordPress y WooCommerce

[Probar como clienta con DeepSeek](PROBAR-LOCAL.md#prueba-como-clienta-con-deepseek) · [Coste, verificación y alcance](evidencia/aceptacion/IA10.md) · [Estado y pendientes](evidencia/aceptacion/CIERRE-PRACTICA.md)

[Venta integral P0–P4](plan/VENTA-INTEGRAL.md) · [Pruebas y pendientes de WhatsApp](evidencia/aceptacion/VENTA-INTEGRAL.md)

Última revisión local · [Ensayos con dobles y verificación de salida](operacion/preflight-salida.md) · [Revisión operativa](evidencia/aceptacion/REVISION-OPERATIVA.md)

**[Retomar con Claude Code](CLAUDE.md)** · [Plan de ejecución](plan/README.md) · [Índice de fichas](plan/INDICE.md) · [Recorrido sin conexión](plan/simulador.html) · [Cola, límites y capacidad del chat web](operacion/chat-web.md)

**Para probar hoy** entra en [Chat BSC local](https://bsc.local/wp-admin/admin.php?page=bsc-chat#/conversaciones), selecciona **Datos demo → Abrir tienda demo → Practicar**. Consulta el [recorrido de validación](PROBAR-LOCAL.md), la [evidencia local](evidencia/aceptacion/DEMO-INTEGRADA.md) y la [activación supervisada de Meta](META-ACTIVACION.md).

La meta es una bandeja para Web, WhatsApp e Instagram que permita atender, vender, transferir a una persona y acompañar un pedido. El servicio debe mantener la tienda disponible ante una caída del proveedor. Hoy hay interfaz integrada y componentes locales. Quedan pendientes conexiones, reconciliación de estados y pruebas de operación. La instalación aún no está lista para activar canales reales.

![BSC dentro de WordPress con el menú de las ocho secciones](diseno/wp-admin/menu.png)

## Qué leer según la tarea

| Si necesitas… | Abre |
|---|---|
| Saber qué funciona y qué falta | [Auditoría resuelta por tema y criterios de entrega](plan/ENTREGA.md) · [Resultados por rol](plan/PRUEBAS-ADVERSARIALES.md) |
| Mantener el diseño | [Galería](DESIGN.md) · [Interacción](plan/INTERFAZ.md) · [Pantallas](plan/PANEL.md) · [React en WordPress](plan/APP.md) |
| Ver la demo | [Cómo probar sin afectar la tienda](PROBAR-LOCAL.md) · [Especificación del selector de datos](plan/SIMULACION.md) |
| Integrar o recuperar mensajes | [WhatsApp, Instagram, Web y consola interna](plan/CANALES.md) |
| Ajustar IA, adjuntos y límites | [Asistente y seguridad](plan/ASISTENTE.md) · [Guía comercial](VENTAS.md) |
| Revisar las respuestas del equipo | [Seis situaciones de venta y posventa](conocimiento/README.md) · [Formulario de asesoría personalizada](conocimiento/asesoria.md) |
| Entender el alcance completo | [Plan de producto](plan/ROADMAP-PRODUCCION.md) · [Escenarios de automatización](AUTOMATIZACIONES.md) · [Métricas propuestas](ANALITICA.md) |
| Asignar o revisar un cambio | [Agentes](plan/AGENTES.md) · [Calidad](plan/CALIDAD.md) · [Evidencias](evidencia/README.md) |

## Fuentes técnicas

- [Módulo del tema](../../plugins/bsc-chat/) · [Composición de servicios](../../plugins/bsc-chat/src/Module.php) · [Interfaz](../../plugins/bsc-chat/app/src/index.jsx) · [Estilos](../../sass/plugins/bsc-chat/assets/css/) · [Pruebas PHP](../../plugins/bsc-chat/tests/).
- [Mapa HTTP original](API.md), [OpenAPI base](openapi.yaml), [extensiones](extensiones.openapi.yaml), [reportes](reportes.openapi.yaml) y [contratos por área](contratos/). Verificar el registro efectivo de rutas con [CONTR01](plan/tickets/CONTR01.md).
- [Diagrama](arquitectura.png), [arquitectura inicial](ARQUITECTURA.md), [capas](CAPAS.md), [explorador de casos](capas.html) y [referencia de DeepSeek](DEEPSEEK.md) explican la intención del diseño. [Esquema](esquema.sql) y [analítica SQL](analitica.sql) son propuestas. El instalador debe utilizar las migraciones PHP del módulo.

Las fechas, versiones y métricas de las [propuestas anteriores](historico/README.md) pertenecen a su corte. La guía de continuidad indica qué prevalece ante una contradicción.
