# PowerShell 7 with Docker, or Windows PowerShell 5.1+ with a local MySQL 8 given by -LocalMySql <bin>.
# Uses disposable MySQL only, with no WordPress configuration or volume mounts.
[CmdletBinding()]
param(
    [string]$Php = 'php', [switch]$WithWoo, [switch]$Hpos,
    # Folder with mysqld, mysql, mysqladmin and mysqldump. A temporary server is created and removed.
    [string]$LocalMySql,
    [int]$Port,
    # WordPress libraries for -WithWoo when the theme is not inside wp-content/themes.
    [string]$WpRoot
)
if ($Hpos) { $WithWoo = $true }
$ErrorActionPreference = 'Stop'
$onWindows = $env:OS -eq 'Windows_NT'
$phpPath = (Get-Command $Php -CommandType Application | Select-Object -First 1).Source
$id = [guid]::NewGuid().ToString('N')
$box = 'bsc-dw-test-' + $id
$tmp = [IO.Path]::GetFullPath([IO.Path]::GetTempPath()).TrimEnd('\', '/')
$work = Join-Path $tmp ('bsc-dw-work-' + $id)
$labPath = Join-Path $tmp $box
$started = $false
$server = $null
$verified = $false
$rootPass = [guid]::NewGuid().ToString('N')
$vars = @{}
function Set-LabVariable([string]$Name, [string]$Value) {
    if (!$vars.ContainsKey($Name)) { $vars[$Name] = [Environment]::GetEnvironmentVariable($Name) }
    [Environment]::SetEnvironmentVariable($Name, $Value)
}
function Get-LabTool([string]$Name) {
    $file = if ($onWindows) { "$Name.exe" } else { $Name }
    (Resolve-Path -LiteralPath (Join-Path $LocalMySql $file)).Path
}
# The root password reaches only the MySQL clients, never the PHP tests.
function Invoke-LocalClient([scriptblock]$Call) {
    $env:MYSQL_PWD = $rootPass
    try { & $Call } finally { $env:MYSQL_PWD = $null }
}
function Invoke-LabSql([string]$Sql) {
    if ($LocalMySql) {
        Invoke-LocalClient { $Sql | & $mysql @cli }
    } else {
        $Sql | docker exec -i $box sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot'
    }
    if ($LASTEXITCODE) { throw "MySQL exit $LASTEXITCODE" }
}
function Export-LabDatabase([string]$Database, [string]$File) {
    if ($LocalMySql) {
        Invoke-LocalClient { & $mysqldump @cli --single-transaction --no-tablespaces "--result-file=$File" $Database }
        if ($LASTEXITCODE) { throw "Copia exit $LASTEXITCODE" }
    } else {
        docker exec $box sh -c ('MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysqldump -uroot --single-transaction --no-tablespaces --result-file=/tmp/copy.sql ' + $Database)
        if ($LASTEXITCODE) { throw "Copia exit $LASTEXITCODE" }
        docker cp "${box}:/tmp/copy.sql" $File
        if ($LASTEXITCODE) { throw "Copia exit $LASTEXITCODE" }
    }
}
# Returns the exit code of the MySQL client so that a rejected copy can be asserted.
function Import-LabDatabase([string]$Database, [string]$File) {
    if ($LocalMySql) {
        $env:MYSQL_PWD = $rootPass
        try {
            $options = @{ FilePath = $mysql; ArgumentList = $cli + "--database=$Database"; RedirectStandardInput = $File
                RedirectStandardError = "$File.err"; NoNewWindow = $true; PassThru = $true }
            # Start-Process -Wait adds about a second of polling, which would distort the restore time.
            $client = Start-Process @options
            $null = $client.Handle
            $client.WaitForExit()
            return $client.ExitCode
        } finally { $env:MYSQL_PWD = $null }
    }
    docker cp $File "${box}:/tmp/restore.sql" | Out-Null
    docker exec $box sh -c ('MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot ' + $Database + ' </tmp/restore.sql 2>/tmp/restore.err') | Out-Null
    return $LASTEXITCODE
}
function Restore-LabDatabase([string]$Database, [string]$File) {
    if (Import-LabDatabase $Database $File) { throw "No se pudo restaurar $Database" }
}
function Invoke-LabTest([string]$File, [string[]]$Stage = @()) {
    $options = @()
    if ($onWindows) {
        $dir = Split-Path -Parent $phpPath
        $options = @('-n', '-d', "extension_dir=$dir\ext", '-d', 'extension=pdo_mysql', '-d', 'extension=mysqli', '-d', 'extension=mbstring',
            '-d', 'memory_limit=512M', '-d', 'allow_url_fopen=0', '-d', 'disable_functions=mail,curl_exec,fsockopen,stream_socket_client')
    }
    & $phpPath @options "$PSScriptRoot/../tests/warehouse/$File.php" @Stage
    if ($LASTEXITCODE) { throw "$File exit $LASTEXITCODE" }
}
try {
    New-Item -ItemType Directory -Path $work | Out-Null
    New-Item -ItemType Directory -Path (Join-Path $work 'lab') | Out-Null
    Set-LabVariable BSC_DW_LAB_TEMP (Join-Path $work 'lab')
    $shell = Get-Command sh -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($shell) { Set-LabVariable BSC_DW_SH $shell.Source }
    elseif ($onWindows -and (Test-Path -LiteralPath "$env:ProgramFiles\Git\bin\sh.exe")) { Set-LabVariable BSC_DW_SH "$env:ProgramFiles\Git\bin\sh.exe" }
    Set-LabVariable BSC_DW_PRIVACY_KEY ([guid]::NewGuid().ToString('N'))
    Set-LabVariable BSC_DW_HOST 127.0.0.1
    Set-LabVariable BSC_DW_DB bsc_dw_test
    Set-LabVariable BSC_DW_MIGRATOR_USER dw_install
    Set-LabVariable BSC_DW_WRITER_USER dw_run
    Set-LabVariable BSC_DW_READER_USER dw_read
    foreach ($role in 'MIGRATOR', 'WRITER', 'READER') {
        Set-LabVariable "BSC_DW_$($role)_PASS" ([guid]::NewGuid().ToString('N'))
    }
    if ($LocalMySql) {
        $mysqld = Get-LabTool mysqld
        $mysql = Get-LabTool mysql
        $mysqladmin = Get-LabTool mysqladmin
        $mysqldump = Get-LabTool mysqldump
        if (!$Port) {
            $probe = [Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback, 0)
            $probe.Start()
            $Port = $probe.LocalEndpoint.Port
            $probe.Stop()
        } elseif ([Net.NetworkInformation.IPGlobalProperties]::GetIPGlobalProperties().GetActiveTcpListeners().Port -contains $Port) {
            throw "Puerto $Port ocupado"
        }
        $data = Join-Path $work 'db'
        $init = @{ FilePath = $mysqld; ArgumentList = "--no-defaults --initialize-insecure --datadir=`"$data`" --console"
            RedirectStandardError = (Join-Path $work 'init.log'); Wait = $true; PassThru = $true; NoNewWindow = $true }
        if ((Start-Process @init).ExitCode) { throw 'No se pudo crear la base temporal' }
        $log = Join-Path $work 'mysqld.log'
        $run = @{ FilePath = $mysqld
            ArgumentList = "--no-defaults --datadir=`"$data`" --port=$Port --mysqlx=OFF --bind-address=127.0.0.1 --skip-log-bin --console"
            RedirectStandardError = $log; PassThru = $true; NoNewWindow = $true }
        $server = Start-Process @run
        $deadline = (Get-Date).AddSeconds(90)
        do {
            Start-Sleep -Milliseconds 400
            if ($server.HasExited) { throw 'MySQL temporal detenido' }
            if ((Get-Date) -gt $deadline) { throw 'MySQL no responde' }
        } until ((Get-Content -LiteralPath $log -Raw) -match 'ready for connections')
        $cli = @('--no-defaults', '--host=127.0.0.1', "--port=$Port", '--user=root')
        # Nothing is written until the server answering on this port proves it is the one created here.
        $actual = & $mysql @cli -N -B -r -e 'SELECT @@datadir'
        if ($LASTEXITCODE -or [IO.Path]::GetFullPath($actual).TrimEnd('\', '/') -ne $data) { throw 'El puerto no corresponde a la base temporal' }
        $verified = $true
        "ALTER USER 'root'@'localhost' IDENTIFIED BY '$rootPass';" | & $mysql @cli
        if ($LASTEXITCODE) { throw 'No se pudo proteger la base temporal' }
        Set-LabVariable BSC_DW_PORT "$Port"
    } else {
        Set-LabVariable MYSQL_ROOT_PASSWORD $rootPass
        docker run --rm -d --name $box --tmpfs /var/lib/mysql:rw -p 127.0.0.1::3306 -e MYSQL_ROOT_PASSWORD mysql:8.0 --innodb-buffer-pool-size=64M | Out-Null
        if ($LASTEXITCODE) { throw 'Error creando MySQL de prueba' }
        $started = $true
        $deadline = (Get-Date).AddSeconds(90)
        do {
            Start-Sleep -Milliseconds 700
            docker exec $box sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -h127.0.0.1 -uroot -e "SELECT 1"' 2>$null | Out-Null
            if ((Get-Date) -gt $deadline) { throw 'MySQL no responde' }
        } while ($LASTEXITCODE)
        Set-LabVariable BSC_DW_PORT ((docker port $box 3306/tcp).Split(':')[-1])
    }
    Invoke-LabSql @"
CREATE DATABASE bsc_dw_test;
CREATE USER 'dw_install'@'%' IDENTIFIED BY '$env:BSC_DW_MIGRATOR_PASS';
CREATE USER 'dw_run'@'%' IDENTIFIED BY '$env:BSC_DW_WRITER_PASS';
CREATE USER 'dw_read'@'%' IDENTIFIED BY '$env:BSC_DW_READER_PASS';
GRANT CREATE,REFERENCES,SELECT,INSERT ON bsc_dw_test.* TO 'dw_install'@'%';
GRANT SELECT,INSERT,UPDATE,DELETE ON bsc_dw_test.* TO 'dw_run'@'%';
"@
    foreach ($name in 'costs', 'history', 'history_ref', 'alerts', 'backup') {
        Invoke-LabSql @"
CREATE DATABASE bsc_dw_lab_$name;
GRANT CREATE,REFERENCES,SELECT,INSERT ON bsc_dw_lab_$name.* TO 'dw_install'@'%';
GRANT SELECT,INSERT,UPDATE,DELETE ON bsc_dw_lab_$name.* TO 'dw_run'@'%';
"@
    }
    foreach ($name in 'restore', 'partial', 'cut') {
        Invoke-LabSql "CREATE DATABASE bsc_dw_lab_$name; GRANT SELECT,INSERT,UPDATE,DELETE ON bsc_dw_lab_$name.* TO 'dw_run'@'%';"
    }
    Invoke-LabTest migrate
    Invoke-LabSql "GRANT SELECT ON bsc_dw_test.dw_daily TO 'dw_read'@'%'; GRANT SELECT ON bsc_dw_test.dw_publication TO 'dw_read'@'%';"
    Invoke-LabTest load
    Invoke-LabTest source
    Invoke-LabSql "CREATE DATABASE bsc_dw_restore; GRANT SELECT,INSERT,UPDATE,DELETE ON bsc_dw_restore.* TO 'dw_run'@'%';"
    $copy = Join-Path $work 'base.sql'
    $watch = [Diagnostics.Stopwatch]::StartNew()
    Export-LabDatabase bsc_dw_test $copy
    Write-Output "Copia sintetica en $($watch.ElapsedMilliseconds) ms"
    $watch.Restart()
    Restore-LabDatabase bsc_dw_restore $copy
    Write-Output "Restauracion sintetica en $($watch.ElapsedMilliseconds) ms"
    Invoke-LabTest privacy
    Invoke-LabTest costs
    Invoke-LabTest history
    Invoke-LabTest alerts

    # DW-10. Backup and restore rehearsal with separate times.
    Invoke-LabTest recovery seed
    $full = Join-Path $work 'full.sql'
    $partial = Join-Path $work 'partial.sql'
    $watch.Restart()
    Export-LabDatabase bsc_dw_lab_backup $full
    Write-Output "Historial de 24 meses: copia en $($watch.ElapsedMilliseconds) ms, $((Get-Item -LiteralPath $full).Length) bytes"
    $watch.Restart()
    Restore-LabDatabase bsc_dw_lab_restore $full
    Write-Output "Historial de 24 meses: restauracion en $($watch.ElapsedMilliseconds) ms"
    Invoke-LabTest recovery cut, $full, $partial
    Restore-LabDatabase bsc_dw_lab_partial $partial
    if (!(Import-LabDatabase bsc_dw_lab_cut "$partial.mid")) { throw 'MySQL acepto una copia cortada dentro de una sentencia' }
    Write-Output 'PASS DW-10 MySQL rechaza la copia cortada dentro de una sentencia'
    $watch.Restart()
    Invoke-LabTest recovery verify
    Write-Output "Verificacion de la copia y bajas en $($watch.ElapsedMilliseconds) ms"

    if ($WithWoo) {
        New-Item -ItemType Directory -Path $labPath | Out-Null
        if ($WpRoot) { Set-LabVariable BSC_DW_WP_ROOT (Resolve-Path -LiteralPath $WpRoot).Path }
        Set-LabVariable BSC_DW_WP_TEMP $labPath
        Set-LabVariable BSC_DW_WP_HPOS ([int][bool]$Hpos)
        Set-LabVariable BSC_DW_WP_PASSWORD ([guid]::NewGuid().ToString('N'))
        Invoke-LabSql @"
CREATE DATABASE wp_lab;
CREATE USER 'wp_lab'@'%' IDENTIFIED BY '$env:BSC_DW_WP_PASSWORD';
GRANT ALL ON wp_lab.* TO 'wp_lab'@'%';
CREATE DATABASE bsc_dw_integration;
GRANT CREATE,REFERENCES,SELECT,INSERT ON bsc_dw_integration.* TO 'dw_install'@'%';
GRANT SELECT,INSERT,UPDATE,DELETE ON bsc_dw_integration.* TO 'dw_run'@'%';
"@
        Invoke-LabTest woo install
        Invoke-LabTest woo exercise
        if (!(Test-Path -LiteralPath (Join-Path $labPath 'passed'))) { throw 'WooCommerce no completo la prueba' }
    }
} finally {
    if ($server -and !$server.HasExited) {
        if ($verified) {
            Invoke-LocalClient { & $mysqladmin @cli shutdown }
            $server.WaitForExit(20000) | Out-Null
        }
        # Only the process started by this run.
        if (!$server.HasExited) { Stop-Process -InputObject $server -Force; $server.WaitForExit(10000) | Out-Null }
    }
    if ($started) { docker stop -t 2 $box | Out-Null }
    # Remove only the two folders this run created directly under the temporary directory.
    foreach ($path in $work, $labPath) {
        if ((Test-Path -LiteralPath $path) -and (Split-Path -Parent $path) -eq $tmp -and (Split-Path -Leaf $path) -match '^bsc-dw-(work|test)-[a-f0-9]{32}$' -and
            !((Get-Item -LiteralPath $path).Attributes -band [IO.FileAttributes]::ReparsePoint)) {
            Remove-Item -LiteralPath $path -Recurse -Force
        }
    }
    foreach ($name in $vars.Keys) { [Environment]::SetEnvironmentVariable($name, $vars[$name]) }
}
