<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Service\OAuth;

/**
 * A registration found no room on its site: thrown inside the admission, so the evictions it
 * made are rolled back with it (tk-oauth-eviction-commits-with-admission).
 */
final class OAuthRegistryFull extends \RuntimeException
{
}
