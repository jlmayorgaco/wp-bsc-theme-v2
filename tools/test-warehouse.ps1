# PowerShell 7. Uses disposable MySQL only, with no WordPress configuration or volume mounts.
[CmdletBinding()]
param([string]$Php = 'php', [switch]$WithWoo, [switch]$Hpos)
if ($Hpos) { $WithWoo = $true }
$ErrorActionPreference = 'Stop'
$phpPath = (Get-Command $Php -CommandType Application).Source
$box = 'bsc-dw-test-' + [guid]::NewGuid().ToString('N')
$started = $false
$labRoot = $null
$vars = @{}
function Set-LabVariable([string]$Name, [string]$Value) {
    $vars[$Name] = [Environment]::GetEnvironmentVariable($Name)
    [Environment]::SetEnvironmentVariable($Name, $Value)
}
function Invoke-LabSql([string]$Sql) {
    $Sql | docker exec -i $box sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot'
    if ($LASTEXITCODE) { throw "MySQL exit $LASTEXITCODE" }
}
function Invoke-LabTest([string]$File, [string]$Stage = '') {
    $options = @()
    if ($IsWindows) {
        $dir = Split-Path -Parent $phpPath
        $options = @('-n','-d',"extension_dir=$dir\ext",'-d','extension=pdo_mysql','-d','extension=mysqli','-d','extension=mbstring')
    }
    & $phpPath @options "$PSScriptRoot/../tests/warehouse/$File.php" $Stage
    if ($LASTEXITCODE) { throw "$File exit $LASTEXITCODE" }
}
try {
    Set-LabVariable MYSQL_ROOT_PASSWORD ([guid]::NewGuid().ToString('N'))
    Set-LabVariable BSC_DW_PRIVACY_KEY ([guid]::NewGuid().ToString('N'))
    Set-LabVariable BSC_DW_HOST 127.0.0.1
    Set-LabVariable BSC_DW_DB bsc_dw_test
    Set-LabVariable BSC_DW_MIGRATOR_USER dw_install
    Set-LabVariable BSC_DW_WRITER_USER dw_run
    Set-LabVariable BSC_DW_READER_USER dw_read
    foreach ($role in 'MIGRATOR','WRITER','READER') {
        Set-LabVariable "BSC_DW_$($role)_PASS" ([guid]::NewGuid().ToString('N'))
    }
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
    Invoke-LabSql @"
CREATE DATABASE bsc_dw_test;
CREATE USER 'dw_install'@'%' IDENTIFIED BY '$env:BSC_DW_MIGRATOR_PASS';
CREATE USER 'dw_run'@'%' IDENTIFIED BY '$env:BSC_DW_WRITER_PASS';
CREATE USER 'dw_read'@'%' IDENTIFIED BY '$env:BSC_DW_READER_PASS';
GRANT CREATE,REFERENCES,SELECT,INSERT ON bsc_dw_test.* TO 'dw_install'@'%';
GRANT SELECT,INSERT,UPDATE,DELETE ON bsc_dw_test.* TO 'dw_run'@'%';
"@
    Invoke-LabTest migrate
    Invoke-LabSql "GRANT SELECT ON bsc_dw_test.dw_daily TO 'dw_read'@'%'; GRANT SELECT ON bsc_dw_test.dw_publication TO 'dw_read'@'%';"
    Invoke-LabTest load
    Invoke-LabTest source
    $watch = [Diagnostics.Stopwatch]::StartNew()
    Invoke-LabSql "CREATE DATABASE bsc_dw_restore; GRANT SELECT,INSERT,UPDATE,DELETE ON bsc_dw_restore.* TO 'dw_run'@'%';"
    docker exec $box sh -c 'export MYSQL_PWD="$MYSQL_ROOT_PASSWORD"; mysqldump -uroot --single-transaction --no-tablespaces bsc_dw_test >/tmp/test.sql && mysql -uroot bsc_dw_restore </tmp/test.sql'
    if ($LASTEXITCODE) { throw 'No se pudo restaurar la base aislada' }
    Write-Output "Copia y restauración sintética en $($watch.ElapsedMilliseconds) ms"
    Invoke-LabTest privacy
    if ($WithWoo) {
        $labPath = Join-Path ([IO.Path]::GetTempPath()) $box
        $labRoot = (New-Item -ItemType Directory -Path $labPath).FullName
        Set-LabVariable BSC_DW_WP_TEMP $labRoot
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
        if (!(Test-Path -LiteralPath (Join-Path $labRoot 'passed'))) { throw 'WooCommerce no completó la prueba' }
    }
} finally {
    if ($started) { docker stop -t 2 $box | Out-Null }
    if ($WithWoo -and $labRoot -and $labRoot -eq [IO.Path]::GetFullPath($labPath) -and
        (Resolve-Path -LiteralPath $labRoot).Path -eq (Join-Path ([IO.Path]::GetTempPath()) $box)) {
        Remove-Item -LiteralPath $labRoot -Recurse -Force
    }
    foreach ($name in $vars.Keys) { [Environment]::SetEnvironmentVariable($name, $vars[$name]) }
}
