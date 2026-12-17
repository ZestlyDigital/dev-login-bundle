<?php

declare(strict_types=1);

namespace Zestly\DevLoginBundle\Tests\Functional;

use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Profiler\Profiler;
use Zestly\DevLoginBundle\DataCollector\DevLoginDataCollector;
use Zestly\DevLoginBundle\Identity\IdentityProviderInterface;
use Zestly\DevLoginBundle\Tests\Fixtures\HostAwareIdentityProvider;
use Zestly\DevLoginBundle\Tests\Fixtures\LimitedIdentityProvider;
use Zestly\DevLoginBundle\Tests\Fixtures\RestoresErrorHandlers;
use Zestly\DevLoginBundle\Tests\Fixtures\TestKernel;
use Zestly\DevLoginBundle\Tests\Fixtures\ThrowingIdentityProvider;

/**
 * The toolbar item and panel, through a real kernel with WebProfilerBundle loaded.
 */
final class ProfilerTest extends TestCase
{
    use RestoresErrorHandlers;

    private const IDENTITIES = [
        ['identifier' => 'admin@example.com', 'label' => 'Admin', 'description' => 'Full access', 'roles' => ['ROLE_ADMIN']],
        ['identifier' => 'requestor@example.com'],
    ];

    /**
     * @param class-string<IdentityProviderInterface>|null $identityProvider
     */
    private function kernel(string $env = 'dev', bool $debug = true, bool $withProfiler = true, ?string $identityProvider = null): TestKernel
    {
        $kernel = new TestKernel(
            $env,
            $debug,
            ['identities' => self::IDENTITIES],
            withProfiler: $withProfiler,
            identityProvider: $identityProvider,
        );
        $kernel->boot();

        return $kernel;
    }

    private function testContainer(TestKernel $kernel): ContainerInterface
    {
        /** @var ContainerInterface $container */
        $container = $kernel->getContainer()->get('test.service_container');

        return $container;
    }

    private function request(TestKernel $kernel, string $uri, string $user = 'admin@example.com'): Response
    {
        $request = Request::create($uri, 'GET', server: [
            'REMOTE_ADDR' => '127.0.0.1',
            'PHP_AUTH_USER' => $user,
            'PHP_AUTH_PW' => 'x',
        ]);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return $response;
    }

    /**
     * @return array{DevLoginDataCollector, string}
     */
    private function profiled(TestKernel $kernel, string $uri, string $user = 'admin@example.com'): array
    {
        $response = $this->request($kernel, $uri, $user);
        $token = (string) $response->headers->get('X-Debug-Token');
        self::assertNotSame('', $token, 'The request must be profiled');

        /** @var Profiler $profiler */
        $profiler = $this->testContainer($kernel)->get('profiler');
        $profile = $profiler->loadProfile($token);
        self::assertNotNull($profile);

        $collector = $profile->getCollector(DevLoginDataCollector::NAME);
        self::assertInstanceOf(DevLoginDataCollector::class, $collector);

        return [$collector, $token];
    }

    private function render(TestKernel $kernel, string $uri): string
    {
        $response = $this->request($kernel, $uri);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return (string) $response->getContent();
    }

    public function testCollectsCurrentUserAndIdentities(): void
    {
        $kernel = $this->kernel();

        self::assertTrue($this->testContainer($kernel)->has('zestly_dev_login.data_collector'));

        [$collector, $token] = $this->profiled($kernel, '/whoami?x=1');

        self::assertSame('admin@example.com', $collector->getCurrent());
        self::assertSame('main', $collector->getTokenFirewall());
        self::assertSame(
            '/_dev/login/requestor@example.com?target=/whoami?x%3D1',
            $collector->getIdentities()[1]['url'],
        );

        $toolbar = $this->render($kernel, '/_wdt/'.$token);
        self::assertStringContainsString('admin@example.com', $toolbar);
        self::assertStringContainsString('href="/_dev/login/requestor@example.com?target=/whoami?x%3D1"', $toolbar);

        $panel = $this->render($kernel, '/_profiler/'.$token.'?panel='.DevLoginDataCollector::NAME);
        self::assertStringContainsString('Full access', $panel);
        self::assertStringContainsString('ROLE_ADMIN', $panel);
        self::assertStringContainsString('Log in', $panel);
        self::assertStringContainsString('data-zestly-dev-login', $panel);
        // Browsers compile pattern with the v flag, where an unescaped / in a class is invalid
        // and the attribute is silently ignored.
        self::assertStringContainsString('pattern="[^\/]+"', $panel, 'The field must refuse identifiers with a slash');
        self::assertStringContainsString(
            'href="/_dev/login/requestor@example.com?target=/whoami?x%3D1" data-turbo="false" data-turbo-prefetch="false"',
            $toolbar,
            'Turbo must not prefetch a link that switches the session',
        );
        self::assertStringNotContainsString('data-zestly-dev-login', $toolbar, 'The free-text field is panel only');
    }

    public function testLargeProviderIsCappedInThePanel(): void
    {
        $identities = array_map(static fn (int $i): array => ['identifier' => 'user'.$i.'@example.com'], range(1, 60));
        $kernel = new TestKernel('dev', true, ['identities' => $identities], withProfiler: true);
        $kernel->boot();

        [$collector, $token] = $this->profiled($kernel, '/whoami');

        self::assertSame(60, $collector->getTotal());
        self::assertStringContainsString('50 more, see the panel', $this->render($kernel, '/_wdt/'.$token));
        self::assertStringContainsString(
            'Showing the first 50 of 60 identities',
            $this->render($kernel, '/_profiler/'.$token.'?panel='.DevLoginDataCollector::NAME),
        );
    }

    public function testNothingIsRegisteredWithoutWebProfilerBundle(): void
    {
        $container = $this->testContainer($this->kernel(withProfiler: false));

        self::assertFalse($container->has('zestly_dev_login.data_collector'));
    }

    public function testNothingIsRegisteredOutsideAllowedEnvs(): void
    {
        $container = $this->testContainer($this->kernel('prod', false));

        self::assertFalse($container->has('zestly_dev_login.data_collector'));
        self::assertFalse($container->has('zestly_dev_login.access_guard'));
    }

    public function testThrowingProviderStillGivesARenderableProfile(): void
    {
        $kernel = $this->kernel(identityProvider: ThrowingIdentityProvider::class);

        [$collector, $token] = $this->profiled($kernel, '/whoami');

        self::assertSame('Database is down', $collector->getError()['message'] ?? null);

        self::assertStringContainsString('Database is down', $this->render($kernel, '/_wdt/'.$token));
        self::assertStringContainsString(
            'Database is down',
            $this->render($kernel, '/_profiler/'.$token.'?panel='.DevLoginDataCollector::NAME),
        );
    }

    public function testLimitedProviderServesThePanelWithoutTheFullList(): void
    {
        $kernel = $this->kernel(identityProvider: LimitedIdentityProvider::class);

        [$collector, $token] = $this->profiled($kernel, '/whoami');

        self::assertNull($collector->getError(), 'The profiler must not call getIdentities()');
        self::assertStringContainsString('2990 more, see the panel', $this->render($kernel, '/_wdt/'.$token));
        self::assertStringContainsString(
            'Showing the first 50 of 3000 identities',
            $this->render($kernel, '/_profiler/'.$token.'?panel='.DevLoginDataCollector::NAME),
        );
    }

    public function testNumericIdentifiersAreComparedAsStrings(): void
    {
        // "1e3" == "1000" in PHP 8 and in Twig's ==: the current user must be matched exactly.
        $kernel = new TestKernel('dev', true, ['identities' => [['identifier' => '1000'], ['identifier' => '1e3']]], withProfiler: true);
        $kernel->boot();

        [, $token] = $this->profiled($kernel, '/whoami', '1000');
        $panel = $this->render($kernel, '/_profiler/'.$token.'?panel='.DevLoginDataCollector::NAME);

        self::assertStringNotContainsString('href="/_dev/login/1000?', $panel, '1000 is the current user: no link');
        self::assertStringContainsString('href="/_dev/login/1e3?target=/whoami"', $panel, '1e3 is someone else: linked');
    }

    public function testIdentitiesFollowTheHost(): void
    {
        $kernel = $this->kernel(identityProvider: HostAwareIdentityProvider::class);

        [$collector] = $this->profiled($kernel, 'http://tenant-a.localhost/whoami');

        self::assertSame('Admin on tenant-a.localhost', $collector->getIdentities()[0]['name']);
    }
}
