#Requires -Version 5.1
# REST client for this Windows profile, including sessions opened before MCP was loaded.
[CmdletBinding()]
param(
    [Parameter(Mandatory,Position=0)]
    [ValidateSet('status','sales','orders','products','inventory','carts','funnel','reconciliation')]
    [string] $Report,
    [ValidatePattern('^20[0-9]{2}-[0-9]{2}-[0-9]{2}$')] [string] $From,
    [ValidatePattern('^20[0-9]{2}-[0-9]{2}-[0-9]{2}$')] [string] $To,
    [ValidateSet('all','low','out','available','untracked')] [string] $State,
    [ValidateRange(1,750)] [int] $Page,
    [ValidateRange(1,50)] [int] $Limit
)
$ErrorActionPreference = 'Stop'
$Report = $Report.ToLowerInvariant()
$dated = $Report -in 'sales','orders','products','funnel','reconciliation'
if ($dated -and (-not $From -or -not $To)) { throw 'Provide -From and -To in YYYY-MM-DD.' }
if (-not $dated -and ($From -or $To)) { throw 'This report uses a current snapshot.' }
if ($Report -ne 'inventory' -and $State) { throw 'State only applies to inventory.' }
if ($Report -notin 'inventory','funnel','reconciliation' -and $Page) { throw 'Page requires a paged report.' }
if ($Report -ne 'reconciliation' -and $Page -gt 60) { throw 'Page exceeds the report limit.' }
if ($Report -ne 'products' -and $Limit) { throw 'Limit only applies to products.' }
$filters = @()
foreach ($name in 'From','To','State','Page','Limit') {
    if ($PSBoundParameters.ContainsKey($name)) {
        $filters += $name.ToLowerInvariant() + '=' + [Uri]::EscapeDataString(([string]$PSBoundParameters[$name]).ToLowerInvariant())
    }
}
$url = 'https://bubblesskincare.com/wp-json/bsc-mcp/v1/' + $Report
if ($filters.Count) { $url += '?' + ($filters -join '&') }
$helper = Join-Path $env:LOCALAPPDATA 'BSC\mcp\headers.ps1'
if (-not (Test-Path -LiteralPath $helper)) { throw 'Missing local BSC credential helper.' }
$auth = (& powershell.exe -NoLogo -NoProfile -NonInteractive -File $helper) | ConvertFrom-Json
if ($auth.Authorization -cnotmatch '^Bearer bsc_[a-f0-9]{64}$') { throw 'Invalid BSC credential.' }
try {
    $response = Invoke-WebRequest -UseBasicParsing -Headers @{Authorization=$auth.Authorization} -Method Get -Uri $url -MaximumRedirection 0 -TimeoutSec 60
    if ($response.StatusCode -ne 200 -or $response.Headers['Content-Type'] -notmatch 'application/json') {
        throw 'Unexpected response.'
    }
    $response.Content
} catch {
    $status = [int]$_.Exception.Response.StatusCode
    throw "BSC $Report failed (HTTP $status). Check the filters and pairing in Tools > BSC MCP."
}
