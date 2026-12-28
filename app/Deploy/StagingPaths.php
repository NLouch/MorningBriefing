<?php

declare(strict_types=1);

namespace MorningBrief\Deploy;

use InvalidArgumentException;

final class StagingPaths
{
    /**
     * @return array{holding: string, public: string, private: string, domain: string}
     */
    public static function fromHoldingPath(string $holdingPath): array
    {
        $holding = rtrim($holdingPath, '/');
        if ($holding === '' || str_contains($holding, '..') || str_contains($holding, '//') || str_starts_with($holding, '~')) {
            throw new InvalidArgumentException('Holding path must be a plain folder path.');
        }
        if (!preg_match('#^(.*)/public_html/projects/MorningBriefing$#', $holding, $matches)) {
            throw new InvalidArgumentException('Holding path must end with public_html/projects/MorningBriefing.');
        }
        $domain = $matches[1];
        if ($domain === '' || str_contains($domain, '..')) {
            throw new InvalidArgumentException('Could not derive the domain folder from the holding path.');
        }
        $public = $domain . '/public_html/projects/MorningBriefing-staging';
        $private = $domain . '/morning-brief/staging';
        if ($public === $holding) {
            throw new InvalidArgumentException('Staging public path must not be the holding folder.');
        }
        return [
            'holding' => $holding,
            'public' => $public,
            'private' => $private,
            'domain' => $domain,
        ];
    }
}
