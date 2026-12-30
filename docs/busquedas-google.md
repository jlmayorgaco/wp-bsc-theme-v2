# BSC · Cómo comprobar el tráfico de búsqueda

El visor local y la herramienta de consola procesan CSV de la propiedad de Bubbles Skin Care. Funcionan sin iniciar sesión, cargar etiquetas ni enviar archivos. Necesitan las exportaciones de la propiedad para obtener cifras reales. Una etiqueta de verificación en la portada no demuestra que una cuenta de BSC conserve el acceso.

## Recuperar la propiedad

1. En [Search Console](https://search.google.com/search-console), revisar el dominio bubblesskincare.com y el prefijo https://bubblesskincare.com/ con una cuenta corporativa. Comprobar quién conserva la propiedad verificada y dar al equipo el mínimo acceso necesario. Registrar el responsable y el respaldo en un lugar privado. Si ya existe una propiedad con historial, recuperar el acceso antes de plantear otra. Si hace falta [verificar la propiedad](https://support.google.com/webmasters/answer/9008080?hl=es), coordinarlo con quien administre el dominio.
2. Revisar incidencias, acciones manuales, indexación e historial del índice wp-sitemap.xml y sus mapas secundarios. Registrar la última lectura, los errores y las páginas detectadas. Confirmar que el XML publicado empieza con la declaración sin bytes previos. Verificar la caché y el archivo robots.txt del servidor antes de volver a enviar el mapa.
3. En la [inspección de URL](https://support.google.com/webmasters/answer/9012289?hl=es), comparar el estado registrado y la prueba publicada, la fecha del último rastreo, el permiso de indexación y las direcciones canónicas declarada y elegida. Empezar por [portada](https://bubblesskincare.com/), [Skin Care](https://bubblesskincare.com/product-category/group-skin-care/), [segunda página de tónicos](https://bubblesskincare.com/product-category/group-skin-care/sk-rutina/sk-rutina-s4-tonicos/page/2/) y [345 Relief Cream](https://bubblesskincare.com/product/crema-345-relief-dr-althea/). Confirmar el stock y la paginación vigentes. Una respuesta HTTP 200 no confirma que Google haya indexado la página.

## Comparar dos periodos

1. Abrir **Busquedas-BSC.html** como archivo local. Introducir el último día completo sin datos preliminares en [Rendimiento de la búsqueda web](https://support.google.com/webmasters/answer/7576553?hl=es). El visor calcula dos intervalos consecutivos de 28 días. Usar días de Google en hora del Pacífico, incluidos ambos extremos. Si la última fecha definitiva fuera el 26 de diciembre de 2026, los intervalos serían del 1 al 28 de noviembre y del 29 de noviembre al 26 de diciembre. En ese ejemplo, el corte siguiente terminaría el 23 de enero de 2027.
2. [Descargar CSV](https://support.google.com/webmasters/answer/12919797?hl=es) de cada intervalo por separado, con agrupación diaria, las cuatro métricas y la misma propiedad, tipo Web y filtros. Evitar filtros por consulta para conservar el total del gráfico. Descomprimir por separado en dos carpetas privadas fuera de la raíz web y del repositorio. No incluir los CSV en tickets.
3. Seleccionar en cada campo los CSV originales de fechas del gráfico, consultas, páginas, dispositivos y filtros. Se admiten encabezados españoles o ingleses, UTF-8, separador coma, punto y coma o tabulador, fechas AAAA-MM-DD y día/mes/año con encabezado Fecha. Si un archivo usa otro esquema, exportar de nuevo sin editar las cifras. El visor identifica las tablas por cabecera, compara los filtros presentes y rechaza páginas fuera del dominio de BSC. Confirmar manualmente la propiedad, los filtros y la fecha efectiva de cada descarga.
4. Elegir **Comparar periodos**. Si falta un día, el visor identifica las fechas ausentes y omite los cambios. Sin un desglose se conserva el total del gráfico. Registrar las lagunas y el siguiente corte propuesto. Si falta historial, conservar la fecha desde la que se dispone de datos y repetir cuando haya 56 días completos.
5. Contrastar el cambio en clics con el de impresiones y CTR por dispositivo. Revisar en el CSV original los registros de páginas que perdieron más clics. La primera fila es el encabezado. Si bajaron las impresiones, inspeccionar indexación, intención y demanda. Si se mantuvieron, comparar título, presentación, precio, competencia y posición. Validar el paso de clic a visita consentida, bolsa, inicio de pago y cobro real por separado. No atribuir causalidad a un solo cambio.

El comparador acepta la cabecera «Filtrar» y la modalidad «Web (basada en texto)» de las exportaciones en español. Comprueba que los dos cortes usen la misma modalidad. Si uno indica solo «Web», descarga ambos con el mismo tipo de búsqueda antes de comparar.

## Interpretación y límites

- Los totales salen de las fechas del gráfico. El CTR se calcula con la suma de clics dividida por la suma de impresiones. La diferencia de CTR se expresa en puntos porcentuales. La posición se pondera por impresiones y puede variar por el redondeo de origen. Una posición numérica menor es mejor. Los ceros de tráfico no producen una posición inventada.
- La marca se refiere a la tienda. «Bubbles Skin Care» y sus variantes se separan de «BSC» o «Bubbles» sin contexto. El grupo sin mención de BSC incluye consultas genéricas y marcas de proveedores. Los términos no se reproducen en el resumen. Esta clasificación local se debe contrastar con el equipo.
- Las consultas omitidas y los límites de filas pueden explicar que el desglose no coincida con el gráfico. La cobertura expresa el porcentaje de clics e impresiones visible en las filas de consulta. Las páginas pueden sumar más impresiones que el gráfico al agruparse por URL. Una página que falta en una tabla no equivale a una página con cero clics. Consultar [discrepancias](https://support.google.com/webmasters/answer/17010575?hl=es) y [agrupación de datos](https://support.google.com/webmasters/answer/17011259?hl=es-CO).
- La comparación de páginas exige la misma URL en ambos archivos. Un cambio de dirección, una redirección o una variante de la canónica requieren revisión aparte. Los resultados de muestra se identifican como simulados y solo se generan al pedir el ejemplo.
- El informe no conserva los términos ni las URL. Las referencias a las filas permiten identificar los registros a quien tenga los originales. Conservar CSV, informe y copias impresas en un espacio privado. Usar **Limpiar** al terminar.

## Comprobación técnica

Con Node desde la raíz del tema, la misma lógica funciona sin navegador ni paquetes externos.

```powershell
node tools/bsc-search-console.cjs --fechas 2026-12-26
node tools/bsc-search-console.cjs --fin 2026-12-26 "D:\Privado\Anterior" "D:\Privado\Actual"
node tools/bsc-search-console.cjs --visor | Set-Content -Encoding utf8 "D:\Privado\Busquedas-BSC.html"
node --test tests/search-console.test.cjs
```

El primer comando calcula fechas y el segundo imprime el resumen JSON. El tercero genera una copia del visor para abrir sin conexión. Los recorridos en tests/e2e/regression/search-console.spec.js usan archivos ficticios y verifican la ausencia de solicitudes externas. El visor y las herramientas quedan fuera del paquete de ejecución del tema.
