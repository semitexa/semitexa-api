<?php

declare(strict_types=1);

namespace Semitexa\Api\Tests\Unit\OAuth;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Api\Application\Handler\PayloadHandler\OAuthAuthorizationServerHandler;
use Semitexa\Api\Application\Handler\PayloadHandler\OAuthProtectedResourceHandler;
use Semitexa\Api\Application\Handler\PayloadHandler\OAuthProtectedRootResourceHandler;
use Semitexa\Api\Application\Payload\Request\OAuthAuthorizationServerPayload;
use Semitexa\Api\Application\Payload\Request\OAuthProtectedResourcePayload;
use Semitexa\Api\Application\Payload\Request\OAuthProtectedRootResourcePayload;
use Semitexa\Api\Application\Service\OAuth\OAuthIssuer;
use Semitexa\Api\Attribute\RequiresScope;
use Semitexa\Api\Pipeline\ExternalApiResponseDecorator;
use Semitexa\Core\Discovery\ResolvedRouteMetadata;
use Semitexa\Core\Discovery\RouteRegistry;
use Semitexa\Core\Http\RoutePathPattern;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\HttpResponse;
use Semitexa\Core\Request;
use Semitexa\Core\Tenant\DefaultTenantContext;
use Semitexa\Core\Tenant\DefaultTenantContextStore;
use Semitexa\Core\Tenant\Layer\OrganizationValue;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Core\Tenant\TenantContextStoreInterface;

/**
 * OAuth discovery (id-mcp-oauth-for-cloud-connectors, O1/O2): how a claude.ai or ChatGPT
 * connector finds the authorization server, and that no request header can choose the URLs
 * it is sent to.
 */
final class OAuthDiscoveryTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $saved = [];

    private ?TenantContextInterface $siteBefore = null;

    /** The store the project binds; null: the framework's. */
    private ?TenantContextStoreInterface $store = null;

    protected function setUp(): void
    {
        $sites = new DefaultTenantContextStore();
        $this->siteBefore = $sites->tryGet();
        $sites->clear();
        $this->state([OAuthIssuer::ENABLE => 'on', 'APP_URL' => 'https://shop.example']);
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $key => $value) {
            putenv($value === false ? $key : "{$key}={$value}");
        }
        $sites = new DefaultTenantContextStore();
        $this->siteBefore === null ? $sites->clear() : $sites->set($this->siteBefore);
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

    /** Review, api#51: the client follows the URL, so it names the path asked for, not the template. */
    #[Test]
    public function the_challenge_names_the_path_that_was_asked_for(): void
    {
        $metadata = new ResolvedRouteMetadata('/items/{id}', 'item', ['PUT'], ScopedFixture::class, ResourceResponse::class, null, null, [], [], []);
        $request = new Request('PUT', '/items/42?x=1', ['Host' => 'shop.example'], [], [], [], []);

        $response = (new ExternalApiResponseDecorator())->decorate(HttpResponse::json([], 401), $request, $metadata);

        self::assertSame(
            'Bearer resource_metadata="https://shop.example/.well-known/oauth-protected-resource/items/42", scope="mcp"',
            $response->getHeaders()['WWW-Authenticate'] ?? null,
        );
    }

    /**
     * tk-oauth-challenge-locale-stripped-path: /uk/mcp reaches the /mcp route once the locale
     * prefix is taken off; the document route would look /uk/mcp up and answer 404, so no
     * challenge names it. The canonical path still gets one, and its document resolves.
     */
    #[Test]
    public function a_route_reached_through_a_locale_prefix_names_no_document_that_would_not_resolve(): void
    {
        $metadata = new ResolvedRouteMetadata('/mcp', 'mcp', ['POST'], ScopedFixture::class, ResourceResponse::class, null, null, [], [], []);
        $routes = new RouteRegistry();
        $routes->register(['path' => '/mcp', 'methods' => ['POST'], 'name' => 'mcp', 'class' => ScopedFixture::class]);
        $decorator = new ExternalApiResponseDecorator();

        $localized = $decorator->decorate(HttpResponse::json([], 401), new Request('POST', '/uk/mcp', ['Host' => 'shop.example'], [], [], [], []), $metadata);
        self::assertSame(HttpResponse::json([], 401)->getHeaders(), $localized->getHeaders(), 'the plain 401, its headers untouched');
        self::assertSame(['Content-Type'], array_keys($localized->getHeaders()));
        self::assertSame(404, OAuthProtectedResourceHandler::document($this->request('shop.example'), 'default', $routes, '/uk/mcp', new ResourceResponse())->getStatusCode(), 'the document it would have named');

        $canonical = $decorator->decorate(HttpResponse::json([], 401), new Request('POST', '/mcp', ['Host' => 'shop.example'], [], [], [], []), $metadata);
        self::assertSame('Bearer resource_metadata="https://shop.example/.well-known/oauth-protected-resource/mcp", scope="mcp"', $canonical->getHeaders()['WWW-Authenticate'] ?? null);
        self::assertSame(200, OAuthProtectedResourceHandler::document($this->request('shop.example'), 'default', $routes, '/mcp', new ResourceResponse())->getStatusCode());
    }

    /** Review, api#51: the document the challenge names is found for every method, and at the root. */
    #[Test]
    public function the_resource_document_is_found_for_any_method_and_at_the_root(): void
    {
        $routes = new RouteRegistry();
        $routes->register(['path' => '/items/{id}', 'methods' => ['PUT'], 'name' => 'item', 'class' => ScopedFixture::class]);
        $routes->register(['path' => '/', 'methods' => ['DELETE'], 'name' => 'root', 'class' => ScopedFixture::class]);
        $routes->register(['path' => '/open', 'methods' => ['GET'], 'name' => 'open', 'class' => UnscopedFixture::class]);
        $request = $this->request('shop.example');

        $item = OAuthProtectedResourceHandler::document($request, 'default', $routes, '/items/42', new ResourceResponse());
        self::assertSame(200, $item->getStatusCode());
        $itemBody = json_decode($item->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($itemBody);
        self::assertSame('https://shop.example/items/42', $itemBody['resource'] ?? null);

        $root = new OAuthProtectedRootResourceHandler();
        (new \ReflectionProperty($root, 'request'))->setValue($root, $request);
        (new \ReflectionProperty($root, 'routes'))->setValue($root, $routes);
        $document = $root->handle(new OAuthProtectedRootResourcePayload(), new ResourceResponse());
        self::assertSame(200, $document->getStatusCode());
        $documentBody = json_decode($document->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($documentBody);
        self::assertSame('https://shop.example/', $documentBody['resource'] ?? null);

        self::assertSame(404, OAuthProtectedResourceHandler::document($request, 'default', $routes, '/open', new ResourceResponse())->getStatusCode());
    }

    /** Review, api#51: every concrete path a challenge can name routes to the document. */
    #[Test]
    public function the_document_route_takes_every_path_a_challenge_names(): void
    {
        $regex = RoutePathPattern::compile('/.well-known/oauth-protected-resource/{resource}', ['resource' => OAuthProtectedResourcePayload::PATH])['regex'];

        foreach (['/mcp', '/items/42', '/items/a:b', '/items/caf%C3%A9', '/a/b@c/d=e'] as $path) {
            self::assertSame(1, preg_match($regex, '/.well-known/oauth-protected-resource' . $path), $path);
        }
        self::assertSame(0, preg_match($regex, '/.well-known/oauth-protected-resource/'), 'an empty tail is the root route');
        self::assertSame(0, preg_match($regex, '/.well-known/oauth-protected-resource/a//b'), 'no empty segment');
    }

    /** Review, api#51: an encoded slash survives from the challenge to the document. */
    #[Test]
    public function an_encoded_path_reaches_the_document_as_it_was_challenged(): void
    {
        $routes = new RouteRegistry();
        $routes->register(['path' => '/items/{id}', 'methods' => ['GET'], 'name' => 'item', 'class' => ScopedFixture::class]);
        $handler = new OAuthProtectedResourceHandler();
        (new \ReflectionProperty($handler, 'request'))->setValue($handler, new Request('GET', '/.well-known/oauth-protected-resource/items/a%2Fb', ['Host' => 'shop.example'], [], [], [], []));
        (new \ReflectionProperty($handler, 'routes'))->setValue($handler, $routes);
        $payload = new OAuthProtectedResourcePayload();
        $payload->setResource('items/a/b'); // what the hydrator hands over: decoded

        $response = $handler->handle($payload, new ResourceResponse());

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame('https://shop.example/items/a%2Fb', $body['resource'] ?? null);
    }

    /** Review, api#51: the document lists the scopes of every operation at the path, HEAD included. */
    #[Test]
    public function the_document_lists_every_operations_scopes(): void
    {
        $classes = ['GET' => ScopedFixture::class, 'POST' => WriteScopedFixture::class];
        self::assertSame(['mcp:write', 'mcp'], OAuthIssuer::scopesAt('/mcp', static fn (string $path, string $method): ?string => $classes[$method] ?? null));
        self::assertSame(['mcp'], OAuthIssuer::scopesAt('/ping', static fn (string $path, string $method): ?string => $method === 'HEAD' ? ScopedFixture::class : null));
        self::assertSame(['mcp'], OAuthIssuer::scopesAt('/probe', static fn (string $path, string $method): ?string => $method === 'OPTIONS' ? ScopedFixture::class : null));
    }

    /** Review, api#51: a challenge the route already sent stays; ours is added beside it. */
    #[Test]
    public function an_existing_challenge_is_kept(): void
    {
        $metadata = new ResolvedRouteMetadata('/mcp', 'mcp', ['POST'], ScopedFixture::class, ResourceResponse::class, null, null, [], [], []);
        $request = new Request('POST', '/mcp', ['Host' => 'shop.example'], [], [], [], []);
        $response = HttpResponse::json([], 401)->withHeaders(['WWW-Authenticate' => 'Basic realm="ops"']);

        $decorated = (new ExternalApiResponseDecorator())->decorate($response, $request, $metadata);

        self::assertSame(
            ['Basic realm="ops"', 'Bearer resource_metadata="https://shop.example/.well-known/oauth-protected-resource/mcp", scope="mcp"'],
            $decorated->getHeaders()['WWW-Authenticate'] ?? null,
        );
    }

    /** Review, api#51: a path the document route cannot take back gets the plain 401. */
    #[Test]
    public function an_unrepresentable_path_gets_no_discovery_challenge(): void
    {
        $metadata = new ResolvedRouteMetadata('/items/{id}', 'item', ['GET'], ScopedFixture::class, ResourceResponse::class, null, null, [], [], []);

        foreach (['/mcp/', '/a//b', '/items/..', '/items/.', '/items/%2E%2E', '/items/.%2e', '/items/%2e.', '/items/%2E'] as $path) {
            $request = new Request('GET', $path, ['Host' => 'shop.example'], [], [], [], []);
            $response = (new ExternalApiResponseDecorator())->decorate(HttpResponse::json([], 401), $request, $metadata);

            self::assertSame(401, $response->getStatusCode(), $path);
            self::assertArrayHasKey('Content-Type', $response->getHeaders(), 'the response keeps its own headers');
            self::assertArrayNotHasKey('WWW-Authenticate', $response->getHeaders(), $path);
        }
    }

    /** Review, api#51: an existing challenge under another case of the name is merged, not doubled. */
    #[Test]
    public function an_existing_challenge_is_kept_whatever_the_case_of_its_name(): void
    {
        $metadata = new ResolvedRouteMetadata('/mcp', 'mcp', ['POST'], ScopedFixture::class, ResourceResponse::class, null, null, [], [], []);
        $request = new Request('POST', '/mcp', ['Host' => 'shop.example'], [], [], [], []);
        $response = HttpResponse::json([], 401)->withHeaders(['www-authenticate' => 'Basic realm="ops"']);

        $headers = (new ExternalApiResponseDecorator())->decorate($response, $request, $metadata)->getHeaders();

        self::assertSame(
            ['Basic realm="ops"', 'Bearer resource_metadata="https://shop.example/.well-known/oauth-protected-resource/mcp", scope="mcp"'],
            $headers['www-authenticate'] ?? null,
        );
        self::assertArrayHasKey('Content-Type', $headers);
        self::assertArrayNotHasKey('WWW-Authenticate', $headers, 'one key, not two');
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

    /** @return iterable<string, array{string, string, ?string}> */
    public static function appUrls(): iterable
    {
        yield 'https origin' => ['https://Shop.Example/', 'shop.example', 'https://shop.example'];
        yield 'https with a port' => ['https://shop.example:8443', 'shop.example:8443', 'https://shop.example:8443'];
        yield 'http on localhost' => ['http://localhost:9502', 'localhost:9502', 'http://localhost:9502'];
        yield 'http on a .test host' => ['http://shop.test', 'shop.test', 'http://shop.test'];
        yield 'http on the internet' => ['http://shop.example', 'shop.example', null];
        yield 'a path' => ['https://shop.example/app', 'shop.example', null];
        yield 'credentials' => ['https://user:pw@shop.example', 'shop.example', null];
        yield 'a query' => ['https://shop.example/?x=1', 'shop.example', null];
        yield 'not a URL' => ['shop.example', 'shop.example', null];
        yield 'unset' => ['', 'shop.example', null];
    }

    #[Test]
    #[DataProvider('appUrls')]
    public function the_issuer_is_app_urls_origin_or_nothing(string $appUrl, string $host, ?string $issuer): void
    {
        $this->state(['APP_URL' => $appUrl]);

        self::assertSame($issuer, OAuthIssuer::for($this->request($host)));
    }

    /** An app has one APP_URL and may serve several sites (tk-oauth-issuer-per-tenant). */
    #[Test]
    public function a_site_with_an_address_of_its_own_is_the_issuer_there_and_nowhere_else(): void
    {
        $this->state(['TENANT_CLOUD_PUBLIC_DOMAIN' => 'Cloud.Example', 'TENANT_MY_MUSEUM_PUBLIC_DOMAINS' => 'museum.example:8443, www.museum.example']);

        $hosts = ['cloud.example', 'museum.example:8443', 'www.museum.example', 'shop.example', 'evil.example'];
        self::assertSame([
            'cloud' => ['cloud.example' => 'https://cloud.example'],
            'my-museum' => ['museum.example:8443' => 'https://museum.example:8443'], // the first it names is the one it goes by
            'default' => ['shop.example' => 'https://shop.example'],
        ], $this->issuersOf(['cloud', 'my-museum', 'default'], $hosts));
    }

    /** Review, api#59: a root site that also states a public domain is still where its clients know it. */
    #[Test]
    public function the_root_site_is_at_app_url_and_only_without_one_at_its_public_domain(): void
    {
        $this->state(['TENANT_DEFAULT_PUBLIC_DOMAIN' => 'root.example', 'TENANT_DEFAULT_DOMAINS' => 'root.example,shop.example']);
        self::assertSame(['default' => ['shop.example' => 'https://shop.example']], $this->issuersOf(['default'], ['shop.example', 'root.example']));

        foreach (['', 'http://shop.example'] as $no) { // the second is an address nobody may send a client to
            $this->state(['APP_URL' => $no]);
            self::assertSame(['default' => ['root.example' => 'https://root.example']], $this->issuersOf(['default'], ['shop.example', 'root.example']));
        }
    }

    /** One site of an app may be the one APP_URL names; the others are not reached there under its name. */
    #[Test]
    public function app_urls_host_speaks_for_a_site_only_when_the_site_names_it_as_its_own(): void
    {
        $this->state([
            'APP_URL' => 'https://museum.example:8443',
            'TENANT_MUSEUM_DOMAINS' => 'www.museum.example, Museum.Example:8443',
            'TENANT_GALLERY_DOMAIN' => 'museum.example',
            'TENANT_CLINIC_DOMAINS' => 'clinic.example,museum.example.clinic.example',
            'TENANT_CLOUD_DOMAINS' => 'museum.example',
            'TENANT_CLOUD_PUBLIC_DOMAIN' => 'cloud.example',
        ]);

        self::assertSame([
            'museum' => ['museum.example' => 'https://museum.example:8443'],
            'gallery' => ['museum.example' => 'https://museum.example:8443'],
            'clinic' => [],
            'cloud' => ['cloud.example' => 'https://cloud.example'], // its public address is the one it goes by
            'stranger' => [], // chosen by a header or a path, it names no address
        ], $this->issuersOf(['museum', 'gallery', 'clinic', 'cloud', 'stranger'], ['museum.example', 'www.museum.example', 'clinic.example', 'cloud.example']));
    }

    #[Test]
    public function no_header_chooses_the_address_of_a_site(): void
    {
        $this->state(['TENANT_CLOUD_PUBLIC_DOMAIN' => 'cloud.example']);
        $this->site('cloud');

        foreach (['X-Forwarded-Host', 'Forwarded', 'X-Host', 'Origin', 'Referer'] as $header) {
            self::assertNull(OAuthIssuer::for($this->request('evil.example', [$header => 'cloud.example'])), $header);
            self::assertSame('https://cloud.example', OAuthIssuer::for($this->request('cloud.example', [$header => 'evil.example'])), $header);
        }
        foreach (['cloud.example.evil.example', 'cloud.example@evil.example', 'evil.example, cloud.example', ''] as $host) {
            self::assertNull(OAuthIssuer::for($this->request($host)), $host);
        }
    }

    /** A name of the site that never leaves the machine is where a developer has it, beside the address it has in public. */
    #[Test]
    public function a_developer_tries_it_at_the_local_address_of_the_site(): void
    {
        $this->state([
            'TENANT_CLOUD_PUBLIC_DOMAIN' => 'cloud.example',
            'TENANT_CLOUD_DOMAIN' => 'cloud.shop.test:9501',
            'TENANT_MUSEUM_DOMAINS' => 'museum.example,museum.test',
            'TENANT_GALLERY_DOMAIN' => 'gallery.test',
            'APP_URL' => 'https://gallery.test',
            'TENANT_STUDIO_PUBLIC_DOMAIN' => 'studio.localhost:9501',
        ]);

        self::assertSame([
            'cloud' => ['cloud.example' => 'https://cloud.example', 'cloud.shop.test:9501' => 'http://cloud.shop.test:9501'],
            'museum' => ['museum.test' => 'http://museum.test'], // http is no issuer for the name others can reach
            'gallery' => ['gallery.test' => 'https://gallery.test'], // the whole address the project states, before a bare name
            'studio' => ['studio.localhost:9501' => 'http://studio.localhost:9501'], // its public name is none either: nobody has a certificate for it
        ], $this->issuersOf(['cloud', 'museum', 'gallery', 'studio'], ['cloud.example', 'cloud.shop.test:9501', 'museum.example', 'museum.test', 'gallery.test', 'studio.localhost:9501']));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function switches(): iterable
    {
        yield 'every site' => [' ON ', ['Cloud', 'museum', 'default', 'no']];
        yield 'those it names' => [' cloud , default', ['Cloud', 'default']];
        yield 'one' => ['museum', ['museum']];
        yield 'off' => ['off', []];
        yield 'no, though a site is called that' => ['no', []];
        yield 'nothing' => ['', []];
    }

    /** @param list<string> $has */
    #[Test]
    #[DataProvider('switches')]
    public function the_server_is_on_for_every_site_or_for_those_the_project_names(string $setting, array $has): void
    {
        $this->state([OAuthIssuer::ENABLE => $setting, 'TENANT_CLOUD_PUBLIC_DOMAIN' => 'cloud.example', 'TENANT_MUSEUM_PUBLIC_DOMAIN' => 'museum.example', 'TENANT_NO_PUBLIC_DOMAIN' => 'no.example']);

        $issuers = $this->issuersOf(['Cloud', 'museum', 'default', 'no'], ['cloud.example', 'museum.example', 'shop.example', 'no.example']);
        self::assertSame($has, array_keys(array_filter($issuers)));
    }

    #[Test]
    public function what_a_client_reads_of_a_site_names_that_site(): void
    {
        $this->state(['TENANT_CLOUD_PUBLIC_DOMAIN' => 'cloud.example']);
        $this->site('cloud');

        self::assertSame(
            'Bearer resource_metadata="https://cloud.example/.well-known/oauth-protected-resource/mcp", scope="mcp"',
            $this->decorated(401, ScopedFixture::class, 'cloud.example')->getHeaders()['WWW-Authenticate'] ?? null,
        );
        $server = $this->serverMetadata('cloud.example');
        self::assertSame(200, $server->getStatusCode());
        self::assertSame(
            ['https://cloud.example', 'https://cloud.example/oauth/token'],
            array_values(array_intersect_key(json_decode($server->getContent(), true, flags: JSON_THROW_ON_ERROR), ['issuer' => 1, 'token_endpoint' => 1])),
        );

        // The app's other address is not this site's, and says nothing of it.
        self::assertSame(404, $this->serverMetadata('shop.example')->getStatusCode());
        self::assertSame(['Content-Type'], array_keys($this->decorated(401, ScopedFixture::class)->getHeaders()));
    }

    /**
     * Review, api#59: a project may bind a store of its own, which tells the site nowhere else. The
     * credentials are asked of that site, so a client has to find its server there as well.
     */
    #[Test]
    public function a_client_finds_the_server_of_the_site_the_project_s_own_store_names(): void
    {
        $this->state(['TENANT_CLOUD_PUBLIC_DOMAIN' => 'cloud.example', 'TENANT_MUSEUM_PUBLIC_DOMAIN' => 'museum.example']);
        $this->site('museum');
        $this->store = new SiteOfItsOwnStore('cloud');
        $routes = new RouteRegistry();
        foreach (['/mcp', '/'] as $path) {
            $routes->register(['path' => $path, 'methods' => ['POST'], 'name' => 'route ' . $path, 'class' => ScopedFixture::class]);
        }
        $found = [];
        foreach (['cloud.example', 'museum.example', 'shop.example'] as $host) {
            $resource = $this->made(new OAuthProtectedResourceHandler(), new Request('GET', '/.well-known/oauth-protected-resource/mcp', ['Host' => $host], [], [], [], []));
            $root = $this->made(new OAuthProtectedRootResourceHandler(), $this->request($host));
            foreach ([$resource, $root] as $handler) {
                (new \ReflectionProperty($handler, 'routes'))->setValue($handler, $routes);
            }
            $found[$host] = [
                $this->decorated(401, ScopedFixture::class, $host)->getHeaders()['WWW-Authenticate'] ?? null,
                $this->serverMetadata($host)->getStatusCode(),
                $resource->handle(new OAuthProtectedResourcePayload(), new ResourceResponse())->getStatusCode(),
                $root->handle(new OAuthProtectedRootResourcePayload(), new ResourceResponse())->getStatusCode(),
            ];
        }

        self::assertSame([
            'cloud.example' => ['Bearer resource_metadata="https://cloud.example/.well-known/oauth-protected-resource/mcp", scope="mcp"', 200, 200, 200],
            'museum.example' => [null, 404, 404, 404],
            'shop.example' => [null, 404, 404, 404],
        ], $found);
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
        self::assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null, 'never cached: the document depends on the tenant');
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

        $request = new Request('POST', '/mcp', ['Host' => $host], [], [], [], []);

        return $this->made(new ExternalApiResponseDecorator())->decorate($response, $request, $metadata);
    }

    private function serverMetadata(string $host): ResourceResponse
    {
        return $this->made(new OAuthAuthorizationServerHandler(), $this->request($host))->handle(new OAuthAuthorizationServerPayload(), new ResourceResponse());
    }

    /**
     * As the container makes it.
     *
     * @template T of object
     * @param T $made
     * @return T
     */
    private function made(object $made, ?Request $request = null): object
    {
        (new \ReflectionProperty($made, 'tenantContextStore'))->setValue($made, $this->store ?? new DefaultTenantContextStore());
        if ($request !== null) {
            (new \ReflectionProperty($made, 'request'))->setValue($made, $request);
        }

        return $made;
    }

    /** @param array<string, string> $settings what the project states; put back after the test */
    private function state(array $settings): void
    {
        foreach ($settings as $key => $value) {
            $this->saved += [$key => getenv($key)];
            putenv("{$key}={$value}");
        }
    }

    private function site(string $tenantId): void
    {
        $context = new DefaultTenantContext();
        $context->setLayers(new OrganizationValue($tenantId));
        (new DefaultTenantContextStore())->set($context);
    }

    /**
     * @param list<string> $sites
     * @param list<string> $hosts
     * @return array<string, array<string, string>> by site, the hosts where it is an issuer, and which
     */
    private function issuersOf(array $sites, array $hosts): array
    {
        $issuers = [];
        foreach ($sites as $site) {
            $this->site($site);
            $issuers[$site] = array_filter(array_combine($hosts, array_map(fn (string $host): ?string => OAuthIssuer::for($this->request($host)), $hosts)));
        }

        return $issuers;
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

#[RequiresScope('mcp:write')]
final class WriteScopedFixture
{
}
