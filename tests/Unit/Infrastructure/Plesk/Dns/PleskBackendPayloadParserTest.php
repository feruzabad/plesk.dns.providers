<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Infrastructure\Plesk\Dns;

use JsonException;
use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Infrastructure\Plesk\Dns\PleskBackendPayloadParser;
use PleskExt\DnsProviders\Infrastructure\Plesk\Dns\PleskCommandType;

final class PleskBackendPayloadParserTest extends TestCase
{
    private PleskBackendPayloadParser $parser;

    protected function setUp(): void
    {
        $this->parser = new PleskBackendPayloadParser();
    }

    public function testParsesZoneAndPtrCommands(): void
    {
        $payload = $this->parser->parse(<<<'JSON'
[
  {
    "command": "update",
    "zone": {
      "name": "example.com.",
      "displayName": "example.com.",
      "soa": {
        "email": "admin@example.com",
        "status": 0,
        "type": "master",
        "ttl": 86400,
        "refresh": 10800,
        "retry": 3600,
        "expire": 1209600,
        "minimum": 10800,
        "serial": "2026110903",
        "serial_format": "YYYYMMDDNN"
      },
      "rr": [
        {
          "host": "www.example.com.",
          "displayHost": "www.example.com.",
          "type": "A",
          "displayValue": "192.0.2.10",
          "opt": "",
          "value": "192.0.2.10",
          "ttl": null
        },
        {
          "host": "example.com.",
          "displayHost": "example.com.",
          "type": "MX",
          "displayValue": "mail.example.com.",
          "opt": "10",
          "value": "mail.example.com.",
          "ttl": null
        },
        {
          "host": "_sip._tcp.example.com.",
          "displayHost": "_sip._tcp.example.com.",
          "type": "SRV",
          "displayValue": "sip.example.com.",
          "opt": "0 5 5060",
          "value": "sip.example.com.",
          "ttl": null
        },
        {
          "host": "example.com.",
          "displayHost": "example.com.",
          "type": "CAA",
          "displayValue": "letsencrypt.org",
          "opt": "0 issue",
          "value": "letsencrypt.org",
          "ttl": null
        },
        {
          "host": "_443._tcp.example.com.",
          "displayHost": "_443._tcp.example.com.",
          "type": "TLSA",
          "displayValue": "BBBB",
          "opt": "3 1 1",
          "value": "BBBB",
          "ttl": null
        },
        {
          "host": "example.com.",
          "displayHost": "example.com.",
          "type": "HTTPS",
          "displayValue": "example.com. alpn=h2",
          "opt": "1",
          "value": "example.com. alpn=h2",
          "ttl": null
        },
        {
          "host": "example.com.",
          "displayHost": "example.com.",
          "type": "NS",
          "displayValue": "ns1.example.com.",
          "opt": "",
          "value": "ns1.example.com.",
          "ttl": null
        },
        {
          "host": "example.com.",
          "displayHost": "example.com.",
          "type": "AXFR",
          "displayValue": "",
          "opt": "",
          "value": "",
          "ttl": null
        }
      ]
    }
  },
  {
    "command": "createPTRs",
    "ptr": {
      "ip_address": "192.0.2.10",
      "hostname": "example.com"
    }
  }
]
JSON);

        $zone = $payload->all()[0]->zone;
        $ptr = $payload->all()[1]->ptr;

        self::assertCount(2, $payload);
        self::assertSame(PleskCommandType::Update, $payload->all()[0]->type);
        self::assertNotNull($zone);
        self::assertSame('example.com', $zone->name->value);
        self::assertCount(7, $zone->records);
        // The AXFR row is Plesk's transfer restriction, not a record.
        self::assertCount(0, $zone->unsupported);
        self::assertSame(PleskCommandType::CreatePtrs, $payload->all()[1]->type);
        self::assertNotNull($ptr);
        self::assertSame('192.0.2.10', $ptr->ipAddress);
    }

    public function testAReverseRecordIsNotARecordOfTheZone(): void
    {
        // Plesk keeps a domain's reverse records in its zone as PTR rows named
        // after the address, with the mask in "opt", and sends them as
        // createPTRs/deletePTRs as well. A PTR record inside the zone stays.
        $payload = $this->parser->parse(<<<'JSON'
[
  {
    "command": "update",
    "zone": {
      "name": "example.com.",
      "rr": [
        {"host": "192.0.2.10", "displayHost": "192.0.2.10", "type": "PTR",
         "displayValue": "example.com.", "opt": 24, "value": "example.com.", "ttl": null},
        {"host": "2001:db8::10", "displayHost": "2001:db8::10", "type": "PTR",
         "displayValue": "example.com.", "opt": "64", "value": "example.com.", "ttl": null},
        {"host": "alias.example.com.", "displayHost": "alias.example.com.", "type": "PTR",
         "displayValue": "target.example.net.", "opt": "", "value": "target.example.net.", "ttl": null}
      ]
    }
  }
]
JSON);

        $zone = $payload->all()[0]->zone;

        self::assertNotNull($zone);
        self::assertCount(1, $zone->records);
        self::assertSame('alias.example.com', $zone->records->all()[0]->name->value);
        self::assertCount(0, $zone->unsupported);
    }

    public function testSkipsACommandItCannotParseAndKeepsTheOthers(): void
    {
        $skipped = [];
        $payload = $this->parser->parse(
            <<<'JSON'
[
  {"command": "update", "zone": {"name": "bad_zone!name.", "rr": []}},
  {"command": "explode", "zone": {"name": "example.org.", "rr": []}},
  "not a command",
  {"command": "update", "zone": {"name": "example.com.", "rr": []}}
]
JSON,
            static function (\Throwable $exception) use (&$skipped): void {
                $skipped[] = $exception->getMessage();
            },
        );

        self::assertCount(1, $payload);
        self::assertSame('example.com', $payload->all()[0]->zone?->name->value);
        self::assertCount(3, $skipped);
    }

    public function testEmptyInputIsAnEmptyPayload(): void
    {
        self::assertTrue($this->parser->parse('')->isEmpty());
        self::assertTrue($this->parser->parse('[]')->isEmpty());
    }

    public function testRejectsInvalidJson(): void
    {
        $this->expectException(JsonException::class);

        $this->parser->parse('{');
    }
}
