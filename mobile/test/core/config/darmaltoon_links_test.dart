import 'package:businessos_pharmacy/core/config/darmaltoon_links.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test('onboarding uses the canonical Darmaltoon registration domain', () {
    expect(DarmaltoonLinks.publicSite, 'https://darmaltoon.com');
    expect(
      DarmaltoonLinks.trialRegistration,
      'https://darmaltoon.com/demo.html?lang=en&request=trial',
    );
    expect(DarmaltoonLinks.trialRegistration, isNot(contains('businessos')));
  });
}
