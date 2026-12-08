import 'package:businessos_pharmacy/core/theme/app_theme.dart';
import 'package:businessos_pharmacy/core/theme/darmaltoon_widgets.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test('preserves verified mobile brand tokens and responsive breakpoints', () {
    expect(AppTheme.light().colorScheme.primary, const Color(0xFF1557C0));
    expect(AppTheme.light().navigationBarTheme.backgroundColor, AppColors.navy);
    expect(DarmaltoonLayout.moduleColumns(320), 2);
    expect(DarmaltoonLayout.moduleColumns(390), 3);
    expect(DarmaltoonLayout.moduleColumns(800), 4);
    expect(DarmaltoonLayout.horizontalPadding(320), 16);
    expect(DarmaltoonLayout.horizontalPadding(1200), 50);
  });

  testWidgets('renders the original bundled brand mark', (tester) async {
    await tester.pumpWidget(
      const MaterialApp(home: Scaffold(body: DarmaltoonBrandMark())),
    );
    await tester.pumpAndSettle();
    final Image mark = tester.widget<Image>(find.byType(Image));
    expect((mark.image as AssetImage).assetName, DarmaltoonBrandMark.assetPath);
    expect(tester.takeException(), isNull);
  });

  for (final TextDirection direction in TextDirection.values) {
    testWidgets('shared card and status wrap at 320px in $direction', (
      WidgetTester tester,
    ) async {
      await tester.binding.setSurfaceSize(const Size(320, 640));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      const String label = 'وضعیت اتصال شبکه و همگام سازی معلومات درملتون';
      await tester.pumpWidget(
        MaterialApp(
          theme: AppTheme.light(),
          home: Directionality(
            textDirection: direction,
            child: const Scaffold(
              body: DarmaltoonCard(
                child: DarmaltoonStatus(
                  label: label,
                  icon: Icons.wifi_off,
                  tone: DarmaltoonStatusTone.warning,
                ),
              ),
            ),
          ),
        ),
      );
      expect(find.text(label), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }
}
