import 'package:businessos_pharmacy/core/theme/app_theme.dart';
import 'package:flutter/material.dart';

/// Shared UI primitives. No database, network, or authentication side effects.
abstract final class DarmaltoonLayout {
  static const double maxContentWidth = 1100;

  static double horizontalPadding(double width) {
    final double extra = (width - maxContentWidth) / 2;
    return extra > AppSpacing.lg ? extra : AppSpacing.lg;
  }

  static int moduleColumns(double width) =>
      width < 360 ? 2 : (width >= 720 ? 4 : 3);
}

class DarmaltoonCard extends StatelessWidget {
  const DarmaltoonCard({
    required this.child,
    this.padding = const EdgeInsets.all(AppSpacing.lg),
    super.key,
  });

  final Widget child;
  final EdgeInsetsGeometry padding;

  @override
  Widget build(BuildContext context) => Card(
    child: Padding(padding: padding, child: child),
  );
}

enum DarmaltoonStatusTone { neutral, success, warning, danger }

class DarmaltoonStatus extends StatelessWidget {
  const DarmaltoonStatus({
    required this.label,
    required this.icon,
    this.tone = DarmaltoonStatusTone.neutral,
    super.key,
  });

  final String label;
  final IconData icon;
  final DarmaltoonStatusTone tone;

  @override
  Widget build(BuildContext context) {
    final Color accent = switch (tone) {
      DarmaltoonStatusTone.neutral => AppColors.primary,
      DarmaltoonStatusTone.success => AppColors.success,
      DarmaltoonStatusTone.warning => AppColors.warning,
      DarmaltoonStatusTone.danger => AppColors.danger,
    };
    return Semantics(
      container: true,
      child: DecoratedBox(
        decoration: BoxDecoration(
          color: Color.alphaBlend(accent.withValues(alpha: 0.10), Colors.white),
          borderRadius: BorderRadius.circular(12),
        ),
        child: Padding(
          padding: const EdgeInsets.symmetric(
            horizontal: AppSpacing.md,
            vertical: AppSpacing.sm,
          ),
          child: Row(
            children: <Widget>[
              Icon(icon, color: AppColors.navy, size: 18),
              const SizedBox(width: AppSpacing.sm),
              Expanded(
                child: Text(
                  label,
                  style: Theme.of(context).textTheme.bodySmall?.copyWith(
                    color: AppColors.navy,
                    fontWeight: FontWeight.w600,
                  ),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// Uses the existing branded Android launcher asset, not a substitute icon.
class DarmaltoonBrandMark extends StatelessWidget {
  const DarmaltoonBrandMark({this.size = 32, super.key});

  static const String assetPath =
      'android/app/src/main/res/mipmap-xxxhdpi/ic_launcher.png';
  final double size;

  @override
  Widget build(BuildContext context) => Image.asset(
    assetPath,
    width: size,
    height: size,
    fit: BoxFit.contain,
    excludeFromSemantics: true,
  );
}
