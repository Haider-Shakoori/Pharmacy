package af.businessos.offline_medicine_ocr

import android.graphics.BitmapFactory
import android.net.Uri
import androidx.exifinterface.media.ExifInterface
import com.google.mlkit.vision.common.InputImage
import com.google.mlkit.vision.text.TextRecognition
import com.google.mlkit.vision.text.latin.TextRecognizerOptions
import com.paddle.ocr.PaddleOCR
import com.paddle.ocr.PaddleOCRConfig
import com.paddle.ocr.EngineConfig
import io.flutter.embedding.engine.plugins.FlutterPlugin
import io.flutter.plugin.common.MethodCall
import io.flutter.plugin.common.MethodChannel
import kotlinx.coroutines.cancel
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.launch
import java.io.File

/** Offline PP-OCRv5 with the validated ML Kit fallback if model assets are absent. */
class OfflineMedicineOcrPlugin : FlutterPlugin, MethodChannel.MethodCallHandler {
    private var channel: MethodChannel? = null
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Main.immediate)
    private var paddle: PaddleOCR? = null

    override fun onAttachedToEngine(binding: FlutterPlugin.FlutterPluginBinding) {
        channel = MethodChannel(binding.binaryMessenger, "darmaltoon/offline_medicine_ocr")
        channel?.setMethodCallHandler(this)
        scope.launch(Dispatchers.IO) {
            try {
                paddle = PaddleOCR.create(
                    binding.applicationContext,
                    config = PaddleOCRConfig(),
                    engineConfig = EngineConfig(),
                    detModelAssetPath = "models/det/inference.onnx",
                    recModelAssetPath = "models/rec/inference.onnx",
                    recConfigAssetPath = "models/rec/inference.yml",
                )
            } catch (_: Throwable) {
                paddle = null
            }
        }
    }

    override fun onDetachedFromEngine(binding: FlutterPlugin.FlutterPluginBinding) {
        channel?.setMethodCallHandler(null)
        channel = null
        scope.launch(Dispatchers.IO) { paddle?.release(); paddle = null }
        scope.cancel()
    }

    override fun onMethodCall(call: MethodCall, result: MethodChannel.Result) {
        when (call.method) {
            "isAvailable" -> result.success(true)
            "recognizeLocalImage" -> recognize(call, result)
            else -> result.notImplemented()
        }
    }

    private fun recognize(call: MethodCall, result: MethodChannel.Result) {
        val raw = call.argument<String>("path")?.trim()
        if (raw.isNullOrEmpty()) { result.error("invalid_path", "Local image path is required", null); return }
        val path = if (raw.startsWith("file://")) {
            val uri = Uri.parse(raw)
            if (uri.scheme != "file" || !uri.host.isNullOrEmpty()) { result.error("invalid_path", "Only local file paths are accepted", null); return }
            uri.path
        } else raw
        if (path.isNullOrBlank() || (raw.contains("://") && !raw.startsWith("file://"))) {
            result.error("invalid_path", "Remote image sources are forbidden", null); return
        }
        val file = File(path)
        if (!file.isAbsolute || !file.isFile || !file.canRead()) { result.error("invalid_path", "Image must be a readable local file", null); return }
        val bounds = BitmapFactory.Options().apply { inJustDecodeBounds = true }
        BitmapFactory.decodeFile(file.path, bounds)
        if (bounds.outWidth <= 0 || bounds.outHeight <= 0) { result.error("invalid_image", "Unable to decode local image", null); return }
        var sample = 1
        while (maxOf(bounds.outWidth, bounds.outHeight) / sample > 2048) sample *= 2
        val bitmap = BitmapFactory.decodeFile(file.path, BitmapFactory.Options().apply { inSampleSize = sample })
        if (bitmap == null) { result.error("invalid_image", "Unable to decode local image", null); return }

        scope.launch(Dispatchers.IO) {
            try {
                val ocr = paddle
                if (ocr != null) {
                    val text = ocr.recognize(bitmap).results.map { it.text }
                    result.success(text)
                } else {
                    fallback(bitmap, file, result)
                }
            } catch (_: Throwable) {
                fallback(bitmap, file, result)
            } finally {
                bitmap.recycle()
            }
        }
    }

    private fun fallback(bitmap: android.graphics.Bitmap, file: File, result: MethodChannel.Result) {
        val recognizer = TextRecognition.getClient(TextRecognizerOptions.DEFAULT_OPTIONS)
        try {
            val orientation = try { ExifInterface(file.path).getAttributeInt(ExifInterface.TAG_ORIENTATION, ExifInterface.ORIENTATION_NORMAL) } catch (_: Exception) { ExifInterface.ORIENTATION_NORMAL }
            val rotation = when (orientation) {
                ExifInterface.ORIENTATION_ROTATE_90 -> 90
                ExifInterface.ORIENTATION_ROTATE_180 -> 180
                ExifInterface.ORIENTATION_ROTATE_270 -> 270
                else -> 0
            }
            recognizer.process(InputImage.fromBitmap(bitmap, rotation))
                .addOnSuccessListener { text -> result.success(text.textBlocks.flatMap { block -> block.lines.map { it.text } }) }
                .addOnFailureListener { result.error("recognition_failed", "Offline OCR could not read image", null) }
                .addOnCompleteListener { recognizer.close() }
        } catch (_: Exception) {
            recognizer.close()
            result.error("recognition_failed", "Unable to start local OCR", null)
        }
    }
}
