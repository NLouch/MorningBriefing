<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Editorial;

final class Exclusions
{
    /**
     * @param list<array{scope:string,pattern:string,match_type:string,enabled?:bool|int,reason?:string}> $rules
     * @return array{blocked:bool,reason:?string}
     */
    public function evaluate(string $haystack, array $rules): array
    {
        $text = mb_strtolower($haystack);
        foreach ($rules as $rule) {
            if (isset($rule['enabled']) && !(bool) $rule['enabled']) {
                continue;
            }
            $pattern = (string) $rule['pattern'];
            $type = (string) $rule['match_type'];
            $matched = match ($type) {
                'phrase', 'keyword' => str_contains($text, mb_strtolower($pattern)),
                'regex' => $this->safeRegex($pattern, $haystack),
                default => false,
            };
            if ($matched) {
                return ['blocked' => true, 'reason' => $rule['reason'] ?? 'Hard exclusion'];
            }
        }
        return ['blocked' => false, 'reason' => null];
    }

    private function safeRegex(string $pattern, string $haystack): bool
    {
        if (strlen($pattern) > 80) {
            return false;
        }
        $delimited = '/' . str_replace('/', '\/', $pattern) . '/iu';
        $result = @preg_match($delimited, $haystack);
        return $result === 1;
    }
}
