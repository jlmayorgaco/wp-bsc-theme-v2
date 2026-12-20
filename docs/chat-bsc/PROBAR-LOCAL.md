# Probar el chat de BSC en local

Todo es simulado: nadie paga, no se llama a Wompi y los correos no salen del equipo.

## Antes de empezar

1. Abre Local y enciende el sitio `bsc`.
2. Abre una terminal en la carpeta del tema y corre este comando. Deja lista a la clienta y el producto:

   ```
   "C:\Users\walla\AppData\Roaming\Local\lightning-services\php-8.2.27+1\bin\win64\php.exe" tools/bsc-chat-local-demo.php preparar
   ```

   En esta guía lo llamamos `demo`. Cada vez que veas `demo pagar 123`, escribe el comando de arriba y cambia `preparar` por `pagar 123`. Repite `demo preparar` al empezar cada vuelta: vacía el carrito de la clienta.

Necesitas **dos ventanas**: una normal, con tu sesión de administradora (la asesora), y una **privada** para la clienta.

## Qué abrir

| Quién | Enlace |
|---|---|
| Clienta, inicio de sesión | https://bsc.local/wp-login.php |
| Clienta, producto | https://bsc.local/product/serum-demo-mvp/ |
| Asesora, conversaciones | https://bsc.local/wp-admin/admin.php?page=bsc-chat#/conversaciones |

Clienta: usuario `con04-clienta`, contraseña `Prueba-BSC-2026`.

## Paso a paso

**1. La clienta saluda y pregunta.** En la ventana privada inicia sesión y abre el producto. Toca el botón del chat y escribe:

- `Hola` → responde que es la asistente virtual.
- `¿Tienen serum demo mvp?` → dice el precio ($50.000) y que está disponible.

**2. Pide comprar.**

- `Quiero comprar serum demo mvp` → te pide confirmar la selección.
- `sí` → dice que una asesora le comparte el enlace.

**3. La asesora envía el enlace.** En tu ventana normal, abre Conversaciones y entra al chat más reciente.

- Verás la bolsa en solo lectura.
- Toca **Tomar chat**.
- Toca **Preparar enlace de pago** y luego **Enviar enlace**.
- Toca **Devolver al bot**, para que el chat siga solo.

**4. La clienta abre el enlace.** Le llega en el chat. Ábrelo, toca **Agregar a mi carrito** y llegas al checkout. **No pagues.** Vuelve al chat y escribe `Hola`: tras «Devolver al bot», el asistente solo habla cuando ella escribe.

**5. Pedido y pago simulado.** Estos comandos van en la terminal:

```
demo pedido            (te dice el número, por ejemplo 69680)
demo pagar 69680
```

La clienta recibe «Tu pago quedó confirmado».

**6. Guía.** `demo guia 69680`. La clienta recibe «Tu pedido ya tiene guía».

**7. Entrega.** `demo entrega`. Llega la pregunta «¿cómo te fue con tu pedido?». Escribe `1`.

**8. Estado del pedido.** Escribe `¿Dónde está mi pedido?`. Responde con la guía y la entrega, solo porque iniciaste sesión.

**Extra.** Con sesión, `me reenvías el link de pago` y `quiero cambiar la dirección a Carrera 7 # 32-10, Bogotá` los atiende el chat. Sin sesión, te pide verificar la cuenta.

## Prueba automática

`BSC_MVP_LIVE=1 npx playwright test tests/e2e/smoke/bsc-chat-mvp.spec.js --project=desktop --workers=1 --retries=0`

Hace todo lo anterior y guarda capturas en `docs/chat-bsc/evidencia/MVP01-capturas/`.

## Lo que aún no funciona

- El chat solo reconoce a la clienta en una página de **producto o categoría**. En el inicio la trata como visitante.
- El pedido no sale del checkout real: el comando `pedido` lo crea. Pagar en Wompi no está conectado.
- WhatsApp e Instagram no están conectados; solo el chat de la web.
- Cambiar la dirección solo deja una solicitud para el equipo. No la aplica.
- La pregunta de entrega solo sale por el chat web.

## Apagar la demo

`demo apagar` renombra el archivo `wp-content/mu-plugins/bsc-chat-local.php` y el chat desaparece del sitio. Para volver: `demo encender`.

El bloqueo de correos, GA4 y Meta vive aparte, en `wp-content/mu-plugins/bsc-local-safety.php`, y **no se apaga con la demo**. No lo borres: la base local es copia de producción y tiene correos reales de clientas.

## Para desarrolladores: `npm run check`

Un solo comando compila y valida todo el tema. Desde la carpeta del tema:

`npm run check`

Ejecuta estos pasos en orden y se detiene en el primero que falle, con un mensaje que dice cuál fue:

1. `compile:css`: compila `sass/` a los CSS y mapas versionados.
2. `build:app`: compila la app React del chat (`app.js`).
3. `build:chat-copy`: regenera `plugins/bsc-chat/generated/copy.php` a partir de los textos.
4. `lint`: todos los `lint:*` (codificación, URLs locales, estilos en línea, JS, SCSS, Stylelint, CSS, app y textos sincronizados, PHP).

Tarda cerca de 80 s, casi todo en la revisión de sintaxis PHP. Como los pasos 1 a 3 reescriben archivos versionados, después de ejecutarlo revisa `git status` y guarda juntos el fuente y su salida.

Reglas que conviene recordar:

- **Nunca edites un `.css` a mano.** Cada CSS del tema nace de un `.scss` en `sass/` con la misma ruta (`sass/admin/bsc-products.scss` → `admin/bsc-products.css`). Si lo editas a mano, el siguiente `compile:css` borra el cambio y `lint:css-build` falla.
- **Un CSS nuevo necesita su `.scss`.** Crea la entrada en `sass/` con la misma ruta. Las únicas excepciones están en `ignoredCssOutputs` de `tools/check-css-build-sync.js` (`style-rtl.css` y los dos archivos minificados de terceros en `vendor/`).
- `compile:css` compila todas las entradas. Si solo trabajas en una, `npx sass sass/<ruta>.scss <ruta>.css --source-map --style=expanded` compila únicamente esa.
