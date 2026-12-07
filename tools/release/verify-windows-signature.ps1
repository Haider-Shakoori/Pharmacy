param(
    [Parameter(Mandatory = $true)][string]$Artifact,
    [Parameter(Mandatory = $true)][string]$ExpectedPublisherCertificateSha256
)
$ErrorActionPreference = 'Stop'
if ($ExpectedPublisherCertificateSha256 -cnotmatch '^[a-f0-9]{64}$') {
    throw 'An independently approved lowercase publisher certificate SHA-256 is required.'
}
$item = Get-Item -LiteralPath $Artifact
if ($item.PSIsContainer -or ($item.Attributes -band [System.IO.FileAttributes]::ReparsePoint) -or
    $item.Extension -notin @('.exe', '.msi')) {
    throw 'A regular local Windows installer is required.'
}
$signature = Get-AuthenticodeSignature -LiteralPath $item.FullName
if ($signature.Status -ne 'Valid' -or $null -eq $signature.SignerCertificate -or $null -eq $signature.TimeStamperCertificate) {
    throw 'A trusted, timestamped Authenticode signature is required.'
}
$sha = [System.Security.Cryptography.SHA256]::Create()
try {
    $actual = [BitConverter]::ToString($sha.ComputeHash($signature.SignerCertificate.RawData)).Replace('-', '').ToLowerInvariant()
} finally {
    $sha.Dispose()
}
if ($actual -cne $ExpectedPublisherCertificateSha256) {
    throw 'Installer publisher differs from the approved signing certificate.'
}
Write-Output 'Windows Authenticode and approved publisher certificate verified.'
