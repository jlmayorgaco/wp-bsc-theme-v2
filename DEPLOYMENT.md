# Revisar y verificar el despliegue

## Antes de abrir el PR

Comprueba el alcance de la rama de origen en GitHub antes de presentar los cambios. Actualizar el SHA de producción no verifica por sí solo el contenido de la entrega.

```powershell
git fetch origin main MVP2
git rev-list --left-right --count origin/main...origin/MVP2
git diff --stat origin/main...origin/MVP2
git status --short
```

Compara el listado del PR con las rutas ensayadas, incluidas las dependencias. Si hay trabajo ajeno al lote, conserva las ramas y prepara la prueba en un worktree con HEAD separado. Un parche aplicado en ese directorio no cambia el contenido de un PR desde MVP2.

## Inventario de solo lectura para OPS-06

Desde la raíz de WordPress, quien administra el servidor puede ejecutar el siguiente comando con una copia revisada de [bsc-deploy-inventory.php](tools/bsc-deploy-inventory.php) fuera del directorio público. Sustituye la ruta por la ubicación de la copia.

```sh
wp --skip-plugins --skip-themes --skip-packages --no-color eval-file /ruta/privada/bsc-deploy-inventory.php
```

El informe describe las versiones instaladas, los plugins activos de la tienda, HPOS, las opciones de caché y el número de tareas de WP-Cron atrasadas más de 15 minutos. No ejecuta tareas ni incluye pedidos, claves, nombres de clientes o argumentos de tareas. La versión de PHP de consola puede diferir de la versión web. Contrasta esta última en Salud del sitio junto con la caché del servidor, la programación externa de cron y la última restauración de respaldo verificada.

## Prevalidación de un lote antes de publicar (VEN-12)

[bsc-deploy-precheck.php](tools/bsc-deploy-precheck.php) revisa un lote sin cargar WordPress, sin ejecutar procesos, sin escribir y sin abrir red. Ejecútalo antes de fusionar, contra una copia del candidato con `HEAD` separado. No lo ejecutes contra el directorio que sirve producción.

1. Copia la [plantilla del lote](#plantilla-del-lote) a un archivo `lote.json` en una carpeta privada y completa los campos `PENDIENTE`. No escribas claves ni datos de clientes. La plantilla sin completar siempre bloquea.
2. Obtén el listado de archivos con `git diff --name-status <anterior> <candidato>` y cada `blob` con `git ls-tree <candidato> -- <rutas>`. La herramienta comprueba los archivos declarados; no descubre los que falten en el listado. El `blob` se compara con los bytes en disco: `.gitattributes` fija LF para PHP, JS y otros textos, pero un archivo sin esa regla puede quedar con CRLF en Windows y bloquear sin haber cambiado. Para evitarlo, crea la copia con `git -c core.autocrlf=false -c core.eol=lf worktree add --detach <carpeta> <candidato>`.
3. Lee el SHA publicado en `deploy-version.txt` y pásalo en `--published`. La herramienta no lo consulta.
4. Ensaya la reversión y guarda su registro junto al manifiesto. El registro debe citar el SHA candidato completo.

```sh
php bsc-deploy-precheck.php --repo=/ruta/candidato --manifest=/ruta/privada/lote.json --published=<sha-publicado>
```

Salida `0`: sin fallos en lo comprobado. `1`: bloqueado. `2`: uso incorrecto o entrada ilegible. Las copias de seguridad quedan como declaración: la herramienta no prueba que se puedan restaurar. Tras la fusión, el SHA servido es el de `main` y se verifica como indica la sección siguiente.

La plantilla lista los cambios de datos que VEN-12 tiene pendientes. La limpieza de los 23 textos y el índice de `robots.txt` constan como hechos en #218 y no se incluyen. Dos puntos a confirmar antes de publicar:

- **Página `cookies`.** El arranque del tema crea las páginas que faltan como máximo una vez al día (`inc/setup/theme-setup.php`). Si `/cookies/` responde 404 tras publicar, quien administra el servidor puede ejecutar `wp transient delete bsc_pages_checked` y cargar una página.
- **Meta Pixel.** El tema no tiene un campo propio para el ID en BSC → Configuración; lo lee de Facebook for WooCommerce.

### Plantilla del lote

```json
{
  "lot": "PENDIENTE: identificador del lote aprobado",
  "candidate_sha": "PENDIENTE: SHA completo revisado en MVP2",
  "previous_sha": "PENDIENTE: SHA completo que sirve producción",
  "files": [
    { "path": "PENDIENTE", "blob": "PENDIENTE: salida de git ls-tree; null si el lote retira el archivo" }
  ],
  "backups": {
    "files": { "reference": "PENDIENTE: referencia privada de la copia", "verified_on": "PENDIENTE" },
    "database": { "reference": "PENDIENTE: referencia privada de la copia", "verified_on": "PENDIENTE" }
  },
  "code_rollback": {
    "sha": "PENDIENTE: igual a previous_sha",
    "method": "PENDIENTE: según DEPLOYMENT.md",
    "rehearsed_on": "PENDIENTE",
    "evidence": "PENDIENTE"
  },
  "data_changes": [
    {
      "id": "agotados-ocultos",
      "change": "Activar woocommerce_hide_out_of_stock_items",
      "current_value_saved": "PENDIENTE",
      "rollback": "Restaurar en woocommerce_hide_out_of_stock_items el valor guardado y purgar caché"
    },
    {
      "id": "telefono-obligatorio",
      "change": "Poner woocommerce_checkout_phone_field en required",
      "current_value_saved": "PENDIENTE",
      "rollback": "Restaurar en woocommerce_checkout_phone_field el valor guardado. El código del tema sigue exigiendo teléfono mientras no se revierta"
    },
    {
      "id": "meta-pixel",
      "change": "Configurar el ID del Pixel en Facebook for WooCommerce",
      "current_value_saved": "PENDIENTE",
      "rollback": "Restaurar en el plugin el ID o el estado desconectado anterior"
    },
    {
      "id": "descripcion-tienda",
      "change": "En blogdescription cambiar solo la antigüedad comercial a +8 años",
      "current_value_saved": "PENDIENTE",
      "rollback": "Restaurar en blogdescription el texto guardado y purgar caché"
    },
    {
      "id": "descripcion-seo",
      "change": "Revisar bsc_seo_default_description y corregir la antigüedad si tiene valor",
      "current_value_saved": "PENDIENTE",
      "rollback": "Restaurar en bsc_seo_default_description el texto guardado, o borrar la opción si no existía"
    },
    {
      "id": "pagina-cookies",
      "change": "Crear la página cookies mediante el arranque del tema",
      "current_value_saved": "PENDIENTE: anotar si la página ya existía y su estado",
      "rollback": "Primero revertir el código, porque el tema vuelve a crearla; después enviar a la papelera solo si no existía antes"
    }
  ]
}
```

## Verificar el despliegue desde PowerShell

Sube tus cambios a `MVP2` y abre un pull request de `MVP2` hacia `main`. GitHub exige que pase **Sintaxis PHP 8.3**. Al fusionar el PR, el webhook actualiza el tema en producción. El workflow **Verificar deploy en produccion** comprueba el commit publicado y que respondan la portada, la tienda, el carrito y el checkout.

Después de fusionar el PR, ejecuta este bloque con Git y GitHub CLI disponibles:

```powershell
$repo = 'jlmayorgaco/wp-bsc-theme-v2'
$remote = git ls-remote "https://github.com/$repo.git" refs/heads/main
if ($LASTEXITCODE -ne 0 -or -not $remote) { throw 'No se pudo leer main.' }
$expected = ($remote -split '\s+')[0]

$run = gh run list --repo $repo --workflow verify-deploy.yml --branch main --commit $expected --event push --limit 1 --json databaseId --jq '.[0].databaseId // empty'
if ($LASTEXITCODE -ne 0 -or -not $run) { throw 'La ejecución aún no aparece en GitHub Actions. Intenta de nuevo en unos segundos.' }
gh run watch $run --repo $repo --exit-status
if ($LASTEXITCODE -ne 0) { throw 'La verificación de producción falló. Revisa esa ejecución en GitHub Actions.' }

$nonce = [guid]::NewGuid().ToString('N')
$response = Invoke-WebRequest -UseBasicParsing -ErrorAction Stop -Uri "https://bubblesskincare.com/deploy-version.txt?check=$nonce"
$published = $response.Content.Trim()
if ($published -cne $expected) { throw "GitHub esperaba $expected y producción reportó $published." }
Write-Output "Despliegue verificado: $published"
```

Si falla la entrega por una interrupción temporal, abre **Settings → Webhooks → Recent Deliveries** y usa **Redeliver** en la entrega del push a `main`. Después vuelve a ejecutar la comprobación en **Actions** y repite el bloque.

### Si la entrega responde HTTP 500

1. Identifica la entrega más reciente de `main`, el commit esperado y el proceso que atiende el webhook en el servidor. El verificador de Actions solo observa la publicación.
2. Antes de intervenir, comprueba el estado del directorio de trabajo, la propiedad de las carpetas que cambiarán, la versión publicada y la disponibilidad de una copia recuperable del tema y la base de datos. Detén la actualización si hay cambios sin identificar.
3. Si el historial remoto cambió y el servidor solo admite avance rápido, compara los árboles de los dos commits de partida. Solo se puede realinear la referencia cuando los árboles son idénticos y la revisión equivalente es antecesora del destino. Mantén la restricción de avance rápido y conserva la revisión anterior para reversión.
4. Revisa el resultado del webhook y comprueba que el árbol esté limpio, que el marcador público coincida con `main` y que las cuatro páginas respondan. Si Nginx todavía sirve la versión anterior del archivo, contrasta el marcador en disco y espera la revalidación de archivos abiertos antes de repetir una entrega.
5. Comprueba la caché con una consulta alfabética sin cookies. Un identificador de ejecución con siete o más dígitos consecutivos activa la protección de datos personales y hace privada la respuesta incluso en portada. Mantén esa protección y verifica carrito y checkout con el mismo parámetro neutro.

## Revertir una publicación desde GitHub sin SSH

Usa este camino cuando una publicación ya llegó a `main` y hay que volver atrás. El webhook (`cicd/deploy.php`) publica siempre `origin/main` con `fetch` y `reset --hard`, así que un commit de reversión se despliega como cualquier otro cambio.

1. En GitHub abre el PR fusionado que causó el problema y pulsa **Revert**. GitHub crea un PR hacia `main` con una rama temporal `revert-…`; si el PR se fusionó con un commit de fusión, el botón ya lo revierte contra el primer padre. Borra esa rama al fusionar.
2. Espera a que pase **Sintaxis PHP 8.3** y fusiona el PR de reversión. No reescribas `main`: el webhook lo aplicaría igualmente (el ensayo lo confirmó), pero perderías la trazabilidad y cualquier copia con el commit anterior quedaría divergente.
3. Sigue la publicación con el bloque de PowerShell de arriba. El commit esperado es el del **commit de reversión**, no el del cambio que se deshizo. Si el verificador queda en rojo, ve a la sección siguiente.
4. Comprueba el marcador. `https://bubblesskincare.com/deploy-version.txt?check=<valor-nuevo>` debe devolver el SHA del commit de reversión. El árbol de ese commit es idéntico al del commit anterior al cambio.
5. Lleva la reversión a `MVP2` (por ejemplo, fusiona `main` en `MVP2`). Si no, el siguiente PR de `MVP2` hacia `main` vuelve a publicar el cambio revertido.

La reversión solo restaura archivos del tema. No deshace cambios en la base de datos, opciones de WordPress ni ajustes del servidor.

## Qué hacer si el webhook falla

El verificador de Actions solo observa. Cuando falla el primer paso (el marcador no coincide tras 36 intentos, unos 3 minutos), abre **Settings → Webhooks → Recent Deliveries**, selecciona la entrega del push a `main` y lee **Response**: el webhook devuelve el registro completo de la publicación y una línea final `branch=… head=… status=… rollback=… version=…`. Ahí no hace falta acceso al servidor.

| Respuesta de la entrega | Qué significa | Qué hacer |
| --- | --- | --- |
| 404 `Not found` | `BSC_DEPLOY_WEBHOOK_ENABLED` no es `1`, `true` o `yes` | Lo corrige quien administra el servidor. |
| 403 `Invalid signature` | El secreto del webhook en GitHub no coincide con `GITHUB_WEBHOOK_SECRET` | Lo corrige quien administra el servidor o el secreto del webhook. |
| 500 `Webhook secret is not configured` | `GITHUB_WEBHOOK_SECRET` está vacío en el servidor | Lo corrige quien administra el servidor. |
| 202 `Ignored ref` o `Ignored event` | El push no fue a la rama configurada (`main` por defecto) o no era un `push` | Nada que hacer si la rama no era `main`. |
| 500 con `status=SYNC_FAILED` | Falló un comando de Git; producción conserva el commit anterior (`head=` lo indica) y el marcador no cambia | Lee el comando que falló en la respuesta. Si fue un fallo de red, usa **Redeliver**. |
| 500 con `status=SMOKE_FAILED` y `rollback=rolled back to <sha> (site recovered)` | La portada no respondió tras publicar; el webhook volvió solo al commit anterior y el marcador reporta ese commit | El sitio está estable en la versión anterior. Corrige el cambio y publícalo de nuevo, o revierte el PR (sección anterior) para que `main` vuelva a coincidir con producción. |
| 500 con `SITE STILL DOWN` | Falló la publicación y también la recuperación | Requiere intervención en el servidor. Avisa a quien lo administra con el SHA anterior (`previous HEAD`) de la respuesta. |
| `version=failed` | Se publicó el código pero no se pudo escribir `deploy-version.txt` | El verificador fallará aunque el sitio esté bien. Avisa a quien administra el servidor. |
| Tiempo agotado o 5xx del servidor | Interrupción temporal | Usa **Redeliver**. |

Notas:

- **Redeliver** es seguro: el webhook solo comprueba la rama del payload y despliega el `origin/main` actual, no el commit de la entrega antigua. Después ejecuta de nuevo la comprobación (**Re-run jobs** o **Run workflow** sobre `main`) y repite el bloque de PowerShell.
- Una reversión automática deja a producción en un commit distinto de `main`. Hasta que `main` y el marcador coincidan, no abras más publicaciones.
- El verificador no distingue una publicación pendiente de una reversión automática: ambas muestran un SHA distinto. La entrega del webhook es la que lo aclara.
- El verificador solo comprueba el marcador, la portada, la tienda, el carrito y el checkout. No detecta fallos en otras rutas, en la base de datos ni en archivos que no cambien el estado HTTP de esas cuatro páginas.

## Ensayo local de la reversión

`tools/rehearse-deploy.sh` monta un remoto Git descartable, un clon que hace de producción y el `cicd/deploy.php` real servido con `php -S`. Recorre publicación A→B, reversión con `git revert` (C, mismo árbol que A), fallo de humo con reversión automática, historial reescrito y exclusión de `tools/`, `tests/` y `.github/`. Requiere `git`, `curl`, `openssl` y PHP:

```sh
BSC_REHEARSAL_PHP=/ruta/a/php tools/rehearse-deploy.sh /ruta/nueva/ensayo
```

Resultado del último ensayo: 33 comprobaciones correctas, 0 fallidas. Conclusiones:

- Un commit de reversión se publica por avance rápido y el marcador pasa a ese commit.
- `deploy.php` usa `git reset --hard origin/main`, por lo que aplica también un historial reescrito. `git merge --ff-only` sobre el mismo historial se niega. Si el servidor real restringe la actualización a avance rápido, aplica el paso 3 de la sección sobre HTTP 500.
- Si falla el humo, el webhook vuelve al commit anterior y escribe ese commit en el marcador; por eso el verificador queda en rojo.
- `tests/verify-deploy-workflow.test.cjs` ejecuta los scripts de `verify-deploy.yml` con `curl` simulado: falla con marcador distinto o sin respuesta, con un 500 en cualquiera de las cuatro páginas, con `Cache-Control` público en carrito o checkout y sin él en portada o tienda.

No cubre Nginx, PHP-FPM, OPcache, la caché de página ni las cabeceras reales. Esas siguen verificándose en producción con el workflow. `php -S` no rellena `filter_input(INPUT_SERVER)`, así que el ensayo sirve una copia de `deploy.php` que lee `$_SERVER`; el resto del archivo es idéntico.

## Pagos y reembolsos de GA4

En el flujo web de GA4 de la tienda, crea un secreto en **Administrar → Flujos de datos → Measurement Protocol → Secretos de API**. Guárdalo en el servidor como variable de entorno `BSC_GA4_API_SECRET` o como constante del mismo nombre en `wp-config.php`. El panel de configuración de BSC indica si está disponible, sin mostrar su valor.

Con esa configuración, GA4 recibe los pagos confirmados y los reembolsos de pedidos con consentimiento de analítica registrado en el checkout. Verifica un pedido pagado y un reembolso de prueba en la propiedad correspondiente.
