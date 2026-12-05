<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Provider\Cloudflare;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Domain\ARecord;
use PleskExt\DnsProviders\Domain\CnameRecord;
use PleskExt\DnsProviders\Domain\DomainName;
use PleskExt\DnsProviders\Domain\DsRecord;
use PleskExt\DnsProviders\Domain\IpAddress;
use PleskExt\DnsProviders\Domain\KeptReason;
use PleskExt\DnsProviders\Domain\KeptRecord;
use PleskExt\DnsProviders\Domain\NameserverSet;
use PleskExt\DnsProviders\Domain\NsRecord;
use PleskExt\DnsProviders\Domain\ProviderAccountId;
use PleskExt\DnsProviders\Domain\ProviderZone;
use PleskExt\DnsProviders\Domain\ProviderZoneId;
use PleskExt\DnsProviders\Domain\RecordName;
use PleskExt\DnsProviders\Domain\RecordOptions;
use PleskExt\DnsProviders\Domain\RecordSet;
use PleskExt\DnsProviders\Domain\Secret;
use PleskExt\DnsProviders\Domain\Ttl;
use PleskExt\DnsProviders\Domain\TxtRecord;
use PleskExt\DnsProviders\Domain\UnsupportedRecord;
use PleskExt\DnsProviders\Domain\UnsupportedRecordCollection;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Domain\ZoneStatus;
use PleskExt\DnsProviders\Port\Exception\AuthenticationFailed;
use PleskExt\DnsProviders\Port\Exception\ProviderUnavailable;
use PleskExt\DnsProviders\Port\Exception\ProviderUnreachable;
use PleskExt\DnsProviders\Port\Exception\RateLimited;
use PleskExt\DnsProviders\Provider\Cloudflare\CloudflareClient;
use Psr\Http\Message\RequestInterface;
use Throwable;

final class CloudflareClientTest extends TestCase
{
    /** @var list<RequestInterface> */
    private array $requests = [];

    public function testVerifiesActiveToken(): void
    {
        $client = $this->client([
            $this->response(['success' => true, 'result' => ['status' => 'active']]),
        ]);

        $client->verifyCredentials();

        self::assertSame('GET', $this->requests[0]->getMethod());
        self::assertSame('/client/v4/user/tokens/verify', $this->requests[0]->getUri()->getPath());
    }

    public function testMapsAuthenticationFailure(): void
    {
        $client = $this->client([
            $this->response([
                'success' => false,
                'errors' => [['code' => 10000, 'message' => 'Authentication error']],
            ], 401),
            $this->response([
                'success' => false,
                'errors' => [['code' => 10000, 'message' => 'Not an account token']],
            ], 401),
        ]);

        $this->expectException(AuthenticationFailed::class);
        $this->expectExceptionMessage('Authentication error');

        $client->verifyCredentials();
    }

    public function testVerifiesAnAccountTokenWithinItsAccount(): void
    {
        $client = $this->client([
            $this->response([
                'success' => false,
                'errors' => [['code' => 1000, 'message' => 'Invalid API Token']],
            ], 401),
            $this->response(['success' => true, 'result' => ['id' => 'token-1', 'status' => 'active']]),
        ], 'cfat_test-token');

        $client->verifyCredentials();

        self::assertSame('/client/v4/user/tokens/verify', $this->requests[0]->getUri()->getPath());
        self::assertSame('/client/v4/accounts/account-1/tokens/verify', $this->requests[1]->getUri()->getPath());
    }

    public function testAsksForTheAccountOfAnAccountToken(): void
    {
        $client = $this->client([
            $this->response([
                'success' => false,
                'errors' => [['code' => 1000, 'message' => 'Invalid API Token']],
            ], 401),
        ], 'cfat_test-token', null);

        $this->expectException(AuthenticationFailed::class);
        $this->expectExceptionMessage('account API token');

        $client->verifyCredentials();
    }

    public function testMapsRateLimit(): void
    {
        $client = $this->client([
            $this->response([
                'success' => false,
                'errors' => [['code' => 10000, 'message' => 'Rate limited']],
            ], 429, ['Retry-After' => '30']),
        ]);

        try {
            $client->verifyCredentials();
            self::fail('Expected a rate-limit exception.');
        } catch (RateLimited $exception) {
            self::assertSame(30, $exception->retryAfterSeconds);
        }
    }

    public function testReportsAProviderThatDidNotAnswerAsUnreachable(): void
    {
        $client = $this->client([
            new ConnectException(
                'cURL error 28: Connection timed out after 10001 milliseconds',
                new Request('GET', 'https://api.cloudflare.com/client/v4/zones'),
            ),
        ]);

        $this->expectException(ProviderUnreachable::class);

        $client->findZone(ZoneName::fromString('example.com'));
    }

    public function testReportsAnyOtherFailedRequestAsUnavailableOnly(): void
    {
        $client = $this->client([
            new RequestException('The request was refused.', new Request('GET', 'https://api.cloudflare.com/client/v4/zones')),
        ]);

        try {
            $client->findZone(ZoneName::fromString('example.com'));
            self::fail('Expected a provider exception.');
        } catch (ProviderUnavailable $exception) {
            self::assertNotInstanceOf(ProviderUnreachable::class, $exception);
            self::assertTrue($exception->retryable);
        }
    }

    public function testListsZones(): void
    {
        $client = $this->client([
            $this->response([
                'success' => true,
                'result' => [$this->zonePayload('zone-1', 'example.com')],
                'result_info' => ['total_pages' => 1],
            ]),
        ]);

        $zones = $client->listZones();

        self::assertCount(1, $zones);
        self::assertSame('example.com', $zones->all()[0]->name->value);
        self::assertSame(ZoneStatus::Active, $zones->all()[0]->status);
        self::assertSame(['kristin.ns.cloudflare.com', 'paul.ns.cloudflare.com'], array_map(
            static fn (DomainName $name): string => $name->value,
            $zones->all()[0]->nameservers->all(),
        ));
    }

    public function testCreatesZoneWithAccount(): void
    {
        $client = $this->client([
            $this->response([
                'success' => true,
                'result' => $this->zonePayload('zone-2', 'new.example.com', 'pending'),
            ]),
        ]);

        $zone = $client->createZone(ProviderAccountId::fromString('account-1'), ZoneName::fromString('new.example.com'));

        self::assertSame('zone-2', $zone->id->value);
        self::assertSame(ZoneStatus::Pending, $zone->status);

        $request = $this->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/client/v4/zones', $request->getUri()->getPath());
        self::assertSame([
            'name' => 'new.example.com',
            'account' => ['id' => 'account-1'],
            'type' => 'full',
            'jump_start' => false,
        ], json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testSnapshotSeparatesUnsupportedRecords(): void
    {
        $client = $this->client([
            $this->response([
                'success' => true,
                'result' => [
                    $this->recordPayload('record-1', 'A', 'www.example.com', '192.0.2.10', 300),
                    [
                        'id' => 'record-2',
                        'type' => 'LOC',
                        'name' => 'example.com',
                        'content' => '52 22 23.000 N 4 53 32.000 E -2.00m',
                        'ttl' => 300,
                    ],
                ],
                'result_info' => ['total_pages' => 1],
            ]),
        ]);

        $snapshot = $client->snapshot($this->zone());

        self::assertCount(1, $snapshot->records);
        self::assertCount(1, $snapshot->unsupported);
        self::assertSame('LOC', $snapshot->unsupported->all()[0]->recordType);
    }

    public function testAppliesCreateUpdateDeleteDiff(): void
    {
        $client = $this->client([
            $this->response([
                'success' => true,
                'result' => [
                    $this->recordPayload('record-a', 'A', 'www.example.com', '192.0.2.10', 300),
                    $this->recordPayload('record-txt', 'TXT', '_dmarc.example.com', 'old', 300),
                ],
                'result_info' => ['total_pages' => 1],
            ]),
            $this->response(['success' => true, 'result' => []]),
            $this->response(['success' => true, 'result' => []]),
            $this->response(['success' => true, 'result' => []]),
        ]);

        $desired = RecordSet::fromRecords(
            new ARecord(
                RecordName::fromString('www.example.com'),
                Ttl::seconds(600),
                IpAddress::fromString('192.0.2.10'),
                RecordOptions::empty()->withBool('proxied', false),
            ),
            new CnameRecord(
                RecordName::fromString('alias.example.com'),
                Ttl::auto(),
                DomainName::fromString('www.example.com'),
                RecordOptions::empty()->withBool('proxied', false),
            ),
        );

        $result = $client->applyRecords($this->zone(), $desired);

        self::assertSame(1, $result->created);
        self::assertSame(1, $result->updated);
        self::assertSame(1, $result->deleted);
        self::assertSame(0, $result->unchanged);
        self::assertFalse($result->hasFailures());

        $methods = array_map(
            static fn (RequestInterface $request): string => $request->getMethod(),
            $this->requests,
        );
        self::assertSame(['GET', 'DELETE', 'PATCH', 'POST'], $methods);
    }

    public function testDeletesConflictingRecordBeforeCreatingNewType(): void
    {
        $client = $this->client([
            $this->response([
                'success' => true,
                'result' => [
                    $this->recordPayload('record-a', 'A', 'www.example.com', '192.0.2.1', 300),
                ],
                'result_info' => ['total_pages' => 1],
            ]),
            $this->response(['success' => true, 'result' => []]),
            $this->response(['success' => true, 'result' => []]),
        ]);

        $desired = RecordSet::fromRecords(new CnameRecord(
            RecordName::fromString('www.example.com'),
            Ttl::auto(),
            DomainName::fromString('example.com'),
            RecordOptions::empty()->withBool('proxied', false),
        ));

        $result = $client->applyRecords($this->zone(), $desired);

        self::assertSame(1, $result->created);
        self::assertSame(1, $result->deleted);
        self::assertFalse($result->hasFailures());
        self::assertSame(
            ['GET', 'DELETE', 'POST'],
            array_map(static fn (RequestInterface $request): string => $request->getMethod(), $this->requests),
        );
    }

    public function testUpdatesAChangedValueInPlace(): void
    {
        $client = $this->client([
            $this->response([
                'success' => true,
                'result' => [
                    $this->recordPayload('record-a', 'A', 'www.example.com', '192.0.2.10', 300),
                ],
                'result_info' => ['total_pages' => 1],
            ]),
            $this->response(['success' => true, 'result' => []]),
        ]);

        $desired = RecordSet::fromRecords(new ARecord(
            RecordName::fromString('www.example.com'),
            Ttl::seconds(300),
            IpAddress::fromString('192.0.2.20'),
            RecordOptions::empty()->withBool('proxied', false),
        ));

        $result = $client->applyRecords($this->zone(), $desired);

        self::assertSame(1, $result->updated);
        self::assertSame(0, $result->deleted);
        self::assertSame(0, $result->created);
        self::assertCount(2, $this->requests);
        self::assertSame('PATCH', $this->requests[1]->getMethod());
        self::assertSame('/client/v4/zones/zone-1/dns_records/record-a', $this->requests[1]->getUri()->getPath());
        self::assertStringContainsString('192.0.2.20', (string) $this->requests[1]->getBody());
    }

    public function testPairsChangedValuesAndDeletesTheRest(): void
    {
        $client = $this->client([
            $this->response([
                'success' => true,
                'result' => [
                    $this->recordPayload('record-1', 'A', 'www.example.com', '192.0.2.1', 300),
                    $this->recordPayload('record-2', 'A', 'www.example.com', '192.0.2.2', 300),
                    $this->recordPayload('record-3', 'A', 'www.example.com', '192.0.2.3', 300),
                ],
                'result_info' => ['total_pages' => 1],
            ]),
            $this->response(['success' => true, 'result' => []]),
            $this->response(['success' => true, 'result' => []]),
        ]);

        $record = static fn (string $ip): ARecord => new ARecord(
            RecordName::fromString('www.example.com'),
            Ttl::seconds(300),
            IpAddress::fromString($ip),
            RecordOptions::empty()->withBool('proxied', false),
        );

        $result = $client->applyRecords($this->zone(), RecordSet::fromRecords($record('192.0.2.2'), $record('192.0.2.9')));

        self::assertSame(1, $result->unchanged);
        self::assertSame(1, $result->updated);
        self::assertSame(1, $result->deleted);
        self::assertSame(0, $result->created);
        self::assertSame(
            ['GET', 'DELETE', 'PATCH'],
            array_map(static fn (RequestInterface $request): string => $request->getMethod(), $this->requests),
        );
    }

    public function testLeavesRecordsAtThePanelsNameserverNamesAlone(): void
    {
        $client = $this->client([
            $this->response([
                'success' => true,
                'result' => [
                    $this->recordPayload('record-ns1', 'A', 'ns1.example.com', '198.51.100.7', 300),
                ],
                'result_info' => ['total_pages' => 1],
            ]),
        ]);

        $result = $client->applyRecords($this->zone(), RecordSet::fromRecords(), ['ns1.example.com']);

        self::assertSame(0, $result->deleted);
        self::assertSame(['GET'], array_map(static fn (RequestInterface $request): string => $request->getMethod(), $this->requests));
    }

    public function testKeepsLiveRecordWhenItsReplacementIsRejected(): void
    {
        $client = $this->client([
            $this->response([
                'success' => true,
                'result' => [
                    $this->recordPayload('record-a', 'A', 'www.example.com', '192.0.2.10', 300),
                ],
                'result_info' => ['total_pages' => 1],
            ]),
        ]);

        // Cloudflare accepts a TTL of 1 (automatic) or 60 to 86400 seconds.
        $desired = RecordSet::fromRecords(new ARecord(
            RecordName::fromString('www.example.com'),
            Ttl::seconds(30),
            IpAddress::fromString('192.0.2.20'),
            RecordOptions::empty()->withBool('proxied', false),
        ));

        $result = $client->applyRecords($this->zone(), $desired);

        self::assertSame(0, $result->deleted);
        self::assertSame(0, $result->created);
        self::assertTrue($result->hasFailures());
        self::assertSame(
            ['GET'],
            array_map(static fn (RequestInterface $request): string => $request->getMethod(), $this->requests),
        );
    }

    public function testRemovesADelegationsDsRecordBeforeItsNsRecord(): void
    {
        // Cloudflare refuses a DS record without an NS record of the same name.
        $client = $this->client([
            $this->response([
                'success' => true,
                'result' => [
                    $this->recordPayload('record-ns', 'NS', 'deleg.example.com', 'ns1.example.net', 300),
                    $this->dsPayload('record-ds', 'deleg.example.com'),
                ],
                'result_info' => ['total_pages' => 1],
            ]),
            $this->response(['success' => true, 'result' => []]),
            $this->response(['success' => true, 'result' => []]),
        ]);

        $client->applyRecords($this->zone(), RecordSet::fromRecords());

        self::assertSame(
            ['/client/v4/zones/zone-1/dns_records/record-ds', '/client/v4/zones/zone-1/dns_records/record-ns'],
            array_map(static fn (RequestInterface $request): string => $request->getUri()->getPath(), array_slice($this->requests, 1)),
        );
    }

    public function testCreatesADelegationsNsRecordBeforeItsDsRecord(): void
    {
        $client = $this->client([
            $this->response(['success' => true, 'result' => [], 'result_info' => ['total_pages' => 1]]),
            $this->response(['success' => true, 'result' => []]),
            $this->response(['success' => true, 'result' => []]),
        ]);

        $client->applyRecords($this->zone(), RecordSet::fromRecords(
            new DsRecord(RecordName::fromString('deleg.example.com'), Ttl::auto(), 12345, 13, 2, str_repeat('0F', 32)),
            new NsRecord(RecordName::fromString('deleg.example.com'), Ttl::auto(), DomainName::fromString('ns1.example.net')),
        ));

        self::assertSame(
            ['NS', 'DS'],
            array_map(
                static function (RequestInterface $request): mixed {
                    $body = json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);

                    return is_array($body) ? ($body['type'] ?? null) : null;
                },
                array_slice($this->requests, 1),
            ),
        );
    }

    public function testLeavesAProxiedRecordWithAPanelTtlAlone(): void
    {
        // Cloudflare stores every proxied record with the automatic TTL.
        $client = $this->client([
            $this->response([
                'success' => true,
                'result' => [
                    ['id' => 'record-a', 'type' => 'A', 'name' => 'www.example.com', 'content' => '192.0.2.10', 'ttl' => 1, 'proxied' => true],
                ],
                'result_info' => ['total_pages' => 1],
            ]),
        ]);

        $desired = RecordSet::fromRecords(new ARecord(
            RecordName::fromString('www.example.com'),
            Ttl::seconds(3600),
            IpAddress::fromString('192.0.2.10'),
            RecordOptions::empty()->withBool('proxied', true),
        ));

        $result = $client->applyRecords($this->zone(), $desired);

        self::assertSame(1, $result->unchanged);
        self::assertSame(0, $result->updated);
        self::assertSame(
            ['GET'],
            array_map(static fn (RequestInterface $request): string => $request->getMethod(), $this->requests),
        );
    }

    public function testPlansTheChangesOfASynchronizationWithoutMakingThem(): void
    {
        $client = $this->client([
            $this->response([
                'success' => true,
                'result' => [
                    $this->recordPayload('record-a', 'A', 'www.example.com', '192.0.2.10', 300),
                    $this->recordPayload('record-txt', 'TXT', '_dmarc.example.com', 'old', 300),
                ],
                'result_info' => ['total_pages' => 1],
            ]),
        ]);

        $desired = RecordSet::fromRecords(
            new ARecord(
                RecordName::fromString('www.example.com'),
                Ttl::seconds(600),
                IpAddress::fromString('192.0.2.10'),
                RecordOptions::empty()->withBool('proxied', false),
            ),
            new CnameRecord(
                RecordName::fromString('alias.example.com'),
                Ttl::auto(),
                DomainName::fromString('www.example.com'),
                RecordOptions::empty()->withBool('proxied', false),
            ),
        );

        $plan = $client->planRecords($this->zone(), $desired);

        self::assertCount(1, $plan->creates);
        self::assertSame('alias.example.com', $plan->creates[0]->name->value);
        self::assertCount(1, $plan->updates);
        self::assertSame(300, $plan->updates[0]->current->ttl->seconds);
        self::assertSame(600, $plan->updates[0]->desired->ttl->seconds);
        self::assertFalse($plan->updates[0]->formatOnly);
        self::assertCount(1, $plan->deletions);
        self::assertSame('_dmarc.example.com', $plan->deletions[0]->name->value);
        self::assertSame(0, $plan->unchanged);
        self::assertSame(2, $plan->replacedCount());
        self::assertSame(
            ['GET'],
            array_map(static fn (RequestInterface $request): string => $request->getMethod(), $this->requests),
        );
    }

    public function testPlansAProxiedRecordWithAPanelTtlAsUnchanged(): void
    {
        $client = $this->client([
            $this->response([
                'success' => true,
                'result' => [
                    ['id' => 'record-a', 'type' => 'A', 'name' => 'www.example.com', 'content' => '192.0.2.10', 'ttl' => 1, 'proxied' => true],
                ],
                'result_info' => ['total_pages' => 1],
            ]),
        ]);

        $plan = $client->planRecords($this->zone(), RecordSet::fromRecords(new ARecord(
            RecordName::fromString('www.example.com'),
            Ttl::seconds(3600),
            IpAddress::fromString('192.0.2.10'),
            RecordOptions::empty()->withBool('proxied', true),
        )));

        self::assertSame(1, $plan->unchanged);
        self::assertSame([], $plan->updates);
    }

    public function testQuotesAnUnquotedTxtRecordOfTheSameValue(): void
    {
        $client = $this->client([
            $this->response([
                'success' => true,
                'result' => [
                    $this->recordPayload('record-txt', 'TXT', 'example.com', 'v=spf1 -all', 300),
                ],
                'result_info' => ['total_pages' => 1],
            ]),
            $this->response(['success' => true, 'result' => []]),
        ]);

        $result = $client->applyRecords($this->zone(), RecordSet::fromRecords($this->txt('example.com', 'v=spf1 -all')));

        self::assertSame(1, $result->updated);
        self::assertSame(0, $result->unchanged);
        self::assertSame('PATCH', $this->requests[1]->getMethod());
        self::assertSame('/client/v4/zones/zone-1/dns_records/record-txt', $this->requests[1]->getUri()->getPath());
        $body = json_decode((string) $this->requests[1]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame('"v=spf1 -all"', $body['content']);
    }

    public function testLeavesQuotedTxtRecordsOfTheSameValueAlone(): void
    {
        // Quoted content in another form than the extension writes is left
        // alone: comparing the text exactly would rewrite such records on
        // every synchronization. Cloudflare splits long values itself, and
        // others write escapes or split differently.
        $long = str_repeat('a', 300);
        $client = $this->client([
            $this->response([
                'success' => true,
                'result' => [
                    $this->recordPayload('record-spf', 'TXT', 'example.com', '"v=spf1 -all"', 300),
                    $this->recordPayload('record-dkim', 'TXT', 'mail._domainkey.example.com', '"' . str_repeat('a', 200) . '" "' . str_repeat('a', 100) . '"', 300),
                    $this->recordPayload('record-dmarc', 'TXT', '_dmarc.example.com', '"v=DMARC1\\059 p=none"', 300),
                ],
                'result_info' => ['total_pages' => 1],
            ]),
        ]);

        $result = $client->applyRecords($this->zone(), RecordSet::fromRecords(
            $this->txt('example.com', 'v=spf1 -all'),
            $this->txt('mail._domainkey.example.com', $long),
            $this->txt('_dmarc.example.com', 'v=DMARC1; p=none'),
        ));

        self::assertSame(3, $result->unchanged);
        self::assertSame(['GET'], array_map(static fn (RequestInterface $request): string => $request->getMethod(), $this->requests));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function listingOrders(): iterable
    {
        yield 'quoted first' => [['"v=spf1 -all"', 'v=spf1 -all']];
        yield 'unquoted first' => [['v=spf1 -all', '"v=spf1 -all"']];
    }

    /**
     * @param list<string> $contents
     */
    #[DataProvider('listingOrders')]
    public function testDeletesTheUnquotedTwinOfAQuotedTxtRecord(array $contents): void
    {
        $records = [];

        foreach ($contents as $content) {
            $records[] = $this->recordPayload($content[0] === '"' ? 'record-quoted' : 'record-unquoted', 'TXT', 'example.com', $content, 300);
        }

        $responses = [
            $this->response(['success' => true, 'result' => $records, 'result_info' => ['total_pages' => 1]]),
            $this->response(['success' => true, 'result' => ['id' => 'record-unquoted']]),
        ];
        $desired = RecordSet::fromRecords($this->txt('example.com', 'v=spf1 -all'));

        $plan = $this->client([$responses[0]])->planRecords($this->zone(), $desired);

        self::assertSame(1, $plan->unchanged);
        self::assertSame([], $plan->updates);
        self::assertCount(1, $plan->deletions);

        $result = $this->client($responses)->applyRecords($this->zone(), $desired);

        self::assertSame(1, $result->unchanged);
        self::assertSame(1, $result->deleted);
        // The plan read the zone once; the synchronization reads and deletes.
        self::assertSame(['GET', 'GET', 'DELETE'], array_map(static fn (RequestInterface $request): string => $request->getMethod(), $this->requests));
        self::assertSame('/client/v4/zones/zone-1/dns_records/record-unquoted', $this->requests[2]->getUri()->getPath());
    }

    public function testRefusesATxtValueThatIsTooLongAsItWouldBeWritten(): void
    {
        $client = $this->client([
            $this->response(['success' => true, 'result' => [], 'result_info' => ['total_pages' => 1]]),
        ]);

        // Within 4096 bytes split at 255 bytes, but the leading spaces need
        // quotes, and quoted strings end at a character: 4097 bytes.
        $result = $client->applyRecords($this->zone(), RecordSet::fromRecords(
            $this->txt('example.com', '  ' . str_repeat('ü', 2039)),
        ));

        self::assertSame(0, $result->created);
        self::assertCount(1, $result->failures);
        self::assertStringContainsString('4097', $result->failures->all()[0]->reason);
        self::assertSame(['GET'], array_map(static fn (RequestInterface $request): string => $request->getMethod(), $this->requests));
    }

    public function testARefusedQuotingLeavesTheRecordAsItIs(): void
    {
        $client = $this->client([
            $this->response([
                'success' => true,
                'result' => [
                    $this->recordPayload('record-txt', 'TXT', 'example.com', 'v=spf1 -all', 300),
                ],
                'result_info' => ['total_pages' => 1],
            ]),
            $this->response([
                'success' => false,
                'errors' => [['code' => 9999, 'message' => 'Refused for a reason of its own.']],
            ], 400),
        ]);

        $result = $client->applyRecords($this->zone(), RecordSet::fromRecords($this->txt('example.com', 'v=spf1 -all')));

        // The value at the provider is right; only its notation is old.
        self::assertFalse($result->hasFailures());
        self::assertSame(0, $result->updated);
        self::assertSame(1, $result->unchanged);
    }

    public function testAnUnquotedTxtRecordWithAnotherTtlIsARealChange(): void
    {
        $client = $this->client([
            $this->response([
                'success' => true,
                'result' => [
                    $this->recordPayload('record-txt', 'TXT', 'example.com', 'v=spf1 -all', 600),
                ],
                'result_info' => ['total_pages' => 1],
            ]),
        ]);

        $plan = $client->planRecords($this->zone(), RecordSet::fromRecords($this->txt('example.com', 'v=spf1 -all')));

        self::assertCount(1, $plan->updates);
        self::assertFalse($plan->updates[0]->formatOnly, 'Binding must confirm a TTL change.');
        self::assertSame(1, $plan->replacedCount());
    }

    public function testPlansQuotingATxtRecordAsAFormatOnlyUpdate(): void
    {
        $client = $this->client([
            $this->response([
                'success' => true,
                'result' => [
                    $this->recordPayload('record-txt', 'TXT', 'example.com', 'v=spf1 -all', 300),
                ],
                'result_info' => ['total_pages' => 1],
            ]),
        ]);

        $plan = $client->planRecords($this->zone(), RecordSet::fromRecords($this->txt('example.com', 'v=spf1 -all')));

        self::assertCount(1, $plan->updates);
        self::assertTrue($plan->updates[0]->formatOnly);
        self::assertSame(0, $plan->replacedCount());
    }

    public function testPlansWhatTheSynchronizationLeavesAlone(): void
    {
        $client = $this->client([
            $this->response([
                'success' => true,
                'result' => [
                    $this->recordPayload('record-ns', 'NS', 'example.com', 'kristin.ns.cloudflare.com', 86400),
                    $this->recordPayload('record-ns1', 'A', 'ns1.example.com', '198.51.100.7', 300),
                    $this->recordPayload('record-txt', 'TXT', '_dkim.example.com', '"v=DKIM1; p=old"', 300),
                    $this->recordPayload('record-sshfp', 'SSHFP', 'host.example.com', '1 1 abcdef', 300),
                ],
                'result_info' => ['total_pages' => 1],
            ]),
        ]);

        $unreadable = new UnsupportedRecordCollection(new UnsupportedRecord(
            RecordName::fromString('_dkim.example.com'),
            'TXT',
            'The value cannot be read.',
        ));

        $plan = $client->planRecords($this->zone(), RecordSet::fromRecords(), ['ns1.example.com'], $unreadable);

        self::assertTrue($plan->isInSync());
        self::assertSame(
            [
                ['NS', 'example.com', KeptReason::ProviderNameserver],
                ['A', 'ns1.example.com', KeptReason::NameserverAddress],
                ['TXT', '_dkim.example.com', KeptReason::PanelRecordNotSynchronized],
            ],
            array_map(
                static fn (KeptRecord $kept): array => [$kept->record->type()->value, $kept->record->name->value, $kept->reason],
                $plan->kept,
            ),
        );
        self::assertCount(1, $plan->unsupported);
        self::assertSame('SSHFP', $plan->unsupported->all()[0]->recordType);
    }

    public function testKeepsLiveRecordsOfAPanelRecordThatCannotBeRead(): void
    {
        $client = $this->client([
            $this->response([
                'success' => true,
                'result' => [
                    $this->recordPayload('record-txt', 'TXT', '_dkim.example.com', 'v=DKIM1; p=old', 300),
                ],
                'result_info' => ['total_pages' => 1],
            ]),
        ]);

        // Plesk holds a value for this name that the extension cannot read,
        // so the desired set has no TXT record there.
        $unreadable = new UnsupportedRecordCollection(new UnsupportedRecord(
            RecordName::fromString('_dkim.example.com'),
            'TXT',
            'The value cannot be read.',
        ));

        $result = $client->applyRecords($this->zone(), RecordSet::fromRecords(), [], $unreadable);

        self::assertSame(0, $result->deleted);
        self::assertSame(
            ['GET'],
            array_map(static fn (RequestInterface $request): string => $request->getMethod(), $this->requests),
        );
    }

    /**
     * @param list<Response|Throwable> $responses
     */
    private function client(array $responses, string $token = 'test-token', ?string $accountId = 'account-1'): CloudflareClient
    {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(function (callable $handler): callable {
            return function (RequestInterface $request, array $options) use ($handler): mixed {
                $this->requests[] = $request;

                return $handler($request, $options);
            };
        });

        return new CloudflareClient(
            new Client([
                'handler' => $stack,
                'http_errors' => false,
                'base_uri' => 'https://api.cloudflare.com/client/v4/',
            ]),
            Secret::fromString($token),
            $accountId === null ? null : ProviderAccountId::fromString($accountId),
        );
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     */
    private function response(array $body, int $status = 200, array $headers = []): Response
    {
        return new Response($status, $headers + ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function zonePayload(string $id, string $name, string $status = 'active'): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'status' => $status,
            'account' => ['id' => 'account-1'],
            'name_servers' => ['kristin.ns.cloudflare.com', 'paul.ns.cloudflare.com'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function recordPayload(string $id, string $type, string $name, string $content, int $ttl): array
    {
        return [
            'id' => $id,
            'type' => $type,
            'name' => $name,
            'content' => $content,
            'ttl' => $ttl,
            'proxied' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function dsPayload(string $id, string $name): array
    {
        return [
            'id' => $id,
            'type' => 'DS',
            'name' => $name,
            'content' => '12345 13 2 ' . str_repeat('0F', 32),
            'data' => ['key_tag' => 12345, 'algorithm' => 13, 'digest_type' => 2, 'digest' => str_repeat('0F', 32)],
            'ttl' => 300,
            'proxied' => false,
        ];
    }

    private function txt(string $name, string $text): TxtRecord
    {
        return new TxtRecord(RecordName::fromString($name), Ttl::seconds(300), $text);
    }

    private function zone(): ProviderZone
    {
        return new ProviderZone(
            ProviderZoneId::fromString('zone-1'),
            ZoneName::fromString('example.com'),
            ProviderAccountId::fromString('account-1'),
            ZoneStatus::Active,
            new NameserverSet(
                DomainName::fromString('kristin.ns.cloudflare.com'),
                DomainName::fromString('paul.ns.cloudflare.com'),
            ),
        );
    }
}
