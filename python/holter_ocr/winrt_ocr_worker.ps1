param(
    [string]$Lang = "en-US"
)

$ErrorActionPreference = "Stop"
[Console]::InputEncoding = [System.Text.Encoding]::UTF8
[Console]::OutputEncoding = [System.Text.Encoding]::UTF8

Add-Type -AssemblyName System.Runtime.WindowsRuntime

$asTaskGeneric = ([System.WindowsRuntimeSystemExtensions].GetMethods() | Where-Object {
    $_.Name -eq 'AsTask' -and $_.GetParameters().Count -eq 1 -and $_.GetParameters()[0].ParameterType.Name -eq 'IAsyncOperation`1'
})[0]

function Await-WinRt($WinRtTask, $ResultType) {
    $asTask = $asTaskGeneric.MakeGenericMethod($ResultType)
    $netTask = $asTask.Invoke($null, @($WinRtTask))
    $netTask.Wait(-1) | Out-Null
    return $netTask.Result
}

[Windows.Storage.StorageFile, Windows.Storage, ContentType=WindowsRuntime] | Out-Null
[Windows.Graphics.Imaging.BitmapDecoder, Windows.Graphics.Imaging, ContentType=WindowsRuntime] | Out-Null
[Windows.Media.Ocr.OcrEngine, Windows.Foundation, ContentType=WindowsRuntime] | Out-Null
[Windows.Media.Ocr.OcrResult, Windows.Foundation, ContentType=WindowsRuntime] | Out-Null
[Windows.Globalization.Language, Windows.Globalization, ContentType=WindowsRuntime] | Out-Null

$engine = $null
try {
    $engine = [Windows.Media.Ocr.OcrEngine]::TryCreateFromLanguage([Windows.Globalization.Language]::new($Lang))
} catch {
    $engine = $null
}
if ($null -eq $engine) {
    $engine = [Windows.Media.Ocr.OcrEngine]::TryCreateFromUserProfileLanguages()
}
if ($null -eq $engine) {
    [Console]::Out.WriteLine('{"ok":false,"error":"WinRT OcrEngine unavailable"}')
    [Console]::Out.Flush()
    exit 1
}

[Console]::Out.WriteLine('{"ready":true}')
[Console]::Out.Flush()

while ($true) {
    $line = [Console]::In.ReadLine()
    if ($null -eq $line) { break }
    $trimmed = $line.Trim()
    if ($trimmed -eq "" -or $trimmed -eq "EXIT") { break }

    try {
        $req = $trimmed | ConvertFrom-Json
        $imgPath = [string]$req.path
        if (-not (Test-Path -LiteralPath $imgPath)) {
            [Console]::Out.WriteLine('{"ok":false,"error":"File not found"}')
            [Console]::Out.Flush()
            continue
        }

        $file = Await-WinRt ([Windows.Storage.StorageFile]::GetFileFromPathAsync($imgPath)) ([Windows.Storage.StorageFile])
        $stream = Await-WinRt ($file.OpenAsync([Windows.Storage.FileAccessMode]::Read)) ([Windows.Storage.Streams.IRandomAccessStream])
        try {
            $decoder = Await-WinRt ([Windows.Graphics.Imaging.BitmapDecoder]::CreateAsync($stream)) ([Windows.Graphics.Imaging.BitmapDecoder])
            $bitmap = Await-WinRt ($decoder.GetSoftwareBitmapAsync()) ([Windows.Graphics.Imaging.SoftwareBitmap])
            $res = Await-WinRt ($engine.RecognizeAsync($bitmap)) ([Windows.Media.Ocr.OcrResult])
        } finally {
            if ($null -ne $stream) { $stream.Dispose() }
        }

        $linesOut = New-Object System.Collections.ArrayList
        foreach ($ocrLine in $res.Lines) {
            $wordsOut = New-Object System.Collections.ArrayList
            foreach ($w in $ocrLine.Words) {
                $r = $w.BoundingRect
                [void]$wordsOut.Add(@{
                    t = $w.Text
                    x = [math]::Round($r.X, 1)
                    y = [math]::Round($r.Y, 1)
                    w = [math]::Round($r.Width, 1)
                    h = [math]::Round($r.Height, 1)
                })
            }
            [void]$linesOut.Add(@{
                text = $ocrLine.Text
                words = $wordsOut
            })
        }

        $angleVal = 0.0
        if ($null -ne $res.TextAngle) {
            $angleVal = [math]::Round([double]$res.TextAngle, 2)
        }

        $payload = @{
            ok = $true
            angle = $angleVal
            lines = $linesOut
        }
        $json = $payload | ConvertTo-Json -Depth 6 -Compress
        [Console]::Out.WriteLine($json)
        [Console]::Out.Flush()
    } catch {
        $errObj = @{ ok = $false; error = $_.Exception.Message }
        [Console]::Out.WriteLine(($errObj | ConvertTo-Json -Compress))
        [Console]::Out.Flush()
    }
}
