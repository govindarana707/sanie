# Official SanIE branding

The supplied artwork is retained in `assets/icon/app_icon_source.png`.
`app_logo.png` removes only the surrounding border-connected white and its
antialias fringe, then crops the exterior padding. All retained RGB values,
including the white S and growth arrow, are copied unchanged. No text is added.

Run `./tool/generate_branding.ps1` from the mobile directory to regenerate the
logo, Android launcher densities/adaptive foreground, native splash densities,
iOS icons/launch images, and configured web, Windows and macOS icons.
The script also repairs a flutter_launcher_icons 0.14.x Xcode-setting rewrite.

The adaptive foreground has no generator inset. Its 76% artwork tile extends
beyond the launcher's visible viewport, leaving the platform to supply circular,
squircle or rounded-square corners. The green background layer fills overscan.
`launcher-masks.png` shows the three simulated masks; the physical Xiaomi launcher
was also inspected. No separate monochrome/themed redesign is supplied.

The shared `SanieLogo` is used in the Flutter splash, login screen and home header.
There are no registration or About screens in the tracked mobile application.
Existing app text and splash scenery remain in place.

Verification on 2026-12-13:

- Pixel comparison: 945,016 retained original RGB pixels, including 175,376
  internal white pixels; transparent exterior corners and all five Android
  launcher density dimensions passed.
- `flutter analyze --no-pub`: no issues found.
- Four temporary layout/render checks passed for light/dark login and splash.
- Debug APK built with the existing ignored local client configuration and
  installed with `adb install -r` on the connected Xiaomi 24094RAD4G.
- All 12 private files in a pre-install snapshot compared identical immediately
  after the first update. The existing signed-in session opened successfully.
- Launcher and native splash inspected on device; native splash scaling was
  corrected after the initial capture showed clipping. Flutter hot restart
  completed successfully.
- No uninstall, data clearing, sign-out, or financial edits were performed.

Device screenshots and private snapshots are kept locally under the ignored
`build/branding-private` directory; financial screenshots are excluded from Git.
iOS assets were generated but cannot be built or device-tested on Windows.
Unrelated existing working-tree changes are excluded from the branding commit.
