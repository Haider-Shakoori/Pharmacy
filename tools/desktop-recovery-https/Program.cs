using System.Runtime.Versioning;
using System.Security.Cryptography;
using System.Text.Json;
using BusinessOS.Pharmacy.Licensing;
using Microsoft.Extensions.Options;

if (!OperatingSystem.IsWindows() || args.Length != 1)
{
    throw new InvalidOperationException("The native verifier requires a Windows runner and one synthetic vector.");
}

using var document = JsonDocument.Parse(File.ReadAllBytes(args[0]));
var vector = document.RootElement;
string Text(string name) => vector.GetProperty(name).GetString() ?? throw new InvalidOperationException("Missing vector value.");
var options = Options.Create(new LicenseApiOptions { SigningPublicKey = Text("public_key") });
var leases = new SignedLeaseVerifier(options);
var denials = new SignedRefreshDenialVerifier(options, leases);
var verifier = new SignedRefreshRecoveryVerifier(options, leases, denials);
var old = Text("old_lease");
var replacement = Text("replacement");
var proof = Text("proof");
var device = Text("device");
var first = DateTimeOffset.FromUnixTimeSeconds(vector.GetProperty("first_verified_at").GetInt64());
var reviewedAt = DateTimeOffset.FromUnixTimeSeconds(vector.GetProperty("verified_at").GetInt64());
var prior = leases.Verify(old);
var activation = new ActivationState(old, device, prior.IssuedAt, prior.IssuedAt, prior);
var retained = new PersistedRefreshDenialPolicy(denials).Observe(Text("denial"), activation, device, first);

var directory = Directory.CreateTempSubdirectory("darmaltoon-https-windows-");
try
{
    var store = new DetachedProtectedAggregateStore(directory.FullName, new WindowsFixtureCodec());
    var digest = store.Initialize(JsonSerializer.SerializeToUtf8Bytes(new State(old, retained, 1)));
    var original = store.Read() ?? throw new InvalidOperationException("Protected initial state missing.");
    var saved = JsonSerializer.Deserialize<State>(original.Plaintext);
    Require(saved is { Revision: 1, Denial: not null } && saved.Lease == old, "Could not read the matching DPAPI-protected state.");
    var restored = saved ?? throw new InvalidOperationException("Could not deserialize the protected state.");
    var verified = verifier.Verify(proof, replacement, activation with { LeaseToken = restored.Lease },
        restored.Denial ?? throw new InvalidOperationException("Protected denial missing."), device, reviewedAt);
    Require(verified.DenialRevision == 1 && verified.AuthorityRevision == 2, "Incorrect proof revisions.");
    Expect<CryptographicException>(() => verifier.Verify(proof, replacement, activation, retained, device, verified.ExpiresAt));
    Expect<CryptographicException>(() => verifier.Verify(proof + ".invalid", replacement, activation, retained, device, reviewedAt));
    Require(store.Read()?.EnvelopeSha256 == digest, "Failed validation changed the store.");
    var newBytes = JsonSerializer.SerializeToUtf8Bytes(new State(replacement, null, verified.AuthorityRevision));
    var committed = store.ReplaceExpected(digest, newBytes);
    Expect<ProtectedAggregateConflictException>(() => store.ReplaceExpected(digest, newBytes));
    var updated = store.Read() ?? throw new InvalidOperationException("The recovery record was not committed.");
    var result = JsonSerializer.Deserialize<State>(updated.Plaintext);
    Require(updated.EnvelopeSha256 == committed && result is { Revision: 2, Denial: null } &&
            result.Lease == replacement, "Wrong recovered state or a stale caller changed it.");
    Console.WriteLine("Windows accepted the actual HTTPS proof, rejected expiry and invalid bytes, and applied one native DPAPI transition.");
}
finally
{
    directory.Delete(recursive: true);
}

static void Require(bool pass, string message)
{
    if (!pass)
    {
        throw new InvalidOperationException(message);
    }
}

static void Expect<T>(Action action) where T : Exception
{
    try
    {
        action();
    }
    catch (T)
    {
        return;
    }

    throw new InvalidOperationException($"Expected {typeof(T).Name}.");
}

sealed record State(string Lease, PersistedRefreshDenial? Denial, long Revision);

[SupportedOSPlatform("windows")]
sealed class WindowsFixtureCodec : IProtectedAggregateCodec
{
    public byte[] Protect(ReadOnlySpan<byte> plaintext)
    {
        var copy = plaintext.ToArray();
        try
        {
            return ProtectedData.Protect(copy, null, DataProtectionScope.LocalMachine);
        }
        finally
        {
            CryptographicOperations.ZeroMemory(copy);
        }
    }

    public byte[] Unprotect(ReadOnlySpan<byte> envelope) =>
        ProtectedData.Unprotect(envelope.ToArray(), null, DataProtectionScope.LocalMachine);
}
