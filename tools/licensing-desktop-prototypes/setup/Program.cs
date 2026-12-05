using System.Text.Json;
using BusinessOS.Pharmacy.StandaloneSetup;

var installation = Guid.Parse("a0000000-0000-4000-8000-000000000001");
var admin = Guid.Parse("a0000000-0000-4000-8000-000000000002");
var database = Guid.Parse("a0000000-0000-4000-8000-000000000003");
var other = Guid.Parse("a0000000-0000-4000-8000-000000000004");
var evidence = new DesktopLicenseEvidence(
    installation, "desktop_only", 1, true, true, false, false, false, LicenseSetupStatus.Operational);
var artifacts = new LocalDatabaseEvidence(database, admin);
var tests = 0;
var assertions = 0;

Run("initial setup uses a stored verified activation when available", () =>
{
    var first = StandaloneSetupFlow.Start();
    Equal(SetupResumeAction.EnterInitialLicenseKey, StandaloneSetupFlow.Resume(first, null));
    Equal(SetupResumeAction.ApplyVerifiedStoredActivation, StandaloneSetupFlow.Resume(first, evidence));
    Equal(SetupResumeAction.CheckStoredLicense, StandaloneSetupFlow.Resume(first, evidence with { IsPublished = false }));
    Equal(SetupStep.PharmacyProfile, StandaloneSetupFlow.AcceptVerifiedActivation(first, evidence).Step);
});

Run("all supported languages complete locally with catalog skipped", () =>
{
    foreach (var language in Enum.GetValues<PharmacyLanguage>())
    {
        var first = Activation();
        var profile = StandaloneSetupFlow.ConfigurePharmacy(first, "  درملتون  ", "  کابل  ", language);
        Equal("درملتون", profile.Profile?.Name);
        Equal("کابل", profile.Profile?.Location);
        Equal(language, profile.Profile!.Language);
        var db = StandaloneSetupFlow.SetLocalAdministrator(profile, admin);
        var catalog = StandaloneSetupFlow.RecordInitializedDatabase(db, artifacts);
        var ready = StandaloneSetupFlow.CompleteCatalogStep(catalog, artifacts, StarterCatalogResult.Skipped);
        Equal(SetupStep.Ready, ready.Step);
        Equal(StarterCatalogResult.Skipped, ready.CatalogResult);
    }
});

Run("bundled catalog is optional and tied to the same database", () =>
{
    var catalog = Catalog();
    var ready = StandaloneSetupFlow.CompleteCatalogStep(catalog, artifacts, StarterCatalogResult.ImportedFromBundledCatalog);
    Equal(StarterCatalogResult.ImportedFromBundledCatalog, ready.CatalogResult);
    Throws<InvalidOperationException>(() =>
        StandaloneSetupFlow.CompleteCatalogStep(catalog, new LocalDatabaseEvidence(other, admin), StarterCatalogResult.Skipped));
    Throws<ArgumentOutOfRangeException>(() =>
        StandaloneSetupFlow.CompleteCatalogStep(catalog, artifacts, (StarterCatalogResult)99));
});

Run("only an operational published standalone contract can begin setup", () =>
{
    foreach (var candidate in new[]
    {
        evidence with { IsPublished = false }, evidence with { EntitlementRevision = 0 },
        evidence with { InstallationId = Guid.Empty }, evidence with { Edition = "all_in_one" },
        evidence with { Edition = "DESKTOP_ONLY" }, evidence with { WindowsAllowed = false },
        evidence with { WebAllowed = true }, evidence with { MobileAllowed = true },
        evidence with { DesktopCloudSyncAllowed = true }, evidence with { Status = LicenseSetupStatus.Revoked },
        evidence with { Status = LicenseSetupStatus.Expired }, evidence with { Status = LicenseSetupStatus.TamperDetected },
        evidence with { Status = LicenseSetupStatus.Suspended }, evidence with { Status = LicenseSetupStatus.VerificationRequired },
    })
        Throws<InvalidOperationException>(() => StandaloneSetupFlow.AcceptVerifiedActivation(StandaloneSetupFlow.Start(), candidate));
});

Run("cannot skip setup stages or repeat activation on an initialized state", () =>
{
    var first = StandaloneSetupFlow.Start();
    Throws<InvalidOperationException>(() => StandaloneSetupFlow.ConfigurePharmacy(first, "Pharmacy", null, PharmacyLanguage.English));
    Throws<InvalidOperationException>(() => StandaloneSetupFlow.SetLocalAdministrator(Activation(), admin));
    Throws<InvalidOperationException>(() => StandaloneSetupFlow.RecordInitializedDatabase(Profile(), artifacts));
    Throws<InvalidOperationException>(() => StandaloneSetupFlow.CompleteCatalogStep(Administrator(), artifacts, StarterCatalogResult.Skipped));
    Throws<InvalidOperationException>(() => StandaloneSetupFlow.AcceptVerifiedActivation(Ready(), evidence));
});

Run("local profile inputs are bounded and normalized", () =>
{
    var activation = Activation();
    var good = StandaloneSetupFlow.ConfigurePharmacy(
        activation, new string('a', 160), new string('b', 100), PharmacyLanguage.English);
    Equal(160, good.Profile!.Name.Length);
    Equal(100, good.Profile.Location!.Length);
    Equal(null, StandaloneSetupFlow.ConfigurePharmacy(activation, "Valid name", "  ", PharmacyLanguage.Pashto).Profile!.Location);
    Throws<ArgumentException>(() => StandaloneSetupFlow.ConfigurePharmacy(activation, " ", "city", PharmacyLanguage.English));
    Throws<ArgumentException>(() => StandaloneSetupFlow.ConfigurePharmacy(activation, new string('a', 161), null, PharmacyLanguage.English));
    Throws<ArgumentException>(() => StandaloneSetupFlow.ConfigurePharmacy(activation, "name", new string('b', 101), PharmacyLanguage.English));
    Throws<ArgumentException>(() => StandaloneSetupFlow.ConfigurePharmacy(activation, "name\ncontrol", null, PharmacyLanguage.English));
    Throws<ArgumentOutOfRangeException>(() => StandaloneSetupFlow.ConfigurePharmacy(activation, "name", null, (PharmacyLanguage)99));
});

Run("SQLite readiness requires the matching staged local administrator", () =>
{
    Throws<ArgumentException>(() => StandaloneSetupFlow.SetLocalAdministrator(Profile(), Guid.Empty));
    Throws<InvalidOperationException>(() =>
        StandaloneSetupFlow.RecordInitializedDatabase(Administrator(), new LocalDatabaseEvidence(database, other)));
    Throws<InvalidOperationException>(() =>
        StandaloneSetupFlow.RecordInitializedDatabase(Administrator(), new LocalDatabaseEvidence(Guid.Empty, admin)));
    Equal(database, Catalog().LocalDatabaseId);
});

Run("restart preserves an interrupted wizard without requesting a fresh key", () =>
{
    Equal(SetupResumeAction.CheckStoredLicense, StandaloneSetupFlow.Resume(Profile(), null));
    Equal(SetupResumeAction.ContinueSetup, StandaloneSetupFlow.Resume(Profile(), evidence));
    Equal(SetupResumeAction.ContinueSetup, StandaloneSetupFlow.Resume(Profile(), evidence with { EntitlementRevision = 2 }));
    Equal(SetupResumeAction.CheckStoredLicense, StandaloneSetupFlow.Resume(Profile(), evidence with { Status = LicenseSetupStatus.Suspended }));
    Equal(SetupResumeAction.EditionNotEligible, StandaloneSetupFlow.Resume(Profile(), evidence with { Edition = "web_only" }));
    Equal(SetupResumeAction.ResolveInstallationMismatch, StandaloneSetupFlow.Resume(Profile(), evidence with { InstallationId = other }));
});

Run("completed local install resumes through the existing access guard", () =>
{
    var ready = Ready();
    Equal(SetupResumeAction.UseExistingLicenseGuard, StandaloneSetupFlow.Resume(ready, evidence, artifacts));
    Equal(SetupResumeAction.UseExistingLicenseGuard, StandaloneSetupFlow.Resume(ready, null, artifacts));
    Equal(SetupResumeAction.UseExistingLicenseGuard,
        StandaloneSetupFlow.Resume(ready, evidence with { Status = LicenseSetupStatus.Expired }, artifacts));
    Equal(SetupResumeAction.ResolveInstallationMismatch,
        StandaloneSetupFlow.Resume(ready, evidence with { InstallationId = other }, artifacts));
    Equal(SetupResumeAction.RepairLocalSetup, StandaloneSetupFlow.Resume(ready, evidence));
    Equal(SetupResumeAction.RepairLocalSetup,
        StandaloneSetupFlow.Resume(ready, evidence, new LocalDatabaseEvidence(database, other)));
});

Run("invalid checkpoint state fails closed", () =>
{
    Throws<InvalidOperationException>(() => StandaloneSetupFlow.Resume(Ready() with { Version = 99 }, evidence, artifacts));
    Throws<InvalidOperationException>(() => StandaloneSetupFlow.Resume(Ready() with { CatalogResult = null }, evidence, artifacts));
    Throws<InvalidOperationException>(() => StandaloneSetupFlow.Resume(Ready() with { LocalAdminId = Guid.Empty }, evidence, artifacts));
    Throws<InvalidOperationException>(() => StandaloneSetupFlow.Resume(Ready() with { Profile = null }, evidence, artifacts));
    Throws<InvalidOperationException>(() =>
        StandaloneSetupFlow.Resume(Activation() with { LocalDatabaseId = database }, evidence, artifacts));
});

Run("checkpoint round-trips only local reference and profile fields", () =>
{
    var ready = Ready();
    var snapshot = JsonSerializer.Serialize(ready);
    using var parsed = JsonDocument.Parse(snapshot);
    var expectedFields = new[] { "Version", "Step", "InstallationId", "Profile", "LocalAdminId", "LocalDatabaseId", "CatalogResult" };
    Equal(true, parsed.RootElement.EnumerateObject().Select(x => x.Name).Order().SequenceEqual(expectedFields.Order()));
    var reopened = JsonSerializer.Deserialize<SetupCheckpoint>(snapshot);
    Equal(ready, reopened);
    Equal(SetupResumeAction.UseExistingLicenseGuard, StandaloneSetupFlow.Resume(reopened!, evidence, artifacts));
});

Console.WriteLine($"Passed {tests} setup-contract cases and {assertions} assertions.");

SetupCheckpoint Activation() => StandaloneSetupFlow.AcceptVerifiedActivation(StandaloneSetupFlow.Start(), evidence);
SetupCheckpoint Profile() => StandaloneSetupFlow.ConfigurePharmacy(Activation(), "Test Pharmacy", null, PharmacyLanguage.English);
SetupCheckpoint Administrator() => StandaloneSetupFlow.SetLocalAdministrator(Profile(), admin);
SetupCheckpoint Catalog() => StandaloneSetupFlow.RecordInitializedDatabase(Administrator(), artifacts);
SetupCheckpoint Ready() => StandaloneSetupFlow.CompleteCatalogStep(Catalog(), artifacts, StarterCatalogResult.Skipped);

void Equal<T>(T expected, T actual)
{
    ++assertions;
    if (!EqualityComparer<T>.Default.Equals(expected, actual))
        throw new Exception($"Expected {expected}, received {actual}.");
}

void Throws<T>(Action action) where T : Exception
{
    ++assertions;
    try { action(); }
    catch (T) { return; }
    throw new Exception($"Expected {typeof(T).Name}.");
}

void Run(string name, Action action)
{
    action();
    ++tests;
    Console.WriteLine($"PASS {name}");
}
