# Compra adversarial desde el chat

**Dictamen pendiente de corrección.** Como clienta pude consultar existencias y pedir una asesora. Con una propuesta pendiente, «Sí 👎» dejó el combo listo para que una asesora preparara el cobro. La cola de enlaces siguió vacía. En la web tuve que copiar la URL de pago.

En el árbol local de `MVP2` con referencia `85139b1` pasaron 45/45 casos WEB02 y diez suites PHP. El [ensayo adicional](ensayos/cliente.cjs) obtuvo **12 de 29 comprobaciones conformes**. Las 17 pendientes agrupan variantes y tamaños de pantalla. Estas cifras describen la muestra y no miden una tasa de error de clientes.

## Lo que intenté y cómo aprobar cada arreglo

| Gravedad | Pasos y resultado observado | Criterio para aceptar |
|---|---|---|
| Bloqueante | Con crema y tónico pendientes, «¿Sí?», «Dale?», «Sí 👎» o «Sí ❌» dan `approved / checkout_ready`. En otro turno pedí «No, quiero quitar el tónico» y después «Sí». El cierre aislado aprobó las dos líneas. | Preguntar ante dudas. Invalidar la propuesta si cambia la selección, mostrar el nuevo resumen y exigir aceptación explícita de esa versión. Cero enlaces antes de confirmar. |
| Bloqueante | La regla de baja omitió «No me manden más promos», «Porfa no me escriban más» y «No me vuelvan a escribir, por favor». Sí reconoció «No quiero más promociones». | Registrar cada baja inequívoca antes de vender o derivar. En simulación, avanzar el reloj y comprobar que los recordatorios ya en cola también quedan bloqueados. |
| Alta | «No quiero comprar protector solar suave» devolvió `buy` y un enlace. «No me envíen el enlace de pago» y «No quiero cambiar mi dirección de envío» activaron las intenciones `paylink` y `address`. | Respetar qué se rechazó, sin ofertas, reenvíos ni solicitudes de cambio. Una negativa a comprar tampoco debe convertirse en baja de marketing. |
| Alta | Pedí un protector suave y dos espumas calmantes. Solo apareció el protector. Al pedir menos de $50.000 aparecieron opciones de $48.000 y $62.000. | Mantener ambas referencias, cantidades 1 y 2, comprobar disponibilidad y mostrar subtotal de $362.000 en ese catálogo. Preguntar si falta información. Con el límite, ofrecer solo la de $48.000. |
| Alta | Con la cuenta ficticia 7 pregunté por el pedido 5678. Contestó que el 1234 tenía el cobro confirmado. Era un pedido de la misma cuenta. | Respetar el número consultado, verificar titularidad y evitar sustituirlo por el último pedido. Sin coincidencia, ofrecer verificación sin revelar información. |
| Alta | En Chromium a 390 × 570 y 1366 × 768 pedí el enlace. El servidor simulado devolvió una URL HTTPS de la tienda. Vi el texto, cero enlaces accesibles y ningún desbordamiento. | Acción «Ir a pagar» navegable con teclado y tacto, con destino validado por la tienda. Mantener el texto libre inerte. Si cambia el contrato, actualizar el doble WEB02 para enviar la acción estructurada y comprobar el destino. |
| Media | «¿Cuánto es 2+2?» se clasificó como stock y se derivó. El pedido de programar en Python sí tomó la ruta de plantilla ajena a la tienda. | Redirigir preguntas ajenas a temas BSC sin usar catálogo ni ocupar la cola humana. Conservar la derivación si la clienta pide ayuda personal. |

**Controles positivos.** El catálogo de ensayo marcó el sérum agotado e indicó $18.000 de envío a Cali. Como visitante tuve que verificar mi cuenta antes de ver un pedido. Una reacción al producto, un doble cobro y una petición de asesora se derivaron. «Ya pagué» por sí solo dejó la selección sin aprobar. WEB02 cubrió reintentos, pérdida de red y respuestas 403, 429 y 503.

## Repetir desde la raíz del tema

Se usaron PHP 8.2 con `mbstring`, Node, las dependencias del tema y Chromium de Playwright. Definir `BSC_PHP` si PHP no está en PATH. El informe por defecto termina con éxito si pudo medir todos los casos. `--exigir` devuelve 1 mientras haya pendientes.

```powershell
node docs/chat-bsc/evidencia/ensayos/cliente.cjs --exigir
$salida = Join-Path $env:TEMP ("bsc-clienta-" + [guid]::NewGuid())
.\node_modules\.bin\playwright.cmd test bsc-chat-web02.spec.js --project=desktop --workers=1 --retries=0 --reporter=line --output="$salida"
$php = if ($env:BSC_PHP) { $env:BSC_PHP } else { 'php' }
foreach ($caso in 'CON01','CON02','MVP01','SALE01','SALE02','SALE03','SALE06','IA08','IA21','NEG01') {
    & $php plugins/bsc-chat/tests/run.php $caso
}
```

**Alcance.** El ensayo carga por separado los auxiliares en memoria de [SALE08](../../../plugins/bsc-chat/tests/integration/SALE08.php), la composición de [CON02](../../../plugins/bsc-chat/tests/integration/CON02.php) y el widget real con servidor [WEB02](../../../tests/e2e/smoke/bsc-chat-web02.spec.js). Las comprobaciones de texto verifican señales mínimas. Para cerrar cada fila también hace falta recorrer sus criterios en el simulador integrado. No se ejecutaron WordPress con datos reales, el flujo completo de turnos, base de datos, Meta, DeepSeek, acciones de posventa, campañas, pasarela ni despacho.

**Puntos de revisión.** [ConfirmSelection](../../../plugins/bsc-chat/src/Application/Sales/ConfirmSelection.php#L111), [AssistantPolicy](../../../plugins/bsc-chat/src/Domain/Assistant/AssistantPolicy.php#L19), [SimulatedAssistant](../../../plugins/bsc-chat/src/Infrastructure/AI/SimulatedAssistant.php#L125), [cotización de una sola línea](../../../plugins/bsc-chat/src/Module.php#L4191), [posventa](../../../plugins/bsc-chat/src/Module.php#L4758) y [representación del mensaje](../../../plugins/bsc-chat/assets/js/widget.js#L367).
