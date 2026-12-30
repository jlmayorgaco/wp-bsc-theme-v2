# Cumpleaños y cupón anual

Cada sección `@@` es un texto aparte que elige `PlanBirthday`. Marcadores: `code` (código del cupón que ya emitió la tienda, solo en `greeting` y `benefit`), `expires` (fecha de vencimiento del cupón, por ejemplo `17 de junio de 2026`, solo en las mismas dos secciones) y `date` (día y mes que dijo la persona, por ejemplo `15 de marzo`, solo en `saved`). Ninguna sección dice el porcentaje ni el tipo del descuento: eso lo define el cupón de la tienda y aquí no se repite. Ninguna sección pide el año de nacimiento. Estas líneas no se envían.

@@ ask_date
Si quieres participar en el beneficio de cumpleaños, cuéntanos solo el día y el mes, por ejemplo 15 de marzo. Es voluntario y no necesitamos el año.
@@ saved
Listo, anotamos tu cumpleaños: {{date}}. Solo guardamos el día y el mes.
@@ unclear
No logramos entender la fecha. Escríbela con el día y el mes, por ejemplo 15 de marzo.
@@ greeting
Feliz cumpleaños de parte de BSC. Tu cupón de cumpleaños es {{code}} y vence el {{expires}}.
@@ benefit
Tu cupón de cumpleaños es {{code}} y vence el {{expires}}.
@@ used
Tu cupón de cumpleaños de este año ya se usó.
@@ expired
Tu cupón de cumpleaños de este año ya venció.
@@ none
Por ahora no tienes un cupón de cumpleaños vigente.
