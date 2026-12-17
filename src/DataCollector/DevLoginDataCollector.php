<?php

declare(strict_types=1);

namespace Zestly\DevLoginBundle\DataCollector;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\DataCollector\DataCollector;
use Symfony\Component\HttpKernel\DataCollector\LateDataCollectorInterface;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Zestly\DevLoginBundle\Identity\IdentityProviderInterface;
use Zestly\DevLoginBundle\Identity\LimitedIdentityProviderInterface;

/**
 * Web profiler toolbar item and panel: who is logged in, and a login link per identity that
 * comes back to the current page.
 *
 * Registered only when WebProfilerBundle is loaded, and only inside the container gate, so it
 * never exists outside `allowed_envs`.
 *
 * Everything that can fail is resolved here rather than in Twig. The routes only exist when
 * the app imports them, so `path()` in the template would take the whole toolbar down when
 * they are missing. Same for the identity provider: an exception is stored and shown, never
 * rethrown into the profile of the request that hit it.
 */
final class DevLoginDataCollector extends DataCollector implements LateDataCollectorInterface
{
    public const NAME = 'zestly_dev_login';
    public const TOOLBAR_LIMIT = 10;

    /**
     * Identities kept in the profile. Every profiled request stores them, and the toolbar
     * unserializes the whole profile, so this bounds both however many the provider returns.
     * The free-text field covers the rest. A LimitedIdentityProviderInterface is asked for only
     * this many.
     */
    public const COLLECT_LIMIT = 50;

    /**
     * Stands in for the identifier in the free-text field's URL template. Only word characters,
     * so the generator leaves it as is in the path.
     */
    public const PLACEHOLDER = '__zestly_dev_login_identifier__';

    private const LOGIN_ROUTE = 'zestly_dev_login';

    /**
     * Kept from collect() for the provider call in lateCollect(). Not part of $this->data, so it
     * is never serialized into the profile. Cleared at the end of lateCollect() and in reset(),
     * so neither a profile's clone nor a long-running worker holds on to it.
     */
    private ?Request $request = null;

    public function __construct(
        private readonly IdentityProviderInterface $identityProvider,
        private readonly TokenStorageInterface $tokenStorage, // security.untracked_token_storage
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly string $firewallName,
        private readonly ?string $secret,
    ) {
    }

    public function collect(Request $request, Response $response, ?\Throwable $exception = null): void
    {
        // The untracked storage does not mark the session as used, so collecting does not
        // change the response's cache headers.
        $token = $this->tokenStorage->getToken();
        $tokenFirewall = null !== $token && method_exists($token, 'getFirewallName') ? $token->getFirewallName() : null;

        $this->request = $request;
        $this->data = [
            'current' => $token?->getUserIdentifier(),
            'token_firewall' => \is_string($tokenFirewall) ? $tokenFirewall : null,
            'firewall' => $this->firewallName,
            'target' => $this->targetOf($request),
            'identities' => [],
            'total' => 0,
            'login_url_template' => null,
            'routes_missing' => false,
            'error' => null,
        ];

        // Built here, not in lateCollect(), so the free-text field works even when the
        // provider throws.
        try {
            $this->data['login_url_template'] = $this->loginUrl(self::PLACEHOLDER);
        } catch (RouteNotFoundException) {
            $this->data['routes_missing'] = true;
        }
    }

    /**
     * Late, so a provider that queries the database runs after the Doctrine collector has
     * read its queries, and stays out of that panel.
     */
    public function lateCollect(): void
    {
        try {
            $this->collectIdentities();
        } finally {
            // The profiler stores a clone of this collector in each profile and runs
            // lateCollect() on that clone, which reset() never reaches. Drop the request here so
            // a clone kept in memory does not hold on to it.
            $this->request = null;
        }
    }

    private function collectIdentities(): void
    {
        try {
            if ($this->identityProvider instanceof LimitedIdentityProviderInterface) {
                // Only what the panel shows, plus a count: no full list on every request.
                $identities = $this->identityProvider->getFirstIdentities(self::COLLECT_LIMIT, $this->request);
                $total = $this->identityProvider->countIdentities($this->request);
            } else {
                $identities = $this->identityProvider->getIdentities($this->request);
                $total = \count($identities);
            }
        } catch (\Throwable $e) {
            $this->data['error'] = ['class' => $e::class, 'message' => $e->getMessage()];

            return;
        }

        $list = [];
        $routesMissing = $this->isRoutesMissing();

        foreach (\array_slice($identities, 0, self::COLLECT_LIMIT) as $identity) {
            $url = null;

            if (!$routesMissing) {
                try {
                    $url = $this->loginUrl($identity->identifier);
                } catch (RoutingException) {
                    // An identifier the route cannot carry (e.g. one with a slash): list it
                    // without a link instead of losing the whole menu.
                }
            }

            $list[] = [
                'identifier' => $identity->identifier,
                'name' => $identity->displayName(),
                'description' => $identity->description,
                'roles' => $identity->roles,
                'url' => $url,
            ];
        }

        $this->data['identities'] = $list;
        $this->data['total'] = $total;
    }

    public function getName(): string
    {
        return self::NAME;
    }

    public function reset(): void
    {
        $this->data = [];
        $this->request = null;
    }

    /**
     * The identifier on the token for this request. Under a firewall other than the
     * configured one this is a different user, see isOtherFirewall().
     */
    public function getCurrent(): ?string
    {
        return $this->data['current'] ?? null;
    }

    /**
     * The current user, but only when it belongs to the configured firewall: the one the
     * login links switch.
     */
    public function getCurrentOnFirewall(): ?string
    {
        return $this->isOtherFirewall() ? null : $this->getCurrent();
    }

    public function getTokenFirewall(): ?string
    {
        return $this->data['token_firewall'] ?? null;
    }

    public function getFirewall(): string
    {
        return $this->data['firewall'] ?? $this->firewallName;
    }

    public function isOtherFirewall(): bool
    {
        $tokenFirewall = $this->getTokenFirewall();

        return null !== $tokenFirewall && $tokenFirewall !== $this->getFirewall();
    }

    /**
     * @return list<array{identifier: string, name: string, description: ?string, roles: list<string>, url: ?string}>
     */
    public function getIdentities(): array
    {
        return $this->data['identities'] ?? [];
    }

    /**
     * @return list<array{identifier: string, name: string, description: ?string, roles: list<string>, url: ?string}>
     */
    public function getToolbarIdentities(): array
    {
        return \array_slice($this->getIdentities(), 0, self::TOOLBAR_LIMIT);
    }

    /**
     * How many identities the provider returned, including those past COLLECT_LIMIT.
     */
    public function getTotal(): int
    {
        return $this->data['total'] ?? 0;
    }

    /**
     * Identities beyond the toolbar hover, shown in the panel or not collected at all.
     */
    public function getHiddenCount(): int
    {
        return max(0, $this->getTotal() - self::TOOLBAR_LIMIT);
    }

    /**
     * Identities the provider returned but the profile does not hold.
     */
    public function getUncollectedCount(): int
    {
        return max(0, $this->getTotal() - \count($this->getIdentities()));
    }

    /**
     * Login URL with PLACEHOLDER in place of the identifier, for the free-text field. Null when
     * the routes are not imported.
     */
    public function getLoginUrlTemplate(): ?string
    {
        return $this->data['login_url_template'] ?? null;
    }

    public function getPlaceholder(): string
    {
        return self::PLACEHOLDER;
    }

    public function isRoutesMissing(): bool
    {
        return $this->data['routes_missing'] ?? false;
    }

    /**
     * @return array{class: string, message: string}|null
     */
    public function getError(): ?array
    {
        return $this->data['error'] ?? null;
    }

    private function loginUrl(string $identifier): string
    {
        return $this->urlGenerator->generate(self::LOGIN_ROUTE, array_filter([
            'identifier' => $identifier,
            'target' => $this->data['target'] ?? null,
            'token' => $this->secret,
        ], static fn (?string $v): bool => null !== $v));
    }

    /**
     * Only a page can be gone back to: not a form post or an XHR, and not the login route
     * itself, which would undo the switch. Without a target the controller falls back to
     * `default_target`.
     */
    private function targetOf(Request $request): ?string
    {
        $route = $request->attributes->get('_route');

        if (!$request->isMethod('GET') || $request->isXmlHttpRequest() || (\is_string($route) && str_starts_with($route, self::LOGIN_ROUTE))) {
            return null;
        }

        return $request->getRequestUri();
    }
}
