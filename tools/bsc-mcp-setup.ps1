#Requires -Version 5.1
# Prepare a per-user Windows DPAPI credential. Only its fingerprint is displayed.
[CmdletBinding()]
param()
$ErrorActionPreference = 'Stop'
if ($env:OS -ne 'Windows_NT') { throw 'This setup requires Windows DPAPI.' }
$dir = Join-Path $env:LOCALAPPDATA 'BSC\mcp'
[void][IO.Directory]::CreateDirectory($dir)
$path = Join-Path $dir 'production.dpapi'
if (-not (Test-Path -LiteralPath $path)) {
    $bytes = New-Object byte[] 32
    $rng = [Security.Cryptography.RandomNumberGenerator]::Create()
    try { $rng.GetBytes($bytes) } finally { $rng.Dispose() }
    $raw = 'bsc_' + [BitConverter]::ToString($bytes).Replace('-', '').ToLowerInvariant()
    $encrypted = ConvertFrom-SecureString (ConvertTo-SecureString -String $raw -AsPlainText -Force)
    New-Item -Path $path -ItemType File -Value $encrypted -ErrorAction Stop | Out-Null
}
$secret = ConvertTo-SecureString (Get-Content -LiteralPath $path -Raw).Trim()
$raw = [Net.NetworkCredential]::new('', $secret).Password
if ($raw -cnotmatch '^bsc_[a-f0-9]{64}$') { throw 'Unexpected credential format.' }
$sha = [Security.Cryptography.SHA256]::Create()
try { $digest = $sha.ComputeHash([Text.Encoding]::ASCII.GetBytes($raw)) } finally { $sha.Dispose() }
$fingerprint = 'sha256:' + [BitConverter]::ToString($digest).Replace('-', '').ToLowerInvariant()
[IO.File]::WriteAllText((Join-Path $dir 'fingerprint.txt'), $fingerprint)

# The Codex helper writes directly to the client pipe, never to a config file.
$helper = Join-Path $dir 'headers.ps1'
@'
$ErrorActionPreference = 'Stop'
# Use the built-in modules of this PowerShell even when launched from another host.
$env:PSModulePath = Join-Path $PSHOME 'Modules'
$secret = ConvertTo-SecureString (Get-Content -LiteralPath (Join-Path $PSScriptRoot 'production.dpapi') -Raw).Trim()
$token = [Net.NetworkCredential]::new('', $secret).Password
if ($token -cnotmatch '^bsc_[a-f0-9]{64}$') { throw 'Unexpected credential format.' }
@{ Authorization = "Bearer $token" } | ConvertTo-Json -Compress
'@ | Set-Content -LiteralPath $helper -Encoding Ascii
if ($helper.Contains("'")) { throw 'This Windows profile path requires manual TOML escaping.' }
$config = @"
[mcp_servers.bsc_production]
url = "https://bubblesskincare.com/wp-json/bsc-mcp/v1/mcp"
http_headers_helper = 'powershell.exe -NoLogo -NonInteractive -NoProfile -File "$helper"'
enabled_tools = ["bsc_status", "bsc_sales", "bsc_orders", "bsc_products", "bsc_inventory", "bsc_carts", "bsc_funnel", "bsc_reconciliation"]
startup_timeout_sec = 20
tool_timeout_sec = 60
"@
[IO.File]::WriteAllText((Join-Path $dir 'config.toml'), $config + [Environment]::NewLine)
Write-Output $fingerprint
