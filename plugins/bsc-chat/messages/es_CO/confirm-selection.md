# Cierre conversacional con aprobación explícita

Cada sección `@@` es un texto aparte que elige `AssistCheckout` según el resultado de `ConfirmSelection`. Marcador: `options`, la lista de líneas que arma el servidor con `[[name:REF]]` y `[[price:REF]]` (nombre y precio salen del resultado de herramienta, nunca de este archivo). Ninguna sección promete precio, existencias, plazo ni envío por su cuenta, y todas pasan por el `GroundingGuard` (la prueba lo comprueba). `suggestion` y `selection` son rótulos internos que acompañan al borrador cuando la autonomía es de sugerencia: no se envían a la clienta.

@@ confirm
Esto es lo que entendí:

{{options}}

El envío se calcula aparte.

¿Lo confirmo así? Si estás de acuerdo, respóndeme que sí y una asesora te comparte el enlace de compra.
@@ repriced
El precio de algo que cotizamos es otro hoy. Así quedaría con el precio de hoy:

{{options}}

El envío se calcula aparte.

¿Lo confirmo así?
@@ approved
Perfecto, dejo tu selección lista. Una asesora te comparte el enlace de compra por aquí.
@@ duplicate
Tu selección ya quedó aprobada. Una asesora te comparte el enlace de compra por aquí.
@@ ask
¿Me confirmas qué productos y cuántas unidades quieres llevar?
@@ ask_options
¿Me confirmas qué quieres llevar? Esto es lo que tengo cotizado:

{{options}}
@@ ambiguous
Para ese producto tengo más de una presentación. ¿Cuál prefieres?

{{options}}
@@ expired
La cotización anterior ya no está vigente. Si quieres, la preparamos de nuevo: cuéntame qué productos y cuántas unidades quieres.
@@ outdated
Tu cotización se actualizó desde que te la mostré. Esto es lo que tengo ahora:

{{options}}

El envío se calcula aparte.

¿Seguimos con esto?
@@ stock
Ya no puedo confirmar esto como lo cotizamos:

{{options}}

Una asesora te ayuda a elegir otra opción.
@@ suggestion
Sugerencia:
@@ selection
Selección confirmada por la clienta:

{{options}}

El enlace de compra lo prepara y lo confirma una asesora.
