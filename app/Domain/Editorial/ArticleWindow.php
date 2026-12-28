<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Editorial;

final class ArticleWindow
{
    public const CLOCK_TOLERANCE_SECONDS = 900;

    /**
     * @return array{start:\DateTimeImmutable,cutoff:\DateTimeImmutable}
     */
    public function resolve(
        \DateTimeImmutable $cutoffUtc,
        ?\DateTimeImmutable $lastSuccessfulCutoffUtc,
        int $firstRunHours = 24,
        int $catchUpCapHours = 72,
    ): array {
        $cutoff = $cutoffUtc->setTimezone(new \DateTimeZone('UTC'));
        $capStart = $cutoff->modify('-' . max(1, $catchUpCapHours) . ' hours');
        if ($lastSuccessfulCutoffUtc === null) {
            $start = $cutoff->modify('-' . max(1, $firstRunHours) . ' hours');
        } else {
            $start = $lastSuccessfulCutoffUtc->setTimezone(new \DateTimeZone('UTC'));
            if ($start < $capStart) {
                $start = $capStart;
            }
        }
        if ($start > $cutoff) {
            $start = $cutoff;
        }
        return ['start' => $start, 'cutoff' => $cutoff];
    }

    /**
     * @return array{accepted:bool,reason:?string,date_unverified:bool}
     */
    public function classify(?string $publishedAt, \DateTimeImmutable $start, \DateTimeImmutable $cutoff, \DateTimeImmutable $nowUtc): array
    {
        if ($publishedAt === null || trim($publishedAt) === '') {
            return ['accepted' => true, 'reason' => null, 'date_unverified' => true];
        }
        try {
            $published = (new \DateTimeImmutable($publishedAt, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Throwable) {
            return ['accepted' => true, 'reason' => null, 'date_unverified' => true];
        }
        $futureLimit = $nowUtc->setTimezone(new \DateTimeZone('UTC'))->modify('+' . self::CLOCK_TOLERANCE_SECONDS . ' seconds');
        if ($published > $futureLimit) {
            return ['accepted' => false, 'reason' => 'future_dated', 'date_unverified' => false];
        }
        if ($published > $cutoff) {
            return ['accepted' => false, 'reason' => 'after_cutoff', 'date_unverified' => false];
        }
        if ($published < $start) {
            return ['accepted' => false, 'reason' => 'outside_lookback', 'date_unverified' => false];
        }
        return ['accepted' => true, 'reason' => null, 'date_unverified' => false];
    }
}
