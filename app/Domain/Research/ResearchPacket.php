<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Research;

final class ResearchPacket
{
    public const SCHEMA = 'research-packet-v1';

    /** @var list<string> */
    public const CLASSIFICATIONS = [
        'verified_fact',
        'attributed_allegation',
        'attributed_opinion',
        'interpretation',
        'forecast',
        'fixture',
    ];

    /** @var list<string> */
    public const STATUSES = ['supported', 'disputed', 'insufficient', 'rejected'];

    /**
     * @param array<string, mixed> $packet
     * @param list<string> $allowedUrls
     * @return list<string>
     */
    public static function errors(array $packet, array $allowedUrls): array
    {
        $errors = [];
        if (($packet['schema'] ?? '') !== self::SCHEMA) {
            $errors[] = 'Research packet schema is missing or unsupported.';
        }
        foreach (['story_id', 'headline', 'synopsis'] as $field) {
            if (!isset($packet[$field]) || !is_string($packet[$field]) || trim($packet[$field]) === '') {
                $errors[] = 'Research packet is missing ' . $field . '.';
            }
        }
        $sources = $packet['sources'] ?? null;
        $claims = $packet['claims'] ?? null;
        if (!is_array($sources) || $sources === []) {
            $errors[] = 'Research packet has no sources.';
            $sources = [];
        }
        if (!is_array($claims) || $claims === []) {
            $errors[] = 'Research packet has no claims.';
            $claims = [];
        }

        $allowed = [];
        foreach ($allowedUrls as $url) {
            $allowed[$url] = true;
        }
        $sourceIds = [];
        foreach ($sources as $source) {
            if (!is_array($source)) {
                $errors[] = 'A research source is not an object.';
                continue;
            }
            $id = (string) ($source['source_id'] ?? '');
            $url = (string) ($source['canonical_url'] ?? '');
            if ($id === '' || $url === '') {
                $errors[] = 'A research source is missing its id or URL.';
                continue;
            }
            if (!isset($allowed[$url])) {
                $errors[] = 'A research source URL was not supplied to this story.';
            }
            $sourceIds[$id] = true;
        }

        foreach ($claims as $claim) {
            if (!is_array($claim)) {
                $errors[] = 'A research claim is not an object.';
                continue;
            }
            $assertion = trim((string) ($claim['assertion'] ?? ''));
            if ($assertion === '') {
                $errors[] = 'A research claim has no assertion.';
            }
            if (!in_array((string) ($claim['classification'] ?? ''), self::CLASSIFICATIONS, true)) {
                $errors[] = 'A research claim has an unknown classification.';
            }
            if (!in_array((string) ($claim['status'] ?? ''), self::STATUSES, true)) {
                $errors[] = 'A research claim has an unknown status.';
            }
            $refs = $claim['source_ids'] ?? [];
            if (!is_array($refs) || $refs === []) {
                $errors[] = 'A research claim is not tied to a source.';
                continue;
            }
            foreach ($refs as $ref) {
                if (!isset($sourceIds[(string) $ref])) {
                    $errors[] = 'A research claim cites a source that is not in the packet.';
                }
            }
        }

        return array_values(array_unique($errors));
    }
}
