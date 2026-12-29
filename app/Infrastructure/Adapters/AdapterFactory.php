<?php

declare(strict_types=1);

namespace MorningBrief\Infrastructure\Adapters;

use MorningBrief\Infrastructure\Http\SafeHttpClient;

final class AdapterFactory
{
    /** @param array<string, mixed> $config */
    public function __construct(
        private readonly array $config,
        private readonly SafeHttpClient $http = new SafeHttpClient(),
    ) {
    }

    public function feed(?string $fixtureXml = null): ProviderAdapter
    {
        $catalog = null;
        if ($fixtureXml === null && $this->useFixtures()) {
            $dir = (string) ($this->config['paths']['fixtures'] ?? '');
            $catalog = $dir !== '' ? new FixtureFeedCatalog($dir) : null;
        }
        return new RssFeedAdapter($this->http, new FeedParser(), $fixtureXml, $catalog);
    }

    /** Real public RSS/Atom fetching. This is the only live adapter a live-feed run may use. */
    public function liveFeed(): RssFeedAdapter
    {
        return new RssFeedAdapter($this->http, new FeedParser());
    }

    public function search(): ProviderAdapter
    {
        if ($this->useFixtures() || ($this->config['providers']['brave']['api_key'] ?? '') === '') {
            return new FixtureAdapter('search', ['items' => []]);
        }
        return new BraveSearchAdapter($this->http, (string) $this->config['providers']['brave']['api_key']);
    }

    public function llm(string $kind = 'research'): ProviderAdapter
    {
        $openai = $this->config['providers']['openai'];
        $model = $kind === 'script' ? (string) $openai['script_model'] : (string) $openai['research_model'];
        if ($this->useFixtures() || ($openai['api_key'] ?? '') === '' || $model === '') {
            return new FixtureAdapter('llm-' . $kind, ['json' => ['blocked' => true, 'reason' => 'fixture']]);
        }
        return new OpenAiAdapter($this->http, (string) $openai['api_key'], $model, $kind, (string) $openai['base_url']);
    }

    public function image(): ProviderAdapter
    {
        $openai = $this->config['providers']['openai'];
        if ($this->useFixtures() || ($openai['api_key'] ?? '') === '' || ($openai['image_model'] ?? '') === '') {
            return new FixtureAdapter('image', ['fallback' => true]);
        }
        return new OpenAiAdapter($this->http, (string) $openai['api_key'], (string) $openai['image_model'], 'image', (string) $openai['base_url']);
    }

    public function tts(): ProviderAdapter
    {
        $el = $this->config['providers']['elevenlabs'];
        if ($this->useFixtures() || ($el['api_key'] ?? '') === '' || ($el['model'] ?? '') === '') {
            return new FixtureAdapter('tts', ['audio' => false]);
        }
        return new ElevenLabsAdapter($this->http, (string) $el['api_key'], (string) $el['model']);
    }

    public function assembler(): ProviderAdapter
    {
        $cc = $this->config['providers']['cloudconvert'];
        if ($this->useFixtures() || ($cc['api_key'] ?? '') === '') {
            $tl = $this->config['providers']['transloadit'];
            if (!$this->useFixtures() && ($tl['key'] ?? '') !== '') {
                return new TransloaditAssembler($this->http, (string) $tl['key'], (string) $tl['secret']);
            }
            return new FixtureAdapter('assembler', ['assembly_verified' => false]);
        }
        return new CloudConvertAssembler($this->http, (string) $cc['api_key'], (string) $cc['region']);
    }

    public function weather(): ProviderAdapter
    {
        $mo = $this->config['providers']['metoffice'];
        if ($this->useFixtures() || ($mo['api_key'] ?? '') === '') {
            return new FixtureAdapter('weather', ['available' => false]);
        }
        return new MetOfficeAdapter($this->http, (string) $mo['api_key'], (string) $mo['latitude'], (string) $mo['longitude']);
    }

    public function notify(): ProviderAdapter
    {
        return new SmtpNotifier($this->config['providers']['smtp']);
    }

    public function useFixtures(): bool
    {
        return ($this->config['adapter_mode'] ?? '') === 'fixture'
            || ($this->config['mode'] ?? '') === 'test'
            || ($this->config['mode'] ?? '') === 'demo';
    }

    /** @return array<string, array<string, mixed>> */
    public function status(): array
    {
        $map = [
            'feed' => $this->feed(),
            'search' => $this->search(),
            'research' => $this->llm('research'),
            'script' => $this->llm('script'),
            'image' => $this->image(),
            'tts' => $this->tts(),
            'assembler' => $this->assembler(),
            'weather' => $this->weather(),
            'notify' => $this->notify(),
        ];
        $out = [];
        foreach ($map as $kind => $adapter) {
            $out[$kind] = [
                'identity' => $adapter->identity(),
                'model' => $adapter->model(),
                'credentials_present' => str_starts_with($adapter->identity(), 'fixture:') ? false : $adapter->credentialsPresent(),
                'fixture' => str_starts_with($adapter->identity(), 'fixture:'),
                'errors' => $adapter->validateConfig(),
                'capabilities' => $adapter->capabilities(),
            ];
        }
        return $out;
    }
}
