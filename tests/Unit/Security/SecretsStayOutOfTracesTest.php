<?php

declare(strict_types=1);

namespace Semitexa\Api\Tests\Unit\Security;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Api\Application\Service\Credential\IssuedMachineCredential;
use Semitexa\Api\Application\Service\OAuth\OAuthAuthorizationCodes;
use Semitexa\Api\Application\Service\OAuth\OAuthTokens;
use Semitexa\Api\Domain\Contract\OAuthGrantRepositoryInterface;
use Semitexa\Api\Domain\Model\MachineCredential;
use Semitexa\Api\Domain\Model\OAuthGrant;
use Semitexa\Api\Domain\Model\OAuthToken;

/**
 * An exception's trace holds what every call was given, and a log, an error page or an error tracker can show it. The
 * app image keeps it (zend.exception_ignore_args=0): what failed while a token was renewed brought the token along.
 */
final class SecretsStayOutOfTracesTest extends TestCase
{
    /** How a parameter that carries one is called here. */
    private const array SECRETS = ['code', 'codeVerifier', 'verifier', 'token', 'accessToken', 'refreshToken', 'refreshKey', 'secret', 'rawSecret'];

    #[Test]
    public function a_token_is_not_in_the_trace_of_what_fails_while_it_is_renewed(): void
    {
        $now = new \DateTimeImmutable();
        $key = str_repeat('k', 43);
        $prefix = (new \ReflectionClassConstant(OAuthTokens::class, 'REFRESH_PREFIX'))->getValue();
        self::assertIsString($prefix);
        $sent = $prefix . $key . '.' . str_repeat('r', 43);
        $grants = $this->createStub(OAuthGrantRepositoryInterface::class);
        $grants->method('findByRefreshKey')->willReturn(new OAuthGrant('g1', 'c', hash('sha256', $key), 'default', 'client', 'Claude', 'alice', 'https://shop.example/mcp', 'mcp', $now));
        $grants->method('findToken')->willReturn(new OAuthToken('t1', 'g1', OAuthToken::REFRESH, hash('sha256', $sent), $now->modify('+1 day'), $now));
        $grants->method('claimRefresh')->willReturn(true);
        $grants->method('atomically')->willReturnCallback(static fn (callable $work): mixed => $work());
        // Made when it is called, or its trace would have none of the calls.
        $grants->method('saveToken')->willReturnCallback(static function (OAuthToken $token): void {
            if ($token->getKind() === OAuthToken::REFRESH) {
                throw new \RuntimeException('the database is away');
            }
        });
        $tokens = new OAuthTokens();
        (new \ReflectionProperty($tokens, 'grants'))->setValue($tokens, $grants);

        $before = (string) ini_set('zend.exception_ignore_args', '0');
        try {
            $tokens->refresh($sent, 'client', 'default', 'https://shop.example', null, $now);
            self::fail('it was renewed');
        } catch (\RuntimeException $e) {
            $trace = $e->getTrace();
        } finally {
            ini_set('zend.exception_ignore_args', $before);
        }

        $own = array_search('refresh', array_column($trace, 'function'), true);
        self::assertIsInt($own);
        $calls = \array_slice($trace, 0, $own + 1);
        self::assertSame(['token', 'issue'], array_values(array_intersect(array_column($calls, 'function'), ['token', 'issue'])));
        $given = array_merge(...array_map(static fn (array $call): array => $call['args'] ?? [], $calls));
        self::assertContains('client', $given, 'the trace has what the calls were given');
        self::assertSame([], array_values(array_filter($given, static fn (mixed $value): bool => \is_string($value) && str_contains($value, $key))));
    }

    /** What the call above does not reach: whatever is added later and is given one has to say so too. */
    #[Test]
    public function whatever_is_given_a_secret_is_marked(): void
    {
        $marked = $plain = [];
        $src = \dirname(__DIR__, 3) . '/src/';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS)) as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $class = 'Semitexa\\Api\\' . strtr(substr($file->getPathname(), \strlen($src), -4), '/', '\\');
            if ($file->getExtension() !== 'php' || !(class_exists($class) || interface_exists($class))) {
                continue;
            }
            foreach ((new \ReflectionClass($class))->getMethods() as $method) {
                if ($method->getDeclaringClass()->getName() !== $class) {
                    continue;
                }
                foreach ($method->getParameters() as $parameter) {
                    $name = substr($class, (int) strrpos($class, '\\') + 1) . '::' . $method->name . '($' . $parameter->name . ')';
                    if ($parameter->getAttributes(\SensitiveParameter::class) !== []) {
                        $marked[] = $name;
                    } elseif (\in_array($parameter->name, self::SECRETS, true) && ltrim((string) $parameter->getType(), '?') === 'string') {
                        $plain[] = $name;
                    }
                }
            }
        }

        self::assertSame([], $plain);
        foreach ([IssuedMachineCredential::class . '::__construct($token)', MachineCredential::class . '::verifySecret($rawSecret)', OAuthAuthorizationCodes::class . '::redeem($code)'] as $known) {
            self::assertContains(substr($known, (int) strrpos($known, '\\') + 1), $marked);
        }
    }
}
