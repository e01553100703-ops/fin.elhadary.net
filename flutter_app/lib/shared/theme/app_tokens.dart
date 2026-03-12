import 'package:flutter/material.dart';

class AppColors {
  static const Color brandPrimary = Color(0xFF0F5F52);
  static const Color brandSecondary = Color(0xFFCF9A42);
  static const Color accent = Color(0xFF2F7D6B);
  static const Color ink = Color(0xFF172426);
  static const Color inkMuted = Color(0xFF5C6968);
  static const Color bgTop = Color(0xFFF5EFE4);
  static const Color bgBottom = Color(0xFFE8F2EE);
  static const Color surface = Colors.white;
  static const Color borderSoft = Color(0x1A0F5F52);

  static const Color success = Color(0xFF1B6D60);
  static const Color warning = Color(0xFFB7791F);
  static const Color danger = Color(0xFFB55D4C);
  static const Color info = Color(0xFF486581);
}

class AppRadius {
  static const BorderRadius card = BorderRadius.all(Radius.circular(24));
  static const BorderRadius cardLg = BorderRadius.all(Radius.circular(30));
  static const BorderRadius input = BorderRadius.all(Radius.circular(18));
  static const BorderRadius chip = BorderRadius.all(Radius.circular(999));
}

class AppShadows {
  static const List<BoxShadow> card = [
    BoxShadow(
      color: Color(0x14000000),
      blurRadius: 24,
      offset: Offset(0, 10),
    ),
  ];
}
