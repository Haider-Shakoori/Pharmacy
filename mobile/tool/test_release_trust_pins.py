import base64
import unittest
from release_trust_pins import validate


class ReleaseTrustPinsTests(unittest.TestCase):
    offline = base64.b64encode(bytes([1]) * 32).decode()
    release = base64.b64encode(bytes([2]) * 32).decode()

    def test_unsigned_rehearsal_without_pins_is_explicitly_disabled(self):
        self.assertEqual("disabled-missing-public-pins", validate("", "", self.offline, "2.0.5"))

    def test_independent_pins(self):
        self.assertEqual("independent-public-pins-configured",
                         validate(self.release, "2.0.4", self.offline, "2.0.5"))

    def test_invalid_or_incomplete_configuration_fails_closed(self):
        for key, floor, offline in [
            (self.release, "", self.offline),
            ("", "2.0.4", self.offline),
            (self.release, "2.0.4", ""),
            (self.offline, "2.0.4", self.offline),
            ("bad", "2.0.4", self.offline),
            (self.release, "2.00.4", self.offline),
            (self.release, "2.0.6", self.offline),
        ]:
            with self.subTest(key=key, floor=floor), self.assertRaises(ValueError):
                validate(key, floor, offline, "2.0.5")


if __name__ == "__main__":
    unittest.main()
