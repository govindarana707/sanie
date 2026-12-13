import 'dart:collection';
import 'dart:convert';
import 'dart:io';

import 'package:image/image.dart' as img;

// Remove border-connected white, including its pale antialias fringe.
// The green boundary stops the flood; internal whites are never visited.
void main() {
  final source = img.decodePng(
    File('assets/icon/app_icon_source.png').readAsBytesSync(),
  )!;
  final artwork = source.convert(numChannels: 4);
  final visited = <int>{};
  final queue = Queue<int>();
  void enqueue(int x, int y) {
    if (x < 0 || y < 0 || x >= source.width || y >= source.height) return;
    final key = y * source.width + x;
    if (!visited.add(key)) return;
    final p = source.getPixel(x, y);
    if (p.r > 32 && p.g > 32 && p.b > 32) queue.add(key);
  }

  for (var x = 0; x < source.width; x++) {
    enqueue(x, 0);
    enqueue(x, source.height - 1);
  }
  for (var y = 0; y < source.height; y++) {
    enqueue(0, y);
    enqueue(source.width - 1, y);
  }
  while (queue.isNotEmpty) {
    final key = queue.removeFirst();
    final x = key % source.width, y = key ~/ source.width;
    artwork.getPixel(x, y).a = 0;
    enqueue(x - 1, y);
    enqueue(x + 1, y);
    enqueue(x, y - 1);
    enqueue(x, y + 1);
  }
  var left = source.width, top = source.height, right = 0, bottom = 0;
  for (final p in artwork) {
    if (p.a == 0) continue;
    if (p.x < left) left = p.x;
    if (p.y < top) top = p.y;
    if (p.x > right) right = p.x;
    if (p.y > bottom) bottom = p.y;
  }
  final cropped = img.copyCrop(
    artwork,
    x: left,
    y: top,
    width: right - left + 1,
    height: bottom - top + 1,
  );
  void save(String path, img.Image image) {
    File(path)
      ..createSync(recursive: true)
      ..writeAsBytesSync(img.encodePng(image));
  }

  save('assets/icon/app_logo.png', cropped);
  File('assets/icon/extraction.json').writeAsStringSync(
    const JsonEncoder.withIndent('  ').convert({
      'left': left,
      'top': top,
      'width': cropped.width,
      'height': cropped.height,
      'method': 'border-connected white only; original RGB preserved',
    }),
  );
  img.Image square(int size) {
    final scaled = img.copyResize(
      cropped,
      width: size,
      interpolation: img.Interpolation.cubic,
    );
    final canvas = img.Image(width: size, height: size, numChannels: 4);
    img.compositeImage(canvas, scaled, dstY: (size - scaled.height) ~/ 2);
    return canvas;
  }

  final icon = square(1024);
  save('assets/icon/app_icon.png', icon);
  final ios = img.Image(width: 1024, height: 1024);
  img.fill(ios, color: img.ColorRgb8(0, 83, 44));
  img.compositeImage(ios, icon);
  save('assets/icon/app_icon_ios.png', ios);
  // The central 72/108 is visible. This tile's corners stay outside all masks,
  // while the S, arrow, chart and leaves fit the central safe circle.
  final foreground = img.Image(width: 1024, height: 1024, numChannels: 4);
  final tile = square(778);
  img.compositeImage(foreground, tile, dstX: 123, dstY: 123);
  save('assets/icon/app_icon_foreground.png', foreground);
  for (var scale = 1; scale <= 3; scale++) {
    final launch = img.copyResize(
      cropped,
      width: 112 * scale,
      interpolation: img.Interpolation.cubic,
    );
    final suffix = scale == 1 ? '' : '@${scale}x';
    save(
      'ios/Runner/Assets.xcassets/LaunchImage.imageset/LaunchImage$suffix.png',
      launch,
    );
  }
  for (final entry in {
    'mdpi': 1.0,
    'hdpi': 1.5,
    'xhdpi': 2.0,
    'xxhdpi': 3.0,
    'xxxhdpi': 4.0,
  }.entries) {
    final size = (288 * entry.value).round();
    final mark = img.copyResize(
      cropped,
      width: (160 * entry.value).round(),
      interpolation: img.Interpolation.cubic,
    );
    final canvas = img.Image(width: size, height: size, numChannels: 4);
    img.compositeImage(
      canvas,
      mark,
      dstX: (size - mark.width) ~/ 2,
      dstY: (size - mark.height) ~/ 2,
    );
    save(
      'android/app/src/main/res/drawable-${entry.key}/sanie_splash_art.png',
      canvas,
    );
  }
  stdout.writeln(
    'Extracted ${cropped.width}x${cropped.height} official artwork.',
  );
}
