<?php

declare(strict_types=1);

namespace Semitexa\Api\Tests\Unit\OAuth;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Api\Application\Handler\PayloadHandler\OAuthAuthorizationServerHandler;
use Semitexa\Api\Application\Payload\Request\OAuthAuthorizationServerPayload;
use Semitexa\Api\Application\Service\OAuth\OAuthIssuer;
use Semitexa\Api\Attribute\RequiresScope;
use Semitexa\Api\Pipeline\ExternalApiResponseDecorator;
use Semitexa\Core\Discovery\ResolvedRouteMetadata;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\HttpResponse;
use Semitexa\Core\Request;

/**
 * OAuth discovery (id-mcp-oauth-for-cloud-connectors, O1/O2): how a claude.ai or ChatGPT
 * connector finds the authorization server, and that no request header can choose the URLs
 * it is sent to.
 */
final class OAuthDiscoveryTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $saved = [];

    protected function setUp(): void
    {
        foreach ([OAuthIssuer::ENABLE, 'APP_URL'] as $key) {
            $this->saved[$key] = getenv($key);
        }
        putenv(OAuthIssuer::ENABLE . '=on');
        putenv('APP_URL=https://shop.example');
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $key => $value) {
            putenv($value === false ? $key : "{$key}={$value}");
        }
    }

    #[Test]
    public function a_protected_resources_401_names_its_metadata_and_scope(): void
    {
        $response = $this->decorated(401, ScopedFixture::class);

        self::assertSame(
            'Bearer resource_metadata="https://shop.example/.well-known/oauth-protected-resource/mcp", scope="mcp"',
            $response->getHeaders()['WWW-Authenticate'] ?? null,
        );
    }

    /** @return iterable<string, array{int, class-string, ?string, string}> */
    public static function noChallenge(): iterable
    {
        yield 'a 403: the caller authenticated' => [403, ScopedFixture::class, 'on', 'shop.example'];
        yield 'a route no token reaches' => [401, UnscopedFixture::class, 'on', 'shop.example'];
        yield 'the server off' => [401, ScopedFixture::class, null, 'shop.example'];
        yield 'another host' => [401, ScopedFixture::class, 'on', 'evil.example'];
    }

    /** @param class-string $class */
    #[Test]
    #[DataProvider('noChallenge')]
    public function no_challenge_where_there_is_no_oauth_to_offer(int $status, string $class, ?string $enabled, string $host): void
    {
        putenv($enabled === null ? OAuthIssuer::ENABLE : OAuthIssuer::ENABLE . '=' . $enabled);

        $response = $this->decorated($status, $class, $host);

        self::assertSame($status, $response->getStatusCode());
        self::assertArrayNotHasKey('WWW-Authenticate', $response->getHeaders());
        self::assertNotSame([], $response->getHeaders(), 'the response keeps its own headers');
    }

    #[Test]
    public function a_forwarded_host_never_chooses_the_issuer(): void
    {
        $spoofed = $this->request('evil.example', ['X-Forwarded-Host' => 'shop.example']);
        $honest = $this->request('shop.example', ['X-Forwarded-Host' => 'evil.example']);

        self::assertNull(OAuthIssuer::for($spoofed), 'the Host that reached us is not the site');
        self::assertSame('https://shop.example', OAuthIssuer::for($honest), 'and a forwarded one changes nothing');
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function appUrls(): iterable
    {
        yield 'https origin' => ['https://Shop.Example/', 'https://shop.example'];
        yield 'https with a port' => ['https://shop.example:8443', 'https://shop.example:8443'];
        yield 'http on localhost' => ['http://localhost:9502', 'http://localhost:9502'];
        yield 'http on a .test host' => ['http://shop.test', 'http://shop.test'];
        yield 'http on the internet' => ['http://shop.example', null];
        yield 'a path' => ['https://shop.example/app', null];
        yield 'credentials' => ['https://user:pw@shop.example', null];
        yield 'a query' => ['https://shop.example/?x=1', null];
        yield 'not a URL' => ['shop.example', null];
        yield 'unset' => ['', null];
    }

    #[Test]
    #[DataProvider('appUrls')]
    public function the_issuer_is_app_urls_origin_or_nothing(string $appUrl, ?string $issuer): void
    {
        putenv('APP_URL=' . $appUrl);

        self::assertSame($issuer, OAuthIssuer::configured());
    }

    #[Test]
    public function the_resource_metadata_names_the_resource_its_server_and_scopes(): void
    {
        $scopes = OAuthIssuer::scopesAt('/mcp', static fn (string $path, string $method): ?string => $path === '/mcp' && $method === 'POST' ? ScopedFixture::class : null);
        self::assertSame(['mcp'], $scopes);

        self::assertSame([
            'resource' => 'https://shop.example/mcp',
            'authorization_servers' => ['https://shop.example'],
            'scopes_supported' => ['mcp'],
            'bearer_methods_supported' => ['header'],
        ], OAuthIssuer::protectedResourceMetadata('https://shop.example', '/mcp', $scopes));
        self::assertNull(OAuthIssuer::scopesAt('/open', static fn (): string => UnscopedFixture::class), 'a route no token reaches is no resource');
        self::assertNull(OAuthIssuer::scopesAt('/nothing', static fn (): ?string => null));
    }

    #[Test]
    public function the_server_metadata_offers_public_clients_and_s256_only(): void
    {
        $response = $this->serverMetadata('shop.example');

        self::assertSame(200, $response->getStatusCode());
        $document = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertSame('https://shop.example', $document['issuer']);
        self::assertSame('https://shop.example/oauth/authorize', $document['authorization_endpoint']);
        self::assertSame('https://shop.example/oauth/token', $document['token_endpoint']);
        self::assertSame('https://shop.example/oauth/register', $document['registration_endpoint']);
        self::assertSame(['S256'], $document['code_challenge_methods_supported']);
        self::assertSame(['none'], $document['token_endpoint_auth_methods_supported']);
        self::assertSame('*', $response->getHeaders()['Access-Control-Allow-Origin'] ?? null, 'a browser client reads it cross-site');
    }

    #[Test]
    public function the_server_metadata_is_not_found_when_off_or_on_another_host(): void
    {
        self::assertSame(404, $this->serverMetadata('evil.example')->getStatusCode());
        putenv(OAuthIssuer::ENABLE);
        self::assertSame(404, $this->serverMetadata('shop.example')->getStatusCode());
    }

    /** @param class-string $class */
    private function decorated(int $status, string $class, string $host = 'shop.example'): HttpResponse
    {
        $metadata = new ResolvedRouteMetadata('/mcp', 'mcp', ['POST'], $class, ResourceResponse::class, null, null, [], [], []);
        $response = HttpResponse::json(['error' => 'x'], $status);

        return (new ExternalApiResponseDecorator())->decorate($response, $this->request($host), $metadata);
    }

    private function serverMetadata(string $host): ResourceResponse
    {
        $handler = new OAuthAuthorizationServerHandler();
        (new \ReflectionProperty($handler, 'request'))->setValue($handler, $this->request($host));

        return $handler->handle(new OAuthAuthorizationServerPayload(), new ResourceResponse());
    }

    /** @param array<string, string> $headers */
    private function request(string $host, array $headers = []): Request
    {
        return new Request('GET', '/', ['Host' => $host] + $headers, [], [], [], []);
    }
}

#[RequiresScope('mcp')]
final class ScopedFixture
{
}

final class UnscopedFixture
{
}
