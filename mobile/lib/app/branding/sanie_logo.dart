import 'package:flutter/material.dart';

/// Official artwork, shared without tinting, clipping or extra padding.
class SanieLogo extends StatelessWidget {
  const SanieLogo({super.key, this.size = 64});

  final double size;

  @override
  Widget build(BuildContext context) => Image.asset(
    'assets/icon/app_logo.png',
    width: size,
    height: size,
    fit: BoxFit.contain,
    filterQuality: FilterQuality.high,
    semanticLabel: 'SanIE logo',
  );
}
