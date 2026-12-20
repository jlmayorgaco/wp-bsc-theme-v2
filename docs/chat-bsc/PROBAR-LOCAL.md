# Probar Chat BSC sin contactar clientes

## Exploración segura

- [Abrir el simulador documental](plan/simulador.html) para recorrer historias ficticias sin instalar el módulo. Verificar con `node docs/chat-bsc/plan/probar-simulador.cjs`.

- En una instalación ya configurada en simulación, abrir BSC → Chat BSC → Conversaciones sin seleccionar un hilo. «Abrir demostración» carga ocho conversaciones en memoria. Es una muestra de la bandeja. Las otras áreas conservan el origen de datos de la instalación.

- Asistente → Campo de pruebas tiene controles propios de simulación. El [selector general de datos demo](plan/SIMULACION.md) todavía es trabajo pendiente.

## Pruebas locales de desarrollo

Desde la raíz del tema, usar el [banco de pruebas](plan/CALIDAD.md) y los [ensayos por rol](plan/PRUEBAS-ADVERSARIALES.md). PHP 8.2 con mbstring, Node y Chromium deben estar disponibles. Los scripts de ensayo aceptan `BSC_PHP` y `BSC_WP_ROOT` debe apuntar a la raíz de WordPress si la estructura difiere. No guardar contraseñas ni tokens en la documentación.

## Recorrido técnico anterior de MVP01

**Solo para una copia desechable, aislada y sin datos reales.** El [CLI local](../../tools/bsc-chat-local-demo.php) modifica usuarios, carrito, pedidos y eventos de la base configurada. `preparar` establece un acceso de prueba predecible. No ejecutarlo sobre una copia con información de producción. Verificar antes el dominio de prueba, los mu-plugins de Local, el aislamiento de red y el bloqueo de correo y analítica. Eliminar la copia desechable al finalizar según el proceso de pruebas.

El procedimiento original usaba Local, una sesión de asesora y otra privada de clienta. `php tools/bsc-chat-local-demo.php` acepta los subcomandos siguientes. No forman parte de la instalación prevista ni se ejecutan para preparar un relevo.

| Paso | Observación esperada en el entorno desechable |
|---|---|
| `preparar` | Crea la cuenta de prueba y producto MVP01, restablece el carrito. Abrir el producto desde la sesión ficticia. |
| Chat Web | Saludar, cotizar, tomar el chat, revisar la bolsa y solicitar un enlace. Registrar fallos de confirmación y enlaces. No introducir dinero ni medios de pago. |
| `pedido` y `pagar <id>` | Crea un pedido y simula un evento de pago. No prueba Wompi ni checkout real. |
| `guia <id>` y `entrega` | Simula guía, adelanta el reloj y ejecuta seguimiento. No prueba un despacho real. |
| `estado [id]` | Inspeccionar solo datos de la copia sintética. No publicar cookies, pantallazos con identidad ni claves. |

El ensayo `bsc-chat-mvp.spec.js` con `BSC_MVP_LIVE=1` sí modifica el sitio local. Evitarlo en el flujo normal. Los subcomandos `apagar` y `encender` renombran un mu-plugin, y no restauran los cambios de datos. Mantener separado el bloqueo de salidas de Local.

## Compilación para desarrollo

Un solo comando compila y valida todo el tema. Desde la carpeta del tema:

`npm run check`

Ejecuta estos pasos en orden y se detiene en el primero que falle, con un mensaje que dice cuál fue:

1. `compile:css`: compila `sass/` a los CSS y mapas versionados.
2. `build:app`: compila la app React del chat (`app.js`).
3. `build:chat-copy`: regenera `plugins/bsc-chat/generated/copy.php` a partir de los textos.
4. `lint`: todos los `lint:*` (codificación, URLs locales, estilos en línea, JS, SCSS, Stylelint, CSS, app y textos sincronizados, PHP).

Como los pasos 1 a 3 reescriben archivos versionados, después de ejecutarlo revisa `git status` y guarda juntos el fuente y su salida.

Reglas que conviene recordar:

- **Nunca edites un `.css` a mano.** Cada CSS del tema nace de un `.scss` en `sass/` con la misma ruta (`sass/admin/bsc-products.scss` → `admin/bsc-products.css`). Si lo editas a mano, el siguiente `compile:css` borra el cambio y `lint:css-build` falla.
- **Un CSS nuevo necesita su `.scss`.** Crea la entrada en `sass/` con la misma ruta. Las únicas excepciones están en `ignoredCssOutputs` de `tools/check-css-build-sync.js` (`style-rtl.css` y los dos archivos minificados de terceros en `vendor/`).
- `compile:css` compila todas las entradas. Si solo trabajas en una, `npx sass sass/<ruta>.scss <ruta>.css --source-map --style=expanded` compila únicamente esa.
