# goodERP: check every file of a downloaded backup against the server's SHA256SUMS.
# Used by backup-old-vps.bat:  powershell -NoProfile -ExecutionPolicy Bypass -File deploy\verify-sha256.ps1 <folder>
# Exit 0 = every file listed is present and identical; 1 = something is missing or different.
param([Parameter(Mandatory = $true)][string]$Folder)

$sums = Join-Path $Folder 'SHA256SUMS'
if (-not (Test-Path -LiteralPath $sums)) {
    Write-Output '    [X] SHA256SUMS is missing'
    exit 1
}

$ok = $true
$count = 0
foreach ($line in Get-Content -LiteralPath $sums) {
    if ($line -notmatch '^([0-9a-fA-F]{64})\s+\*?(.+)$') { continue }
    $expected = $Matches[1].ToLower()
    $name = $Matches[2].Trim()
    $path = Join-Path $Folder $name
    $count++
    if (-not (Test-Path -LiteralPath $path)) {
        Write-Output ("    [X] missing  {0}" -f $name)
        $ok = $false
        continue
    }
    $actual = (Get-FileHash -Algorithm SHA256 -LiteralPath $path).Hash.ToLower()
    $size = (Get-Item -LiteralPath $path).Length
    if ($actual -eq $expected) {
        Write-Output ("    [ok] {0,-22} {1,14:N0} bytes  identical to the server" -f $name, $size)
    } else {
        Write-Output ("    [X] DIFFERENT {0}" -f $name)
        $ok = $false
    }
}

if ($count -lt 6) {
    Write-Output ("    [X] SHA256SUMS lists only {0} files (expected 6)" -f $count)
    $ok = $false
}
if ($ok) { exit 0 } else { exit 1 }
