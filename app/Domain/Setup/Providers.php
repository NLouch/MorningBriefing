<?php

declare(strict_types=1);

namespace MorningBrief\Domain\Setup;

/** The provider roles setup covers. Model IDs are never fixed here. */
final class Providers
{
    /** @var array<string, array{label:string,adapter:string,env:string,field:string}> */
    public const CREDENTIALS = [
        'openai' => ['label' => 'OpenAI API key', 'adapter' => 'openai', 'env' => 'OPENAI_API_KEY', 'field' => 'api_key'],
        'elevenlabs' => ['label' => 'ElevenLabs API key', 'adapter' => 'elevenlabs', 'env' => 'ELEVENLABS_API_KEY', 'field' => 'api_key'],
        'brave' => ['label' => 'Brave Search API key', 'adapter' => 'brave', 'env' => 'BRAVE_SEARCH_API_KEY', 'field' => 'api_key'],
        'cloudconvert' => ['label' => 'CloudConvert API key', 'adapter' => 'cloudconvert', 'env' => 'CLOUDCONVERT_API_KEY', 'field' => 'api_key'],
        'transloadit_key' => ['label' => 'Transloadit auth key', 'adapter' => 'transloadit', 'env' => 'TRANSLOADIT_KEY', 'field' => 'key'],
        'transloadit_secret' => ['label' => 'Transloadit auth secret', 'adapter' => 'transloadit', 'env' => 'TRANSLOADIT_SECRET', 'field' => 'secret'],
        'metoffice' => ['label' => 'Met Office API key', 'adapter' => 'metoffice', 'env' => 'METOFFICE_API_KEY', 'field' => 'api_key'],
        'smtp' => ['label' => 'SMTP password', 'adapter' => 'smtp', 'env' => 'SMTP_PASSWORD', 'field' => 'password'],
    ];

    /**
     * Each billable role maps to a provider_profiles kind.
     *
     * @var array<string, array{label:string,kind:string,adapter:string,credentials:list<string>,model_key:?string,config_model:?string,meter:?string,unit:?string,quantity:int,paid:bool}>
     */
    public const ROLES = [
        'research' => ['label' => 'OpenAI research', 'kind' => 'llm', 'adapter' => 'openai', 'credentials' => ['openai'], 'model_key' => 'model', 'config_model' => 'research_model', 'meter' => 'tokens', 'unit' => 'tokens', 'quantity' => 1_000_000, 'paid' => true],
        'script' => ['label' => 'OpenAI script', 'kind' => 'llm', 'adapter' => 'openai', 'credentials' => ['openai'], 'model_key' => 'script_model', 'config_model' => 'script_model', 'meter' => 'tokens', 'unit' => 'tokens', 'quantity' => 1_000_000, 'paid' => true],
        'image' => ['label' => 'OpenAI image', 'kind' => 'image', 'adapter' => 'openai', 'credentials' => ['openai'], 'model_key' => 'model', 'config_model' => 'image_model', 'meter' => 'images', 'unit' => 'images', 'quantity' => 1, 'paid' => true],
        'tts' => ['label' => 'ElevenLabs voices', 'kind' => 'tts', 'adapter' => 'elevenlabs', 'credentials' => ['elevenlabs'], 'model_key' => 'model', 'config_model' => 'model', 'meter' => 'characters', 'unit' => 'characters', 'quantity' => 1000, 'paid' => true],
        'search' => ['label' => 'Brave Search', 'kind' => 'search', 'adapter' => 'brave', 'credentials' => ['brave'], 'model_key' => null, 'config_model' => null, 'meter' => 'searches', 'unit' => 'searches', 'quantity' => 1000, 'paid' => true],
        'cloudconvert' => ['label' => 'CloudConvert assembly', 'kind' => 'assembler', 'adapter' => 'cloudconvert', 'credentials' => ['cloudconvert'], 'model_key' => null, 'config_model' => null, 'meter' => 'credits', 'unit' => 'credits', 'quantity' => 1000, 'paid' => true],
        'transloadit' => ['label' => 'Transloadit assembly', 'kind' => 'assembler_fallback', 'adapter' => 'transloadit', 'credentials' => ['transloadit_key', 'transloadit_secret'], 'model_key' => null, 'config_model' => null, 'meter' => 'megabytes', 'unit' => 'MB', 'quantity' => 1000, 'paid' => true],
        'weather' => ['label' => 'Met Office weather', 'kind' => 'weather', 'adapter' => 'metoffice', 'credentials' => ['metoffice'], 'model_key' => null, 'config_model' => null, 'meter' => null, 'unit' => null, 'quantity' => 1, 'paid' => false],
        'smtp' => ['label' => 'SMTP notifications', 'kind' => 'notify', 'adapter' => 'smtp', 'credentials' => ['smtp'], 'model_key' => null, 'config_model' => null, 'meter' => null, 'unit' => null, 'quantity' => 1, 'paid' => false],
    ];

    /** Example model IDs offered as suggestions only. Any valid ID can be entered. */
    public const SUGGESTED_MODELS = [
        'research' => ['gpt-6.2-sol', 'gpt-6.1-terra', 'gpt-6-luna'],
        'script' => ['gpt-6.2-sol', 'gpt-6.1-terra', 'gpt-6-luna'],
        'image' => ['gpt-image-2.6-flare', 'gpt-image-2.6-sunburst'],
        'tts' => ['eleven_v4', 'eleven_v4_turbo'],
    ];

    public static function validId(string $id): bool
    {
        return preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/-]{0,79}$#', $id) === 1;
    }
}
