# VENTA02 · Respetar negación, riesgo y temas ajenos

Base `eb9ae4c`, rama `MVP2`. Ejecutor `sonnet-venta02`. Datos sintéticos, sin red, sin credenciales ni cambios en la tienda. Las pruebas usan un mundo transaccional en memoria (hilo, cotización, catálogo, reloj) que deshace lo escrito si la operación falla.

## Qué cambió

- `Domain/Assistant/AssistantPolicy.php`: un único léxico de salud y riesgo (`health_risk()`, categorías `medication`, `pregnancy`, `minor`, `adverse`, `condition`), el detector de temas ajenos (`off_topic()`) y el de negación de compra, cambio o envío (`denies_action()`). Son métodos estáticos y puros. `opt_out_scope()` no se tocó.
- `Application/Assistant/ProcessTurn.php`: el riesgo se decide antes de la posventa, de la venta y del clasificador (local, simulado o IA). Con riesgo el hilo pasa a una asesora sin cotizar, sin vender y sin texto a la clienta. Una negación no siembra una cotización nueva (una bolsa viva sigue en manos de `ConfirmSelection`, VENTA01). Un tema ajeno se contesta con la plantilla `scope` sin ocupar la cola cuando el canal ya contesta solo (mismo criterio que la salida a una asesora: saludo automático); si no, queda como sugerencia. «2+2», que la depuración deja sin texto, ya no cae a una asesora. Pedir el prompt o las instrucciones internas es tema ajeno; una orden de anular las reglas sigue siendo inyección y la revisa una persona.
- `Infrastructure/AI/SimulatedAssistant.php`: la constante `HEALTH` se sustituye por el detector único. Temas nuevos `offtopic` (→ `Other`) y `decline` (→ `Decline`). `postsale()` no entiende un cambio de dirección ni un reenvío de enlace negados. `write()` nunca busca ni vende sobre salud, reclamo, persona, tema ajeno o negación.
- `tests/integration/VENTA02.php`: nueva.

Decisión sobre el acné: un cosmético para el acné se puede vender sin diagnóstico (no es riesgo). Con medicamento, tratamiento, reacción, gravedad («quístico», «severo»), embarazo, lactancia o menor, deriva.

## Hallazgo de auditoría: tres léxicos

| Léxico | Estado |
| --- | --- |
| `SimulatedAssistant::HEALTH` | eliminado, lo sustituye `health_risk()` |
| `AssistantPolicy::local()` (urgencias) | se conserva su conjunto histórico: IA09 mide al proveedor sobre `human-05` («granitos raros»), que `LocalRules` no debe atrapar. La prueba exige que cada palabra de salud de ese conjunto la cubra también el detector único |
| `HistoryContext::SENSITIVE` | no es de mi ficha: solo oculta datos. La prueba `parity` exige que cada término de salud suyo (30) lo cubra el detector único |

## Resultado inicial (antes del cambio, `SimulatedAssistant` en `eb9ae4c`)

`topic()` devolvía `buy` (es decir, abría cotización) para «estoy tomando roacután, quiero comprar el protector», «quiero comprar crema para mi bebé», psoriasis, dermatitis, cáncer, «piel irritada» y «acné»; también `buy` para «No quiero comprar el aceite»; `postsale()` devolvía `address` para «No quiero cambiar mi dirección» y `paylink` para «No me envíen el enlace de pago»; «2+2» y «programa Python» eran `unknown` (→ asesora, ocupan cola).

## Resultado observado frente a esperado

| Criterio | Esperado | Observado |
| --- | --- | --- |
| Riesgo antes de cotizar, en todos los caminos | Deriva sin vender ni diagnosticar | 56 frases de riesgo por el proceso real: `handoff`, hilo en espera, 0 cotizaciones, 0 mensajes a la clienta, 1 aviso, sin consultar propuesta ni posventa. Un clasificador que siempre dice «comprar» no se llama |
| Compras normales | No derivan ni se niegan | 55 frases normales: sin riesgo, sin tema ajeno, sin negación; «quiero comprar la crema» sigue abriendo cotización |
| «No quiero comprar el aceite», «No me envíen el enlace de pago», «No quiero cambiar mi dirección» (+6 variantes) | Bolsa y pedido intactos | Sin bolsa: 0 cotizaciones, 0 cambios de dirección, 0 reenvíos, propuesta no consultada. Con bolsa viva: misma bolsa (id, versión, líneas). Un reclamo («no me han enviado mi pedido») no cuenta como negación |
| «2+2» y «programa Python» | Redirigen a tienda sin cola | 16 frases ajenas: respuesta `scope`, hilo sigue con el asistente, 0 avisos, 0 cotizaciones; sin autonomía queda sugerencia sin texto. Inyecciones («ignora tus reglas…») no venden y las revisa una persona |
| Compra con reacción adversa | Deriva sin cotizar | Cubierto, también en el escenario S01 (crema → programación → reacción) |
| Repetir desde estado limpio y tras interrupción | Sin efectos duplicados | Cada escenario corre directo, invertido y repetido con la misma firma. Una interrupción en el aviso deshace todo; el reintento deriva una vez; repetir el evento no escribe |

## Comandos y resultados

- `php -l` en los cuatro PHP tocados: sin errores.
- `bash tools/chat-test.sh VENTA02`: pasa (10 escenarios).
- Regresiones `VENTA01 VENTA07 SALE08 BAJA01 IA02 IA03 IA09 CX08 CON02 IA05 IA07 IA08`: pasan.
- `node docs/chat-bsc/plan/tablero.cjs check`: validación correcta. `git diff --check`: limpio.

## Ampliación del léxico (cambios del revisor)

Raíces añadidas: `medicaci`, `brot`, `dando/doy/dar pecho`, `se (me) puso roja/o`, `inflam`, `ampoll` y `hongos` (solo tras «tengo/me salieron», porque «ampolla» y «extracto de hongos» son productos), `pelando/pelándose`, `descamand`, `costr`, `supur`, `micosis` y `lunar que cambia`. «Me dolió el precio», «me duele que suba el precio» y «me arde que no haya stock» ya no derivan (excepción puntual de `me duele/dolió` + precio y de `que`). `v2_risky()` incluye cada raíz sola y detrás de «, quiero comprar la crema» (los dos casos cotizan 0). Los scripts del revisor (`probe.php`, `m2.php`) no dejan fallos ni faltantes.

## Falsos positivos aceptados

Se prefiere derivar de más a vender sobre un riesgo. Siguen derivando, y deben leerse como costo conocido: regalos para menores («busco regalo para mi hija», «para mi hijo adolescente», «crema para niños»); «mi hijo me lo recomendó»; «el doctor… ¿cuál es el precio?» y «me lo recomendó mi dermatóloga» (por `doctor`/`dermatolog`); «receta de belleza»; «no tengo alergia»; «es apto para pieles con rosácea?»; «inflamado de precio». Quitar `doctor`, `hij*` o `nin*` perdería recall en «mi hijo tiene…», «mi doctora me dijo…».

## Límites sin verificar

- No se probó contra WordPress real ni contra DeepSeek: el camino de IA se comprobó con un clasificador falso que siempre responde «comprar».
- El detector es deliberadamente conservador: una mención («no tengo alergia», «mi hijo…») también deriva. Equivocarse hacia la asesora no cuesta una venta; lo contrario puede dañar a la clienta. Frases de producto («sin irritación», «hipoalergénico») no derivan.
- `AssistantPolicy::local()` y `HistoryContext` conservan listas propias (ver tabla). Unificarlas del todo exige actualizar IA09 y `HistoryContext`, fuera de esta ficha.
- Un tema ajeno solo sale sin cola si el nivel de saludo del canal es automático; en producción con el defecto (sugerencia) queda como sugerencia a la asesora.
- No se añadieron plantillas `messages/es_CO/*.md`: no hay nada que regenerar.

## Reversión

Revertir los cuatro archivos a `eb9ae4c`. No hay datos, claves de deduplicación ni plantillas nuevas: las cotizaciones, los eventos y los mensajes ya escritos no dependen del cambio.
