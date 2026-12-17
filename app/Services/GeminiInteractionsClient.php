<?php

namespace App\Services;

use App\Exceptions\WebsiteAiGenerationException;
use App\Exceptions\WebsiteAiUnavailableException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use JsonException;

class GeminiInteractionsClient
{
    private const MAX_ATTEMPTS = 3;

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     *
     * @throws WebsiteAiGenerationException
     * @throws WebsiteAiUnavailableException
     */
    public function generateJson(string $systemPrompt, string $userPrompt, array $schema): array
    {
        $apiKey = trim((string) config('seo.gemini.api_key'));
        if ($apiKey === '') {
            throw new WebsiteAiUnavailableException(
                'Google Gemini is not configured. Set GEMINI_API_KEY on the Laravel server.',
            );
        }

        try {
            $response = $this->sendWithOverloadRetry($apiKey, [
                'model' => config('seo.gemini.model', 'gemini-4-hydrogen'),
                'input' => $userPrompt,
                'system_instruction' => $systemPrompt,
                'response_format' => [
                    'type' => 'text',
                    'mime_type' => 'application/json',
                    'schema' => $schema,
                ],
                'store' => false,
            ]);
        } catch (ConnectionException $exception) {
            throw new WebsiteAiUnavailableException(
                'Google Gemini could not be reached. Check the Laravel server connection and timeout settings.',
                previous: $exception,
            );
        }

        if (! $response->successful()) {
            if (in_array($response->status(), [401, 403], true)) {
                throw new WebsiteAiUnavailableException(
                    'Google Gemini rejected the API key. Verify GEMINI_API_KEY on the Laravel server.',
                );
            }

            if ($response->status() === 404) {
                throw new WebsiteAiUnavailableException(
                    'Google Gemini could not find the configured model. Verify GEMINI_MODEL.',
                );
            }

            if ($response->status() === 503) {
                throw new WebsiteAiUnavailableException(
                    'Google Gemini is temporarily experiencing high demand. Try again shortly.',
                );
            }

            throw new WebsiteAiUnavailableException(
                'Google Gemini could not complete generation (HTTP '.$response->status().').',
            );
        }

        if ($response->json('status') !== 'completed') {
            throw new WebsiteAiGenerationException('Google Gemini did not complete the generation.');
        }

        $content = $this->outputText($response->json('steps'));
        if ($content === '') {
            throw new WebsiteAiGenerationException('Google Gemini returned an empty response.');
        }

        try {
            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new WebsiteAiGenerationException(
                'Google Gemini returned invalid structured content.',
                previous: $exception,
            );
        }

        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new WebsiteAiGenerationException('Google Gemini returned an invalid response shape.');
        }

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sendWithOverloadRetry(string $apiKey, array $payload): Response
    {
        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            $response = Http::connectTimeout(5)
                ->timeout(max(10, (int) config('seo.gemini.timeout', 120)))
                ->withOptions(['allow_redirects' => false])
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->post('https://generativelanguage.googleapis.com/v1beta/interactions', $payload);

            if (! in_array($response->status(), [429, 503], true) || $attempt === self::MAX_ATTEMPTS) {
                return $response;
            }

            $retryAfter = $response->header('Retry-After');
            $delaySeconds = is_string($retryAfter) && ctype_digit($retryAfter)
                ? min(5, (int) $retryAfter)
                : min(4, 2 ** ($attempt - 1));
            if ($delaySeconds > 0) {
                sleep($delaySeconds);
            }
        }

        throw new \LogicException('The Gemini retry loop ended without a response.');
    }

    private function outputText(mixed $steps): string
    {
        if (! is_array($steps)) {
            return '';
        }

        $text = '';
        foreach ($steps as $step) {
            if (! is_array($step) || ($step['type'] ?? null) !== 'model_output') {
                continue;
            }

            $contentBlocks = $step['content'] ?? [];
            if (! is_array($contentBlocks)) {
                continue;
            }

            foreach ($contentBlocks as $content) {
                if (is_array($content) && ($content['type'] ?? null) === 'text' && is_string($content['text'] ?? null)) {
                    $text .= $content['text'];
                }
            }
        }

        return trim($text);
    }
}
