# Contrato de interfaz de Chat BSC

[Galería de referencia](../DESIGN.md) · [Mapa de secciones](PANEL.md) · [Código de la aplicación](APP.md) · [Casos por rol](PRUEBAS-ADVERSARIALES.md)

## Plantilla estable

- El ancho se calcula sobre el contenido real de WordPress después del menú y avisos. Respetar el menú de 160 px, plegado de 36 px y el control móvil nativo. Mantener barra superior y avisos utilizables. Evitar estilos que afecten al escritorio WP, tienda u otros módulos.
- Cabecera rosa compartida de 58 px o 52 px en el formato reducido. Secciones a la derecha según permisos, sin segunda barra fija de pestañas. En escritorio ofrecer el acceso directo a Inicio desde la bandeja y a Conversaciones desde el resto del panel. Indicar la sección activa y cerrar el menú con Escape devolviendo el foco.
- Las vistas locales usan enlaces en escritorio y un selector cuando falta espacio. Conservar sus rutas, el historial del navegador y los borradores del chat al volver. Los cambios en la cola de atención deben poder actualizar la cabecera sin reconstruir formularios ni volver a consultar informes.
- Mostrar modo y pausa según permisos. Estado desconocido muestra «Consultando estado». Indicar canal, cuenta y entorno antes de cambiar una pausa.
- Al entrar a Conversaciones mostrar cola, selección y contexto suficiente. Nunca tomar automáticamente por abrir. Las acciones menos frecuentes viven en el menú de la conversación. Venta se abre bajo demanda. No cargar pedidos de fondo si está cerrada.
- Separar borradores de Respuesta y Nota por identidad autorizada, hilo y revisión en memoria. No persistir contenido personal en almacenamiento del navegador. Un acuse afecta solo al texto enviado. El historial se desplaza por separado de la lista. Conservar la posición si llega otro mensaje mientras se lee.
- Las acciones de escritura incluyen versión, llave de idempotencia y explicación del estado. Diferenciar En cola, Enviado, Entregado, Fallido y Por confirmar. Inhabilitar con razón si falta permiso, ventana, titularidad o certeza.
- Títulos breves, etiquetas visibles, controles táctiles de referencia de 44 px, foco distinguible y orden lógico. Evitar colocar una barra de ayuda y métricas sobre cada hilo. Ubicar lo secundario en detalles o Inicio.

## Contrato del selector previsto

Tienda y Datos demo son fuentes de datos. Supervisado, apagado o simulado describen el estado del bot. Separar ambos conceptos. El [selector de SIM03](SIMULACION.md) debe estar disponible con teclado y conservar un indicador textual en 320 px. Ninguna transición concede permisos, cambia el modo de producción o reutiliza una petición iniciada en otra fuente.

## Recorridos de aceptación

1. **Escritorio y tableta.** Probar 1440 × 900, 1366 × 768, 1120 px y 768 × 1024 con avisos, menú nativo expandido y plegado. Abrir y cerrar Venta sin perder texto. En 1366 × 768 reservar al menos 45 % del alto al historial en la conversación normal y con envío incierto.
2. **Móvil.** Probar 390 × 844, 390 × 570 y 320 × 640, además de zoom 200 %. En 390 × 844 aplicar el mismo mínimo del 45 %. Con teclado real y cuatro líneas mostrar acción de envío y permitir leer el último turno sin desplazamiento lateral. Usar Atrás, Escape y Volver y verificar foco y borrador.
3. **Red y estados.** Simular carga lenta, respuesta vacía, sin resultados, 401, 403, 409, 429, 503 y pérdida de acuse. No presentar éxito hasta comprobarlo. No permitir que una respuesta anterior devuelva datos revocados.
4. **Accesibilidad.** Completar búsqueda, toma, respuesta, nota, edición de combo y cierre con teclado. Verificar lector de pantalla, avisos de cambios sin repetir todo el historial, contraste y movimiento reducido. Ningún atajo intercepta escritura.
5. **Roles.** La clienta observa exclusivamente su conversación pública. La asesora ve su equipo. Supervisión puede revisar según alcance. Practicar se identifica en cabecera y dentro del resultado. Denegar a quien no tenga permiso, también en REST.

UX01–14, ACC01, QA08 y QA10 son referencias de trabajo. La aceptación final se hace con personas además de automatización.
