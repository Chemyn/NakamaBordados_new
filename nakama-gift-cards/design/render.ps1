[CmdletBinding()]
param(
    [string]$Edge = "${env:ProgramFiles(x86)}\Microsoft\Edge\Application\msedge.exe"
)

# Renderiza las imágenes de la tarjeta de regalo desde card.html con Edge headless.
#   assets/images/product-<monto>.png   1200×1200 (producto)
#   assets/images/email-<monto>.png     1012×638  (cara para el correo, proporción CR80)
#   assets/print/print-front-<monto>.png 1082×709 (85.6×54 mm + 3 mm de sangrado a 300 dpi)
#   assets/print/print-back.png          1082×709 (reverso con zona para el código)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$designRoot = Split-Path -Parent $MyInvocation.MyCommand.Path
$pluginRoot = Split-Path -Parent $designRoot
$imagesDir  = Join-Path $pluginRoot 'assets\images'
$printDir   = Join-Path $pluginRoot 'assets\print'
New-Item -ItemType Directory -Force -Path $imagesDir, $printDir | Out-Null

if (-not (Test-Path -LiteralPath $Edge)) {
    throw "No se encontró Microsoft Edge en $Edge"
}

$pageUri = ([System.Uri](Join-Path $designRoot 'card.html')).AbsoluteUri
$edgeProfile = Join-Path ([System.IO.Path]::GetTempPath()) ('nakama-gc-edge-' + [guid]::NewGuid().ToString('N'))

function Invoke-Render([string]$Query, [int]$Width, [int]$Height, [string]$Output) {
    $arguments = @(
        '--headless=new', '--disable-gpu', '--hide-scrollbars', '--no-first-run',
        '--force-device-scale-factor=1', "--user-data-dir=$edgeProfile",
        "--window-size=$Width,$Height", '--virtual-time-budget=15000',
        "--screenshot=$Output", "$($pageUri)?$Query"
    )
    if (Test-Path -LiteralPath $Output) { Remove-Item -LiteralPath $Output -Force }
    # El operador & cita cada argumento (las rutas tienen espacios) y espera a Edge.
    # Edge escribe avisos inofensivos en stderr: no deben detener el script.
    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    & $Edge @arguments 2>$null | Out-Null
    $ErrorActionPreference = $previous
    if (-not (Test-Path -LiteralPath $Output)) {
        throw "Edge no generó $Output."
    }
    Write-Output $Output
}

try {
    foreach ($amount in 300, 500, 1000, 2000) {
        Invoke-Render "view=product&amount=$amount" 1200 1200 (Join-Path $imagesDir "product-$amount.png")
        Invoke-Render "view=face&amount=$amount" 1012 638 (Join-Path $imagesDir "email-$amount.png")
        Invoke-Render "view=print-front&amount=$amount" 1082 709 (Join-Path $printDir "print-front-$amount.png")
    }
    Invoke-Render 'view=print-back' 1082 709 (Join-Path $printDir 'print-back.png')

    # Resolución física de 300 dpi para la imprenta (requiere Python con Pillow).
    $python = Get-Command python -ErrorAction SilentlyContinue
    if ($python) {
        & $python.Source (Join-Path $designRoot 'set-print-dpi.py') $printDir
    } else {
        Write-Warning 'Python no está disponible: las plantillas quedan sin marca de 300 dpi.'
    }
} finally {
    if (Test-Path -LiteralPath $edgeProfile) {
        Remove-Item -LiteralPath $edgeProfile -Recurse -Force -ErrorAction SilentlyContinue
    }
}
