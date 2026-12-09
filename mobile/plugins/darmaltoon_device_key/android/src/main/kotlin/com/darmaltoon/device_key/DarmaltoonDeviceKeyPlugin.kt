package com.darmaltoon.device_key

import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyInfo
import android.security.keystore.KeyProperties
import android.util.Base64
import io.flutter.embedding.engine.plugins.FlutterPlugin
import io.flutter.plugin.common.MethodChannel
import java.security.KeyFactory
import java.security.KeyPairGenerator
import java.security.KeyStore
import java.security.Signature
import java.security.spec.ECGenParameterSpec
import java.util.UUID

class DarmaltoonDeviceKeyPlugin : FlutterPlugin {
    private var channel: MethodChannel? = null
    override fun onDetachedFromEngine(binding: FlutterPlugin.FlutterPluginBinding) {
        channel?.setMethodCallHandler(null)
        channel = null
    }
    override fun onAttachedToEngine(binding: FlutterPlugin.FlutterPluginBinding) {
        channel = MethodChannel(binding.binaryMessenger, "darmaltoon/device-key-v2")
        channel!!
            .setMethodCallHandler { call, result ->
                if (call.method != "open" && call.method != "sign") {
                    result.notImplemented()
                    return@setMethodCallHandler
                }
                try {
                    val device = call.argument<String>("device") ?: error("Missing installation")
                    require(UUID.fromString(device).toString() == device)
                    val alias = "Darmaltoon.Licensing.V2." + device
                    val store = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }
                    if (call.method == "open") {
                        if (!store.containsAlias(alias)) {
                            require(call.argument<Boolean>("create") == true)
                            val generator = KeyPairGenerator.getInstance(KeyProperties.KEY_ALGORITHM_EC, "AndroidKeyStore")
                            generator.initialize(KeyGenParameterSpec.Builder(alias, KeyProperties.PURPOSE_SIGN)
                                .setAlgorithmParameterSpec(ECGenParameterSpec("secp256r1"))
                                .setDigests(KeyProperties.DIGEST_SHA256)
                                .setUserAuthenticationRequired(false)
                                .build())
                            generator.generateKeyPair()
                        }
                        val privateKey = store.getKey(alias, null) as? java.security.PrivateKey ?: error("Missing key")
                        val info = KeyFactory.getInstance(privateKey.algorithm, "AndroidKeyStore")
                            .getKeySpec(privateKey, KeyInfo::class.java)
                        val publicKey = store.getCertificate(alias)?.publicKey ?: error("Missing public key")
                        result.success(mapOf("spki" to Base64.encodeToString(publicKey.encoded, Base64.NO_WRAP),
                            "provider" to if (info.isInsideSecureHardware) "android_hardware" else "android_keystore"))
                    } else {
                        val payload = call.argument<String>("payload") ?: error("Missing proof")
                        require(payload.length in 1..8192)
                        val key = store.getKey(alias, null) as? java.security.PrivateKey ?: error("Missing enrolled key")
                        val signer = Signature.getInstance("SHA256withECDSA")
                        signer.initSign(key)
                        signer.update(payload.toByteArray(Charsets.UTF_8))
                        result.success(Base64.encodeToString(signer.sign(), Base64.NO_WRAP))
                    }
                } catch (_: Exception) {
                    // Never replace an inaccessible enrolled key or disclose key material.
                    result.error("DEVICE_KEY_UNAVAILABLE", "The enrolled device key is unavailable.", null)
                }
            }
    }
}
