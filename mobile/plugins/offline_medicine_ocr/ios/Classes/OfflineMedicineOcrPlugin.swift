import Flutter
import UIKit
import Vision

public class OfflineMedicineOcrPlugin: NSObject, FlutterPlugin {
  private let channelName = "darmaltoon/offline_medicine_ocr"

  public static func register(with registrar: FlutterPluginRegistrar) {
    let channel = FlutterMethodChannel(name: "darmaltoon/offline_medicine_ocr", binaryMessenger: registrar.messenger())
    let instance = OfflineMedicineOcrPlugin()
    registrar.addMethodCallDelegate(instance, channel: channel)
  }

  public func handle(_ call: FlutterMethodCall, result: @escaping FlutterResult) {
    switch call.method {
    case "isAvailable":
      result(true)
    case "recognizeLocalImage":
      guard let args = call.arguments as? [String: Any],
            let path = args["path"] as? String,
            path.hasPrefix("/") else {
        result(FlutterError(code: "INVALID_IMAGE", message: "A local absolute image path is required", details: nil))
        return
      }
      recognize(path: path, result: result)
    default:
      result(FlutterMethodNotImplemented)
    }
  }

  private func recognize(path: String, result: @escaping FlutterResult) {
    guard let image = UIImage(contentsOfFile: path)?.cgImage else {
      result(FlutterError(code: "INVALID_IMAGE", message: "Unable to decode image", details: nil))
      return
    }

    DispatchQueue.global(qos: .userInitiated).async {
      let request = VNRecognizeTextRequest { request, error in
        if let error = error {
          DispatchQueue.main.async {
            result(FlutterError(code: "OCR_FAILED", message: error.localizedDescription, details: nil))
          }
          return
        }
        let lines = (request.results as? [VNRecognizedTextObservation] ?? [])
          .compactMap { $0.topCandidates(1).first?.string.trimmingCharacters(in: .whitespacesAndNewlines) }
          .filter { !$0.isEmpty }
        DispatchQueue.main.async { result(Array(NSOrderedSet(array: lines))) }
      }
      request.recognitionLevel = .accurate
      request.usesLanguageCorrection = true
      request.recognitionLanguages = ["en-US"]
      do {
        try VNImageRequestHandler(cgImage: image, options: [:]).perform([request])
      } catch {
        DispatchQueue.main.async {
          result(FlutterError(code: "OCR_FAILED", message: error.localizedDescription, details: nil))
        }
      }
    }
  }
}
