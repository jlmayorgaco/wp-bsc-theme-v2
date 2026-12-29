# Una ejecución del planificador de la demo. No almacena credenciales.
param(
    [Parameter(Mandatory)][string]$Php,
    [Parameter(Mandatory)][string]$WpCli,
    [Parameter(Mandatory)][ValidateRange(1,65535)][int]$Port
)
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '..\..\..\..')).Path.TrimEnd('\')
$guard = Join-Path $PSScriptRoot 'bsc-chat-local-guard.php'
if (!(Test-Path -LiteralPath (Join-Path $root 'wp-load.php'))) { exit 2 }

# Si Local está apagado, salir antes de cargar WordPress.
$client = New-Object System.Net.Sockets.TcpClient
try {
    $result = $client.BeginConnect('127.0.0.1', $Port, $null, $null)
    if (!$result.AsyncWaitHandle.WaitOne(500)) { exit 0 }
    $client.EndConnect($result)
} catch [System.Net.Sockets.SocketException] {
    exit 0
} finally {
    $client.Dispose()
}

$extensions = Join-Path (Split-Path $Php -Parent) 'ext'
$options = @('-n', '-d', "extension_dir=$extensions", '-d', 'memory_limit=512M')
foreach ($extension in 'mbstring','openssl','sodium','mysqli','curl') {
    $options += @('-d', "extension=$extension")
}
$command = @($WpCli, "--path=$root", "--require=$guard", '--no-color',
    'action-scheduler', 'run', '--group=bsc-chat', '--hooks=bsc_chat_job,bsc_chat_watchdog',
    '--batches=3', '--batch-size=25')
& $Php @options @command
exit $LASTEXITCODE
