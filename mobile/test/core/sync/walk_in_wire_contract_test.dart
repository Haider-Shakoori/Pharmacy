import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test(
    'adjusted sales use a distinct wire event but retain local identity',
    () {
      const event = SyncOutboxEvent(
        idempotencyKey: 'sale:1:completed',
        aggregateId: '1',
        eventType: 'sale.completed',
        payload: {
          'walk_in_adjustment_v1': {
            'original_total': '480.0000',
            'target_total': '500.0000',
          },
        },
      );
      expect(event.eventType, 'sale.completed');
      expect(event.toApi()['event_type'], 'sale.walk_in_adjusted.v1');
      expect(event.toApi()['idempotency_key'], event.idempotencyKey);
      expect(event.toApi()['payload'], event.payload);
    },
  );

  test('legacy sales keep their original wire type', () {
    const event = SyncOutboxEvent(
      idempotencyKey: 'sale:2:completed',
      aggregateId: '2',
      eventType: 'sale.completed',
      payload: {},
    );
    expect(event.toApi()['event_type'], 'sale.completed');
  });
}
