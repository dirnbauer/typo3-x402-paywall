<?php

declare(strict_types=1);

/*
 * This file is part of the TYPO3 extension "x402_paywall" by webconsulting.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 */

namespace Webconsulting\X402Paywall\Tests\Unit\Utility;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;
use Webconsulting\X402Paywall\Utility\HttpUrl;

final class HttpUrlTest extends UnitTestCase
{
    #[Test]
    public function allowsPublicHttpIp(): void
    {
        self::assertTrue(HttpUrl::isAllowedOutboundHttpUrl('https://93.184.216.34/premium'));
    }

    #[Test]
    public function rejectsNonHttpSchemes(): void
    {
        self::assertFalse(HttpUrl::isAllowedOutboundHttpUrl('file:///etc/passwd'));
        self::assertFalse(HttpUrl::isAllowedOutboundHttpUrl('ftp://93.184.216.34/'));
    }

    #[Test]
    public function rejectsLocalhostAndValidatesResolvedHostAddresses(): void
    {
        self::assertFalse(HttpUrl::isAllowedOutboundHttpUrl('http://localhost/premium'));
        self::assertFalse(HttpUrl::isAllowedOutboundHttpUrl('http://foo.localhost/premium'));
        self::assertFalse(HttpUrl::isAllowedOutboundHttpUrl('https://does-not-exist.invalid/premium', static fn(): array => []));
        self::assertFalse(HttpUrl::isAllowedOutboundHttpUrl('https://resolver-error.example.test/premium', static fn(): ?array => null));
        self::assertTrue(HttpUrl::isAllowedOutboundHttpUrl('https://public.example.test/premium', static fn(): array => ['93.184.216.34']));
        self::assertFalse(HttpUrl::isAllowedOutboundHttpUrl('https://internal.example.test/premium', static fn(): array => ['93.184.216.34', '10.0.0.5']));
    }

    #[Test]
    public function allowsSingleFamilyWhenOtherFamilyIsEmptyButFailsClosedOnPartialDnsFailure(): void
    {
        // IPv4-only host with valid empty AAAA answer is allowed.
        self::assertTrue(HttpUrl::isAllowedOutboundHttpUrl(
            'https://ipv4-only.example.test/premium',
            null,
            static fn(string $host, int $type): array => $type === DNS_A ? [['ip' => '93.184.216.34']] : [],
        ));

        // Partial-family resolver failure (AAAA returns false while A succeeds) must fail closed.
        self::assertFalse(HttpUrl::isAllowedOutboundHttpUrl(
            'https://partial-failure.example.test/premium',
            null,
            static fn(string $host, int $type): array|false => $type === DNS_A ? [['ip' => '93.184.216.34']] : false,
        ));

        // Partial-family resolver warning (native E_WARNING emitted during AAAA lookup) must fail closed.
        self::assertFalse(HttpUrl::isAllowedOutboundHttpUrl(
            'https://partial-warning.example.test/premium',
            null,
            static function (string $host, int $type): array {
                if ($type === DNS_A) {
                    return [['ip' => '93.184.216.34']];
                }
                // Trigger a native in-memory E_WARNING (like dns_get_record() on resolver failure).
                self::assertFalse(hex2bin('abc'));

                return [];
            },
        ));
    }

    #[Test]
    public function rejectsPrivateAndReservedIpRanges(): void
    {
        self::assertFalse(HttpUrl::isAllowedOutboundHttpUrl('http://127.0.0.1/status'));
        self::assertFalse(HttpUrl::isAllowedOutboundHttpUrl('http://10.0.0.1/status'));
        self::assertFalse(HttpUrl::isAllowedOutboundHttpUrl('http://192.168.0.10/status'));
        self::assertFalse(HttpUrl::isAllowedOutboundHttpUrl('http://169.254.169.254/latest/meta-data'));
        self::assertFalse(HttpUrl::isAllowedOutboundHttpUrl('http://[::1]/status'));
    }
}
