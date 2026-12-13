$ErrorActionPreference = 'Stop'
Push-Location (Split-Path $PSScriptRoot)
try {
    & dart format tool/process_icon.dart tool/verify_branding.dart
    if ($LASTEXITCODE -ne 0) { throw 'Formatting failed' }
    & dart run tool/process_icon.dart
    if ($LASTEXITCODE -ne 0) { throw 'Artwork processing failed' }
    & dart run flutter_launcher_icons
    if ($LASTEXITCODE -ne 0) { throw 'Launcher generation failed' }
    # flutter_launcher_icons 0.14.x also matches this unrelated Xcode setting.
    $project = Join-Path (Get-Location) 'ios/Runner.xcodeproj/project.pbxproj'
    $text = [IO.File]::ReadAllText($project).Replace(
        'ASSETCATALOG_COMPILER_GENERATE_SWIFT_ASSET_SYMBOL_EXTENSIONS = AppIcon;',
        'ASSETCATALOG_COMPILER_GENERATE_SWIFT_ASSET_SYMBOL_EXTENSIONS = YES;')
    [IO.File]::WriteAllText($project, $text, [Text.UTF8Encoding]::new($false))
    & dart run tool/verify_branding.dart
    if ($LASTEXITCODE -ne 0) { throw 'Branding verification failed' }
} finally {
    Pop-Location
}
