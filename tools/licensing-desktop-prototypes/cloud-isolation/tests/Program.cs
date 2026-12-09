using Darmaltoon.Licensing.Contracts;

var policy = new DesktopCloudIsolationPolicy();
var checks = 0;
var standalone = DesktopCloudEntitlement.Verified(DesktopEdition.DesktopOnlyStandalone, true, 2, false);
var standaloneWithoutLan = DesktopCloudEntitlement.Verified(DesktopEdition.DesktopOnlyStandalone, true, 0, false);
var connected = DesktopCloudEntitlement.Verified(DesktopEdition.AllInOne, true, 2, true, cloudBackupAllowed: true);
var web = DesktopCloudEntitlement.Verified(DesktopEdition.WebOnly, false, 0, false);
var unverified = DesktopCloudEntitlement.VerificationRequired();

void Check(string name, DesktopCloudDecision expect, DesktopCloudDecision actual)
{
    ++checks;
    if (expect != actual)
    {
        throw new InvalidOperationException($"{name}: expected {expect}, got {actual}.");
    }
}

var cloudOperations = new[]
{
    DesktopOperation.CloudSync, DesktopOperation.CreateCloudOutbox, DesktopOperation.CustomerOperationalEgress,
    DesktopOperation.CloudAccount, DesktopOperation.CloudBackup, DesktopOperation.CloudNotifications
};
foreach (var operation in cloudOperations)
{
    foreach (var payload in Enum.GetValues<DesktopPayloadKind>())
    {
        Check($"standalone blocks {operation}/{payload}", DesktopCloudDecision.Deny,
            policy.Decide(standalone, operation, payload, true, true));
    }
}

foreach (var operation in new[] { DesktopOperation.ActivateLicense, DesktopOperation.VerifyLicense, DesktopOperation.RenewLicense })
{
    Check($"standalone permits licensing {operation}", DesktopCloudDecision.Allow,
        policy.Decide(standalone, operation, DesktopPayloadKind.LicensingMetadataOnly));
    Check($"standalone blocks operational payload on {operation}", DesktopCloudDecision.Deny,
        policy.Decide(standalone, operation, DesktopPayloadKind.PharmacyOperationalData));
}

Check("standalone local operations", DesktopCloudDecision.Allow,
    policy.Decide(standalone, DesktopOperation.LocalOperation, DesktopPayloadKind.PharmacyOperationalData));
Check("entitled LAN", DesktopCloudDecision.Allow,
    policy.Decide(standalone, DesktopOperation.LanOperation, DesktopPayloadKind.PharmacyOperationalData));
Check("zero LAN allowance", DesktopCloudDecision.Deny,
    policy.Decide(standaloneWithoutLan, DesktopOperation.LanOperation, DesktopPayloadKind.PharmacyOperationalData));
Check("verified opted-in update lane", DesktopCloudDecision.Allow,
    policy.Decide(standalone, DesktopOperation.OptionalApplicationUpdate, DesktopPayloadKind.VerifiedReleaseEnvelope, optionalUpdatesEnabled: true));
Check("no update check without opt-in", DesktopCloudDecision.Deny,
    policy.Decide(standalone, DesktopOperation.OptionalApplicationUpdate, DesktopPayloadKind.VerifiedReleaseEnvelope));
Check("no operational data in update lane", DesktopCloudDecision.Deny,
    policy.Decide(standalone, DesktopOperation.OptionalApplicationUpdate, DesktopPayloadKind.PharmacyOperationalData, optionalUpdatesEnabled: true));
Check("connected sync without consent", DesktopCloudDecision.Deny,
    policy.Decide(connected, DesktopOperation.CloudSync, DesktopPayloadKind.PharmacyOperationalData));
Check("connected sync with scoped consent", DesktopCloudDecision.Allow,
    policy.Decide(connected, DesktopOperation.CloudSync, DesktopPayloadKind.PharmacyOperationalData, authorizedCloudOperationalConsent: true));
Check("connected backup with separate grant and consent", DesktopCloudDecision.Allow,
    policy.Decide(connected, DesktopOperation.CloudBackup, DesktopPayloadKind.PharmacyOperationalData, authorizedCloudOperationalConsent: true));
Check("connected existing account access is not implied", DesktopCloudDecision.Deny,
    policy.Decide(connected, DesktopOperation.CloudAccount, DesktopPayloadKind.CloudServiceMetadata, authorizedCloudOperationalConsent: true));
Check("Web Only cannot activate Windows", DesktopCloudDecision.Deny,
    policy.Decide(web, DesktopOperation.ActivateLicense, DesktopPayloadKind.LicensingMetadataOnly));
Check("unverified new install can request central activation", DesktopCloudDecision.Allow,
    policy.Decide(unverified, DesktopOperation.ActivateLicense, DesktopPayloadKind.LicensingMetadataOnly));
Check("unverified install cannot renew an unknown subscription", DesktopCloudDecision.Deny,
    policy.Decide(unverified, DesktopOperation.RenewLicense, DesktopPayloadKind.LicensingMetadataOnly));
Check("unverified install cannot operate", DesktopCloudDecision.Deny,
    policy.Decide(unverified, DesktopOperation.LocalOperation, DesktopPayloadKind.PharmacyOperationalData));
Check("explicit legacy delegation is not an allow", DesktopCloudDecision.DelegateLegacy,
    policy.Decide(DesktopCloudEntitlement.ConfirmedLegacy(), DesktopOperation.CloudSync, DesktopPayloadKind.PharmacyOperationalData));

try
{
    _ = DesktopCloudEntitlement.Verified(DesktopEdition.DesktopOnlyStandalone, true, 0, true);
    throw new InvalidOperationException("Standalone must not be constructed with cloud sync.");
}
catch (ArgumentException)
{
    ++checks;
}

Console.WriteLine($"{checks} desktop isolation assertions passed.");
