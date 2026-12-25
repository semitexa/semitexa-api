<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Handler\PayloadHandler;

use Semitexa\Api\Application\Payload\Request\OAuthRegisterPayload;
use Semitexa\Api\Application\Service\OAuth\OAuthClientMetadata;
use Semitexa\Api\Application\Service\OAuth\OAuthIssuer;
use Semitexa\Api\Application\Service\OAuth\OAuthMetadataResponse;
use Semitexa\Api\Application\Service\OAuth\OAuthRegistrationError;
use Semitexa\Api\Application\Service\OAuth\OAuthRegistryFull;
use Semitexa\Api\Domain\Contract\OAuthClientRepositoryInterface;
use Semitexa\Api\Domain\Model\OAuthClient;
use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Exception\RateLimitException;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\RateLimit\RateLimiter;
use Semitexa\Core\Request;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Orm\Application\Service\Uuid7;

/**
 * Registers a public OAuth client on this site (RFC 7591).
 *
 * A site holds at most MAX_CLIENTS. Registering first removes the clients that registered a
 * day ago or more and were never used; at the cap it makes room by removing the oldest client
 * never used and older than EVICTABLE_AFTER. A connector authorizes seconds after it
 * registers, which marks it used, so anonymous registrations can only push out each other
 * (review, api#52). A site with no such client refuses.
 *
 * The count is read, then the client inserted: registrations racing at the cap can pass it
 * by as many as run at once. The cap bounds abandoned rows, not access, and the per-address
 * limits keep the race narrow, so it is not worth a lock (review, api#52).
 */
#[AsPayloadHandler(payload: OAuthRegisterPayload::class, resource: ResourceResponse::class)]
final class OAuthRegisterHandler implements TypedHandlerInterface
{
    public const MAX_CLIENTS = 500;

    public const UNUSED_CLIENT_LIFETIME = '-1 day';

    /**
     * How long a client waits for its first use before the cap may evict it: a connector
     * authorizes within seconds, so one registered this recently is not abandoned (review,
     * api#52).
     */
    public const EVICTABLE_AFTER = '-10 minutes';

    /** Evictions one registration may make: a race that passed the cap is bounded by concurrency. */
    private const EVICTIONS_PER_REQUEST = 10;

    /** Registrations per client address: [limit, window in seconds]. */
    public const RATE_LIMITS = [[5, 60], [20, 3600]];

    #[InjectAsMutable]
    protected Request $request;

    #[InjectAsReadonly]
    protected OAuthClientRepositoryInterface $clients;

    #[InjectAsReadonly]
    protected TenantContextStoreInterface $tenantContextStore;

    #[InjectAsMutable]
    protected RateLimiter $limiter;

    public function handle(OAuthRegisterPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $tenant = TenantContextAccess::tenantIdOrDefault(isset($this->tenantContextStore) ? $this->tenantContextStore->tryGet() : null);
        if (OAuthIssuer::for($this->request, $tenant) === null) {
            return OAuthMetadataResponse::notFound($resource);
        }
        $this->holdRateLimits();
        // Objects stay objects (review, api#52): decoded to arrays, {"0":"https://..."} would
        // pass where the metadata wants a list.
        $body = json_decode((string) $this->request->getContent(), false);
        try {
            if (!$body instanceof \stdClass) {
                throw OAuthRegistrationError::metadata('The body is a JSON object.');
            }
            $metadata = OAuthClientMetadata::from(get_object_vars($body), $this->request->getHost());
        } catch (OAuthRegistrationError $e) {
            return OAuthMetadataResponse::json($resource, ['error' => $e->error, 'error_description' => $e->getMessage()])
                ->setStatusCode(400);
        }

        $now = new \DateTimeImmutable();
        // Age, not admission: the day-old clients go whatever this registration's fate.
        $this->clients->purgeUnusedForTenant($tenant, $now->modify(self::UNUSED_CLIENT_LIFETIME));
        // Room and the new client together (tk-oauth-eviction-commits-with-admission): a refusal
        // or a failed insert rolls the evictions back, so no connector loses its id to a
        // registration that was never admitted.
        try {
            $client = $this->clients->atomically(function () use ($tenant, $metadata, $now): OAuthClient {
                if (!$this->makeRoom($tenant)) {
                    throw new OAuthRegistryFull();
                }
                $client = new OAuthClient(Uuid7::generate(), $tenant, $metadata->clientName, $metadata->redirectUris, $now);
                $this->clients->save($client);

                return $client;
            });
        } catch (OAuthRegistryFull) {
            return OAuthMetadataResponse::json($resource, ['error' => 'temporarily_unavailable', 'error_description' => 'This site holds as many clients as it may; try again later.'])
                ->setStatusCode(503)
                ->setHeader('Retry-After', '3600');
        }

        return OAuthMetadataResponse::json($resource, array_filter([
            'client_id' => $client->getId(),
            'client_id_issued_at' => $now->getTimestamp(),
            'client_name' => $client->getClientName(),
            'redirect_uris' => $client->getRedirectUris(),
            'grant_types' => OAuthClientMetadata::REGISTERED_GRANT_TYPES,
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ], static fn (mixed $value): bool => $value !== null))->setStatusCode(201);
    }

    /**
     * Below the cap, by evicting unused clients as long as it takes: a race that passed the cap
     * is taken back by the next registration, not carried on (review, api#52).
     */
    private function makeRoom(string $tenant): bool
    {
        $before = (new \DateTimeImmutable())->modify(self::EVICTABLE_AFTER);
        // Recounted before each eviction: another registration may have made room meanwhile.
        // An eviction that found nothing is followed by one more count: the row it chose may have
        // gone to another registration that freed the room (review, api#52).
        for ($evicted = 0; !$this->hasRoom($tenant); $evicted++) {
            if ($evicted === self::EVICTIONS_PER_REQUEST) {
                return false;
            }
            if (!$this->clients->evictOldestUnusedForTenant($tenant, $before)) {
                return $this->hasRoom($tenant);
            }
        }

        return true;
    }

    /** Asked afresh on every call: other registrations change the count between two. */
    private function hasRoom(string $tenant): bool
    {
        return $this->clients->countForTenant($tenant) < self::MAX_CLIENTS;
    }

    /** Every limit holds, or none is spent: a client refused by the hour keeps its minute. */
    private function holdRateLimits(): void
    {
        $spent = [];
        foreach (self::RATE_LIMITS as [$limit, $window]) {
            $decision = $this->limiter->attempt(OAuthRegisterPayload::class, $limit, $window);
            if (!$decision->allowed) {
                foreach ($spent as $allowed) {
                    $this->limiter->release($allowed);
                }

                throw new RateLimitException($decision->retryAfter, $decision->limit);
            }
            $spent[] = $decision;
        }
    }
}
