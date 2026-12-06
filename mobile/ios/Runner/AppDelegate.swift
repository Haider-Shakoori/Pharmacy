import Flutter
import UIKit
import Security

@main
@objc class AppDelegate: FlutterAppDelegate, FlutterImplicitEngineDelegate {
  override func application(
    _ application: UIApplication,
    didFinishLaunchingWithOptions launchOptions: [UIApplication.LaunchOptionsKey: Any]?
  ) -> Bool {
    return super.application(application, didFinishLaunchingWithOptions: launchOptions)
  }

  func didInitializeImplicitFlutterEngine(_ engineBridge: FlutterImplicitEngineBridge) {
    GeneratedPluginRegistrant.register(with: engineBridge.pluginRegistry)
    guard let registrar = engineBridge.pluginRegistry.registrar(forPlugin: "DarmaltoonDeviceKeyV2") else { return }
    let channel = FlutterMethodChannel(name: "darmaltoon/device-key-v2", binaryMessenger: registrar.messenger())
    channel.setMethodCallHandler { call, result in
      guard call.method == "open" || call.method == "sign" else {
        result(FlutterMethodNotImplemented)
        return
      }
      do {
        guard let args = call.arguments as? [String: Any],
              let device = args["device"] as? String,
              let uuid = UUID(uuidString: device),
              uuid.uuidString.lowercased() == device else { throw DeviceKeyError.invalid }
        let tag = Data(("Darmaltoon.Licensing.V2." + device).utf8)
        if call.method == "open" {
          let key = try self.openDeviceKey(tag: tag, create: args["create"] as? Bool == true)
          guard let publicKey = SecKeyCopyPublicKey(key),
                let point = SecKeyCopyExternalRepresentation(publicKey, nil) as Data?,
                point.count == 65, point.first == 4 else { throw DeviceKeyError.invalid }
          // DER SubjectPublicKeyInfo for ecPublicKey + prime256v1.
          let prefix: [UInt8] = [0x30,0x59,0x30,0x13,0x06,0x07,0x2a,0x86,0x48,0xce,0x3d,0x02,0x01,
            0x06,0x08,0x2a,0x86,0x48,0xce,0x3d,0x03,0x01,0x07,0x03,0x42,0x00]
          let spki = Data(prefix) + point
          let attrs = SecKeyCopyAttributes(key) as? [String: Any]
          let enclave = attrs?[kSecAttrTokenID as String] as? String == kSecAttrTokenIDSecureEnclave as String
          result(["spki": spki.base64EncodedString(), "provider": enclave ? "ios_secure_enclave" : "ios_keychain"])
        } else {
          guard let payload = args["payload"] as? String, !payload.isEmpty, payload.utf8.count <= 8192 else {
            throw DeviceKeyError.invalid
          }
          let key = try self.openDeviceKey(tag: tag, create: false)
          guard let signature = SecKeyCreateSignature(key, .ecdsaSignatureMessageX962SHA256,
              Data(payload.utf8) as CFData, nil) as Data? else { throw DeviceKeyError.invalid }
          result(signature.base64EncodedString())
        }
      } catch {
        result(FlutterError(code: "DEVICE_KEY_UNAVAILABLE", message: "The enrolled device key is unavailable.", details: nil))
      }
    }
  }

  private enum DeviceKeyError: Error { case invalid }

  private func openDeviceKey(tag: Data, create: Bool) throws -> SecKey {
    let query: [String: Any] = [
      kSecClass as String: kSecClassKey,
      kSecAttrApplicationTag as String: tag,
      kSecAttrKeyType as String: kSecAttrKeyTypeECSECPrimeRandom,
      kSecReturnRef as String: true,
      kSecMatchLimit as String: kSecMatchLimitOne,
    ]
    var value: CFTypeRef?
    let status = SecItemCopyMatching(query as CFDictionary, &value)
    if status == errSecSuccess, let value = value { return value as! SecKey }
    // Only a genuinely missing key on first enrollment can be created.
    guard status == errSecItemNotFound, create else { throw DeviceKeyError.invalid }
    let base: [String: Any] = [
      kSecAttrKeyType as String: kSecAttrKeyTypeECSECPrimeRandom,
      kSecAttrKeySizeInBits as String: 256,
    ]
    if let control = SecAccessControlCreateWithFlags(nil, kSecAttrAccessibleWhenUnlockedThisDeviceOnly,
        .privateKeyUsage, nil) {
      var hardware = base
      hardware[kSecAttrTokenID as String] = kSecAttrTokenIDSecureEnclave
      hardware[kSecPrivateKeyAttrs as String] = [
        kSecAttrIsPermanent as String: true,
        kSecAttrApplicationTag as String: tag,
        kSecAttrAccessControl as String: control,
      ]
      if let key = SecKeyCreateRandomKey(hardware as CFDictionary, nil) { return key }
    }
    // Simulator / unavailable enclave fallback: device-only Keychain storage.
    // Not represented as hardware-backed; no fallback during refresh.
    var software = base
    software[kSecPrivateKeyAttrs as String] = [
      kSecAttrIsPermanent as String: true,
      kSecAttrApplicationTag as String: tag,
      kSecAttrAccessible as String: kSecAttrAccessibleWhenUnlockedThisDeviceOnly,
    ]
    guard let key = SecKeyCreateRandomKey(software as CFDictionary, nil) else { throw DeviceKeyError.invalid }
    return key
  }
}
