<?php

namespace Tests\Unit;

use App\Http\Middleware\RequireLicensedChannel;
use App\Services\Licensing\AuthenticatedChannelEvidenceProvider;
use App\Services\Licensing\ChannelOperation;
use App\Services\Licensing\ChannelPolicyEvidence;
use App\Services\Licensing\ChannelPolicyGuard;
use App\Services\Subscriptions\EntitlementPolicy;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class RequireLicensedChannelTest extends TestCase
{
    private Container $original;

    private Repository $config;

    protected function setUp(): void
    {
        parent::setUp();

        $this->original = Container::getInstance();
        $sandbox = new Container;
        $this->config = new Repository(['license_channel_access' => ['enabled' => false]]);
        $sandbox->instance('config', $this->config);
        Container::setInstance($sandbox);
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->original);

        parent::tearDown();
    }

    public function test_disabled_is_an_exact_pass_through_before_auth_or_provider(): void
    {
        $request = Request::create('/fixture');
        $request->setUserResolver(static function (): never {
            self::fail('Disabled channel gate must not resolve a principal.');
        });
        $provider = $this->createMock(AuthenticatedChannelEvidenceProvider::class);
        $provider->expects(self::never())->method('forAuthenticated');
        $originalResponse = new Response('preexisting', 202, ['X-Test' => 'retained']);
        $next = static function (Request $passed) use ($request, $originalResponse): Response {
            self::assertSame($request, $passed);

            return $originalResponse;
        };

        self::assertSame($originalResponse, (new RequireLicensedChannel(new ChannelPolicyGuard, $provider))
            ->handle($request, $next, 'web-ui'));
    }

    public function test_enabled_requires_the_authorized_principal_before_resolving_evidence(): void
    {
        $this->enable();
        $request = Request::create('/fixture');
        $request->setUserResolver(static fn (?string $guard) => null);
        $provider = $this->createMock(AuthenticatedChannelEvidenceProvider::class);
        $provider->expects(self::never())->method('forAuthenticated');
        $middleware = new RequireLicensedChannel(new ChannelPolicyGuard, $provider);

        $this->expectException(AuthenticationException::class);

        $middleware->handle($request, static fn () => self::fail('An unauthenticated route cannot continue.'), 'web-ui', 'fixture');
    }

    public function test_verified_active_channel_continues_with_the_exact_framework_principal(): void
    {
        $this->enable();
        [$request, $user] = $this->authenticated();
        $provider = $this->createMock(AuthenticatedChannelEvidenceProvider::class);
        $provider->expects(self::once())->method('forAuthenticated')->with($request, $user, ChannelOperation::WebUi)
            ->willReturn(ChannelPolicyEvidence::verifiedActive($this->webPolicy()));
        $response = new Response('authorized');

        self::assertSame($response, (new RequireLicensedChannel(new ChannelPolicyGuard, $provider))
            ->handle($request, static fn () => $response, 'web-ui', 'fixture'));
    }

    public function test_confirmed_legacy_continues_preexisting_checks(): void
    {
        $this->enable();
        [$request, $user] = $this->authenticated();
        $provider = $this->createMock(AuthenticatedChannelEvidenceProvider::class);
        $provider->expects(self::once())->method('forAuthenticated')->with($request, $user, ChannelOperation::WindowsVerification)
            ->willReturn(ChannelPolicyEvidence::confirmedLegacy());
        $response = new Response('existing-route-checks', 409);

        self::assertSame($response, (new RequireLicensedChannel(new ChannelPolicyGuard, $provider))
            ->handle($request, static fn () => $response, 'windows-verification', 'fixture'));
    }

    public function test_no_provider_is_not_legacy_when_enabled(): void
    {
        $this->enable();
        [$request] = $this->authenticated();

        $this->expectException(AccessDeniedHttpException::class);

        (new RequireLicensedChannel(new ChannelPolicyGuard))->handle(
            $request, static fn () => self::fail('Unverified evidence must not continue.'), 'web-ui', 'fixture',
        );
    }

    public function test_provider_scope_does_not_authorize_a_disabled_channel(): void
    {
        $this->enable();
        [$request, $user] = $this->authenticated();
        $provider = $this->createMock(AuthenticatedChannelEvidenceProvider::class);
        $provider->expects(self::once())->method('forAuthenticated')->with($request, $user, ChannelOperation::IosOperationalApi)
            ->willReturn(ChannelPolicyEvidence::verifiedActive($this->webPolicy()));

        $this->expectException(AccessDeniedHttpException::class);

        (new RequireLicensedChannel(new ChannelPolicyGuard, $provider))->handle(
            $request, static fn () => self::fail('Disabled channel must not continue.'), 'ios-operational-api', 'fixture',
        );
    }

    private function enable(): void
    {
        $this->config->set('license_channel_access.enabled', true);
    }

    private function authenticated(): array
    {
        $request = Request::create('/fixture');
        $user = new GenericUser(['id' => 'fixture-principal']);
        $request->setUserResolver(static function (?string $guard) use ($user): GenericUser {
            self::assertSame('fixture', $guard);

            return $user;
        });

        return [$request, $user];
    }

    private function webPolicy(): EntitlementPolicy
    {
        return EntitlementPolicy::fromArray([
            'schema_version' => 1, 'entitlement_version' => 4, 'edition' => 'web_only',
            'web' => true, 'desktop' => false, 'mobile' => false, 'desktop_cloud_sync' => false,
            'max_active_users' => 5, 'max_branches' => 1, 'max_windows_devices' => 0,
            'max_lan_terminals' => 0, 'max_android_devices' => 0, 'max_ios_devices' => 0,
            'offline_verification_seconds' => 0, 'features' => [],
        ]);
    }
}
