# MKT03 · Origen del chat por anuncio

## Resumen

Dos clases autónomas. `ReferralCodec` (Infrastructure/Meta) interpreta el objeto `referral` de Meta y devuelve solo tipo de origen, id de anuncio y, si viene, id de campaña. `RecordReferral` (Application/Analytics) recibe ese origen ya decodificado como primitivos, lo revalida con reglas propias y guarda un toque `referral` ligado al episodio mediante el puerto `AnalyticsStore` (tabla `touches`). Application no depende de Infrastructure. Una referencia mal formada, enorme o con tipos inesperados no escribe ni lanza.

## Archivos (todos propios, nuevos)

- `plugins/bsc-chat/src/Infrastructure/Meta/ReferralCodec.php`
- `plugins/bsc-chat/src/Application/Analytics/RecordReferral.php`
- `plugins/bsc-chat/tests/integration/MKT03.php`

## Correcciones de la revisión

1. Capas: `RecordReferral::record( $episode_id, $channel, $account_id, $source_type, $ad_id, $campaign_id, $occurred_at )` ya no importa el códec. Revalida tipo `ad`, canal, UUID, y ids numéricos 1 a 24 dígitos sin ceros únicos. El adaptador o el ingreso llama a `ReferralCodec`.
2. Idempotencia: antes de escribir lee los toques del episodio (`AnalyticsStore::read`) y, si ya hay uno con el mismo anuncio, devuelve true sin escribir (gana el primer registro, con su hora y cuenta). Si dos entregas compiten y el almacén responde `Conflicting analytics fact.`, también devuelve true. Cualquier otro `RuntimeException` (fallo real) se propaga.
3. Prueba contra el MySQL real desechable (prefijo propio, tablas eliminadas al final).
4. Un id compuesto solo de ceros se rechaza en códec y operación.

## Comandos

```
$ bash tools/chat-test.sh MKT03 BI03
Pasaron 2 de 2.

$ BSC_CHAT_TEST_DB_*=<contenedor desechable> bash tools/chat-test.sh --php plugins/bsc-chat/tests/integration/MKT03.php
MKT03 MySQL OK
MKT03 OK

$ bash tools/chat-test.sh F03
--- F03  ... ThreadMemory.php: línea 15: BSC\Chat\Infrastructure\AI\HistoryContext
Pasaron 2 de 3.
```
F03 falla por `src/Application/Assistant/ThreadMemory.php` (archivo de otro ticket). Ningún mensaje menciona los archivos de MKT03; con mi corrección ya no hay arista Application a Infrastructure en ellos.

`php -l` correcto en los 3 archivos; phpcs sin errores en las 2 clases de src. PHPStan no ejecutado.

## Criterios

1. Atribución: la prueba registra un anuncio de WhatsApp (por el adaptador de prueba que decodifica y llama a `record`) y verifica la fila con `episode_id`, `evidence=referral`, `ad_id`, cuenta, vencimiento a 90 días y campaña opcional. Lo mismo contra MySQL real, leyendo con `read('touches')`.
2. Referencia mal formada: 15 casos (null, cadena, entero, vacío, publicación, tipos no cadena, id entero, SQL, 100000 caracteres, vacío, sin id, ceros, más de 500 campos, salto de línea) devuelven null en el códec y false en la operación, sin escribir. Además casos con primitivos directos (UUID, canal, tipo, ceros, texto, id enorme).
3. Normal y adverso sin residuos: doble en memoria nuevo por caso; MySQL con prefijo aleatorio y DROP en `finally`.
4. Idempotencia (revisión): reentrega con otra hora y con otra cuenta no lanza y conserva el primer registro, en el doble (que lanza `Conflicting analytics fact.` como el real) y en MySQL. Un fallo real del almacén se propaga (prueba con doble que lanza `Analytics write failed.`).

Privacidad: titular, texto, URL con parámetros y `ctwa_clid` no aparecen en el resultado ni en la fila.

## No probado

- La forma exacta del `referral` (fixtures sintéticos según la documentación pública); se confirmará en el ensayo con Meta (QA02).
- PHPStan. Sin la base desechable, la suite omite el tramo MySQL e imprime «MKT03 MySQL OMITIDO». `chat-test.sh MKT03` oculta la salida si pasa; la línea «MKT03 MySQL OK» se vio ejecutando el archivo con las variables del contenedor.
- Carrera real entre dos conexiones: solo cubierta por el manejo del mensaje de conflicto, no probada con concurrencia.

## Integración pendiente (archivos ajenos)

- Almacén: `AnalyticsStore::put('touches', ...)`, tabla `bsc_bi_touches`. Ya existe; sin migración.
- Invocar tras conocer el id del episodio del primer mensaje: el adaptador/ingreso (Infrastructure) llama `ReferralCodec::decode( $referral )` o `ReferralCodec::from_metadata( $item->metadata )` y pasa `source_type`, `ad_id` y `campaign_id` a `RecordReferral::record(...)`.
- Ajuste mínimo en META05: `WhatsApp.php` (~línea 57) conserva solo `source_id` y `ctwa_clid`; falta `source_type` para distinguir anuncio de publicación (sin él, `from_metadata` ignora `source_id`). Instagram ya conserva `ad_id`. `ctwa_clid` ya queda en metadatos cifrados del evento; MKT03 no lo persiste.

## Riesgos

- Un fallo real del almacén se propaga; el llamador decide si lo captura para no bloquear el chat.
- La detección del conflicto se apoya en el mensaje del almacén; si cambia, la carrera volvería a lanzar.
- Si Meta usa ids no numéricos, la referencia se ignora (se pierde atribución, no ingreso).

## Reversión

Borrar los tres archivos nuevos. Sin migraciones ni cambios compartidos. Los toques escritos caducan por `expires_at` o con `AnalyticsStore::purge`.
