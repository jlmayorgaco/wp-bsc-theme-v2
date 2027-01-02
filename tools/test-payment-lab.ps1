# Laboratorio aislado de cobros y privacidad (DAT01, REV01, REV02).
#
# MySQL 8.0 de LocalWP temporal, solo en 127.0.0.1, con datos, usuarios y claves efímeros que se eliminan al final.
# Nunca usa wp-config.php, la base de la tienda ni la red. Las bibliotecas de WordPress, WooCommerce y Wompi se leen de
# -WpRoot (o BSC_WP_ROOT) sin escribir nada allí.
#
#   pwsh -NoProfile -File tools/test-payment-lab.ps1 -Suites DAT01,OPS02
#   pwsh -NoProfile -File tools/test-payment-lab.ps1 -Woo tests/rev01-payment-concurrency-integration.php -Hpos 1
param(
	[string[]] $Suites = @(),
	[string[]] $Woo = @(),
	[ValidateSet('0', '1')][string] $Hpos = '1',
	[int] $Port = 39519,
	[string] $WpRoot = $env:BSC_WP_ROOT,
	[string] $Php = $env:BSC_PHP,
	[string] $MysqlBin = "$env:APPDATA\Local\lightning-services\mysql-8.0.35+4\bin\win64\bin",
	[switch] $Full
)
$ErrorActionPreference = 'Stop'
$theme = (Resolve-Path -LiteralPath (Split-Path $PSScriptRoot -Parent)).Path
if (-not $Php) { $Php = "$env:APPDATA\Local\lightning-services\php-8.2.29+0\bin\win64\php.exe" }
if (-not (Test-Path -LiteralPath $Php) -or -not (Test-Path -LiteralPath "$MysqlBin\mysqld.exe")) { throw 'Falta PHP 8.2 o MySQL 8.0 local (BSC_PHP, -MysqlBin).' }
$Suites = @($Suites | ForEach-Object { $_ -split ',' } | Where-Object { $_ })
$Woo = @($Woo | ForEach-Object { $_ -split ',' } | Where-Object { $_ })
if ($Woo.Count -and (-not $WpRoot -or -not (Test-Path -LiteralPath "$WpRoot\wp-settings.php") -or -not (Test-Path -LiteralPath "$WpRoot\wp-content\plugins\woocommerce\woocommerce.php"))) {
	throw 'Las pruebas Woo necesitan -WpRoot (o BSC_WP_ROOT) con WordPress y WooCommerce.'
}
if ([Net.NetworkInformation.IPGlobalProperties]::GetIPGlobalProperties().GetActiveTcpListeners().Port -contains $Port) { throw "Puerto $Port ocupado." }

$tmp = [IO.Path]::GetFullPath([IO.Path]::GetTempPath()).TrimEnd('\')
$lab = Join-Path $tmp ('bsc-lab-' + [guid]::NewGuid().ToString('N'))
New-Item -Path $lab -ItemType Directory | Out-Null
$proc = $null
$verified = $false
$failed = @()
try {
	$init = Start-Process -WindowStyle Hidden -FilePath "$MysqlBin\mysqld.exe" -ArgumentList "--no-defaults --initialize-insecure --datadir=""$lab\db"" --console" -RedirectStandardError "$lab\init.log" -Wait -PassThru
	if ($init.ExitCode) { throw 'No se pudo inicializar el MySQL temporal.' }
	$proc = Start-Process -WindowStyle Hidden -FilePath "$MysqlBin\mysqld.exe" -ArgumentList "--no-defaults --datadir=""$lab\db"" --port=$Port --mysqlx=OFF --bind-address=127.0.0.1 --skip-log-bin --console" -RedirectStandardError "$lab\mysqld.log" -PassThru
	for ($i = 0; $i -lt 100; $i++) {
		Start-Sleep -Milliseconds 400
		if ($proc.HasExited) { throw 'El MySQL temporal se detuvo.' }
		if ((Get-Content "$lab\mysqld.log" -Raw) -match 'ready for connections') { break }
	}
	$cli = @('--no-defaults', '--host=127.0.0.1', "--port=$Port", '--user=root')
	# Antes de cualquier escritura: el servidor que responde es el nuestro.
	$actual = & "$MysqlBin\mysql.exe" @cli -N -e 'SELECT @@datadir'
	if ($LASTEXITCODE -or $actual.Replace('\\', '\').TrimEnd('\') -ne "$lab\db") { throw 'El servidor del puerto no es el temporal.' }
	$verified = $true
	$password = [guid]::NewGuid().ToString('N')
	@"
CREATE DATABASE bsc_chat_test_w19;
CREATE DATABASE wp_lab;
CREATE USER 'test_chat'@'127.0.0.1' IDENTIFIED BY '$password';
CREATE USER 'wp_lab'@'127.0.0.1' IDENTIFIED BY '$password';
GRANT ALL ON bsc_chat_test_w19.* TO 'test_chat'@'127.0.0.1';
GRANT ALL ON wp_lab.* TO 'wp_lab'@'127.0.0.1';
"@ | & "$MysqlBin\mysql.exe" @cli
	if ($LASTEXITCODE) { throw 'No se pudieron preparar las bases efímeras.' }

	$ext = Join-Path (Split-Path $Php -Parent) 'ext'
	@"
extension_dir="$ext"
extension=mbstring
extension=mysqli
extension=pdo_mysql
extension=openssl
extension=sodium
extension=intl
extension=fileinfo
extension=gd
memory_limit=768M
allow_url_fopen=0
disable_functions=mail,curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client
"@ | Set-Content -LiteralPath "$lab\php.ini" -Encoding ascii
	# Las suites del chat usan exec, shell_exec y Node local (compilados); la red y el correo siguen cortados.
	$node = "$env:ProgramFiles\nodejs"
	if (-not (Get-Command node -ErrorAction SilentlyContinue) -and (Test-Path -LiteralPath "$node\node.exe")) { $env:PATH = "$node;$env:PATH" }
	$env:PHPRC = $lab
	$env:BSC_CHAT_TEST_DB_DISPOSABLE = '1'
	$env:BSC_CHAT_TEST_DB_HOST = "127.0.0.1:$Port"
	$env:BSC_CHAT_TEST_DB_NAME = 'bsc_chat_test_w19'
	$env:BSC_CHAT_TEST_DB_USER = 'test_chat'
	$env:BSC_CHAT_TEST_DB_PASSWORD = $password
	$env:BSC_CHAT_ENV_FILE = ''

	Push-Location -LiteralPath $theme
	try {
		# Windows PowerShell 5.1 convierte la salida de error nativa en error terminante: aquí se juzga por el código de salida.
		$ErrorActionPreference = 'Continue'
		foreach ($suite in $Suites) {
			$log = "$lab\$suite.log"
			& $Php plugins/bsc-chat/tests/run.php $suite *> $log
			$code = $LASTEXITCODE
			Write-Output "== $suite exit=$code"
			if ($code -or $Full) { Get-Content $log } else { Get-Content $log -Tail 3 }
			if ($code) { $failed += $suite }
		}
		if ($Woo.Count) {
			# Con WordPress cargado, además, sin ejecutar órdenes del sistema (los procesos hijos usan proc_open).
			(Get-Content -LiteralPath "$lab\php.ini") -replace '^disable_functions=', 'disable_functions=exec,shell_exec,passthru,system,' | Set-Content -LiteralPath "$lab\php.ini" -Encoding ascii
			$env:BSC_LAB = '1'
			$env:BSC_LAB_WP_ROOT = (Resolve-Path -LiteralPath $WpRoot).Path
			$env:BSC_LAB_DB_PORT = "$Port"
			$env:BSC_LAB_DB_PASSWORD = $password
			$env:BSC_LAB_HPOS = $Hpos
			$env:BSC_TEST_TMP = $lab
			foreach ($test in $Woo) {
				$path = (Resolve-Path -LiteralPath (Join-Path $theme $test)).Path
				if (-not $path.StartsWith("$theme\tests\")) { throw 'Solo pruebas bajo tests/.' }
				$name = [IO.Path]::GetFileNameWithoutExtension($path)
				# Cada prueba parte de una base y una carpeta de contenido nuevas: opciones, claves y testigos no pasan a la siguiente.
				'DROP DATABASE wp_lab; CREATE DATABASE wp_lab;' | & "$MysqlBin\mysql.exe" @cli
				if ($LASTEXITCODE) { throw 'No se pudo recrear wp_lab.' }
				$content = Join-Path $lab ('bsc-lab-content-' + [guid]::NewGuid().ToString('N'))
				New-Item -Path $content -ItemType Directory | Out-Null
				$env:BSC_LAB_CONTENT = $content
				$log = "$lab\install-$name.log"
				& $Php tests/support/isolated-wp.php install *> $log
				if ($LASTEXITCODE) { Get-Content $log -Tail 20; throw 'No se pudo instalar WordPress en el laboratorio.' }
				$log = "$lab\$name.log"
				& $Php $path *> $log
				$code = $LASTEXITCODE
				Write-Output "== $name (HPOS=$Hpos) exit=$code"
				Get-Content $log
				if ($code) { $failed += $name }
			}
		}
	} finally {
		$ErrorActionPreference = 'Stop'
		Pop-Location
	}
} finally {
	if ($proc -and -not $proc.HasExited) {
		if ($verified) { & "$MysqlBin\mysqladmin.exe" @cli shutdown; $proc.WaitForExit(20000) | Out-Null }
		if (-not $proc.HasExited) { Stop-Process -Id $proc.Id -Force; $proc.WaitForExit(10000) | Out-Null }
	}
	# Borra solo la carpeta temporal creada arriba, tras comprobar nombre, ubicación y que no sea un enlace.
	if ((-not $proc -or $proc.HasExited) -and (Resolve-Path -LiteralPath $lab).Path -eq $lab -and (Split-Path $lab -Parent) -eq $tmp -and (Split-Path $lab -Leaf) -match '^bsc-lab-[a-f0-9]{32}$' -and -not ((Get-Item -LiteralPath $lab).Attributes -band [IO.FileAttributes]::ReparsePoint)) {
		Remove-Item -LiteralPath $lab -Recurse -Force
	}
}
if ($failed.Count) { Write-Output "FALLARON: $($failed -join ', ')"; exit 1 }
Write-Output 'LABORATORIO OK'
