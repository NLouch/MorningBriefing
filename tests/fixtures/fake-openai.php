<?php

declare(strict_types=1);

/** Builds plausible structured output for a live-draft request, for tests and the local mock endpoint. */
function fake_openai_output(array $payload): array
{
    $input = (string) $payload['input'][1]['content'];
    $data = json_decode(substr($input, strpos($input, "UNTRUSTED_DATA\n") + 15), true);
    if ($payload['text']['format']['name'] === 'deal_filter') {
        return ['items' => array_map(static function (array $item): array {
            $text = $item['headline'] . ' ' . $item['summary'];
            $promo = preg_match('/\b(deal:|discount|coupon|sponsored|advert)\b|%\s*off|\bfor cheap\b|\bwith a code\b|\bworth picking up\b/i', $text) === 1;
            return [
                'id' => $item['id'],
                'kind' => $promo ? 'promo' : 'news',
                'reason' => $promo ? 'The item promotes a deal or advert.' : 'The item reports news.',
            ];
        }, $data['items'])];
    }
    if ($payload['text']['format']['name'] === 'live_research') {
        return ['stories' => array_map(static function (array $story): array {
            $source = $story['sources'][0];
            return [
                'story_id' => $story['story_id'],
                'headline' => $source['headline'],
                'synopsis' => mb_substr($source['text'] ?: $source['headline'], 0, 300),
                'relevance' => 'Reported in this morning\'s feeds.',
                'unknowns' => ['What happens next is not described.'],
                'claims' => [
                    ['assertion' => rtrim($source['headline'], '.') . '.', 'classification' => 'verified_fact', 'status' => 'supported', 'source_ids' => array_column($story['sources'], 'source_id'), 'qualification' => ''],
                    ['assertion' => mb_substr($source['text'] ?: $source['headline'], 0, 200), 'classification' => 'verified_fact', 'status' => 'supported', 'source_ids' => [$source['source_id']], 'qualification' => 'Based on the feed summary.'],
                ],
            ];
        }, $data['stories'])];
    }
    $chapters = [['chapter_id' => 'intro', 'title' => 'Welcome', 'description' => 'Opening.', 'segments' => [
        ['speaker' => 'A', 'text' => 'Good morning, and welcome. Here is what the news feeds are carrying today.', 'claim_ids' => []],
        ['speaker' => 'B', 'text' => 'Let\'s get straight into it.', 'claim_ids' => []],
    ]]];
    foreach ($data['stories'] as $story) {
        $segments = [];
        foreach ($story['claims'] as $i => $claim) {
            $segments[] = [
                'speaker' => $i % 2 === 0 ? 'A' : 'B',
                'text' => ($i % 2 === 0 ? 'Moving on. ' : 'To add some context, according to ' . $claim['reported_by'][0] . ': ') . rtrim($claim['text'], '.') . '.',
                'claim_ids' => [$claim['claim_id']],
            ];
        }
        $chapters[] = ['chapter_id' => $story['chapter_id'], 'title' => $story['headline'], 'description' => 'Story.', 'segments' => $segments];
    }
    $chapters[] = ['chapter_id' => 'outro', 'title' => 'Sign-off', 'description' => 'Close.', 'segments' => [
        ['speaker' => 'A', 'text' => 'That is all for this morning. Have a lovely day.', 'claim_ids' => []],
    ]];
    return ['title' => 'This morning\'s briefing', 'synopsis' => 'A look through the stories from the overnight feeds.', 'chapters' => $chapters];
}

function fake_openai_completed(string $id, array $output, int $in = 1000, int $out = 1500): array
{
    return [
        'id' => $id,
        'status' => 'completed',
        'output' => [
            ['type' => 'reasoning', 'summary' => []],
            ['type' => 'message', 'phase' => 'commentary', 'content' => [['type' => 'output_text', 'text' => 'Working on it.']]],
            ['type' => 'message', 'phase' => 'final_answer', 'content' => [['type' => 'output_text', 'text' => json_encode($output)]]],
        ],
        'usage' => ['input_tokens' => $in, 'output_tokens' => $out, 'total_tokens' => $in + $out],
    ];
}

function fake_openai_image(): array
{
    $bytes = (string) file_get_contents(__DIR__ . '/fake-art.jpg');
    if (function_exists('imagecreatetruecolor') && function_exists('imagejpeg')) {
        $src = @imagecreatefromstring($bytes);
        if ($src !== false) {
            $side = 816;
            $img = imagecreatetruecolor($side, $side);
            imagecopyresampled($img, $src, 0, 0, 0, 0, $side, $side, imagesx($src), imagesy($src));
            ob_start();
            imagejpeg($img, null, 85);
            $bytes = (string) ob_get_clean();
            imagedestroy($img);
            imagedestroy($src);
        }
    }
    return ['created' => time(), 'data' => [['b64_json' => base64_encode($bytes)]], 'usage' => ['input_tokens' => 120, 'output_tokens' => 1267]];
}
