<?php

declare(strict_types=1);

namespace Zestly\DevLoginBundle\Tests\Fixtures;

use Symfony\Component\HttpFoundation\Request;
use Zestly\DevLoginBundle\Identity\Identity;
use Zestly\DevLoginBundle\Identity\LimitedIdentityProviderInterface;

/**
 * Stands in for a provider backed by a large table. The full list is off limits, so a test
 * fails if the profiler asks for it.
 */
final class LimitedIdentityProvider implements LimitedIdentityProviderInterface
{
    public const TOTAL = 3000;

    public ?int $requestedLimit = null;
    public ?Request $request = null;

    public function getIdentities(?Request $request = null): array
    {
        throw new \LogicException('The profiler must not load the full list from a limited provider.');
    }

    public function getFirstIdentities(int $limit, ?Request $request = null): array
    {
        $this->requestedLimit = $limit;
        $this->request = $request;

        return array_map(
            static fn (int $i): Identity => new Identity('user'.$i.'@example.com'),
            range(1, min($limit, self::TOTAL)),
        );
    }

    public function countIdentities(?Request $request = null): int
    {
        return self::TOTAL;
    }
}
