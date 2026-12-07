namespace Darmaltoon.Licensing.Contracts;

public enum DesktopEdition
{
    DesktopOnlyStandalone,
    WebOnly,
    MobileOnly,
    AllInOne,
    Custom
}

public enum DesktopOperation
{
    ActivateLicense,
    VerifyLicense,
    RenewLicense,
    LocalOperation,
    LanOperation,
    OptionalApplicationUpdate,
    CloudSync,
    CreateCloudOutbox,
    CustomerOperationalEgress,
    CloudAccount,
    CloudBackup,
    CloudNotifications
}

public enum DesktopPayloadKind
{
    None,
    LicensingMetadataOnly,
    VerifiedReleaseEnvelope,
    PharmacyOperationalData,
    CloudServiceMetadata,
    Unknown
}

public enum DesktopCloudDecision
{
    Deny,
    Allow,
    DelegateLegacy
}

public enum DesktopPolicyState
{
    VerificationRequired,
    ConfirmedLegacy,
    Verified
}

/// <summary>
/// Constructed only by a trusted licensing adapter after authoritative
/// entitlement verification. This type is not a proof or connection grant.
/// </summary>
public sealed class DesktopCloudEntitlement
{
    private DesktopCloudEntitlement(DesktopPolicyState state, DesktopEdition? edition,
        bool desktopAllowed, int lanTerminalAllowance, bool cloudOperationalSync,
        bool cloudAccountAllowed, bool cloudBackupAllowed, bool cloudNotificationsAllowed)
    {
        State = state;
        Edition = edition;
        DesktopAllowed = desktopAllowed;
        LanTerminalAllowance = lanTerminalAllowance;
        CloudOperationalSync = cloudOperationalSync;
        CloudAccountAllowed = cloudAccountAllowed;
        CloudBackupAllowed = cloudBackupAllowed;
        CloudNotificationsAllowed = cloudNotificationsAllowed;
    }

    public DesktopPolicyState State { get; }
    public DesktopEdition? Edition { get; }
    public bool DesktopAllowed { get; }
    public int LanTerminalAllowance { get; }
    public bool CloudOperationalSync { get; }
    public bool CloudAccountAllowed { get; }
    public bool CloudBackupAllowed { get; }
    public bool CloudNotificationsAllowed { get; }

    public static DesktopCloudEntitlement VerificationRequired() =>
        new(DesktopPolicyState.VerificationRequired, null, false, 0, false, false, false, false);

    public static DesktopCloudEntitlement ConfirmedLegacy() =>
        new(DesktopPolicyState.ConfirmedLegacy, null, false, 0, false, false, false, false);

    public static DesktopCloudEntitlement Verified(DesktopEdition edition, bool desktopAllowed,
        int lanTerminalAllowance, bool cloudOperationalSync, bool cloudAccountAllowed = false,
        bool cloudBackupAllowed = false, bool cloudNotificationsAllowed = false)
    {
        var hasCloudService = cloudAccountAllowed || cloudBackupAllowed || cloudNotificationsAllowed;
        if (!System.Enum.IsDefined(edition) || lanTerminalAllowance < 0
            || (!desktopAllowed && (lanTerminalAllowance != 0 || cloudOperationalSync || hasCloudService))
            || (hasCloudService && !cloudOperationalSync))
        {
            throw new System.ArgumentException("Inconsistent desktop entitlement.");
        }

        switch (edition)
        {
            case DesktopEdition.DesktopOnlyStandalone when !desktopAllowed || cloudOperationalSync:
            case DesktopEdition.WebOnly or DesktopEdition.MobileOnly when desktopAllowed:
            case DesktopEdition.AllInOne when !desktopAllowed || !cloudOperationalSync:
                throw new System.ArgumentException("Desktop access conflicts with the edition.");
        }

        return new DesktopCloudEntitlement(DesktopPolicyState.Verified, edition, desktopAllowed,
            lanTerminalAllowance, cloudOperationalSync, cloudAccountAllowed, cloudBackupAllowed,
            cloudNotificationsAllowed);
    }
}

public sealed class DesktopCloudIsolationPolicy
{
    /// <summary>
    /// A trusted caller classifies the operation and validates its payload.
    /// Unknown payloads deny. Sync consent must be authoritative and explicit;
    /// it must never be inferred from an edition change or a preference alone.
    /// </summary>
    public DesktopCloudDecision Decide(DesktopCloudEntitlement entitlement, DesktopOperation operation,
        DesktopPayloadKind payload, bool optionalUpdatesEnabled = false,
        bool authorizedCloudOperationalConsent = false)
    {
        if (!System.Enum.IsDefined(operation) || !System.Enum.IsDefined(payload)
            || payload == DesktopPayloadKind.Unknown)
        {
            return DesktopCloudDecision.Deny;
        }

        if (entitlement.State == DesktopPolicyState.ConfirmedLegacy)
        {
            return DesktopCloudDecision.DelegateLegacy;
        }

        if (entitlement.State == DesktopPolicyState.VerificationRequired)
        {
            return Decision((operation is DesktopOperation.ActivateLicense or DesktopOperation.VerifyLicense)
                && payload == DesktopPayloadKind.LicensingMetadataOnly);
        }

        if (entitlement.State != DesktopPolicyState.Verified || !entitlement.DesktopAllowed)
        {
            return DesktopCloudDecision.Deny;
        }

        var localPayload = payload is DesktopPayloadKind.None or DesktopPayloadKind.PharmacyOperationalData;
        var cloudEnabled = entitlement.Edition != DesktopEdition.DesktopOnlyStandalone
            && entitlement.CloudOperationalSync && authorizedCloudOperationalConsent;

        return Decision(operation switch
        {
            DesktopOperation.ActivateLicense or DesktopOperation.VerifyLicense or DesktopOperation.RenewLicense
                => payload == DesktopPayloadKind.LicensingMetadataOnly,
            DesktopOperation.LocalOperation => localPayload,
            DesktopOperation.LanOperation => entitlement.LanTerminalAllowance > 0 && localPayload,
            DesktopOperation.OptionalApplicationUpdate
                => optionalUpdatesEnabled && payload == DesktopPayloadKind.VerifiedReleaseEnvelope,
            DesktopOperation.CloudSync
                => cloudEnabled && (payload is DesktopPayloadKind.PharmacyOperationalData or DesktopPayloadKind.CloudServiceMetadata),
            DesktopOperation.CreateCloudOutbox or DesktopOperation.CustomerOperationalEgress
                => cloudEnabled && payload == DesktopPayloadKind.PharmacyOperationalData,
            DesktopOperation.CloudAccount
                => cloudEnabled && entitlement.CloudAccountAllowed && payload == DesktopPayloadKind.CloudServiceMetadata,
            DesktopOperation.CloudBackup
                => cloudEnabled && entitlement.CloudBackupAllowed && payload == DesktopPayloadKind.PharmacyOperationalData,
            DesktopOperation.CloudNotifications
                => cloudEnabled && entitlement.CloudNotificationsAllowed && payload == DesktopPayloadKind.CloudServiceMetadata,
            _ => false
        });
    }

    private static DesktopCloudDecision Decision(bool allowed) =>
        allowed ? DesktopCloudDecision.Allow : DesktopCloudDecision.Deny;
}
