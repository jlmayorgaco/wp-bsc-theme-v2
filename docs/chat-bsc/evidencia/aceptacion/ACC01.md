# ACC01 · Evidencia de accesibilidad

Base Git `2e98cb7` con cambios locales compartidos en MVP2. PHP 8.2.29, Playwright 1.59.1, Chromium. No hay commit de esta entrega.

## Resultado

WEB02 pasó 47/47 antes y después de la corrección. El campo del chat no exponía `aria-invalid` ni una descripción asociada cuando se rechazaba marcado. Se corrigió el JS servido directamente por Widget.php para asociar el aviso y retirar la asociación al editar. La prueba de regresión verifica el aviso, foco, descripción y limpieza.

ACC01 pasó 24/24 en los proyectos mobile, tablet y desktop. Los tamaños explícitos fueron 1366 × 768, 390 × 844 y 320 × 640. La tienda se montó con PHP y funciones WordPress/WooCommerce simuladas. El panel utilizó la carcasa de WordPress local y el proceso PHP sintético de SIM04. La práctica web aceptó preguntas, compra como invitada, cotización, confirmación, dirección ficticia y pago aprobado por Supervisión. Después se solicitó atención humana y la asesora tomó el hilo. El ensayo verificó que no hubo solicitudes externas ni escrituras en la tienda.

El recorrido guiado del panel usa Tab y Enter para los pasos de compra. El recorrido conversacional usa controles de Playwright para cambiar rol y escribir. La tienda verifica apertura, envío y cierre con teclado. La prueba inicial con una carcasa Woo incompleta falló por la fixture. Se completaron sus funciones antes de la ejecución válida.

## Verificación

```powershell
npx --no-install playwright test tests/e2e/smoke/bsc-chat-acc01.spec.js --workers=1 --retries=0 --output=.git/bsc-chat-local/play-acc01 --reporter=list
npx --no-install playwright test tests/e2e/smoke/bsc-chat-web02.spec.js --project=desktop --workers=1 --retries=0 --output=.git/bsc-chat-local/play-acc01 --reporter=list
node docs/chat-bsc/plan/tablero.cjs check
git diff --check
```

El tablero devolvió código 1 por cobertura OpenAPI incorrecta con Search_order ausente. `git diff --check` devolvió 0. La discrepancia pertenece a los cambios compartidos y queda pendiente de revisión del coordinador.

## Límites y reversión

No se comprobó un lector de pantalla real, zoom de navegador al 200 %, orientación física ni una instalación WordPress en ejecución. Los anuncios únicos requieren validación con lector real. El ancho de 320 px y la emulación de movimiento reducido ofrecen cobertura parcial. La prueba de compra usa dinero y datos sintéticos.

Si aparece una regresión, retirar únicamente el cambio de asociación del error en widget.js y volver a probar WEB02 y ACC01. Conservar datos, permisos y cambios de otros trabajos. Requiere revisión independiente antes del cierre.
