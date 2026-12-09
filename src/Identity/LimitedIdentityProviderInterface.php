<?php

declare(strict_types=1);

namespace Zestly\DevLoginBundle\Identity;

use Symfony\Component\HttpFoundation\Request;

/**
 * Optional: lets the web profiler fetch only what it shows.
 *
 * The profiler collects on every profiled request but keeps only the first few identities. With
 * a plain IdentityProviderInterface it has to load the whole list to get them, which is fine for
 * a handful of fixture users and wasteful for a table of thousands. Implement this to serve the
 * slice and the count with cheap queries instead:
 *
 *     public function getFirstIdentities(int $limit, ?Request $request = null): array
 *     {
 *         return $this->toIdentities($this->repository->findBy([], ['name' => 'ASC'], $limit));
 *     }
 *
 *     public function countIdentities(?Request $request = null): int
 *     {
 *         return $this->repository->count([]);
 *     }
 *
 * The discovery endpoint and the console command still call getIdentities(): they list
 * everything.
 */
interface LimitedIdentityProviderInterface extends IdentityProviderInterface
{
    /**
     * The first $limit identities, in the same order as getIdentities().
     *
     * @param positive-int $limit
     *
     * @return list<Identity>
     */
    public function getFirstIdentities(int $limit, ?Request $request = null): array;

    /**
     * How many identities getIdentities() would return.
     */
    public function countIdentities(?Request $request = null): int;
}
