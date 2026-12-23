<?php

declare(strict_types=1);

namespace Semitexa\Api\Tests\Integration\OAuth;

use Semitexa\Core\Environment;
use Semitexa\Orm\OrmManager;

/** For what only InnoDB shows: snapshots, row locks, requests that write at once. */
trait NeedsMysql
{
    private function skipWithoutMysql(OrmManager $orm): void
    {
        if ($orm->getDriver() !== 'mysql') {
            self::markTestSkipped('not MySQL: what this tests is InnoDB\'s');
        }
        if ((string) Environment::getEnvValue('DB_HOST') === '') {
            self::markTestSkipped('DB_HOST not configured: the test needs the real database');
        }
    }
}
