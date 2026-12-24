<#
.SYNOPSIS
    Staging copy, compare, push, failure and undo, end to end, on a small WordPress of its own.

.DESCRIPTION
    Makes a throwaway WordPress in -Dir from a LocalWP site's core files, with its own tables
    ("sfbox_") in that site's database; the site itself is only read. SiteFerry is linked in.
    Everything made is removed at the end.
#>
param([Parameter(Mandatory)] [string] $Site, [Parameter(Mandatory)] [string] $Dir)
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'lib\LocalSite.ps1')
$from = Get-LocalSite $Site
$root = Split-Path $PSScriptRoot -Parent
$box = Join-Path $Dir 'sfbox'
if (Test-Path $box) { throw "$box exists already; look at it and remove it first." }

function Box { & $from.Php -c $from.Ini -d display_startup_errors=0 $script:WpCliPhar "--path=$box" @args }

New-Item -ItemType Directory -Force (Join-Path $box 'wp-content\plugins'), (Join-Path $box 'wp-content\themes'), (Join-Path $box 'wp-content\uploads') | Out-Null
$code = 1
try {
    foreach ($name in 'wp-admin', 'wp-includes') {
        robocopy (Join-Path $from.Public $name) (Join-Path $box $name) *.php *.json *.crt /S /MT:8 /NFL /NDL /NJH /NJS /NP | Out-Null
    }
    Get-ChildItem $from.Public -File -Filter '*.php' | Where-Object { $_.Name -notin 'wp-config.php', 'local-xdebuginfo.php' } | Copy-Item -Destination $box
    robocopy (Join-Path $from.Public 'wp-content\themes\twentytwentyfive') (Join-Path $box 'wp-content\themes\twentytwentyfive') *.php *.json style.css /S /NFL /NDL /NJH /NJS /NP | Out-Null
    $config = [IO.File]::ReadAllText((Join-Path $from.Public 'wp-config.php')) -replace '(?m)^\s*\$table_prefix\s*=.*$', "`$table_prefix = 'sfbox_';"
    if ($config -notmatch 'sfbox_') { throw 'The table prefix could not be set.' }
    [IO.File]::WriteAllText((Join-Path $box 'wp-config.php'), $config, (New-Object Text.UTF8Encoding $false))
    cmd /c mklink /J "$box\wp-content\plugins\siteferry" "$root" | Out-Null
    Box core install --url=http://box.test --title=Box --admin_user=boxadmin --admin_email=box@example.com --skip-email | Out-Null
    if ($LASTEXITCODE -ne 0) { throw 'The throwaway WordPress could not be installed.' }
    Box plugin activate siteferry | Out-Null
    Box eval-file (Join-Path $PSScriptRoot 'wp\test-push.php')
    $code = $LASTEXITCODE
} finally {
    if (Test-Path (Join-Path $box 'wp-config.php')) {
        Box --skip-plugins eval-file (Join-Path $PSScriptRoot 'wp\push-drop.php')
    }
    # The link goes first, by itself: what it points to must stay.
    if (Test-Path "$box\wp-content\plugins\siteferry") { cmd /c rmdir "$box\wp-content\plugins\siteferry" }
    if (Test-Path "$box\wp-content\plugins\siteferry") { throw 'The link to SiteFerry could not be removed; the folder is left as it is.' }
    cmd /c rd /s /q "$box"
}
exit $code
