<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Provider\Cloudflare;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use InvalidArgumentException;
use PleskExt\DnsProviders\Domain\AaaaRecord;
use PleskExt\DnsProviders\Domain\Exception\RecordTooLong;
use PleskExt\DnsProviders\Domain\ApplyResult;
use PleskExt\DnsProviders\Domain\ARecord;
use PleskExt\DnsProviders\Domain\KeptReason;
use PleskExt\DnsProviders\Domain\KeptRecord;
use PleskExt\DnsProviders\Domain\NsRecord;
use PleskExt\DnsProviders\Domain\ProviderAccount;
use PleskExt\DnsProviders\Domain\ProviderAccountCollection;
use PleskExt\DnsProviders\Domain\ProviderAccountId;
use PleskExt\DnsProviders\Domain\ProviderCapabilities;
use PleskExt\DnsProviders\Domain\ProviderId;
use PleskExt\DnsProviders\Domain\ProviderZone;
use PleskExt\DnsProviders\Domain\ProviderZoneCollection;
use PleskExt\DnsProviders\Domain\Record;
use PleskExt\DnsProviders\Domain\RecordFailure;
use PleskExt\DnsProviders\Domain\RecordFailureCollection;
use PleskExt\DnsProviders\Domain\RecordName;
use PleskExt\DnsProviders\Domain\RecordPlan;
use PleskExt\DnsProviders\Domain\RecordSet;
use PleskExt\DnsProviders\Domain\RecordType;
use PleskExt\DnsProviders\Domain\RecordUpdate;
use PleskExt\DnsProviders\Domain\Secret;
use PleskExt\DnsProviders\Domain\Ttl;
use PleskExt\DnsProviders\Domain\TxtRecord;
use PleskExt\DnsProviders\Domain\UnsupportedRecord;
use PleskExt\DnsProviders\Domain\UnsupportedRecordCollection;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Domain\ZoneSnapshot;
use PleskExt\DnsProviders\Port\Exception\AccessDenied;
use PleskExt\DnsProviders\Port\Exception\AuthenticationFailed;
use PleskExt\DnsProviders\Port\Exception\ProviderException;
use PleskExt\DnsProviders\Port\Exception\ProviderUnavailable;
use PleskExt\DnsProviders\Port\Exception\ProviderUnreachable;
use PleskExt\DnsProviders\Port\Exception\ProviderValidationFailed;
use PleskExt\DnsProviders\Port\Exception\RateLimited;
use PleskExt\DnsProviders\Port\Exception\ResourceNotFound;
use PleskExt\DnsProviders\Port\ProviderClient;
use Psr\Http\Client\NetworkExceptionInterface;

final class CloudflareClient implements ProviderClient
{
    private const PER_PAGE = 50;

    private const ACCOUNT_TOKEN_PREFIX = 'cfat_';

    public function __construct(
        private readonly ClientInterface $http,
        private readonly Secret $token,
        private readonly ?ProviderAccountId $accountId,
        private readonly CloudflareRecordMapper $recordMapper = new CloudflareRecordMapper(),
        private readonly CloudflareZoneMapper $zoneMapper = new CloudflareZoneMapper(),
        private readonly CloudflareErrorTranslator $errorTranslator = new CloudflareErrorTranslator(),
    ) {
    }

    public function providerId(): ProviderId
    {
        return CloudflareCapabilities::create()->providerId;
    }

    public function capabilities(): ProviderCapabilities
    {
        return CloudflareCapabilities::create();
    }

    public function verifyCredentials(): void
    {
        try {
            $result = $this->request('GET', 'user/tokens/verify')->result();
        } catch (AuthenticationFailed|AccessDenied|ProviderValidationFailed $exception) {
            // An account API token is verified within its account; the user
            // endpoint is only for tokens of a user.
            $result = $this->verifyAccountToken($exception);
        }

        $status = $result['status'] ?? null;

        if ($status !== 'active') {
            throw new AuthenticationFailed('The Cloudflare API token is not active.');
        }
    }

    /**
     * @return array<mixed>
     */
    private function verifyAccountToken(ProviderException $userTokenFailure): array
    {
        if ($this->accountId === null) {
            if (str_starts_with($this->token->reveal(), self::ACCOUNT_TOKEN_PREFIX)) {
                throw new AuthenticationFailed(
                    'This is a Cloudflare account API token. Enter the ID of its account.',
                    false,
                    $userTokenFailure,
                );
            }

            throw $userTokenFailure;
        }

        try {
            return $this->request(
                'GET',
                sprintf('accounts/%s/tokens/verify', rawurlencode($this->accountId->value)),
            )->result();
        } catch (AuthenticationFailed|AccessDenied|ProviderValidationFailed|ResourceNotFound) {
            // Neither a valid user token nor a token of this account: the
            // user endpoint's answer is the more useful one.
            throw $userTokenFailure;
        }
    }

    public function listAccounts(): ProviderAccountCollection
    {
        $accounts = [];
        $page = 1;

        do {
            $response = $this->request('GET', sprintf('accounts?per_page=%d&page=%d', self::PER_PAGE, $page));

            foreach ($response->result() as $item) {
                if (!is_array($item)) {
                    throw new ProviderUnavailable('Cloudflare returned an invalid account entry.');
                }

                /** @var array<string, mixed> $item */
                $accounts[] = new ProviderAccount(
                    ProviderAccountId::fromString(CloudflarePayload::string($item, 'id')),
                    CloudflarePayload::string($item, 'name'),
                );
            }

            $page++;
        } while ($this->hasNextPage($response, $page));

        return new ProviderAccountCollection(...$accounts);
    }

    public function listZones(?ProviderAccountId $accountId = null): ProviderZoneCollection
    {
        $zones = [];
        $page = 1;

        do {
            $path = sprintf('zones?per_page=%d&page=%d', self::PER_PAGE, $page);
            $filterAccount = $accountId ?? $this->accountId;

            if ($filterAccount !== null) {
                $path .= '&account.id=' . rawurlencode($filterAccount->value);
            }

            $response = $this->request('GET', $path);

            foreach ($response->result() as $item) {
                if (!is_array($item)) {
                    throw new ProviderUnavailable('Cloudflare returned an invalid zone entry.');
                }

                /** @var array<string, mixed> $item */
                $zones[] = $this->zoneMapper->toDomain($item);
            }

            $page++;
        } while ($this->hasNextPage($response, $page));

        return new ProviderZoneCollection(...$zones);
    }

    public function findZone(ZoneName $name, ?ProviderAccountId $accountId = null): ?ProviderZone
    {
        $path = sprintf('zones?name=%s&per_page=%d&page=1', rawurlencode($name->value), self::PER_PAGE);
        $filterAccount = $accountId ?? $this->accountId;

        if ($filterAccount !== null) {
            $path .= '&account.id=' . rawurlencode($filterAccount->value);
        }

        $response = $this->request('GET', $path);

        foreach ($response->result() as $item) {
            if (!is_array($item)) {
                continue;
            }

            /** @var array<string, mixed> $item */
            $zone = $this->zoneMapper->toDomain($item);

            if ($zone->name->equals($name)) {
                return $zone;
            }
        }

        return null;
    }

    public function createZone(ProviderAccountId $accountId, ZoneName $name): ProviderZone
    {
        $response = $this->request('POST', 'zones', [
            'name' => $name->value,
            'account' => ['id' => $accountId->value],
            'type' => 'full',
            'jump_start' => false,
        ]);

        $result = $response->result();

        if ($result === []) {
            throw new ProviderUnavailable('Cloudflare returned an empty zone response.');
        }

        /** @var array<string, mixed> $result */
        return $this->zoneMapper->toDomain($result);
    }

    public function deleteZone(ProviderZone $zone): void
    {
        try {
            $this->request('DELETE', sprintf('zones/%s', rawurlencode($zone->id->value)));
        } catch (ResourceNotFound) {
            return;
        }
    }

    public function snapshot(ProviderZone $zone): ZoneSnapshot
    {
        $listing = $this->fetchListing($zone);
        $records = [];

        foreach ($listing->records as $raw) {
            $records[] = $raw->record;
        }

        return new ZoneSnapshot(
            RecordSet::fromIterable($records),
            $listing->unsupported,
        );
    }

    public function applyRecords(
        ProviderZone $zone,
        RecordSet $desired,
        array $nameserverHosts = [],
        ?UnsupportedRecordCollection $unreadable = null,
    ): ApplyResult {
        $plan = $this->plan($zone, $desired, $nameserverHosts, $unreadable);
        $failures = $plan['failures'];
        $created = 0;
        $updated = 0;
        $deleted = 0;
        $unchanged = $plan['unchanged'];

        foreach ($plan['deletions'] as $raw) {
            try {
                $this->deleteRecord($zone, $raw->id);
                $deleted++;
            } catch (ProviderException $exception) {
                $this->recordFailure($exception, $raw->record, $failures);
            }
        }

        foreach ($plan['updates'] as [$existing, $record, $formatOnly]) {
            try {
                $this->updateRecord($zone, $existing->id, $record);
                $updated++;
            } catch (ProviderException $exception) {
                if ($formatOnly && $this->isRecordFailure($exception)) {
                    // The provider has the right value in an old notation;
                    // that is no failure of the synchronization.
                    $unchanged++;
                    continue;
                }

                $this->recordFailure($exception, $record, $failures);
            }
        }

        foreach ($plan['creates'] as $record) {
            try {
                $this->createRecord($zone, $record);
                $created++;
            } catch (ProviderException $exception) {
                $this->recordFailure($exception, $record, $failures);
            }
        }

        return new ApplyResult(
            $created,
            $updated,
            $deleted,
            $unchanged,
            new RecordFailureCollection(...$failures),
        );
    }

    public function planRecords(
        ProviderZone $zone,
        RecordSet $desired,
        array $nameserverHosts = [],
        ?UnsupportedRecordCollection $unreadable = null,
    ): RecordPlan {
        $plan = $this->plan($zone, $desired, $nameserverHosts, $unreadable);

        return new RecordPlan(
            $plan['creates'],
            array_map(
                static fn (array $update): RecordUpdate => new RecordUpdate($update[0]->record, $update[1], $update[2]),
                $plan['updates'],
            ),
            array_map(static fn (CloudflareDnsRecord $raw): Record => $raw->record, $plan['deletions']),
            $plan['unchanged'],
            new RecordFailureCollection(...$plan['failures']),
            $plan['kept'],
            $plan['unsupported'],
        );
    }

    /**
     * The writes that reconcile the zone with the desired records, in the
     * order they have to be made.
     *
     * @param list<string> $nameserverHosts
     * @return array{
     *     deletions: list<CloudflareDnsRecord>,
     *     updates: list<array{CloudflareDnsRecord, Record, bool}>,
     *     creates: list<Record>,
     *     unchanged: int,
     *     failures: list<RecordFailure>,
     *     kept: list<KeptRecord>,
     *     unsupported: UnsupportedRecordCollection,
     * }
     */
    private function plan(
        ProviderZone $zone,
        RecordSet $desired,
        array $nameserverHosts,
        ?UnsupportedRecordCollection $unreadable,
    ): array {
        $listing = $this->fetchListing($zone);
        $nameservers = array_fill_keys($nameserverHosts, true);

        foreach ($listing->records as $raw) {
            if ($raw->record instanceof NsRecord && $zone->name->isApexOf($raw->record->name)) {
                $nameservers[$raw->record->nameserver->value] = true;
            }
        }

        $nameserverNames = array_keys($nameservers);
        $current = [];
        $desiredByIdentity = [];
        // Type and name of desired records the provider would refuse, and of
        // panel records that could not be read. Their live counterparts are
        // kept: deleting them would take a working record offline without
        // being able to replace it.
        $rejectedSlots = [];

        foreach ($unreadable ?? [] as $record) {
            $rejectedSlots[strtoupper($record->recordType) . '|' . $record->name->value] = true;
        }

        $failures = [];
        $unchanged = 0;
        $kept = [];
        // Further live records with the value of a record in $current, such
        // as a TXT value stored once quoted and once unquoted.
        /** @var list<CloudflareDnsRecord> $twins */
        $twins = [];

        foreach ($listing->records as $raw) {
            $managedBecause = $this->providerManagedReason($zone, $raw->record, $nameserverNames);

            if ($managedBecause !== null) {
                $kept[] = new KeptRecord($raw->record, $managedBecause);
                continue;
            }

            $identity = $raw->record->identityKey();
            $first = $current[$identity] ?? null;

            if ($first === null) {
                $current[$identity] = $raw;
                continue;
            }

            // One record stands for the value; the one in the current
            // notation is preferred, so that nothing has to be rewritten.
            if ($first->formatDrift && !$raw->formatDrift) {
                $current[$identity] = $raw;
                $twins[] = $first;
            } else {
                $twins[] = $raw;
            }
        }

        foreach ($desired as $record) {
            if ($this->providerManagedReason($zone, $record, $nameserverNames) !== null) {
                continue;
            }

            try {
                $this->capabilities()->validateRecord($record);
                $this->validateTxtLength($record);
            } catch (InvalidArgumentException $exception) {
                $failures[] = new RecordFailure($record, $exception->getMessage(), false);
                $rejectedSlots[$this->slot($record)] = true;
                continue;
            }

            $identity = $record->identityKey();

            if (array_key_exists($identity, $desiredByIdentity)) {
                $failures[] = new RecordFailure($record, 'Duplicate desired record.', false);
                continue;
            }

            $desiredByIdentity[$identity] = $record;
        }

        // Live records that are no longer desired, by type and name.
        /** @var array<string, list<CloudflareDnsRecord>> $obsolete */
        $obsolete = [];

        foreach ($current as $identity => $raw) {
            if (array_key_exists($identity, $desiredByIdentity)) {
                continue;
            }

            if (array_key_exists($this->slot($raw->record), $rejectedSlots)) {
                $kept[] = new KeptRecord($raw->record, KeptReason::PanelRecordNotSynchronized);
                continue;
            }

            $obsolete[$this->slot($raw->record)][] = $raw;
        }

        // A twin is surplus whatever Plesk has: it goes like an obsolete
        // record, unless its type and name are kept.
        foreach ($twins as $raw) {
            if (array_key_exists($this->slot($raw->record), $rejectedSlots)) {
                $kept[] = new KeptRecord($raw->record, KeptReason::PanelRecordNotSynchronized);
                continue;
            }

            $obsolete[$this->slot($raw->record)][] = $raw;
        }

        /** @var list<array{CloudflareDnsRecord, Record, bool}> $updates (the bool: format only) */
        $updates = [];
        $creates = [];

        foreach ($desiredByIdentity as $identity => $record) {
            if (array_key_exists($identity, $current)) {
                $existing = $current[$identity];

                $sameValue = $this->storedFingerprint($existing->record) === $this->storedFingerprint($record);

                if ($sameValue && !$existing->formatDrift) {
                    $unchanged++;
                } else {
                    // A record in an old notation is written again in the
                    // current one, although its value is the same.
                    $updates[] = [$existing, $record, $sameValue];
                }

                continue;
            }

            // A new value for a name and type that has an obsolete record is
            // written into that record, so the name never goes without one.
            $slot = $this->slot($record);

            if (($obsolete[$slot] ?? []) !== []) {
                $updates[] = [array_shift($obsolete[$slot]), $record, false];
                continue;
            }

            $creates[] = $record;
        }

        // Deletes go first: a host that changes between A/AAAA and CNAME
        // must be free before the new type is created (Cloudflare 81053).
        // A DS record needs the NS record of its name, so DS records are
        // deleted before and created after the other records.
        $deletions = array_merge(...array_values($obsolete));
        $isDs = static fn (CloudflareDnsRecord $raw): bool => $raw->record->type() === RecordType::DS;

        return [
            'deletions' => [
                ...array_values(array_filter($deletions, $isDs)),
                ...array_values(array_filter($deletions, static fn (CloudflareDnsRecord $raw): bool => !$isDs($raw))),
            ],
            'updates' => $updates,
            'creates' => [
                ...array_values(array_filter($creates, static fn (Record $record): bool => $record->type() !== RecordType::DS)),
                ...array_values(array_filter($creates, static fn (Record $record): bool => $record->type() === RecordType::DS)),
            ],
            'unchanged' => $unchanged,
            'failures' => $failures,
            'kept' => $kept,
            'unsupported' => $listing->unsupported,
        ];
    }

    private function fetchListing(ProviderZone $zone): CloudflareRecordListing
    {
        $records = [];
        $unsupported = [];
        $page = 1;

        do {
            $response = $this->request(
                'GET',
                sprintf('zones/%s/dns_records?per_page=100&page=%d', rawurlencode($zone->id->value), $page)
            );

            foreach ($response->result() as $item) {
                if (!is_array($item)) {
                    continue;
                }

                /** @var array<string, mixed> $item */
                try {
                    $records[] = new CloudflareDnsRecord(
                        CloudflarePayload::string($item, 'id'),
                        $this->recordMapper->toDomain($item),
                        $this->recordMapper->hasFormatDrift($item),
                    );
                } catch (InvalidArgumentException $exception) {
                    $unsupported[] = $this->unsupportedRecord($item, $exception);
                }
            }

            $page++;
        } while ($this->hasNextPage($response, $page));

        return new CloudflareRecordListing($records, new UnsupportedRecordCollection(...$unsupported));
    }

    /**
     * @param array<string, mixed> $item
     */
    private function unsupportedRecord(array $item, InvalidArgumentException $exception): UnsupportedRecord
    {
        $name = $item['name'] ?? null;
        $type = $item['type'] ?? null;

        return new UnsupportedRecord(
            RecordName::fromString(is_string($name) ? $name : 'invalid.invalid'),
            is_string($type) ? $type : 'UNKNOWN',
            $exception->getMessage(),
        );
    }

    private function createRecord(ProviderZone $zone, Record $record): void
    {
        $this->request(
            'POST',
            sprintf('zones/%s/dns_records', rawurlencode($zone->id->value)),
            $this->recordMapper->toPayload($record),
        );
    }

    private function updateRecord(ProviderZone $zone, string $recordId, Record $record): void
    {
        $this->request(
            'PATCH',
            sprintf('zones/%s/dns_records/%s', rawurlencode($zone->id->value), rawurlencode($recordId)),
            $this->recordMapper->toPayload($record),
        );
    }

    private function deleteRecord(ProviderZone $zone, string $recordId): void
    {
        $this->request(
            'DELETE',
            sprintf('zones/%s/dns_records/%s', rawurlencode($zone->id->value), rawurlencode($recordId)),
        );
    }

    /**
     * The fingerprint of a record as Cloudflare stores it. A proxied record
     * always has the automatic TTL there, whatever TTL the panel gives it.
     */
    private function storedFingerprint(Record $record): string
    {
        if (!$record->type()->isProxyable() || !$record->options->boolOr('proxied', false)) {
            return $record->fingerprint();
        }

        return sprintf('%s|%s|%s', $record->identityKey(), Ttl::auto()->fingerprint(), $record->options->fingerprint());
    }

    private function slot(Record $record): string
    {
        return $record->type()->value . '|' . $record->name->value;
    }

    /**
     * Why the provider keeps the record, or null when it is synchronized.
     *
     * @param list<string> $nameservers the provider's apex name servers and the panel's name-server host names
     */
    private function providerManagedReason(ProviderZone $zone, Record $record, array $nameservers): ?KeptReason
    {
        if ($record->type() === RecordType::NS && $zone->name->isApexOf($record->name)) {
            return KeptReason::ProviderNameserver;
        }

        if (($record instanceof ARecord || $record instanceof AaaaRecord) && in_array($record->name->value, $nameservers, true)) {
            return KeptReason::NameserverAddress;
        }

        return null;
    }

    /**
     * @param list<RecordFailure> $failures
     */
    private function recordFailure(ProviderException $exception, Record $record, array &$failures): void
    {
        if (!$this->isRecordFailure($exception)) {
            throw $exception;
        }

        $failures[] = new RecordFailure($record, $exception->getMessage(), false);
    }

    /**
     * Whether the provider refused this record, rather than the request as a
     * whole failing.
     */
    private function isRecordFailure(ProviderException $exception): bool
    {
        return !(
            $exception instanceof AuthenticationFailed
            || $exception instanceof AccessDenied
            || $exception instanceof RateLimited
            || $exception instanceof ProviderUnavailable
            || $exception->retryable
        );
    }

    /**
     * The record model measures a TXT value in strings of 255 bytes; quoted
     * strings end at a character and can need one more.
     */
    private function validateTxtLength(Record $record): void
    {
        if (!$record instanceof TxtRecord) {
            return;
        }

        $wireLength = CloudflareTxtContent::wireLength($record->text, CloudflareCapabilities::MAX_TXT_WIRE_LENGTH);

        if ($wireLength > CloudflareCapabilities::MAX_TXT_WIRE_LENGTH) {
            throw RecordTooLong::txt($wireLength, CloudflareCapabilities::MAX_TXT_WIRE_LENGTH, $this->providerId());
        }
    }

    private function hasNextPage(CloudflareResponse $response, int $nextPage): bool
    {
        $totalPages = $response->resultInfo()['total_pages'] ?? null;

        return is_int($totalPages) && $nextPage <= $totalPages;
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function request(string $method, string $path, ?array $body = null): CloudflareResponse
    {
        $options = [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->token->reveal(),
            ],
        ];

        if ($body !== null) {
            $options['json'] = $body;
        }

        try {
            $response = $this->http->request($method, $path, $options);
        } catch (NetworkExceptionInterface $exception) {
            // No response at all: the connection failed or timed out.
            throw new ProviderUnreachable('Cloudflare could not be reached: ' . $exception->getMessage(), true, $exception);
        } catch (GuzzleException $exception) {
            throw new ProviderUnavailable('Cloudflare request failed: ' . $exception->getMessage(), true, $exception);
        }

        $parsed = CloudflareResponse::fromPsrResponse($response);

        if (!$parsed->isSuccessful()) {
            throw $this->errorTranslator->translate($parsed);
        }

        return $parsed;
    }
}
