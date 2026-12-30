# Guía de certificación física de checkout móvil

Esta lista complementa las pruebas automatizadas con equipos físicos. No registra datos de clientes ni autoriza compras de producción. Ejecutar aprobación, rechazo o interrupción únicamente con una tienda de ensayo y credenciales de sandbox; sin sandbox disponible, detener el recorrido antes de pagar.

## Registrar antes de probar

Completar una fila por equipo. Anotar la versión de la aplicación y la ruta de apertura (Instagram → navegador integrado, Safari o Chrome). No capturar nombre, teléfono, correo, dirección, código de pedido, token, URL de pago ni información bancaria.

| Fecha y hora local | Entorno y commit publicado | Equipo / modelo | Sistema y versión | Aplicación / versión | Ruta y navegador abierto | Resultado / referencia sintética |
|---|---|---|---|---|---|---|
| Pendiente |  |  |  | Instagram | Instagram → destino |  |
| Pendiente |  |  |  | Safari | Safari directo |  |
| Pendiente |  |  |  | Instagram | Instagram → destino |  |
| Pendiente |  |  |  | Chrome | Chrome directo |  |

## Recorrido

Usar un producto de ensayo disponible y valores ficticios admitidos por el entorno. Repetir los pasos 1–7 como invitado y con una cuenta de ensayo recurrente; usar otra dirección de envío solo en el caso indicado. No completar ni conservar información de personas reales.

1. Abrir la ficha desde Instagram y agregar el producto. Confirmar que “Pagar” permanece visible y que la bolsa conserva producto y cantidad.
2. En checkout, probar autocompletado del dispositivo para nombre, correo, celular y dirección. Confirmar que los valores quedan en los campos correctos. Mantener el código postal vacío.
3. En el caso de dirección alternativa, activar “Enviar a otra dirección”, completar campos de envío sintéticos y confirmar que el resumen recalcula el costo con esa dirección. Desactivarla y confirmar que vuelve a usar la dirección de facturación.
4. Provocar errores de formato de correo y celular. Confirmar mensaje junto al campo, foco en el primer error y que todavía no se envió el formulario. Corregir los campos y comprobar que el error desaparece.
5. Cambiar departamento y ciudad. Esperar el recálculo antes de pagar. Interrumpir una respuesta de recálculo si la tienda de ensayo lo permite; verificar que aparece una acción para reintentar y que no se crea un pedido.
6. En sandbox, iniciar Wompi y probar aprobación, rechazo e interrupción por separado. Confirmar retorno al pedido correcto. La pantalla de retorno por sí sola no demuestra pago: comprobar el estado actualizado por el servidor. Para reintentar, reutilizar el mismo pedido elegible y verificar que no se inicia otro cobro en paralelo.
7. Repetir desde Instagram y desde el navegador directo. Anotar solo resultado, etapa y referencia sintética del ensayo.

## Cierre y evidencia

- Guardar fecha, versiones y resultado de cada fila; distinguir claramente equipo físico de emulación.
- Registrar fallos por etapa (`form_validation`, `city_load`, `order_review`, `order_submission` o la respuesta visible de pago) sin copiar texto que contenga información personal.
- Adjuntar únicamente capturas recortadas y anonimizadas del comportamiento de interfaz. No adjuntar URLs de retorno, formularios llenos, transacciones ni datos bancarios.
- Una fila vacía o una emulación no certifica un dispositivo físico. Los escenarios de compra se consideran completos solo cuando la prueba controlada verifica estado del pedido en servidor.

## Cobertura automatizada local de esta revisión

La suite `checkout-autofill.spec.js` usa campos y valores ficticios; comprueba invitado, cliente recurrente, pistas de autocompletado, dirección alternativa y conservación de valores. `checkout-review.spec.js` cubre bolsa, transporte, errores de recálculo y validación de checkout sin enviar pedidos. `checkout-analytics.spec.js` cubre señales sintéticas de retorno Wompi sin invocar el proveedor. Ninguna de estas suites sustituye las cuatro filas físicas ni acredita una transacción aprobada.
