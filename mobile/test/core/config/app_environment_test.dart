import 'package:businessos_pharmacy/core/config/app_environment.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  group('AppEnvironment', () {
    test('allows an unconfigured tenant endpoint', () {
      final AppEnvironment environment = AppEnvironment.fromValues();

      expect(environment.apiBaseUri, isNull);
      expect(environment.isApiConfigured, isFalse);
    });

    test('accepts the canonical Darmaltoon HTTPS endpoint', () {
      final AppEnvironment environment = AppEnvironment.fromValues(
        apiBaseUrl: 'https://demo.darmaltoon.com',
      );

      expect(environment.apiBaseUri?.scheme, 'https');
      expect(environment.apiBaseUri?.host, 'demo.darmaltoon.com');
      expect(environment.isApiConfigured, isTrue);
    });

    test('rejects public HTTP endpoints', () {
      expect(
        () => AppEnvironment.fromValues(apiBaseUrl: 'http://example.com'),
        throwsFormatException,
      );
    });

    test('allows Android emulator localhost during development', () {
      final AppEnvironment environment = AppEnvironment.fromValues(
        flavor: 'development',
        apiBaseUrl: 'http://10.0.2.2:8000',
      );

      expect(environment.apiBaseUri?.host, '10.0.2.2');
      expect(environment.isApiConfigured, isTrue);
    });
  });
}
