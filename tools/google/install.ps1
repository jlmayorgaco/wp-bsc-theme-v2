#Requires -Version 5.1
# Run as the user who owns the two local, encrypted read-only grants.
[CmdletBinding()]
param([string] $Python, [switch] $PrepareOnly)
$ErrorActionPreference = 'Stop'
$root = Join-Path $env:LOCALAPPDATA 'BSC\panel'
$runtime = Join-Path $root 'runtime'
$google = Join-Path $runtime 'google'
$py = Join-Path $root 'venv\Scripts\python.exe'
$node = (Get-Command node.exe -CommandType Application | Select-Object -First 1).Source
if ((Get-TimeZone).Id -ne 'SA Pacific Standard Time') { throw 'Revisa la zona horaria. Esta tarea usa la hora de Bogota.' }
if (-not (Test-Path -LiteralPath $py)) {
    if (-not $Python) { throw 'Indica la ruta de Python 3.10 o posterior con -Python.' }
    & $Python -m venv (Join-Path $root 'venv')
    if ($LASTEXITCODE -ne 0) { throw 'No se pudo crear el entorno.' }
}
& $py -I -c "import importlib.metadata as m,sys; sys.exit(0 if any(d.name=='analytics-mcp' and d.version=='1.1.1' for d in m.distributions()) else 1)"
if ($LASTEXITCODE -ne 0) {
    & $py -I -m pip install --disable-pip-version-check --only-binary=:all: --no-input analytics-mcp==1.1.1
    if ($LASTEXITCODE -ne 0) { throw 'Fallo la instalacion de analytics-mcp.' }
}
New-Item -ItemType Directory -Force -Path $google | Out-Null
# Only distribute audited local dependencies. The task never executes a changing checkout.
foreach ($file in 'analytics_mcp_stdio.py','mcp-client.cjs','panel.html','panel-ui.js','data.cjs','update.cjs') {
    Copy-Item -LiteralPath (Join-Path $PSScriptRoot $file) -Destination $google
}
$tools = Split-Path -Parent $PSScriptRoot
$dictionary = Join-Path $root 'js'
New-Item -ItemType Directory -Force -Path $dictionary | Out-Null
Copy-Item -LiteralPath (Join-Path (Split-Path -Parent $tools) 'js\analytics-journey.js') -Destination $dictionary
foreach ($file in 'bsc-daily-close.cjs','bsc-report.ps1','bsc-google-panel.cjs','bsc-ga4-connect.cjs','bsc-ga4-daily.cjs') {
    Copy-Item -LiteralPath (Join-Path $tools $file) -Destination $runtime
}
if ($PrepareOnly) { return }
$taskName = 'BSC - Panel de Google'
$owner = [System.Security.Principal.WindowsIdentity]::GetCurrent().Name
$wscript = Join-Path $env:SystemRoot 'System32\wscript.exe'
$launcher = Join-Path $root 'actualizar.vbs'
$script = Join-Path $google 'update.cjs'
$label = 'BSC Google Analytics MCP - panel privado de solo lectura'
$existing = Get-ScheduledTask -TaskName $taskName -TaskPath '\' -ErrorAction SilentlyContinue
if ($existing -and ($existing.Description -ne $label -or $existing.State -eq 'Running')) { throw 'Revisa la tarea existente antes de instalar.' }
# No console on screen. Propagate the Node exit code to Task Scheduler.
$body = 'Dim shell, rc' + [Environment]::NewLine + 'Set shell = CreateObject("WScript.Shell")' + [Environment]::NewLine +
    'rc = shell.Run("""' + $node + '"" ""' + $script + '"" --auto", 0, True)' + [Environment]::NewLine + 'WScript.Quit rc'
[IO.File]::WriteAllText($launcher,$body,[Text.Encoding]::Unicode)
$action = New-ScheduledTaskAction -Execute $wscript -Argument ('//B //Nologo "' + $launcher + '"') -WorkingDirectory $root
$principal = New-ScheduledTaskPrincipal -UserId $owner -LogonType Interactive -RunLevel Limited
$triggers = @(
    New-ScheduledTaskTrigger -Daily -At '08:00'
    New-ScheduledTaskTrigger -Daily -At '17:00'
    New-ScheduledTaskTrigger -AtLogOn -User $owner
)
$settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 20) -RestartCount 2 -RestartInterval (New-TimeSpan -Minutes 15)
Register-ScheduledTask -TaskName $taskName -TaskPath '\' -Description $label -Principal $principal -Settings $settings -Trigger $triggers -Action $action -Force | Out-Null
Get-ScheduledTask -TaskName $taskName -TaskPath '\' | Select-Object TaskName,State
