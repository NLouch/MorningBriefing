<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Security;

final class SsrfGuard
{
    /** @param (\Closure(string): list<string>)|null $resolver */
    public function __construct(private readonly ?\Closure $resolver = null)
    {
    }

    /** @return list<string> The validated addresses for the URL's host. */
    public function assertPublicHttpUrl(string $url): array
    {
        $host = $this->assertWellFormed($url);
        $ips = $this->resolve($host);
        if ($ips === []) {
            throw new \InvalidArgumentException('Host could not be resolved.');
        }
        foreach ($ips as $ip) {
            if ($this->isBlockedIp($ip)) {
                throw new \InvalidArgumentException('Private or reserved addresses are blocked.');
            }
        }
        return $ips;
    }

    /** Checks the URL shape without a DNS lookup and returns its host. */
    public function assertWellFormed(string $url): string
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            throw new \InvalidArgumentException('URL is not a valid HTTP(S) address.');
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new \InvalidArgumentException('Only HTTP(S) URLs are allowed.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new \InvalidArgumentException('URLs with embedded credentials are blocked.');
        }
        if (preg_match('/[\s\\\\]/', $url) === 1) {
            throw new \InvalidArgumentException('URL is not a valid HTTP(S) address.');
        }
        $host = strtolower(rtrim(trim($parts['host'], '[]'), '.'));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || $host === 'metadata.google.internal') {
            throw new \InvalidArgumentException('Local and metadata hosts are blocked.');
        }
        if (filter_var($host, FILTER_VALIDATE_IP) && $this->isBlockedIp($host)) {
            throw new \InvalidArgumentException('Private or reserved addresses are blocked.');
        }
        return $host;
    }

    public function isBlockedIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($ip);
            // 100.64.0.0/10 shared address space, and multicast 224.0.0.0/4.
            if (($long & 0xFFC00000) === 0x64400000 || ($long & 0xF0000000) === 0xE0000000) {
                return true;
            }
            return !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $packed = inet_pton($ip);
            if ($packed === false) {
                return true;
            }
            if ($ip === '::1' || str_starts_with(strtolower($ip), 'fc') || str_starts_with(strtolower($ip), 'fd') || str_starts_with(strtolower($ip), 'fe80')) {
                return true;
            }
            $first = ord($packed[0]);
            $second = ord($packed[1]);
            if ($first === 0xFF || ($first === 0xFE && ($second & 0xC0) === 0x80)) {
                return true;
            }
            // IPv4-mapped addresses are judged by their IPv4 part.
            if (substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
                return $this->isBlockedIp((string) inet_ntop(substr($packed, 12)));
            }
            // Only global unicast 2000::/3 is allowed, excluding 6to4 and Teredo tunnels.
            if (($first & 0xE0) !== 0x20 || ($first === 0x20 && ($second === 0x02 || ($second === 0x01 && $packed[2] === "\0" && $packed[3] === "\0")))) {
                return true;
            }
            return !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        }
        return true;
    }

    /** @return list<string> */
    private function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }
        if ($this->resolver !== null) {
            return ($this->resolver)($host);
        }
        $ips = [];
        $records = dns_get_record($host, DNS_A + DNS_AAAA) ?: [];
        foreach ($records as $record) {
            if (isset($record['ip'])) {
                $ips[] = $record['ip'];
            }
            if (isset($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }
        if ($ips === []) {
            $resolved = gethostbyname($host);
            if ($resolved !== $host) {
                $ips[] = $resolved;
            }
        }
        return $ips;
    }
}
