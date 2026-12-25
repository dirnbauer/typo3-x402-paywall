<?php

declare(strict_types=1);

/*
 * This file is part of the TYPO3 extension "x402_paywall" by webconsulting.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 */

namespace Webconsulting\X402Paywall\Utility;

/**
 * Validates outbound URLs before server-side probes.
 */
final class HttpUrl
{
    /**
     * @param (callable(string): (list<string>|null))|null $hostResolver Optional host resolver override returning resolved IPs or null on resolver failure
     * @param (callable(string, int): (array<int, array<string, mixed>>|false))|null $dnsRecordLookup Optional per-family DNS lookup override for deterministic tests
     */
    public static function isAllowedOutboundHttpUrl(
        string $url,
        ?callable $hostResolver = null,
        ?callable $dnsRecordLookup = null,
    ): bool {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower(trim($parts['host'] ?? '', '[]'));

        if (($scheme !== 'http' && $scheme !== 'https') || $host === '') {
            return false;
        }

        if ($host === 'localhost' || $host === 'localhost.localdomain' || str_ends_with($host, '.localhost')) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return self::isPublicIp($host);
        }

        $resolvedAddresses = $hostResolver !== null
            ? $hostResolver($host)
            : self::resolveHost($host, $dnsRecordLookup);
        if ($resolvedAddresses === null || $resolvedAddresses === []) {
            return false;
        }

        foreach ($resolvedAddresses as $ipAddress) {
            if (!self::isPublicIp($ipAddress)) {
                return false;
            }
        }

        return true;
    }

    private static function isPublicIp(string $ipAddress): bool
    {
        return filter_var(
            $ipAddress,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) !== false;
    }

    /**
     * Resolves A and AAAA records for a host, failing closed (returning null)
     * whenever either family encounters a resolver error or emits an E_WARNING.
     * A valid empty answer ([]) for one family is allowed when the other family
     * resolves cleanly.
     *
     * @param (callable(string, int): (array<int, array<string, mixed>>|false))|null $dnsRecordLookup
     * @return list<string>|null
     */
    private static function resolveHost(string $host, ?callable $dnsRecordLookup = null): ?array
    {
        $lookup = $dnsRecordLookup ?? static fn(string $queryHost, int $type): array|false => dns_get_record($queryHost, $type);
        $addresses = [];
        $warningTriggered = false;

        set_error_handler(static function () use (&$warningTriggered): bool {
            $warningTriggered = true;

            return true;
        }, E_WARNING);

        try {
            foreach ([DNS_A, DNS_AAAA] as $recordType) {
                $records = $lookup($host, $recordType);
                if (!is_array($records) || $warningTriggered) {
                    return null;
                }
                foreach ($records as $record) {
                    foreach (['ip', 'ipv6'] as $key) {
                        if (isset($record[$key]) && is_scalar($record[$key])) {
                            $addresses[] = (string)$record[$key];
                        }
                    }
                }
            }
        } finally {
            restore_error_handler();
        }

        return array_values(array_unique($addresses));
    }
}
