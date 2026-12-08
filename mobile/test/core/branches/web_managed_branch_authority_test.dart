import 'package:businessos_pharmacy/core/branches/branch_command_policy.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test('native branch commands never authorize branch administration', () {
    final granted = {
      'settings.manage',
      'branches.manage',
      'users.manage',
      'roles.manage',
      ...BranchCommandPolicy.permissions.values.expand((value) => value),
    };
    for (final command in [
      'branch.created',
      'branch.updated',
      'branch.deleted',
      'mobile.branch.create',
      'mobile.branch.update',
      'mobile.branch.activate',
      'mobile.branch.deactivate',
      'mobile.branch.assign',
    ]) {
      expect(BranchCommandPolicy.allowed(command, {}, granted), isFalse);
    }
    expect(
      BranchCommandPolicy.allowed('sale.completed', {}, granted),
      isTrue,
    );
  });
}
