<?php

declare(strict_types=1);

namespace Zestly\DevLoginBundle\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Zestly\DevLoginBundle\DataCollector\DevLoginDataCollector;
use Zestly\DevLoginBundle\Identity\ConfiguredIdentityProvider;
use Zestly\DevLoginBundle\Identity\Identity;
use Zestly\DevLoginBundle\Identity\IdentityProviderInterface;
use Zestly\DevLoginBundle\Tests\Fixtures\HostAwareIdentityProvider;
use Zestly\DevLoginBundle\Tests\Fixtures\LimitedIdentityProvider;
use Zestly\DevLoginBundle\Tests\Fixtures\ThrowingIdentityProvider;

final class DevLoginDataCollectorTest extends TestCase
{
    private function collector(
        ?IdentityProviderInterface $provider = null,
        ?string $loggedInAs = null,
        string $tokenFirewall = 'main',
        bool $withRoutes = true,
        ?string $secret = null,
    ): DevLoginDataCollector {
        $routes = new RouteCollection();

        if ($withRoutes) {
            $routes->add('zestly_dev_login', new Route('/_dev/login/{identifier}'));
        }

        $tokenStorage = new TokenStorage();

        if (null !== $loggedInAs) {
            $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser($loggedInAs, null), $tokenFirewall));
        }

        return new DevLoginDataCollector(
            $provider ?? new ConfiguredIdentityProvider([
                ['identifier' => 'admin@example.com', 'label' => 'Admin', 'description' => 'Full access', 'roles' => ['ROLE_ADMIN']],
                ['identifier' => 'user@example.com'],
            ]),
            $tokenStorage,
            new UrlGenerator($routes, new RequestContext()),
            'main',
            $secret,
        );
    }

    private function collected(DevLoginDataCollector $collector, ?Request $request = null): DevLoginDataCollector
    {
        $collector->collect($request ?? Request::create('/orders?page=2'), new Response());
        $collector->lateCollect();

        return $collector;
    }

    public function testListsIdentitiesWithLinksBackToTheCurrentPage(): void
    {
        $collector = $this->collected($this->collector(loggedInAs: 'user@example.com'));

        self::assertSame('user@example.com', $collector->getCurrent());
        self::assertSame('user@example.com', $collector->getCurrentOnFirewall());
        self::assertSame([
            [
                'identifier' => 'admin@example.com',
                'name' => 'Admin',
                'description' => 'Full access',
                'roles' => ['ROLE_ADMIN'],
                'url' => '/_dev/login/admin@example.com?target=/orders?page%3D2',
            ],
            [
                'identifier' => 'user@example.com',
                'name' => 'user@example.com',
                'description' => null,
                'roles' => [],
                'url' => '/_dev/login/user@example.com?target=/orders?page%3D2',
            ],
        ], $collector->getIdentities());
        self::assertFalse($collector->isRoutesMissing());
        self::assertNull($collector->getError());
    }

    public function testAnonymousRequestHasNoCurrentUser(): void
    {
        self::assertNull($this->collected($this->collector())->getCurrent());
    }

    public function testSecretIsAddedToTheLinks(): void
    {
        $collector = $this->collected($this->collector(secret: 's3cret'));

        self::assertStringContainsString('token=s3cret', (string) $collector->getIdentities()[0]['url']);
    }

    /**
     * @return iterable<string, array{Request}>
     */
    public static function requestsWithoutTarget(): iterable
    {
        yield 'form post' => [Request::create('/orders', 'POST')];
        yield 'xhr' => [Request::create('/orders', server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'])];

        $login = Request::create('/_dev/login/admin@example.com');
        $login->attributes->set('_route', 'zestly_dev_login');
        yield 'login route' => [$login];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('requestsWithoutTarget')]
    public function testNoTargetWhenThePageCannotBeGoneBackTo(Request $request): void
    {
        $collector = $this->collected($this->collector(), $request);

        self::assertSame('/_dev/login/admin@example.com', $collector->getIdentities()[0]['url']);
    }

    public function testProviderErrorIsStoredNotThrown(): void
    {
        $collector = $this->collected($this->collector(new ThrowingIdentityProvider()));

        self::assertSame(['class' => \RuntimeException::class, 'message' => 'Database is down'], $collector->getError());
        self::assertSame([], $collector->getIdentities());
        self::assertNotNull($collector->getLoginUrlTemplate(), 'The free-text field must survive a broken provider');
    }

    public function testMissingRoutesLeaveIdentitiesWithoutLinks(): void
    {
        $collector = $this->collected($this->collector(withRoutes: false));

        self::assertTrue($collector->isRoutesMissing());
        self::assertCount(2, $collector->getIdentities());
        self::assertNull($collector->getIdentities()[0]['url']);
        self::assertNull($collector->getLoginUrlTemplate());
    }

    public function testIdentifierTheRouteCannotCarryIsListedWithoutLink(): void
    {
        $provider = new ConfiguredIdentityProvider([['identifier' => 'a/b'], ['identifier' => 'ok']]);
        $collector = $this->collected($this->collector($provider));

        self::assertNull($collector->getIdentities()[0]['url']);
        self::assertNotNull($collector->getIdentities()[1]['url']);
        self::assertFalse($collector->isRoutesMissing());
    }

    public function testProviderGetsTheRequest(): void
    {
        $collector = $this->collected(
            $this->collector(new HostAwareIdentityProvider()),
            Request::create('http://tenant-a.localhost/'),
        );

        self::assertSame('Admin on tenant-a.localhost', $collector->getIdentities()[0]['name']);
    }

    public function testUserOnAnotherFirewallIsNotTreatedAsCurrent(): void
    {
        $collector = $this->collected($this->collector(loggedInAs: 'admin@example.com', tokenFirewall: 'admin'));

        self::assertSame('admin@example.com', $collector->getCurrent());
        self::assertTrue($collector->isOtherFirewall());
        self::assertSame('admin', $collector->getTokenFirewall());
        self::assertNull($collector->getCurrentOnFirewall());
    }

    public function testToolbarIsLimited(): void
    {
        $many = array_map(static fn (int $i): array => ['identifier' => 'user'.$i], range(1, 25));
        $collector = $this->collected($this->collector(new ConfiguredIdentityProvider($many)));

        self::assertCount(25, $collector->getIdentities());
        self::assertCount(DevLoginDataCollector::TOOLBAR_LIMIT, $collector->getToolbarIdentities());
        self::assertSame(15, $collector->getHiddenCount());
        self::assertSame(0, $collector->getUncollectedCount());
    }

    public function testCollectionIsCappedButTotalIsKept(): void
    {
        $many = array_map(static fn (int $i): array => ['identifier' => 'user'.$i], range(1, 5000));
        $collector = $this->collected($this->collector(new ConfiguredIdentityProvider($many)));

        self::assertCount(DevLoginDataCollector::COLLECT_LIMIT, $collector->getIdentities());
        self::assertSame('user1', $collector->getIdentities()[0]['identifier']);
        self::assertSame(5000, $collector->getTotal());
        self::assertSame(4990, $collector->getHiddenCount());
        self::assertSame(4950, $collector->getUncollectedCount());
        self::assertLessThan(20_000, \strlen(serialize($collector)), 'Profile size must not grow with the provider');
    }

    public function testLimitedProviderIsAskedOnlyForTheSliceAndTheCount(): void
    {
        $provider = new LimitedIdentityProvider();
        $request = Request::create('http://tenant-a.localhost/');
        $collector = $this->collected($this->collector($provider), $request);

        self::assertNull($collector->getError(), 'getIdentities() must not be called');
        self::assertSame(DevLoginDataCollector::COLLECT_LIMIT, $provider->requestedLimit);
        self::assertSame($request, $provider->request);
        self::assertCount(DevLoginDataCollector::COLLECT_LIMIT, $collector->getIdentities());
        self::assertNotNull($collector->getIdentities()[0]['url']);
        self::assertSame(LimitedIdentityProvider::TOTAL, $collector->getTotal());
        self::assertSame(LimitedIdentityProvider::TOTAL - DevLoginDataCollector::TOOLBAR_LIMIT, $collector->getHiddenCount());
    }

    public function testLoginUrlTemplateCarriesTargetAndSecret(): void
    {
        $collector = $this->collected($this->collector(secret: 's3cret'));

        self::assertSame(
            '/_dev/login/'.DevLoginDataCollector::PLACEHOLDER.'?target=/orders?page%3D2&token=s3cret',
            $collector->getLoginUrlTemplate(),
        );
    }

    /**
     * @return IdentityProviderInterface&object{seen: list<?Request>}
     */
    private function spyProvider(): IdentityProviderInterface
    {
        return new class implements IdentityProviderInterface {
            /** @var list<?Request> */
            public array $seen = [];

            public function getIdentities(?Request $request = null): array
            {
                $this->seen[] = $request;

                return [new Identity('admin@example.com')];
            }
        };
    }

    public function testRequestIsNotSerialized(): void
    {
        $collector = $this->collected($this->collector($this->spyProvider()));

        self::assertStringNotContainsString(Request::class, serialize($collector));
    }

    public function testProfileCloneDropsTheRequestAfterLateCollect(): void
    {
        // What the profiler does: collect() on the original, lateCollect() on a clone kept in
        // the profile. reset() only ever reaches the original.
        $provider = $this->spyProvider();
        $collector = $this->collector($provider);
        $request = Request::create('/orders');
        $collector->collect($request, new Response());

        $clone = clone $collector;
        $clone->lateCollect();
        $clone->lateCollect();

        self::assertSame([$request, null], $provider->seen, 'The clone must drop the request after lateCollect()');
    }

    public function testRequestIsDroppedEvenWhenTheProviderThrows(): void
    {
        $collector = $this->collector(new ThrowingIdentityProvider());
        $collector->collect(Request::create('/orders'), new Response());
        $collector->lateCollect();

        self::assertNull((new \ReflectionProperty($collector, 'request'))->getValue($collector));
    }

    public function testResetDropsTheRequestAndTheData(): void
    {
        $provider = $this->spyProvider();
        $collector = $this->collector($provider, loggedInAs: 'admin@example.com');
        $collector->collect(Request::create('/orders'), new Response());

        $collector->reset();
        $collector->lateCollect();

        self::assertSame([null], $provider->seen, 'reset() must drop the kept request');
        self::assertNull($collector->getCurrent());
    }
}
