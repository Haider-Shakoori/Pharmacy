package af.businessos.offline_medicine_ocr

import android.graphics.BitmapFactory
import androidx.exifinterface.media.ExifInterface
import com.google.android.gms.tasks.Tasks
import com.google.mlkit.vision.common.InputImage
import com.google.mlkit.vision.text.TextRecognition
import com.google.mlkit.vision.text.latin.TextRecognizerOptions
import io.flutter.embedding.engine.plugins.FlutterPlugin
import io.flutter.plugin.common.MethodCall
import io.flutter.plugin.common.MethodChannel
import java.io.File
import java.util.concurrent.Executors

class OfflineMedicineOcrPlugin : FlutterPlugin, MethodChannel.MethodCallHandler {
    private lateinit var channel: MethodChannel
    private val executor = Executors.newSingleThreadExecutor()
    private val recognizer by lazy { TextRecognition.getClient(TextRecognizerOptions.DEFAULT_OPTIONS) }

    override fun onAttachedToEngine(binding: FlutterPlugin.FlutterPluginBinding) {
        channel = MethodChannel(binding.binaryMessenger, "darmaltoon/offline_medicine_ocr")
        channel.setMethodCallHandler(this)
    }

    override fun onMethodCall(call: MethodCall, result: MethodChannel.Result) {
        when (call.method) {
            "isAvailable" -> result.success(true)
            "recognizeLocalImage" -> {
                val path = call.argument<String>("path")?.trim()
                if (path.isNullOrEmpty() || !path.startsWith("/") || !File(path).isFile) {
                    result.error("INVALID_IMAGE", "A local absolute image path is required", null)
                    return
                }
                executor.execute {
                    try {
                        val bitmap = BitmapFactory.decodeFile(path)
                            ?: throw IllegalArgumentException("Unable to decode image")
                        val image = InputImage.fromBitmap(bitmap, rotationDegrees(path))
                        val text = Tasks.await(recognizer.process(image))
                        val lines = text.textBlocks.flatMap { block ->
                            block.lines.map { it.text.trim() }.filter { it.isNotEmpty() }
                        }.distinct()
                        result.success(lines)
                    } catch (error: Exception) {
                        result.error("OCR_FAILED", error.message, null)
                    }
                }
            }
            else -> result.notImplemented()
        }
    }

    private fun rotationDegrees(path: String): Int = try {
        when (ExifInterface(path).getAttributeInt(
            ExifInterface.TAG_ORIENTATION, ExifInterface.ORIENTATION_NORMAL
        )) {
            ExifInterface.ORIENTATION_ROTATE_90 -> 90
            ExifInterface.ORIENTATION_ROTATE_180 -> 180
            ExifInterface.ORIENTATION_ROTATE_270 -> 270
            else -> 0
        }
    } catch (_: Exception) { 0 }

    override fun onDetachedFromEngine(binding: FlutterPlugin.FlutterPluginBinding) {
        channel.setMethodCallHandler(null)
        recognizer.close()
        executor.shutdown()
    }
}
