import 'package:businessos_pharmacy/core/localization/app_locale.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';

class LocalePreferences {
  const LocalePreferences(this.store);
  final SecureStore store;
  static const key = 'darmaltoon.device.locale.v1';
  Future<AppLocale> load() async => AppLocale.fromCode(await store.read(key));
  Future<void> save(AppLocale locale) => store.write(key, locale.code);
}
