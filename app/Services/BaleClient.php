<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class BaleClient
{
    public function token(): string
    {
        $file = config('rmm.bale.token_file');
        $token = $file && is_readable($file) ? trim((string) file_get_contents($file)) : (string) config('rmm.bale.token');
        if ($token === '') {
            throw new RuntimeException('Bale bot token is not configured');
        }

        return $token;
    }

    public function chatId(): string
    {
        return (string) config('rmm.bale.chat_id');
    }

    protected function url(string $method): string
    {
        return rtrim(config('rmm.bale.api'), '/').'/bot'.$this->token().'/'.$method;
    }

    public function call(string $method, array $params = []): array
    {
        $res = Http::timeout(60)->asForm()->post($this->url($method), $this->encodeMarkup($params));

        return $this->check($method, $res);
    }

    /** Long-poll for updates (offset = last update_id + 1). */
    public function getUpdates(int $offset, int $timeout = 25): array
    {
        $res = Http::timeout($timeout + 15)->asForm()->post($this->url('getUpdates'), array_filter([
            'offset' => $offset ?: null, 'timeout' => $timeout, 'limit' => 20,
        ]));

        return $this->check('getUpdates', $res);
    }

    public function reply(string $chatId, string $text, ?int $replyTo = null, ?array $markup = null): array
    {
        return $this->call('sendMessage', array_filter([
            'chat_id' => $chatId,
            'text' => mb_substr($text, 0, 4000),
            'reply_to_message_id' => $replyTo,
            'reply_markup' => $markup,
        ], fn ($value) => $value !== null));
    }

    public function sendMessage(string $text, ?string $chatId = null, ?array $markup = null): array
    {
        return $this->call('sendMessage', array_filter([
            'chat_id' => $chatId ?? $this->chatId(),
            'text' => mb_substr($text, 0, 4000),
            'reply_markup' => $markup,
        ], fn ($value) => $value !== null));
    }

    public function answerCallback(string $callbackId, ?string $text = null): array
    {
        return $this->call('answerCallbackQuery', array_filter([
            'callback_query_id' => $callbackId,
            'text' => $text,
        ], fn ($value) => $value !== null && $value !== ''));
    }

    public function setMyCommands(array $commands): array
    {
        return $this->call('setMyCommands', ['commands' => json_encode($commands, JSON_UNESCAPED_UNICODE)]);
    }

    /** $method: sendVideo|sendAudio|sendPhoto|sendDocument; $field: video|audio|photo|document */
    public function sendFile(string $method, string $field, string $path, string $caption, ?string $chatId = null, array $extra = []): array
    {
        $res = Http::timeout(600)
            ->attach($field, fopen($path, 'r'), basename($path))
            ->post($this->url($method), array_merge([
                'chat_id' => $chatId ?? $this->chatId(),
                'caption' => mb_substr($caption, 0, 1000),
            ], $extra));

        return $this->check($method, $res);
    }

    protected function encodeMarkup(array $params): array
    {
        if (isset($params['reply_markup']) && is_array($params['reply_markup'])) {
            $params['reply_markup'] = json_encode($params['reply_markup'], JSON_UNESCAPED_UNICODE);
        }

        return $params;
    }

    protected function check(string $method, $res): array
    {
        $json = $res->json() ?? [];
        if (! $res->successful() || ! ($json['ok'] ?? false)) {
            $desc = $json['description'] ?? mb_substr($res->body(), 0, 300);
            throw new RuntimeException("Bale {$method} failed (HTTP {$res->status()}): {$desc}");
        }

        return $json['result'] ?? [];
    }
}
