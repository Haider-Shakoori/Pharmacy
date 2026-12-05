namespace BusinessOS.Pharmacy.StandaloneSetup;

public enum SetupStep
{
    InitialActivation, PharmacyProfile, LocalAdministrator, LocalDatabase, StarterCatalog, Ready
}

public enum PharmacyLanguage
{
    English, Dari, Pashto
}

public enum LicenseSetupStatus
{
    VerificationRequired, Operational, Expired, Suspended, Revoked, TamperDetected
}

public enum StarterCatalogResult
{
    Skipped, ImportedFromBundledCatalog
}

public enum SetupResumeAction
{
    EnterInitialLicenseKey, ApplyVerifiedStoredActivation, CheckStoredLicense, EditionNotEligible,
    ResolveInstallationMismatch, ContinueSetup, RepairLocalSetup, UseExistingLicenseGuard
}

/// <summary>
/// In-process facts from the existing trusted verifier after signature, device binding,
/// lease, validity and server-authorized policy publication have been checked. Not a
/// bearer token and not a deserialization contract. Never construct from wizard input.
/// </summary>
public sealed record DesktopLicenseEvidence(
    Guid InstallationId,
    string Edition,
    long EntitlementRevision,
    bool IsPublished,
    bool WindowsAllowed,
    bool WebAllowed,
    bool MobileAllowed,
    bool DesktopCloudSyncAllowed,
    LicenseSetupStatus Status);

/// <summary>Local immutable references, verified by reopening the installed database.</summary>
public sealed record LocalDatabaseEvidence(Guid DatabaseId, Guid LocalAdminId);

public sealed record LocalPharmacyProfile(string Name, string? Location, PharmacyLanguage Language);

/// <summary>
/// Data-only local checkpoint, not proof of license, database state, or authentication.
/// Its adapter must write only after the matching local operation has committed.
/// </summary>
public sealed record SetupCheckpoint(
    int Version,
    SetupStep Step,
    Guid? InstallationId = null,
    LocalPharmacyProfile? Profile = null,
    Guid? LocalAdminId = null,
    Guid? LocalDatabaseId = null,
    StarterCatalogResult? CatalogResult = null);

public static class StandaloneSetupFlow
{
    public const int CheckpointVersion = 1;
    public const string DesktopOnlyEdition = "desktop_only";

    public static SetupCheckpoint Start() => new(CheckpointVersion, SetupStep.InitialActivation);

    public static SetupCheckpoint AcceptVerifiedActivation(SetupCheckpoint state, DesktopLicenseEvidence evidence)
    {
        RequireStep(state, SetupStep.InitialActivation);
        ArgumentNullException.ThrowIfNull(evidence);
        if (!HasStandaloneAccess(evidence))
            throw new InvalidOperationException("A verified, published Desktop Only license is required.");

        return state with { InstallationId = evidence.InstallationId, Step = SetupStep.PharmacyProfile };
    }

    public static SetupCheckpoint ConfigurePharmacy(
        SetupCheckpoint state, string name, string? location, PharmacyLanguage language)
    {
        RequireStep(state, SetupStep.PharmacyProfile);
        if (!Enum.IsDefined(language))
            throw new ArgumentOutOfRangeException(nameof(language));

        var profile = new LocalPharmacyProfile(
            NormalizeRequiredName(name), NormalizeLocation(location), language);
        return state with { Profile = profile, Step = SetupStep.LocalAdministrator };
    }

    /// <summary>
    /// References staged local provisioning. Password capture/verification is owned
    /// by the local authentication adapter and must never enter this checkpoint.
    /// </summary>
    public static SetupCheckpoint SetLocalAdministrator(SetupCheckpoint state, Guid localAdminId)
    {
        RequireStep(state, SetupStep.LocalAdministrator);
        if (!IsNonEmpty(localAdminId))
            throw new ArgumentException("A local administrator reference is required.", nameof(localAdminId));

        return state with { LocalAdminId = localAdminId, Step = SetupStep.LocalDatabase };
    }

    /// <summary>
    /// The local storage adapter must verify committed SQLite schema and administrator
    /// before passing evidence. Do not report a ready database until both are present.
    /// </summary>
    public static SetupCheckpoint RecordInitializedDatabase(SetupCheckpoint state, LocalDatabaseEvidence evidence)
    {
        RequireStep(state, SetupStep.LocalDatabase);
        ArgumentNullException.ThrowIfNull(evidence);
        if (!IsNonEmpty(evidence.DatabaseId) || evidence.LocalAdminId != state.LocalAdminId)
            throw new InvalidOperationException("The initialized database must contain the staged local administrator.");

        return state with { LocalDatabaseId = evidence.DatabaseId, Step = SetupStep.StarterCatalog };
    }

    /// <summary>
    /// Imported means the caller completed a bundled, local import. Standalone setup
    /// must never fetch a cloud catalog or operational data to finish this step.
    /// </summary>
    public static SetupCheckpoint CompleteCatalogStep(
        SetupCheckpoint state, LocalDatabaseEvidence evidence, StarterCatalogResult result)
    {
        RequireStep(state, SetupStep.StarterCatalog);
        if (!MatchesDatabase(state, evidence))
            throw new InvalidOperationException("The local catalog decision must apply to the initialized database.");

        if (!Enum.IsDefined(result))
            throw new ArgumentOutOfRangeException(nameof(result));

        return state with { CatalogResult = result, Step = SetupStep.Ready };
    }

    /// <summary>
    /// Chooses setup navigation only. It never grants dashboard admission or replaces
    /// the normal signed lease, authentication, or read-only enforcement.
    /// </summary>
    public static SetupResumeAction Resume(
        SetupCheckpoint state,
        DesktopLicenseEvidence? verifiedLocalLicense,
        LocalDatabaseEvidence? verifiedLocalDatabase = null)
    {
        Validate(state);

        if (state.Step == SetupStep.InitialActivation)
        {
            if (verifiedLocalLicense is null)
                return SetupResumeAction.EnterInitialLicenseKey;
            return HasStandaloneAccess(verifiedLocalLicense)
                ? SetupResumeAction.ApplyVerifiedStoredActivation
                : SetupResumeAction.CheckStoredLicense;
        }

        if (verifiedLocalLicense is not null && verifiedLocalLicense.InstallationId != state.InstallationId)
            return SetupResumeAction.ResolveInstallationMismatch;

        if (state.Step is SetupStep.StarterCatalog or SetupStep.Ready
            && !MatchesDatabase(state, verifiedLocalDatabase))
            return SetupResumeAction.RepairLocalSetup;

        // Complete local installs re-enter the ordinary access/expiry flow; missing
        // or changed licensing never starts a destructive first-run setup again.
        if (state.Step == SetupStep.Ready)
            return SetupResumeAction.UseExistingLicenseGuard;

        if (verifiedLocalLicense is null || verifiedLocalLicense.Status != LicenseSetupStatus.Operational)
            return SetupResumeAction.CheckStoredLicense;

        return HasStandaloneAccess(verifiedLocalLicense)
            ? SetupResumeAction.ContinueSetup
            : SetupResumeAction.EditionNotEligible;
    }

    private static void RequireStep(SetupCheckpoint state, SetupStep expected)
    {
        Validate(state);
        if (state.Step != expected)
            throw new InvalidOperationException("The setup step is out of order.");
    }

    private static void Validate(SetupCheckpoint state)
    {
        ArgumentNullException.ThrowIfNull(state);
        if (state.Version != CheckpointVersion || !Enum.IsDefined(state.Step))
            throw new InvalidOperationException("The setup checkpoint version or step is unsupported.");

        var needsActivationAfter = state.Step >= SetupStep.PharmacyProfile;
        var needsProfileAfter = state.Step >= SetupStep.LocalAdministrator;
        var needsAdminAfter = state.Step >= SetupStep.LocalDatabase;
        var needsDatabaseAfter = state.Step >= SetupStep.StarterCatalog;
        var needsCatalogAfter = state.Step == SetupStep.Ready;

        if (state.InstallationId.HasValue != needsActivationAfter
            || state.LocalAdminId.HasValue != needsAdminAfter
            || state.LocalDatabaseId.HasValue != needsDatabaseAfter
            || (state.Profile is not null) != needsProfileAfter
            || state.CatalogResult.HasValue != needsCatalogAfter
            || state.InstallationId == Guid.Empty || state.LocalAdminId == Guid.Empty
            || state.LocalDatabaseId == Guid.Empty
            || (state.CatalogResult is { } result && !Enum.IsDefined(result)))
            throw new InvalidOperationException("The setup checkpoint does not match its completed steps.");

        if (state.Profile is { } profile
            && (!Enum.IsDefined(profile.Language)
                || !string.Equals(profile.Name, NormalizeRequiredName(profile.Name), StringComparison.Ordinal)
                || !string.Equals(profile.Location, NormalizeLocation(profile.Location), StringComparison.Ordinal)))
            throw new InvalidOperationException("The stored pharmacy setup details are invalid.");
    }

    private static bool HasStandaloneAccess(DesktopLicenseEvidence evidence) =>
        IsNonEmpty(evidence.InstallationId)
        && string.Equals(evidence.Edition, DesktopOnlyEdition, StringComparison.Ordinal)
        && evidence.EntitlementRevision > 0 && evidence.IsPublished && evidence.WindowsAllowed
        && !evidence.WebAllowed && !evidence.MobileAllowed && !evidence.DesktopCloudSyncAllowed
        && evidence.Status == LicenseSetupStatus.Operational;

    private static bool MatchesDatabase(SetupCheckpoint state, LocalDatabaseEvidence? evidence) =>
        evidence is not null
        && IsNonEmpty(evidence.DatabaseId)
        && IsNonEmpty(evidence.LocalAdminId)
        && evidence.DatabaseId == state.LocalDatabaseId
        && evidence.LocalAdminId == state.LocalAdminId;

    private static bool IsNonEmpty(Guid id) => id != Guid.Empty;

    private static string NormalizeRequiredName(string? name)
    {
        return NormalizeOptionalText(name, 160, nameof(name))
            ?? throw new ArgumentException("A pharmacy name is required.", nameof(name));
    }

    private static string? NormalizeLocation(string? location) =>
        NormalizeOptionalText(location, 100, nameof(location));

    private static string? NormalizeOptionalText(string? value, int maxLength, string parameter)
    {
        // Check controls before trimming so persisted details cannot contain layout
        // controls while normal RTL letters and spacing are accepted.
        if (value?.Any(char.IsControl) == true)
            throw new ArgumentException("The field must not contain control characters.", parameter);

        var normalized = value?.Trim();
        if (string.IsNullOrEmpty(normalized))
            return null;
        if (normalized.Length > maxLength)
            throw new ArgumentException("The field exceeds its maximum length.", parameter);

        return normalized;
    }
}
