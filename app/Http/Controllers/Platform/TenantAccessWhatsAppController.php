<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Support\PharmacyInvitationText;
use App\Support\WhatsAppNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class TenantAccessWhatsAppController extends Controller
{
    public function __invoke(Tenant $tenant): RedirectResponse
    {
        $tenant->loadMissing('business');
        if ($tenant->provisioning_status !== 'application_ready' || ! $tenant->business) {
            return back()->withErrors(['whatsapp' => 'The pharmacy is not ready.']);
        }
        if (! config('relaywa-integration.invitation_enabled', false)) {
            return back()->withErrors(['whatsapp' => 'WhatsApp invitations are not enabled.']);
        }
        $business = $tenant->business;
        $email = $business->owner_email;
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return back()->withErrors(['whatsapp' => 'Owner email is invalid.']);
        }
        try {
            $recipient = WhatsAppNumber::normalize((string) $business->phone_whatsapp);
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['whatsapp' => $exception->getMessage()]);
        }
        $base = rtrim((string) config('relaywa-integration.url'), '/');
        $session = (string) config('relaywa-integration.session_id');
        $apiToken = (string) config('relaywa-integration.api_token');
        if (! str_starts_with($base, 'https://') || ! $session || ! $apiToken) {
            return back()->withErrors(['whatsapp' => 'RelayWA is not configured securely.']);
        }

        $attemptId = (string) Str::uuid();
        $lock = Cache::lock('pharmacy-whatsapp-invite-lock:'.$tenant->id, 90);
        if (! $lock->get()) {
            return back()->withErrors(['whatsapp' => 'An invitation is already being processed.']);
        }
        try {
            $attempts = DB::connection('central')->table('pharmacy_access_whatsapp_attempts');
            $recent = (clone $attempts)->where('tenant_id', $tenant->id)->whereIn('status', ['pending', 'submitted'])
                ->where('created_at', '>=', now()->subMinutes(5))->exists();
            if ($recent) {
                return back()->withErrors(['whatsapp' => 'An invitation was recently submitted. Wait five minutes before retrying.']);
            }
            $locale = in_array($business->default_locale, ['en', 'fa', 'ps'], true) ? $business->default_locale : 'en';
            $attempts->insert([
                'id' => $attemptId, 'tenant_id' => $tenant->id, 'recipient' => $recipient,
                'locale' => $locale, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $token = Str::random(48);
            $expires = now()->addMinutes(30);
            Cache::put('pharmacy-access:'.$token, $email, $expires);
            $login = 'https://'.$business->slug.'.'.config('pharmacy.tenant_domain').'/login';
            $setup = URL::temporarySignedRoute('pharmacy.access.setup', $expires, [
                'pharmacy' => $business->slug, 'email' => $email, 'token' => $token,
            ]);
            $message = PharmacyInvitationText::render($locale, $business->pharmacy_name, $login, $setup, $email);
            $response = Http::withToken($apiToken)->acceptJson()->timeout(20)->post(
                $base.'/api/v1/sessions/'.rawurlencode($session).'/messages/text',
                ['to' => '+'.$recipient, 'text' => $message, 'clientMessageId' => $attemptId]
            );
            if (! $response->successful()) {
                throw new RuntimeException('RelayWA returned HTTP '.$response->status());
            }
            (clone $attempts)->where('id', $attemptId)->update(['status' => 'submitted', 'submitted_at' => now(), 'updated_at' => now()]);

            return back()->with('success', 'WhatsApp invitation submitted to +'.$recipient.'. This is not delivery confirmation.');
        } catch (Throwable $exception) {
            DB::connection('central')->table('pharmacy_access_whatsapp_attempts')->where('id', $attemptId)
                ->update(['status' => 'failed', 'error' => 'RelayWA submission failed', 'updated_at' => now()]);
            report(new RuntimeException('RelayWA invitation submission failed.'));

            return back()->withErrors(['whatsapp' => 'WhatsApp submission failed. Review the attempt log before retrying.']);
        } finally {
            $lock->release();
        }
    }
}
