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

## Pagos y reembolsos de GA4

En el flujo web de GA4 de la tienda, crea un secreto en **Administrar → Flujos de datos → Measurement Protocol → Secretos de API**. Guárdalo en el servidor como variable de entorno `BSC_GA4_API_SECRET` o como constante del mismo nombre en `wp-config.php`. El panel de configuración de BSC indica si está disponible, sin mostrar su valor.

Con esa configuración, GA4 recibe los pagos confirmados y los reembolsos de pedidos con consentimiento de analítica registrado en el checkout. Verifica un pedido pagado y un reembolso de prueba en la propiedad correspondiente.
