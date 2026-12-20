# Auditoría recibida de Claude Code

Texto aportado por el usuario. Se conserva como antecedente. No se adjuntaron los 80 ejemplos ni trazas que certifiquen sus cifras. La fase 4 se interrumpe a mitad de una frase. Las estimaciones, la reducción a 35 fichas y el recorte de canales fueron propuestas. Para ejecutar, consultar [decisiones y trazabilidad](../plan/ENTREGA.md).

~~~text
Auditoría completa de Chat BSC y plan definitivo para lanzar

No me quedé en las fichas: revisé el código, las rutas y la interfaz en vivo, y pasé 80 frases de clientas por las clases reales del bot. La conclusión principal es esta: las 181 fichas cerradas existen como código probado, pero buena parte no está conectada al sistema. Funcionan en las pruebas, no en el producto.

Cómo está hoy

Lo que funciona de verdad:
- La suite completa pasa: 158 de 158 sobre el último commit.
- El chat web en modo supervisado: el widget, la bandeja, tomar un chat, responder, notas internas y bolsa con enlace al checkout de WooCommerce.
- El pago con Wompi lo hace el tema, y el chat recibe el aviso de pago.
- La seguridad está sólida: el mensaje se cifra en la base de datos, cada ruta exige permiso y nonce, y las claves se guardan fuera de la carpeta web y la interfaz nunca las muestra. No hay ningún bloqueo de seguridad para atender al primer cliente.
- La interfaz de Codex (sin commit todavía) arregla los cinco problemas de interfaz que se habían reportado:
  - el historial ya no queda aplastado por el composer, ahora tiene 2,4 veces más alto;
  - el botón Enviar se ve en el móvil;
  - el título ya no muestra un recuadro;
  - los selects tienen flecha;
  - los radios de Reportes ya no parecen deshabilitados.

  No da errores de JavaScript, ninguna pantalla se desborda y la compilación coincide con las fuentes.

Lo que no funciona, aunque las fichas digan que sí:

┌─────────────────────────────────────────────────────────────────────────────────────────────────┬───────────────────┐
│                                            Hallazgo                                             │     Gravedad      │
├─────────────────────────────────────────────────────────────────────────────────────────────────┼───────────────────┤
│ No hay IA conectada. Las clases de DeepSeek, redacción de respuestas, control de costo y        │                   │
│ transcripción de voz existen, pero nadie las crea (Module.php:1313, 1357). En producción el bot │ Crítico           │
│  solo reconoce unas diez frases exactas y todo lo demás pasa a una asesora.                     │                   │
├─────────────────────────────────────────────────────────────────────────────────────────────────┼───────────────────┤
│ WhatsApp e Instagram no reciben ni envían nada. El webhook está escrito pero no se registra en  │ Crítico           │
│ ninguna ruta, y no hay transporte HTTP (Module.php:1629).                                       │                   │
├─────────────────────────────────────────────────────────────────────────────────────────────────┼───────────────────┤
│ El bot no reconoce muchas bajas: «porfa no me escriban más», «STOP 🙏» o «no me manden más      │ Crítico           │
│ promos» no se detectan. Es un riesgo legal (Ley 1581) y con Meta.                               │                   │
├─────────────────────────────────────────────────────────────────────────────────────────────────┼───────────────────┤
│ Fallos de venta: «No quiero comprar el aceite» se toma como compra. Si piden 2, cotiza 1.       │                   │
│ «Limpiador y tónico» cotiza solo el limpiador. Elige la primera variante sin preguntar. «Estoy  │ Alto              │
│ tomando roacután, quiero el protector» llega a cotizar.                                         │                   │
├─────────────────────────────────────────────────────────────────────────────────────────────────┼───────────────────┤
│ Producción no arranca sola: las flags solo se leen como variables de entorno, nada instala las  │ Crítico para      │
│ tablas, y la cola solo corre gracias a un truco del mu-plugin local. Además, el esquema no      │ desplegar         │
│ puede modificar tablas que ya existen.                                                          │                   │
├─────────────────────────────────────────────────────────────────────────────────────────────────┼───────────────────┤
│ Unas 55 fichas dejaron clases que solo usan las pruebas: contraentrega, verificación de         │ Hay que           │
│ identidad, privacidad, recompra, disparadores de campaña, referidos y otras.                    │ conectarlas o     │
│                                                                                                 │ retirarlas        │
├─────────────────────────────────────────────────────────────────────────────────────────────────┼───────────────────┤
│ Interfaz: los contactos aparecen como «Contacto 1b26b5af». Inicio dice «Nada pendiente» con 13  │                   │
│ chats esperando desde hace 18 horas. La bolsa permite buscar sin haber tomado el chat. Se ven   │ Medio             │
│ nombres internos como bsc_chat_sell. Hay un 404 repetido cada 10 s en los hilos sin carrito.    │                   │
└─────────────────────────────────────────────────────────────────────────────────────────────────┴───────────────────┘

Por eso corrijo mi estimación anterior: no son 2–3 semanas. Faltaba conectar el cerebro y el canal principal, y eso no se veía en el tablero.

Sobre el plan de Codex: sus 110 fichas abiertas suman unos 92 días de desarrollo. La mitad es simulador, verificaciones y ceremonias de cierre. Propongo reducirlas a unas 35 fichas y dejar para después del lanzamiento campañas, fidelización, talleres, Instagram, foto, voz, push y el simulador.

Plan definitivo

Alcance del lanzamiento: chat web y WhatsApp en modo supervisado. La IA redacta y la asesora aprueba o edita antes de enviar.

Fase: 0. Ordenar
Contenido: 1. Commitear el trabajo de Codex. Antes hay que incluir dos archivos que aún no están en git
  (InboxControls.jsx y _workspace.scss) y correr sus 6 pruebas de interfaz.<br>2. Reducir el tablero a unas 35
  fichas.<br>3. Añadir una prueba por capacidad que arranque el sistema completo, para que nada vuelva a cerrarse sin
  estar conectado.
Duración: 1–2 días
Necesita de ti: Nada
────────────────────────────────────────
Fase: 1. Conversación segura
Contenido: 1. Bajas: normalizar el texto (acentos, emoji, «porfa») y un corpus de pruebas.<br>2. Negaciones y un solo
  detector de salud antes de cotizar.<br>3. Que la cotización se escriba en el orden correcto.<br>4. Permisos de hilo y
  bolsa: quitar el hilo cuando se pierde el acceso y exigir permiso de venta.<br>5. Pausa fiable.<br>6. Migraciones que
  puedan modificar tablas existentes.
Duración: ~1 semana
Necesita de ti: Nada
────────────────────────────────────────
Fase: 2. Cerebro real
Contenido: 1. Conectar DeepSeek para clasificar y redactar, con tope de gasto diario y un presupuesto aparte para el
  chat web anónimo.<br>2. Cantidades, varios productos y pregunta de variante.<br>3. Leer juntos los mensajes que llegan
  en ráfaga.<br>4. Respuestas para «gracias», horario y contraentrega.
Duración: ~1,5 semanas
Necesita de ti: Cuenta de DeepSeek con crédito
────────────────────────────────────────
Fase: 3. WhatsApp real
Contenido: 1. Registrar el webhook y crear el transporte HTTP.<br>2. Plantillas aprobadas y ventana de 24 h.<br>3. Acuse
  automático para notas de voz.
Duración: ~1 semana
Necesita de ti: App de Meta, número y plantillas
────────────────────────────────────────
Fase: 4. Listo para producción
Contenido: 1. Flags por constante, no solo por variable de entorno.<br>2. Comando de instalación, cron del sistema y
  respaldo de la clave de cifrado.<br>3. No desplegar las pruebas al servidor.<br>4. Límite por IP correcto detrás del
Fase: Después
Contenido: Instagram, foto y voz con transcripción, campañas, recompra, cumpleaños, talleres, atribución y push.
Duración: —
Necesita de ti: Reglas de negocio

Total: unas 5–6 semanas de desarrollo y luego el piloto. Las cuentas de DeepSeek y Meta conviene pedirlas ya, porque Meta suele tardar en aprobar el número y las plantillas.

Decisiones que necesito de ti

1. ¿El lanzamiento es Web + WhatsApp supervisado, o solo Web primero? Solo Web se puede lanzar sin esperar a Meta, unas 2 semanas antes.
2. ¿DeepSeek como IA principal? Si prefieres Claude u OpenAI, la conexión cuesta lo mismo.
3. ¿Contraentrega entra en el lanzamiento? Ya hay 701 líneas escritas sin conectar.

Si te parece, guardo este plan en docs/chat-bsc/plan/, reduzco el tablero a esas ~35 fichas y empiezo por las fases 0 y 1, que no dependen de nada externo.
~~~
