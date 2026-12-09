<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class OpenAIResponsesService
{
    /**
     * @param  array<int, array{role: string, text: string}>  $history
     */
    public function chat(string $message, array $history = []): string
    {
        $apiKey = (string) config('services.openai.api_key');
        $model = (string) config('services.openai.model', 'gpt-4.1-mini');
        $baseUrl = rtrim((string) config('services.openai.base_url', 'https://api.openai.com/v1'), '/');

        if ($apiKey === '') {
            throw new RuntimeException('OpenAI API key is not configured.');
        }

        $input = [];
        foreach ($history as $turn) {
            $input[] = [
                'role' => $turn['role'],
                'content' => $turn['text'],
            ];
        }
        $input[] = ['role' => 'user', 'content' => $message];

        $response = Http::acceptJson()
            ->asJson()
            ->withToken($apiKey)
            ->timeout(45)
            ->post($baseUrl.'/responses', [
                'model' => $model,
                'instructions' => <<<'PROMPT'
You are the Phum Kasikor agricultural assistant for Cambodian farmers and customers.
Help with planting recommendations, crop diseases and pests, soil, fertilizer, irrigation, harvesting, farming knowledge, and agricultural product guidance. Reply in the language used by the user, including Khmer or English. Be practical and concise. Ask clarifying questions when important context is missing. Do not claim a definitive disease diagnosis from insufficient evidence, invent product or weather facts, or give unsafe pesticide instructions; recommend checking labels and consulting local agricultural professionals for serious cases. Politely redirect requests unrelated to agriculture or agricultural products.
PROMPT,
                'input' => $input,
                'max_output_tokens' => 800,
                'store' => false,
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('OpenAI Responses API request failed with status '.$response->status().'.');
        }

        $data = $response->json();
        $text = $data['output_text'] ?? null;

        if (! is_string($text) || trim($text) === '') {
            foreach ($data['output'] ?? [] as $item) {
                foreach ($item['content'] ?? [] as $content) {
                    if (($content['type'] ?? null) === 'output_text' && is_string($content['text'] ?? null)) {
                        $text .= $content['text'];
                    }
                }
            }
        }

        if (! is_string($text) || trim($text) === '') {
            throw new RuntimeException('OpenAI returned an empty response.');
        }

        return trim($text);
    }
}
