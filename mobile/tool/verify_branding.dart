import 'dart:convert';
import 'dart:io';
import 'dart:math' as math;

import 'package:image/image.dart' as img;

void main() {
  img.Image read(String path) => img.decodePng(File(path).readAsBytesSync())!;
  final source = read('assets/icon/app_icon_source.png');
  final logo = read('assets/icon/app_logo.png');
  final bounds = jsonDecode(
    File('assets/icon/extraction.json').readAsStringSync(),
  ) as Map<String, dynamic>;
  var preserved = 0, internalWhite = 0;
  for (final p in logo) {
    if (p.a == 0) continue;
    final original = source.getPixel(
      p.x + (bounds['left'] as int),
      p.y + (bounds['top'] as int),
    );
    if (p.r != original.r || p.g != original.g || p.b != original.b) {
      throw StateError('Original artwork changed at ${p.x},${p.y}');
    }
    preserved++;
    if (p.r > 225 && p.g > 225 && p.b > 225) internalWhite++;
  }
  if (logo.getPixel(0, 0).a != 0 || internalWhite < 100000) {
    throw StateError('Exterior transparency or internal whites were lost');
  }
  for (final entry in {
    'mdpi': 48,
    'hdpi': 72,
    'xhdpi': 96,
    'xxhdpi': 144,
    'xxxhdpi': 192,
  }.entries) {
    final icon = read(
      'android/app/src/main/res/mipmap-${entry.key}/ic_launcher.png',
    );
    if (icon.width != entry.value || icon.height != entry.value) {
      throw StateError('Incorrect launcher density ${entry.key}');
    }
  }
  final foreground = read('assets/icon/app_icon_foreground.png');
  final sheet = img.Image(width: 1200, height: 440, numChannels: 4);
  img.fill(sheet, color: img.ColorRgba8(235, 239, 237, 255));
  for (var mask = 0; mask < 3; mask++) {
    for (var y = 0; y < 360; y++) {
      for (var x = 0; x < 360; x++) {
        final dx = (x - 179.5) / 180, dy = (y - 179.5) / 180;
        final visible = switch (mask) {
          0 => dx * dx + dy * dy <= 1,
          1 => math.pow(dx.abs(), 4) + math.pow(dy.abs(), 4) <= 1,
          _ =>
            math.pow(math.max(dx.abs() - .5, 0), 2) +
                    math.pow(math.max(dy.abs() - .5, 0), 2) <=
                .25,
        };
        if (!visible) continue;
        final p = foreground.getPixel(
          (1024 / 6 + x * 1024 / 540).floor(),
          (1024 / 6 + y * 1024 / 540).floor(),
        );
        final alpha = p.a / 255;
        sheet.setPixelRgba(
          mask * 400 + x + 20,
          y + 20,
          (p.r * alpha).round(),
          (p.g * alpha + 83 * (1 - alpha)).round(),
          (p.b * alpha + 44 * (1 - alpha)).round(),
          255,
        );
      }
    }
    img.drawString(
      sheet,
      ['Circle', 'Squircle', 'Rounded square'][mask],
      font: img.arial24,
      x: mask * 400 + 65,
      y: 400,
      color: img.ColorRgba8(20, 45, 30, 255),
    );
  }
  Directory('docs/branding').createSync(recursive: true);
  File('docs/branding/launcher-masks.png')
      .writeAsBytesSync(img.encodePng(sheet));
  stdout.writeln(
    'PASS: $preserved original RGB pixels and $internalWhite internal white pixels preserved; all Android densities valid.',
  );
}
