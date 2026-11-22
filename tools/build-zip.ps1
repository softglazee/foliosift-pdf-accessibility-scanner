<#
    Builds dist\foliosift-pdf-accessibility-scanner.zip from the plugin's
    committed files, in steps 0 to 9 below, and audits the result.

    Run from anywhere:
        powershell -NoProfile -ExecutionPolicy Bypass -File tools/build-zip.ps1

    No local PHP is needed. Composer, Strauss, the notices tool and the
    vendor-prefixed audit run in PHP 8.3 compiled to WebAssembly
    (dev\phpwasm\php.mjs, Node), with the repository mounted at /work.
    tools/setup-dev.sh installs php-wasm and the pinned composer.phar and
    strauss.phar. Only composer install gets outbound network access
    (Packagist and GitHub dist downloads).

    Every failed step stops the build and deletes any ZIP it was writing. The
    ZIP from an earlier build is deleted at the start, so a failed build never
    leaves an old ZIP that looks current.

    Pure ASCII with CRLF line endings: Windows PowerShell 5.1 reads a BOM-less
    script in the ANSI code page, so the en dash of the display name is built
    from [char]0x2013 instead of being typed here.
#>

[CmdletBinding()]
param()

Set-StrictMode -Version 2.0
$ErrorActionPreference = 'Stop'

$Slug          = 'foliosift-pdf-accessibility-scanner'
$Root          = (Resolve-Path -LiteralPath (Split-Path -Parent $PSScriptRoot)).ProviderPath
$Src           = Join-Path $Root $Slug
$BuildParent   = Join-Path $Root 'build'
$BuildRoot     = Join-Path $BuildParent $Slug
$Dist          = Join-Path $Root 'dist'
$ZipPath       = Join-Path $Dist ($Slug + '.zip')
$ToolsDir      = Join-Path $Root 'tools'
$ToolsBin      = Join-Path $ToolsDir 'bin'
$ContainerWork = '/work/build/' + $Slug
$PhpMjs        = Join-Path $Root 'dev\phpwasm\php.mjs'
$WasmPhp       = '8.3'
$ExpectedName  = 'Foliosift ' + [char]0x2013 + ' PDF Accessibility Scanner'
$PluginUri     = 'https://softglaze.com/plugins/foliosift-pdf-accessibility-scanner/'
$VendorPrefix  = 'SoftGlaze\PdfTriage\Vendor\'
$Utf8          = New-Object System.Text.UTF8Encoding($false)
$Started       = Get-Date

function Write-Step([string]$Text) {
    Write-Host ''
    Write-Host ('== ' + $Text)
}

# Native tools write progress to stderr. Windows PowerShell 5.1 turns redirected
# stderr into terminating errors under 'Stop', so it is relaxed around each call
# and the exit code decides.
function Invoke-Php([string]$What, [string]$Cwd, [bool]$Net, [string[]]$Arguments) {
    $wasm = @($PhpMjs, ('--wasm-php=' + $WasmPhp), ('--wasm-cwd=' + $Cwd))
    if ($Net) {
        $wasm += '--wasm-net'
    }
    $old = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        & node @($wasm + $Arguments) | Out-Host
        $code = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $old
    }
    if ($code -ne 0) {
        throw ($What + ' failed with exit code ' + $code)
    }
}

function Invoke-Capture([string]$Exe, [string[]]$Arguments) {
    $old = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $out  = & $Exe @Arguments 2>$null
        $code = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $old
    }
    $lines = @()
    if ($null -ne $out) {
        $lines = @($out | ForEach-Object { [string]$_ })
    }
    return @{ Code = $code; Lines = $lines }
}

# Directory.Delete is used because Remove-Item -Recurse in Windows PowerShell 5.1
# can stop on deep trees with "directory is not empty".
function Remove-Tree([string]$Path) {
    if (Test-Path -LiteralPath $Path) {
        [System.IO.Directory]::Delete($Path, $true)
    }
    if (Test-Path -LiteralPath $Path) {
        throw ('Could not remove ' + $Path)
    }
}

function Read-Utf8([string]$Path) {
    return [System.IO.File]::ReadAllText($Path, [System.Text.Encoding]::UTF8)
}

function Get-RelativePath([string]$Base, [string]$FullName) {
    return $FullName.Substring($Base.Length + 1).Replace('\', '/')
}

# The same lookup WordPress's get_file_data() does on the first 8 KB.
function Get-PluginHeader([string]$Text, [string]$Name) {
    $head = $Text
    if ($head.Length -gt 8192) {
        $head = $head.Substring(0, 8192)
    }
    $head = $head.Replace("`r", "`n")
    $m = [regex]::Match($head, '(?mi)^(?:[ \t]*<\?php)?[ \t/*#@]*' + [regex]::Escape($Name) + ':(.*)$')
    if (-not $m.Success) {
        return $null
    }
    return ([regex]::Replace($m.Groups[1].Value, '\s*(?:\*/|\?>).*', '')).Trim()
}

# .distignore line to a regex on a forward-slash path relative to the plugin root.
# A leading slash anchors the pattern to the root; '*' and '?' stay inside one segment.
function ConvertTo-IgnoreRegex([string]$Pattern) {
    $anchored = $Pattern.StartsWith('/')
    $body     = $Pattern.Trim('/')
    $sb       = New-Object System.Text.StringBuilder
    foreach ($ch in $body.ToCharArray()) {
        if ($ch -eq '*') {
            [void]$sb.Append('[^/]*')
        } elseif ($ch -eq '?') {
            [void]$sb.Append('[^/]')
        } else {
            [void]$sb.Append([regex]::Escape([string]$ch))
        }
    }
    if ($anchored) {
        return '^' + $sb.ToString() + '(/.*)?$'
    }
    return '(^|/)' + $sb.ToString() + '(/.*)?$'
}

try {
    if (Test-Path -LiteralPath $ZipPath) {
        Remove-Item -LiteralPath $ZipPath -Force
        Write-Host ('Removed the ZIP from an earlier build: ' + $ZipPath)
    }

    # ------------------------------------------------------------------ 0
    Write-Step '0. Preconditions'

    $r = Invoke-Capture 'node' @('--version')
    if ($r.Code -ne 0 -or $r.Lines.Count -eq 0) {
        throw 'node is not available.'
    }
    Write-Host ('ok      node ' + $r.Lines[0])
    if (-not (Test-Path -LiteralPath $PhpMjs)) {
        throw ('Not found: ' + $PhpMjs)
    }
    $r = Invoke-Capture 'node' @($PhpMjs, ('--wasm-php=' + $WasmPhp), '-r', 'echo PHP_VERSION;')
    if ($r.Code -ne 0 -or $r.Lines.Count -eq 0) {
        throw 'php-wasm did not start (dev\phpwasm\php.mjs).'
    }
    Write-Host ('ok      php-wasm PHP ' + $r.Lines[0])

    $r = Invoke-Capture 'git' @('--version')
    if ($r.Code -ne 0) {
        throw 'git is not available.'
    }
    Write-Host ('ok      ' + $r.Lines[0])

    foreach ($p in @($Src, (Join-Path $ToolsDir 'add-strauss-notices.php'), (Join-Path $ToolsDir 'audit-vendor-prefixed.php'))) {
        if (-not (Test-Path -LiteralPath $p)) {
            throw ('Not found: ' + $p)
        }
    }

    $checksumFile = Join-Path $ToolsBin 'CHECKSUMS.txt'
    if (-not (Test-Path -LiteralPath $checksumFile)) {
        throw ('Not found: ' + $checksumFile)
    }
    $checksums = Read-Utf8 $checksumFile
    foreach ($name in @('composer.phar', 'strauss.phar')) {
        $m = [regex]::Match($checksums, '(?m)^([0-9a-f]{64})\s+' + [regex]::Escape($name) + '\s+\((\d+)\)')
        if (-not $m.Success) {
            throw ('CHECKSUMS.txt has no SHA-256 line for ' + $name)
        }
        $file = Join-Path $ToolsBin $name
        if (-not (Test-Path -LiteralPath $file)) {
            throw ('Not found: ' + $file)
        }
        $hash = (Get-FileHash -LiteralPath $file -Algorithm SHA256).Hash.ToLowerInvariant()
        $size = (Get-Item -LiteralPath $file).Length
        if ($hash -ne $m.Groups[1].Value) {
            throw ($name + ' SHA-256 ' + $hash + ' does not match CHECKSUMS.txt ' + $m.Groups[1].Value)
        }
        if ($size -ne [long]$m.Groups[2].Value) {
            throw ($name + ' is ' + $size + ' bytes; CHECKSUMS.txt says ' + $m.Groups[2].Value)
        }
        Write-Host ('ok      ' + $hash + '  ' + $name + '  (' + $size + ' bytes)')
    }

    $r = Invoke-Capture 'node' @($PhpMjs, ('--wasm-php=' + $WasmPhp), '/work/tools/bin/composer.phar', '--version', '--no-ansi')
    $composerVersion = ($r.Lines -join ' ')
    if ($r.Code -ne 0 -or $composerVersion -notmatch 'Composer version 2\.10\.3 ') {
        throw ('tools/bin/composer.phar is not Composer 2.10.3: ' + $composerVersion)
    }
    Write-Host ('ok      ' + ($r.Lines | Where-Object { $_ -match 'Composer version' } | Select-Object -First 1))

    $r = Invoke-Capture 'node' @($PhpMjs, ('--wasm-php=' + $WasmPhp), '/work/tools/bin/strauss.phar', '--version')
    $straussVersion = ($r.Lines -join ' ')
    if ($r.Code -ne 0 -or $straussVersion -notmatch '\b0\.31\.1\b') {
        throw ('tools/bin/strauss.phar is not Strauss 0.31.1: ' + $straussVersion)
    }
    Write-Host ('ok      ' + $straussVersion.Trim())

    # ------------------------------------------------------------------ 1
    Write-Step '1. Metadata gate'

    $mainFile   = Join-Path $Src ($Slug + '.php')
    $readmeFile = Join-Path $Src 'readme.txt'
    $main       = Read-Utf8 $mainFile
    $readme     = Read-Utf8 $readmeFile
    $meta       = New-Object System.Collections.Generic.List[string]

    $h = @{}
    foreach ($key in @('Plugin Name', 'Plugin URI', 'Version', 'Requires at least', 'Requires PHP', 'License', 'Text Domain', 'Domain Path', 'Update URI', 'Network', 'Requires Plugins')) {
        $h[$key] = Get-PluginHeader $main $key
    }

    $readmeLines = $readme.Replace("`r", '') -split "`n"
    $tm = [regex]::Match($readmeLines[0], '^===\s*(.+?)\s*===\s*$')
    $readmeTitle = $null
    if ($tm.Success) {
        $readmeTitle = $tm.Groups[1].Value
    }
    $rf = @{}
    $i  = 1
    while ($i -lt $readmeLines.Count -and $readmeLines[$i].Trim() -ne '') {
        $fm = [regex]::Match($readmeLines[$i], '^\s*([A-Za-z][A-Za-z ]*?)\s*:\s*(.*?)\s*$')
        if ($fm.Success) {
            $rf[$fm.Groups[1].Value.ToLowerInvariant()] = $fm.Groups[2].Value
        }
        $i++
    }
    $shortParts = New-Object System.Collections.Generic.List[string]
    while ($i -lt $readmeLines.Count -and -not $readmeLines[$i].StartsWith('==')) {
        if ($readmeLines[$i].Trim() -ne '') {
            $shortParts.Add($readmeLines[$i].Trim())
        }
        $i++
    }
    $shortDescription = $shortParts -join ' '

    function Get-ReadmeField([string]$Key) {
        $k = $Key.ToLowerInvariant()
        if ($rf.ContainsKey($k)) {
            return $rf[$k]
        }
        return $null
    }

    $constMatch = [regex]::Match($main, "define\(\s*'SOFTGLAZE_PDFT_VERSION'\s*,\s*'([^']*)'\s*\)")
    $constVersion = $null
    if ($constMatch.Success) {
        $constVersion = $constMatch.Groups[1].Value
    }

    $stableTag  = Get-ReadmeField 'Stable tag'
    $testedUpTo = Get-ReadmeField 'Tested up to'
    $tagsField  = Get-ReadmeField 'Tags'
    $tags       = @()
    if ($null -ne $tagsField) {
        $tags = @($tagsField.Split(',') | ForEach-Object { $_.Trim() } | Where-Object { $_ -ne '' })
    }

    $dash = '(none)'
    if ($null -ne $h['Plugin Name'] -and $h['Plugin Name'].Length -gt 10) {
        $dash = 'U+' + ([int]$h['Plugin Name'][10]).ToString('X4')
    }
    Write-Host ('Plugin Name        ' + $h['Plugin Name'] + '   (character 11: ' + $dash + '; the console may print it as -)')
    Write-Host ('readme title       ' + $readmeTitle)
    Write-Host ('Version / Stable tag / SOFTGLAZE_PDFT_VERSION   ' + $h['Version'] + ' / ' + $stableTag + ' / ' + $constVersion)
    Write-Host ('License            ' + $h['License'] + ' | readme ' + (Get-ReadmeField 'License'))
    Write-Host ('Requires at least  ' + $h['Requires at least'] + ' | readme ' + (Get-ReadmeField 'Requires at least'))
    Write-Host ('Requires PHP       ' + $h['Requires PHP'] + ' | readme ' + (Get-ReadmeField 'Requires PHP'))
    Write-Host ('Tested up to       ' + $testedUpTo)
    Write-Host ('Text Domain        ' + $h['Text Domain'])
    Write-Host ('Plugin URI         ' + $(if ($null -eq $h['Plugin URI']) { '(absent)' } else { $h['Plugin URI'] }))
    Write-Host ('Tags               ' + $tags.Count + ': ' + ($tags -join ', '))
    Write-Host ('Short description  ' + $shortDescription.Length + ' characters')

    if ($h['Plugin Name'] -cne $ExpectedName) {
        $meta.Add('Plugin Name is not the display name with the en dash U+2013')
    }
    if ($readmeTitle -cne $ExpectedName) {
        $meta.Add('readme title is not the display name with the en dash U+2013')
    }
    if ($null -eq $h['Version'] -or $h['Version'] -notmatch '^\d+(\.\d+)*$') {
        $meta.Add('Version is missing or not digits and dots')
    }
    if ($h['Version'] -cne $stableTag -or $h['Version'] -cne $constVersion) {
        $meta.Add('Version, Stable tag and SOFTGLAZE_PDFT_VERSION differ')
    }
    if ($h['License'] -cne 'GPLv2 or later' -or (Get-ReadmeField 'License') -cne 'GPLv2 or later') {
        $meta.Add('License is not "GPLv2 or later" in both the header and the readme')
    }
    foreach ($key in @('Requires at least', 'Requires PHP')) {
        if ([string]::IsNullOrEmpty($h[$key]) -or $h[$key] -cne (Get-ReadmeField $key)) {
            $meta.Add($key + ' is missing or differs between the header and the readme')
        }
    }
    if ($null -eq $testedUpTo -or $testedUpTo -notmatch '^\d+\.\d+$') {
        $meta.Add('Tested up to is not major.minor')
    }
    if ($h['Text Domain'] -cne $Slug) {
        $meta.Add('Text Domain is not ' + $Slug)
    }
    if ($null -ne $h['Plugin URI'] -and $h['Plugin URI'] -cne $PluginUri) {
        $meta.Add('Plugin URI is present but is not ' + $PluginUri)
    }
    foreach ($key in @('Domain Path', 'Update URI', 'Network', 'Requires Plugins')) {
        if ($null -ne $h[$key]) {
            $meta.Add('The header has a ' + $key + ' line')
        }
    }
    if ($tags.Count -gt 5) {
        $meta.Add('More than 5 tags')
    }
    if ($shortDescription.Length -eq 0 -or $shortDescription.Length -gt 150) {
        $meta.Add('Short description is empty or longer than 150 characters')
    }

    $noticeCount = 0
    $un = [regex]::Match($readme.Replace("`r", ''), '(?ms)^==\s*Upgrade Notice\s*==[ \t]*\n(.*?)(?=^==[^=]|\z)')
    if ($un.Success) {
        $entry = $null
        $texts = New-Object System.Collections.Generic.List[string]
        foreach ($line in ($un.Groups[1].Value -split "`n")) {
            $em = [regex]::Match($line, '^=\s*(.+?)\s*=\s*$')
            if ($em.Success) {
                if ($null -ne $entry) {
                    $texts.Add($entry)
                }
                $entry = ''
            } elseif ($null -ne $entry -and $line.Trim() -ne '') {
                $entry = ($entry + ' ' + $line.Trim()).Trim()
            }
        }
        if ($null -ne $entry) {
            $texts.Add($entry)
        }
        foreach ($t in $texts) {
            $noticeCount++
            if ($t.Length -gt 300) {
                $meta.Add('An Upgrade Notice entry is longer than 300 characters (' + $t.Length + ')')
            }
        }
    }
    Write-Host ('Upgrade Notice     ' + $noticeCount + ' entries')

    if ($meta.Count -gt 0) {
        foreach ($f in $meta) {
            Write-Host ('FAIL    ' + $f)
        }
        throw ('Metadata gate failed (' + $meta.Count + ')')
    }
    Write-Host 'Metadata gate passed'

    # ------------------------------------------------------------------ 2
    Write-Step '2. Fresh copy of what git tracks, minus .distignore'

    Remove-Tree $BuildRoot
    [void](New-Item -ItemType Directory -Path $BuildRoot -Force)

    $r = Invoke-Capture 'git' @('-C', $Src, '-c', 'core.quotepath=off', 'ls-files')
    if ($r.Code -ne 0 -or $r.Lines.Count -eq 0) {
        throw 'git ls-files failed in the plugin repository'
    }
    $tracked = @($r.Lines | Where-Object { $_ -ne '' } | Sort-Object)

    $status = Invoke-Capture 'git' @('-C', $Src, 'status', '--porcelain')
    if ($status.Lines.Count -gt 0) {
        Write-Host 'Note: the plugin repository has uncommitted changes; the working-tree content is copied:'
        $status.Lines | ForEach-Object { Write-Host ('        ' + $_) }
    } else {
        $head = Invoke-Capture 'git' @('-C', $Src, 'log', '-1', '--format=%h %s')
        Write-Host ('Working tree clean at ' + ($head.Lines -join ' '))
    }

    $patterns = @()
    foreach ($line in ((Read-Utf8 (Join-Path $Src '.distignore')).Replace("`r", '') -split "`n")) {
        $p = $line.Trim()
        if ($p -eq '' -or $p.StartsWith('#')) {
            continue
        }
        $patterns += , @($p, (ConvertTo-IgnoreRegex $p))
    }

    $copied = 0
    foreach ($rel in $tracked) {
        $hit = $null
        foreach ($pat in $patterns) {
            if ([regex]::IsMatch($rel, $pat[1])) {
                $hit = $pat[0]
                break
            }
        }
        if ($null -ne $hit) {
            Write-Host ('skip    ' + $rel + '  (.distignore ' + $hit + ')')
            continue
        }
        $from = Join-Path $Src ($rel.Replace('/', '\'))
        $to   = Join-Path $BuildRoot ($rel.Replace('/', '\'))
        $dir  = Split-Path -Parent $to
        if (-not (Test-Path -LiteralPath $dir)) {
            [void](New-Item -ItemType Directory -Path $dir -Force)
        }
        [System.IO.File]::Copy($from, $to, $true)
        $copied++
    }
    Write-Host ('Copied ' + $copied + ' of ' + $tracked.Count + ' tracked files to build\' + $Slug)

    # ------------------------------------------------------------------ 3
    Write-Step '3. composer install --no-dev (php-wasm, tools/bin/composer.phar)'

    # Without git metadata in the copy, Composer would record the root version as 1.0.0+no-version-set.
    $env:COMPOSER_ROOT_VERSION = $h['Version']
    Invoke-Php 'composer install' $ContainerWork $true @('/work/tools/bin/composer.phar', 'install', '--no-dev', '--prefer-dist', '--no-interaction',
        '--no-progress', '--no-scripts', '--optimize-autoloader', '--no-ansi')

    $installedJson = Join-Path $BuildRoot 'vendor\composer\installed.json'
    if (-not (Test-Path -LiteralPath $installedJson)) {
        throw 'composer install did not create vendor/composer/installed.json'
    }
    $installed = (Read-Utf8 $installedJson) | ConvertFrom-Json
    foreach ($pkg in @($installed.packages)) {
        Write-Host ('installed ' + $pkg.name + ' ' + $pkg.version)
    }

    # ------------------------------------------------------------------ 4
    Write-Step '4. Strauss (php-wasm, tools/bin/strauss.phar)'

    Invoke-Php 'Strauss' $ContainerWork $false @('/work/tools/bin/strauss.phar')
    if (-not (Test-Path -LiteralPath (Join-Path $BuildRoot 'vendor-prefixed\autoload.php'))) {
        throw 'Strauss did not create vendor-prefixed/autoload.php'
    }

    Write-Step '4a. Strauss modification notices (php-wasm, tools/add-strauss-notices.php)'
    Invoke-Php 'add-strauss-notices.php' $ContainerWork $false @('/work/tools/add-strauss-notices.php', '.', '/work/tools/bin/strauss.phar')

    Write-Step '4b. vendor-prefixed audit with vendor/ still present (notice check runs)'
    Invoke-Php 'audit-vendor-prefixed.php (before the strip)' $ContainerWork $false @('/work/tools/audit-vendor-prefixed.php', '.')

    # ------------------------------------------------------------------ 5
    Write-Step '5. Remove vendor/'

    $vendorDir = Join-Path $BuildRoot 'vendor'
    Remove-Tree $vendorDir
    Write-Host 'vendor/ removed'

    # ------------------------------------------------------------------ 6
    Write-Step '6. Strip dev files from vendor-prefixed/ at any depth'

    $vp            = Join-Path $BuildRoot 'vendor-prefixed'
    $stripDirs     = @('tests', 'test', 'Tests', 'doc', 'docs', 'examples', 'samples', '.github', 'bin')
    $stripFiles    = @('*.md', '*.dist', '*.sh', '*.phar', '.git*', '.editorconfig', '.php-cs-fixer*', 'phpunit*.xml*', 'phpstan*', 'psalm*.xml', 'Makefile', '*.neon')
    $keepFiles     = @('LICENSE*', 'COPYING*', 'composer.json')
    $resourcesPath = Join-Path $vp 'symfony\polyfill-mbstring\Resources'
    $removed       = 0

    $dirs = @(Get-ChildItem -LiteralPath $vp -Recurse -Directory -Force | Where-Object { $stripDirs -ccontains $_.Name } | Sort-Object { $_.FullName.Length })
    foreach ($d in $dirs) {
        if (-not (Test-Path -LiteralPath $d.FullName)) {
            continue
        }
        if ($d.FullName.StartsWith($resourcesPath)) {
            continue
        }
        Write-Host ('removed dir  ' + (Get-RelativePath $BuildRoot $d.FullName))
        Remove-Item -LiteralPath $d.FullName -Recurse -Force
        $removed++
    }
    foreach ($f in @(Get-ChildItem -LiteralPath $vp -Recurse -File -Force)) {
        if ($f.FullName.StartsWith($resourcesPath)) {
            continue
        }
        $keep = $false
        foreach ($k in $keepFiles) {
            if ($f.Name -like $k) {
                $keep = $true
            }
        }
        if ($keep) {
            continue
        }
        foreach ($pat in $stripFiles) {
            if ($f.Name -like $pat) {
                Write-Host ('removed file ' + (Get-RelativePath $BuildRoot $f.FullName))
                Remove-Item -LiteralPath $f.FullName -Force
                $removed++
                break
            }
        }
    }
    Write-Host ($removed.ToString() + ' paths removed')

    # ------------------------------------------------------------------ 7
    Write-Step '7. Audit the build tree'

    $fail      = New-Object System.Collections.Generic.List[string]
    $items     = @(Get-ChildItem -LiteralPath $BuildRoot -Recurse -Force)
    $fileItems = @($items | Where-Object { -not $_.PSIsContainer })
    $badExt    = @('.sh', '.phar', '.dist', '.zip', '.gz', '.tgz', '.rar', '.tar', '.7z', '.exe', '.bin', '.so', '.o', '.a', '.log', '.ps1', '.py', '.md', '.pdf')
    $badDirs   = @('tests', 'test', 'Tests', 'docs', 'doc', 'examples', 'samples', 'fixtures', 'node_modules', 'vendor', '.github', '.vscode', '.git', '.svn', '.hg', '.bzr', 'build', 'dist')
    $lowerSeen = @{}

    foreach ($it in $items) {
        $rel      = Get-RelativePath $BuildRoot $it.FullName
        $segments = $rel.Split('/')
        $isDir    = $it.PSIsContainer
        foreach ($s in $segments) {
            if ($s.StartsWith('.')) {
                $fail.Add('dot path: ' + $rel)
                break
            }
        }
        foreach ($s in $segments) {
            if ($s -cnotmatch '^[A-Za-z0-9._-]+$') {
                $fail.Add('name outside A-Za-z0-9._-: ' + $rel)
                break
            }
        }
        $dirSegments = $segments
        if (-not $isDir) {
            if ($segments.Count -gt 1) {
                $dirSegments = $segments[0..($segments.Count - 2)]
            } else {
                $dirSegments = @()
            }
        }
        foreach ($s in $dirSegments) {
            if ($badDirs -ccontains $s) {
                $fail.Add('denied directory ' + $s + ': ' + $rel)
                break
            }
        }
        if (-not $isDir) {
            $name = $it.Name
            $ext  = [System.IO.Path]::GetExtension($name).ToLowerInvariant()
            if ($badExt -contains $ext) {
                $fail.Add('denied extension ' + $ext + ': ' + $rel)
            }
            if ($name -like 'phpcs.xml*' -or $name -like 'phpunit.xml*' -or $name -ieq 'composer.phar' -or $name -ieq 'strauss.phar') {
                $fail.Add('denied file: ' + $rel)
            }
        }
        if ($rel -match '(?i)strauss|brianhenryie') {
            $fail.Add('Strauss name in path: ' + $rel)
        }
        $low = $rel.ToLowerInvariant()
        if ($lowerSeen.ContainsKey($low)) {
            $fail.Add('paths differ only by case: ' + $lowerSeen[$low] + ' and ' + $rel)
        } else {
            $lowerSeen[$low] = $rel
        }
    }

    $nsCount  = 0
    $refCount = 0
    $refRegex = '(?<!SoftGlaze\\{1,2}PdfTriage\\{1,2}Vendor\\{1,2})(?<![A-Za-z0-9_])Composer\\{1,2}(?:Autoload\\{1,2}ClassLoader|InstalledVersions)'
    foreach ($f in @($fileItems | Where-Object { $_.FullName.StartsWith($vp + '\') })) {
        $rel = Get-RelativePath $BuildRoot $f.FullName
        if ($f.Extension -ieq '.php') {
            $code = Read-Utf8 $f.FullName
            foreach ($m in [regex]::Matches($code, '(?m)^[ \t]*namespace[ \t]+([A-Za-z0-9_\\]+)[ \t]*[;{]')) {
                $nsCount++
                if (-not ($m.Groups[1].Value + '\').StartsWith($VendorPrefix)) {
                    $fail.Add('unprefixed namespace ' + $m.Groups[1].Value + ': ' + $rel)
                }
            }
        }
        if ($f.Extension -ieq '.php' -or $f.Extension -ieq '.json') {
            $text = Read-Utf8 $f.FullName
            foreach ($m in [regex]::Matches($text, $refRegex)) {
                $refCount++
                $fail.Add('unprefixed Composer runtime reference ' + $m.Value + ': ' + $rel)
            }
        }
    }
    Write-Host ($nsCount.ToString() + ' namespace declarations in vendor-prefixed/, ' + $refCount + ' unprefixed Composer runtime references')

    if (Test-Path -LiteralPath (Join-Path $vp 'composer\platform_check.php')) {
        $fail.Add('vendor-prefixed/composer/platform_check.php is present')
    }

    $lock      = (Read-Utf8 (Join-Path $BuildRoot 'composer.lock')) | ConvertFrom-Json
    $lockNames = @($lock.packages | ForEach-Object { $_.name } | Sort-Object)
    $lockDev   = @()
    if ($null -ne $lock.'packages-dev') {
        $lockDev = @($lock.'packages-dev')
    }
    Write-Host ('composer.lock packages: ' + (($lock.packages | ForEach-Object { $_.name + ' ' + $_.version }) -join ', ') + '; packages-dev: ' + $lockDev.Count)
    if (($lockNames -join ',') -cne 'smalot/pdfparser,symfony/polyfill-mbstring') {
        $fail.Add('composer.lock lists packages other than smalot/pdfparser and symfony/polyfill-mbstring')
    }
    if ($lockDev.Count -ne 0) {
        $fail.Add('composer.lock packages-dev is not empty')
    }

    $required = @(($Slug + '.php'), 'readme.txt', 'uninstall.php', 'license.txt', 'licenses/gpl-3.0.txt', 'licenses/third-party-notices.txt',
        'composer.json', 'composer.lock', 'vendor-prefixed/autoload.php', 'vendor-prefixed/smalot/pdfparser/LICENSE.txt',
        'vendor-prefixed/symfony/polyfill-mbstring/LICENSE', 'vendor-prefixed/composer/LICENSE')
    foreach ($req in $required) {
        if (-not (Test-Path -LiteralPath (Join-Path $BuildRoot ($req.Replace('/', '\'))) -PathType Leaf)) {
            $fail.Add('missing required file ' + $req)
        }
    }

    $ours = @($fileItems | Where-Object { -not $_.FullName.StartsWith($vp + '\') })
    foreach ($f in $ours) {
        $rel = Get-RelativePath $BuildRoot $f.FullName
        if (@('.php', '.js', '.css', '.txt') -contains $f.Extension.ToLowerInvariant()) {
            $bytes = [System.IO.File]::ReadAllBytes($f.FullName)
            if ($bytes.Length -ge 3 -and $bytes[0] -eq 0xEF -and $bytes[1] -eq 0xBB -and $bytes[2] -eq 0xBF) {
                $fail.Add('UTF-8 BOM: ' + $rel)
            }
            if ([Array]::IndexOf($bytes, [byte]13) -ge 0) {
                $fail.Add('CR line ending: ' + $rel)
            }
        }
        if ($f.Extension -ieq '.php') {
            $code = Read-Utf8 $f.FullName
            if ($rel -ceq 'uninstall.php') {
                $guard = "if\s*\(\s*!\s*defined\(\s*'WP_UNINSTALL_PLUGIN'\s*\)\s*\)\s*\{?\s*exit\b"
            } else {
                $guard = "if\s*\(\s*!\s*defined\(\s*'ABSPATH'\s*\)\s*\)\s*\{?\s*exit\b"
            }
            if ($code -notmatch $guard) {
                $fail.Add('no direct-access guard: ' + $rel)
            }
        }
    }
    Write-Host ($ours.Count.ToString() + ' files of ours checked for BOM, CR and the direct-access guard')

    Write-Host 'vendor-prefixed audit on the stripped tree (notice check is skipped without vendor/):'
    $old = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        & node $PhpMjs ('--wasm-php=' + $WasmPhp) ('--wasm-cwd=' + $ContainerWork) '/work/tools/audit-vendor-prefixed.php' '.' | Out-Host
        $auditCode = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $old
    }
    if ($auditCode -ne 0) {
        $fail.Add('tools/audit-vendor-prefixed.php failed on the stripped tree (exit ' + $auditCode + ')')
    }

    if ($fail.Count -gt 0) {
        foreach ($f in $fail) {
            Write-Host ('FAIL    ' + $f)
        }
        throw ('Build audit failed (' + $fail.Count + ')')
    }
    Write-Host ('Build audit passed: ' + $fileItems.Count + ' files, ' + ($items.Count - $fileItems.Count) + ' folders')

    # ------------------------------------------------------------------ 8
    Write-Step '8. ZIP with forward-slash entries (System.IO.Compression)'

    Add-Type -AssemblyName System.IO.Compression
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    if (-not (Test-Path -LiteralPath $Dist)) {
        [void](New-Item -ItemType Directory -Path $Dist -Force)
    }
    $entryNames = New-Object System.Collections.Generic.List[string]
    $sources    = @($fileItems | Sort-Object { Get-RelativePath $BuildParent $_.FullName } -CaseSensitive)
    $zip = [System.IO.Compression.ZipFile]::Open($ZipPath, [System.IO.Compression.ZipArchiveMode]::Create)
    try {
        foreach ($f in $sources) {
            $rel = Get-RelativePath $BuildParent $f.FullName
            [void][System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile($zip, $f.FullName, $rel, [System.IO.Compression.CompressionLevel]::Optimal)
            $entryNames.Add($rel)
        }
    } finally {
        $zip.Dispose()
    }
    Write-Host ('Wrote ' + $entryNames.Count + ' entries to ' + $ZipPath)

    # ------------------------------------------------------------------ 9
    Write-Step '9. Re-open the ZIP and verify'

    $verify = New-Object System.Collections.Generic.List[string]
    $zip = [System.IO.Compression.ZipFile]::OpenRead($ZipPath)
    try {
        $names = @($zip.Entries | ForEach-Object { $_.FullName })
    } finally {
        $zip.Dispose()
    }
    if ($names.Count -ne $fileItems.Count) {
        $verify.Add('entry count ' + $names.Count + ' is not the file count ' + $fileItems.Count)
    }
    foreach ($n in $names) {
        if ($n.Contains('\')) {
            $verify.Add('backslash in entry ' + $n)
        }
        if (-not $n.StartsWith($Slug + '/')) {
            $verify.Add('entry outside ' + $Slug + '/: ' + $n)
        }
    }
    $missing = @($entryNames | Where-Object { $names -cnotcontains $_ })
    foreach ($n in $missing) {
        $verify.Add('file not in the ZIP: ' + $n)
    }
    $zipSize = (Get-Item -LiteralPath $ZipPath).Length
    if ($zipSize -ge 10MB) {
        $verify.Add('ZIP is ' + $zipSize + ' bytes, not under 10 MB')
    }
    if ($verify.Count -gt 0) {
        foreach ($v in $verify) {
            Write-Host ('FAIL    ' + $v)
        }
        throw ('ZIP verification failed (' + $verify.Count + ')')
    }

    $sha = (Get-FileHash -LiteralPath $ZipPath -Algorithm SHA256).Hash.ToLowerInvariant()
    foreach ($n in $names) {
        Write-Host ('  ' + $n)
    }
    Write-Host ''
    Write-Host ('ZIP      ' + $ZipPath)
    Write-Host ('SHA-256  ' + $sha)
    Write-Host ('Entries  ' + $names.Count + ' (files ' + $fileItems.Count + ', backslash entries 0)')
    Write-Host ('Size     ' + $zipSize + ' bytes')
    Write-Host ('BUILD PASSED in ' + [int]((Get-Date) - $Started).TotalSeconds + ' s')
    exit 0
} catch {
    Write-Host ''
    Write-Host ('BUILD FAILED: ' + $_.Exception.Message)
    if (Test-Path -LiteralPath $ZipPath) {
        Remove-Item -LiteralPath $ZipPath -Force
        Write-Host ('Removed the partial ZIP ' + $ZipPath)
    }
    exit 1
}
