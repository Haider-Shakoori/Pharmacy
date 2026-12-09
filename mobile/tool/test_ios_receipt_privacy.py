import pathlib
import plistlib
import unittest


class IosReceiptPrivacyTest(unittest.TestCase):
    def test_bluetooth_and_network_privacy_declarations(self):
        plist = pathlib.Path(__file__).resolve().parents[1] / "ios" / "Runner" / "Info.plist"
        with plist.open("rb") as stream:
            values = plistlib.load(stream)
        for key in ("NSBluetoothAlwaysUsageDescription", "NSLocalNetworkUsageDescription"):
            self.assertIsInstance(values.get(key), str)
            self.assertTrue(values[key].strip(), key)


if __name__ == "__main__":
    unittest.main()
