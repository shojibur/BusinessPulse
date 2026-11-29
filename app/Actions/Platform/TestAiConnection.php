<?php

namespace App\Actions\Platform;

use App\Models\PlatformAdmin;
use App\Services\AI\AiSettings;
use App\Services\AI\ChatRequest;
use App\Services\AI\Exceptions\ProviderException;
use App\Services\AI\Exceptions\RecoverableProviderException;
use App\Services\AI\OpenAiClient;
use App\Services\AI\SpeechRequest;
use App\Services\AI\TranscriptionRequest;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Sends one tiny request with the saved settings of one capability and reports a plain result. It proves the key, the
 * address and the model name work together. Nothing from the provider's answer is stored or shown, only a fixed
 * message. The transcription test uploads one second of generated silence (no real audio leaves the server).
 */
final class TestAiConnection
{
    public function __construct(private readonly OpenAiClient $client, private readonly PlatformAudit $audit) {}

    /**
     * @param  'text'|'transcription'|'speech'  $kind
     * @return array{ok: bool, message: string}
     */
    public function handle(PlatformAdmin $admin, string $kind = 'text'): array
    {
        $settings = app(AiSettings::class);
        $endpoint = match ($kind) {
            'transcription' => $settings->transcription(),
            'speech' => $settings->speech(),
            default => $settings->text(),
        };

        if (! $endpoint->configured()) {
            return ['ok' => false, 'message' => 'The '.$kind.' settings are incomplete: an address, an API key, a model'.($kind === 'speech' ? ' and a voice' : '').' are all needed.'];
        }

        try {
            $result = ['ok' => true, 'message' => match ($kind) {
                'transcription' => $this->transcription((string) $endpoint->model),
                'speech' => $this->speech(),
                default => $this->text(),
            }];
        } catch (RecoverableProviderException $e) {
            $result = ['ok' => false, 'message' => match ($e->errorCode()) {
                'rate_limited' => 'The provider is rate limiting this key. Try again in a minute.',
                'timeout' => 'The provider did not answer in time. Check the address and try again.',
                default => 'The provider had a temporary problem. Try again shortly.',
            }];
        } catch (ProviderException $e) {
            $result = ['ok' => false, 'message' => $e->errorCode() === 'invalid_response'
                ? match ($kind) {
                    'transcription' => 'The provider answered, but not in the OpenAI speech-to-text format. Check the address and the model name.',
                    'speech' => 'The provider answered, but not with MP3 audio. Check the address, the model and the voice.',
                    default => 'The provider answered, but not with the structured JSON this application needs. Check that the model supports structured output.',
                }
                : 'The provider rejected the request. Check the API key, the address and the model name.'];
        }

        $this->audit->record($admin, 'ai.connection_tested', null, ['ok' => $result['ok'], 'provider' => $endpoint->provider, 'kind' => $kind]);

        return $result;
    }

    private function text(): string
    {
        $this->client->chat(new ChatRequest(
            messages: [
                ['role' => 'system', 'content' => 'Reply with a JSON object only.'],
                ['role' => 'user', 'content' => 'Return {"ok": true}.'],
            ],
            schema: ['type' => 'object', 'additionalProperties' => false, 'required' => ['ok'], 'properties' => ['ok' => ['type' => 'boolean']]],
            briefId: 0,
            schemaName: 'connection_test',
            timeoutSeconds: 30,
        ));

        return 'The provider answered correctly. Briefs and task extraction will use these settings.';
    }

    private function transcription(string $model): string
    {
        $path = 'ai-test/'.Str::random(24).'.wav';
        Storage::disk('local')->put($path, $this->silentWav());

        try {
            $this->client->transcribe(new TranscriptionRequest(0, 'local', $path, 'test.wav', 'audio/wav', $model, 30));
        } finally {
            Storage::disk('local')->delete($path);
        }

        return 'The provider accepted the audio and answered. Recording uploads will be transcribed with these settings.';
    }

    private function speech(): string
    {
        $this->client->speech(new SpeechRequest(0, 'Connection test.'));

        return 'The provider returned audio. Spoken briefs will use these settings.';
    }

    /** One second of 8 kHz mono 8-bit silence. */
    private function silentWav(): string
    {
        $samples = 8000;

        return 'RIFF'.pack('V', 36 + $samples).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8).'data'.pack('V', $samples).str_repeat("\x80", $samples);
    }
}
