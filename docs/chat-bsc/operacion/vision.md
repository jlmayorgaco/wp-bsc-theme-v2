# Visión de productos

La revisión de fotos requiere modo supervisado, `BSC_CHAT_VISION_ENABLED`, credencial de servidor `BSC_CHAT_GEMINI_KEY`, acceso a medios de Meta y presupuesto explícito. El flujo de IA31 solicita permiso antes de descargar y analizar. Si falta permiso, configuración o presupuesto, se conserva la alternativa de atención humana.

`GeminiMediaAnalyzer` usa `Secrets::get('gemini')` mediante inyección desde el módulo. El destino HTTPS pertenece a Google y no admite URL configurables. El modelo predeterminado es `gemini-3.5-flash-lite`. La lista cerrada admite también `gemini-3.8-flash`. Se pueden pasar como cuarto argumento del constructor tras la clave, el transporte y el límite de bytes. Una selección inválida falla al construir el adaptador.

Google documenta entrada de imágenes y salida estructurada en las fichas de [Flash-Lite](https://ai.google.dev/gemini-api/docs/models/gemini-3.5-flash-lite) y [Flash](https://ai.google.dev/gemini-api/docs/models/gemini-3.8-flash). El [contrato REST](https://ai.google.dev/api/generate-content) define `generateContent`, y la [guía de imágenes](https://ai.google.dev/gemini-api/docs/image-understanding) describe la entrada inline.

La respuesta solo contiene candidatos, confianza y señal de riesgo. El texto libre de la imagen se descarta. El catálogo debe confirmar los candidatos antes de mostrarlos. Una señal de riesgo deriva a una persona. El modelo carece de herramientas y no verifica pagos. La confianza es una estimación del modelo, sin calibración clínica ni garantía de identificación. Las instrucciones impresas en una imagen pueden influir en la salida, por lo que se mantienen las validaciones y la comprobación de catálogo.

`php plugins/bsc-chat/tests/run.php IA90` verifica el contrato HTTP con un transporte falso, errores y respuestas dudosas. IA31 cubre permiso y alternativas con dobles y requiere su base de datos desechable para la parte integrada. No se efectuaron llamadas a Google. La disponibilidad por cuenta, las tarifas y la calidad real requieren validación operativa antes de habilitar producción. Si falla una llamada con resultado incierto, se conserva la reserva de gasto según IA31.

## Instagram

WhatsApp conserva el identificador de medio y lo resuelve después del permiso. Instagram entrega una URL temporal en el adjunto, pero el contrato actual descarta esa URL y rechaza referencias de voz de Instagram al reconstruir el evento. Por ello las fotos y los audios de Instagram requieren atención humana. El sistema conserva únicamente el tipo de adjunto. Habilitar análisis futuro requiere diseñar el almacenamiento cifrado y la caducidad de referencias, autorización y validación de origen antes de descargar.

`php plugins/bsc-chat/tests/run.php IA91` verifica firmas sintéticas válidas y alteradas, clasificación de foto y audio, y ausencia de URL en los metadatos. IA90 también rechaza campos adicionales, incluidos precios y pagos, y respuestas con varios candidatos del proveedor.

## Presupuesto compartido

`MediaUsageStore` reserva primero en la admisión global diaria y mensual y luego en el libro de uso. La admisión multimedia omite los contadores de frecuencia porque el flujo ya comprueba el ritmo del adjunto. La conciliación ajusta la misma reserva global al consumo registrado. Los fallos inciertos conservan el importe reservado. Una operación solo puede conciliarse desde la instancia que la reservó. Si falla el segundo registro por excepción, la cuota queda comprometida para revisión. Un rechazo explícito concilia la admisión sin llamada al proveedor.

IA92 comprueba con dobles la propiedad, los duplicados, los límites y las reservas inciertas. IA26 incluye comprobaciones sobre MySQL desechable para la conciliación global, voz y duplicados. Requiere las variables de un entorno de pruebas autorizado. Reiniciar un proceso entre reserva y conciliación puede dejar una reserva pendiente. Revisar el libro antes de cualquier ajuste manual.
