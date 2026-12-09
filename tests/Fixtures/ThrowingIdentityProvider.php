<?php

declare(strict_types=1);

namespace Zestly\DevLoginBundle\Tests\Fixtures;

use Symfony\Component\HttpFoundation\Request;
use Zestly\DevLoginBundle\Identity\IdentityProviderInterface;

/**
 * A provider whose backing store is down. The profile of the request must survive it.
 */
final class ThrowingIdentityProvider implements IdentityProviderInterface
{
    public function getIdentities(?Request $request = null): array
    {
        throw new \RuntimeException('Database is down');
    }
}
