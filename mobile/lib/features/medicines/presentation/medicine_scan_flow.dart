import 'package:businessos_pharmacy/features/medicines/domain/medicine_image_acquisition.dart';
import 'package:businessos_pharmacy/features/medicines/domain/medicine_scan_coordinator.dart';
import 'package:businessos_pharmacy/features/medicines/domain/medicine_scan_review.dart';
import 'package:businessos_pharmacy/features/medicines/domain/offline_medicine_text_parser.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_scan_review_panel.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_ui_strings.dart';
import 'package:flutter/material.dart';

/// Local-only scan flow. Returns reviewed catalog details to the caller.
/// It never saves a medicine or changes inventory.
class MedicineScanFlow extends StatefulWidget {
  const MedicineScanFlow({
    required this.images,
    required this.scanner,
    required this.onConfirmed,
    super.key,
  });

  final MedicineImageAcquisition images;
  final MedicineScanCoordinator scanner;
  final ValueChanged<ReviewedMedicineScan> onConfirmed;

  @override
  State<MedicineScanFlow> createState() => _MedicineScanFlowState();
}

class _MedicineScanFlowState extends State<MedicineScanFlow> {
  bool _busy = false;
  String? _error;
  MedicineScanDraft? _draft;
  final List<String> _recognized = [];
  static const int _maxImages = 5;

  Future<void> _scan(MedicineImageOrigin origin) async {
    if (_busy || _recognized.length >= _maxImages) return;
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final image = await widget.images.acquire(origin);
      if (image == null) return;
      final draft = await widget.scanner.scanLocalImage(image.localPath);
      if (mounted) {
        setState(() {
          _recognized.add(draft.sourceText);
          _draft = const OfflineMedicineTextParser().parse(
            _recognized.expand((text) => text.split('\n')).toList(),
          );
        });
      }
    } catch (_) {
      if (mounted) {
        setState(() {
          _error = medicineText(
            context,
            'Unable to scan offline. Enter medicine details manually.',
            'اسکن آفلاین ممکن نشد؛ معلومات دوا را دستی وارد کنید.',
            'آفلاین سکن ونه شو؛ د درملو معلومات په لاس ولیکئ.',
          );
        });
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  void _confirm(ReviewedMedicineScan reviewed) {
    widget.onConfirmed(reviewed);
    if (mounted) {
      setState(() {
        _draft = null;
        _recognized.clear();
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text(
          medicineText(
            context,
            'Scan medicine label (offline)',
            'اسکن آفلاین لیبل دوا',
            'د درملو آفلاین سکن',
          ),
        ),
        const SizedBox(height: 8),
        Wrap(
          spacing: 8,
          children: [
            OutlinedButton.icon(
              onPressed: _busy || _recognized.length >= _maxImages
                  ? null
                  : () => _scan(MedicineImageOrigin.camera),
              icon: const Icon(Icons.camera_alt_outlined),
              label: Text(medicineText(context, 'Camera', 'کمره', 'کمره')),
            ),
            OutlinedButton.icon(
              onPressed: _busy || _recognized.length >= _maxImages
                  ? null
                  : () => _scan(MedicineImageOrigin.gallery),
              icon: const Icon(Icons.photo_library_outlined),
              label: Text(medicineText(context, 'Gallery', 'گالری', 'ګالري')),
            ),
          ],
        ),
        Text(
          medicineText(
            context,
            'Use up to 5 images of the same package. Adding an image replaces unconfirmed suggestions; review all fields again.',
            'تا ۵ عکس از همان بسته استفاده کنید. افزودن عکس پیشنهادهای تأییدنشده را عوض می‌کند؛ همه فیلدها را دوباره بررسی کنید.',
            'د همدې بستې تر ۵ انځورونو وکاروئ. نوی انځور ناتایید شوي وړاندیزونه بدلوي؛ ټول معلومات بیا وګورئ.',
          ),
        ),
        if (_recognized.isNotEmpty) Text('${_recognized.length}/$_maxImages'),
        if (_busy) const LinearProgressIndicator(),
        if (_error != null)
          Text(
            _error!,
            style: TextStyle(color: Theme.of(context).colorScheme.error),
          ),
        if (_draft != null) ...[
          MedicineScanReviewPanel(
            key: ValueKey(_draft),
            draft: _draft!,
            onConfirmed: _confirm,
            enabled: !_busy,
          ),
          TextButton.icon(
            onPressed: _busy
                ? null
                : () => setState(() {
                    _draft = null;
                    _recognized.clear();
                  }),
            icon: const Icon(Icons.delete_outline),
            label: Text(
              medicineText(context, 'Discard scan', 'حذف اسکن', 'سکن ړنګول'),
            ),
          ),
        ],
      ],
    );
  }
}
