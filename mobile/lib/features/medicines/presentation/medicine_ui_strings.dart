import 'package:flutter/material.dart';

String medicineText(BuildContext context, String en, String fa, String ps) =>
    switch (Localizations.localeOf(context).languageCode) {
      'fa' => fa,
      'ps' => ps,
      _ => en,
    };
