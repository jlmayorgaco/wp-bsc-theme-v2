# Supervisión de Chat BSC · prueba adversarial

Como supervisora necesito saber si el bot puede responder antes de dejar la tienda sin vigilancia. **El caso que bloquea la salida es SUP-1.** La interfaz me aseguró que nada había cambiado cuando WhatsApp ya aparecía activo.

Ensayo de un agente con rol de supervisora en la versión local basada en `85139b1`. Se ejecutaron siete recorridos en Chromium, seis a 1440 × 900 y uno a 390 × 844. La interfaz compilada, la vista PHP y los recursos de WordPress son locales. Las cuentas, la sesión, los permisos y REST se simulan con los escenarios APP01, APP03 y BI11. Se bloqueó el tráfico ajeno a esas respuestas. No se utilizaron clientes, credenciales ni proveedores reales.

| Caso y gravedad | Acción y resultado observado | Criterio de aceptación |
| --- | --- | --- |
| SUP-1 · Bloqueante | Con ambos canales pausados, reanudé WhatsApp. El servidor ficticio aplicó el cambio y perdió la respuesta. La fila cambió a «Activo», el diálogo dijo «No se aplicó ningún cambio» y dejó confirmar de nuevo. | Mostrar «Verificando estado» hasta releer cuenta, canal y versión. Si ya está activo, indicarlo y retirar el reintento. Si falla la lectura, mantener «Estado sin confirmar». Cubrir también pausa, éxito parcial y dos supervisoras en paralelo. |
| SUP-2 · Alta | Tras abrir con permiso, el control informó `can_pause=false`. Pude pulsar Pausar, emitir un POST y conservar el botón habilitado tras el 403. El servidor rechazó la operación. | Sin capacidad vigente o con permiso desconocido, explicar el motivo y emitir cero escrituras. Si la revocación ocurre durante la operación, un 403 obliga a recargar permisos antes de permitir otro intento. |
| SUP-3 · Alta | Elegí «Todos los canales». La pantalla confirmó una pausa total tras dos operaciones, WhatsApp e Instagram. El código de la web excluye la pausa. | Mostrar cuenta y canales incluidos antes y después. Si la web sigue activa, decirlo de forma inequívoca. Una pausa global debe cubrir todos los canales habilitados o indicar el alcance parcial. |
| SUP-4 · Alta | Cambié el saludo, guardé y pulsé publicar sin probar. La simulación REST aceptó `settings/drafts` y `settings/2/publish` en sucesión. La interfaz anunció v2 publicada. En el PHP revisado falta el corpus de evaluación y la publicación se bloquea. | Informar qué versión está activa y qué falta para publicar. Evaluar el borrador exacto, mostrar diferencias, fallos y canales, y confirmar el alcance. Un rechazo conserva v1 y el borrador. Verificar también con PHP y un corpus válido. |
| SUP-5 · Conforme | Abrí Asistente → Pruebas en modo supervisado. La vista explicó el bloqueo, desactivó enviar y registró cero llamadas a `playground`. | Mantener este comportamiento si falta aislamiento. Ofrecer una entrada clara al entorno de ensayo sin pedir a la supervisora editar constantes PHP. |
| SUP-6 · Conforme | Forcé un 503 en Reportes → Campañas. Tras «Reintentar», el gasto ausente mostró «Sin dato / Sin gasto registrado» y los pedidos restringidos, «Oculto». | Conservar error recuperable, dato ausente, valor cero y dato oculto como estados distintos. Ninguna ausencia debe computarse como cero. |
| SUP-7 · Alta | En móvil, el arranque indicó simulación y el control devolvió supervisado. En Pruebas escribí «Hola». La cabecera mostró «Supervisado», el ensayo ejecutó solo `playground/turn` y vi «Respuesta automática». | Distinguir siempre el modo de la tienda del destino de esta prueba, también en móvil. Ante un desacuerdo sobre el entorno efectivo, impedir efectos reales hasta verificarlo. Mostrar el canal ficticio y si existe consumo de modelo. |

## Cómo repetir

Desde la raíz del tema, con las dependencias de desarrollo, Chromium, los recursos compilados del plugin y WordPress local. Si PHP 8.2 con mbstring ya está en PATH, basta el segundo comando.

```powershell
$env:BSC_PHP = Join-Path $env:APPDATA 'Local/lightning-services/php-8.2.29+0/bin/win64/php.exe'
node docs/chat-bsc/evidencia/ensayos/supervision.cjs
```

El [ensayo](ensayos/supervision.cjs) imprime una observación por caso. El código de salida indica si completó los recorridos. Para aceptar una corrección hay que comparar lo observado con la última columna y convertir las expectativas en pruebas de regresión. El guion reproduce la interfaz de referencia y depende de los selectores y la preparación de las tres suites.

## Cobertura y límites

El [plan de producción](../plan/ROADMAP-PRODUCCION.md) de `d0be473` cubre permisos y errores en SEC01b y CNX07, evaluación del asistente en IA10 e IA11 y reportes en CNX05. Añadir como condiciones explícitas la respuesta perdida, el alcance web, el cambio de permisos en sesión y el desacuerdo de modo. Los casos conformes también deben sobrevivir al rediseño dentro de wp-admin.

La interpretación de SUP-3 y SUP-4 se apoya en [Header.jsx](../../../plugins/bsc-chat/app/src/shell/Header.jsx), [Assistant.jsx](../../../plugins/bsc-chat/app/src/sections/assistant/Assistant.jsx), [Module.php](../../../plugins/bsc-chat/src/Module.php) y [PublishGate.php](../../../plugins/bsc-chat/src/Application/Assistant/PublishGate.php). La prueba del navegador no acredita entrega, pausa efectiva del canal web, publicación real, cobros ni aislamiento del servidor. El desacuerdo de SUP-7 fue deliberado. No se midió su frecuencia en una tienda.
