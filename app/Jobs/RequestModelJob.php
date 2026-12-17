<?php

namespace App\Jobs;

use App\Common\RequestHelper;
use App\Jobs\Base\BaseQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

class RequestModelJob extends BaseQueue
{
    public function __construct(
        private array $data,
        private string $prompt,
        private string $key,
        private string $user,
        private string $instructionId,
    ) {
        $this->onQueue('model');
    }

    public function handle(): void
    {
        $historyKey = "AI_Chat_History_{$this->data['chat_id']}_{$this->user}";
        $useHistory = $this->instructionId === 'chat';
        $history = $useHistory ? Cache::get($historyKey, []) : [];
        $input = [];
        foreach ($history as $round) {
            $input[] = ['role' => 'user', 'content' => $round['user']];
            $input[] = ['role' => 'assistant', 'content' => $round['assistant']];
        }
        $input[] = ['role' => 'user', 'content' => $this->prompt];
        $start = Carbon::now();
        try {
            $response = RequestHelper::getInstance(timeout: 60, retry: 1)
                ->baseUrl(config('openai.base_url'))
                ->withToken(config('openai.api_key'))
                ->post('responses', [
                    'model' => config('openai.model'),
                    'instructions' => config("openai.instructions.{$this->instructionId}"),
                    'input' => $input,
                    'tools' => $this->instructionId === 'ask' ? [
                        ['type' => 'web_search'],
                    ] : [],
                    'tool_choice' => $this->instructionId === 'ask' ? 'required' : 'none',
                    'user' => $this->user,
                    'max_output_tokens' => 256,
                    'reasoning' => ['effort' => $this->instructionId === 'ask' ? 'low' : 'none'],
                    'stream' => false,
                ]);
        } catch (Throwable) {
            $response = null;
        }
        $end = Carbon::now();
        if ($response === null || !$response->successful()) {
            $this->data['text'] = 'Model request failed.';
            EditMessageTextWithKeyJob::dispatch($this->data, $this->key)->onQueue('model-messages');
            return;
        }
        $result = $response->json();
        $text = '';
        if (($result['status'] ?? '') === 'completed' || (($result['status'] ?? '') === 'incomplete' && ($result['incomplete_details']['reason'] ?? '') === 'max_output_tokens')) {
            foreach ($result['output'] ?? [] as $item) {
                if (($item['type'] ?? '') !== 'message') {
                    continue;
                }
                foreach ($item['content'] ?? [] as $content) {
                    $text .= match ($content['type'] ?? '') {
                        'output_text' => $content['text'],
                        'refusal' => $content['refusal'],
                        default => '',
                    };
                }
            }
        }
        if ($text === '') {
            $text = 'Model response failed.';
        } else {
            if ($useHistory) {
                $history[] = ['user' => $this->prompt, 'assistant' => $text];
                $history = array_slice($history, -5);
                $length = 0;
                foreach ($history as $round) {
                    $length += mb_strlen($round['user']) + mb_strlen($round['assistant']);
                }
                while ($length > 512) {
                    $round = array_shift($history);
                    $length -= mb_strlen($round['user']) + mb_strlen($round['assistant']);
                }
                $expiresAt = Carbon::now(config('app.timezone'))->addMinutes(10);
                Cache::put($historyKey, $history, $expiresAt);
            }
            $inputTokens = $result['usage']['input_tokens'] ?? '-';
            $outputTokens = $result['usage']['output_tokens'] ?? '-';
            $totalTokens = $result['usage']['total_tokens'] ?? '-';
            $cacheHitTokens = $result['usage']['input_tokens_details']['cached_tokens'] ?? $result['usage']['prompt_cache_hit_tokens'] ?? '-';
            $cacheMissTokens = $result['usage']['prompt_cache_miss_tokens'] ?? ($inputTokens !== '-' && $cacheHitTokens !== '-' ? $inputTokens - $cacheHitTokens : '-');
            $duration = number_format($start->diffInSeconds($end), 2);
            $text .= "\n\nToken 用量：输入 $inputTokens";
            if ($this->instructionId === 'ask') {
                $reasoningTokens = $result['usage']['output_tokens_details']['reasoning_tokens'] ?? '-';
                $text .= " / 推理 $reasoningTokens";
            }
            $text .= " / 输出 $outputTokens / 合计 $totalTokens";
            $text .= "\nToken 缓存：命中 $cacheHitTokens / 未命中 $cacheMissTokens";
            if ($this->instructionId === 'ask') {
                $searchCount = $result['usage']['server_tool_use']['tool_search'] ?? 0;
                $fetchCount = $result['usage']['server_tool_use']['tool_fetch'] ?? 0;
                $text .= "\n网页工具：搜索 $searchCount 次 / 抓取 $fetchCount 次";
            }
            $text .= "\n请求耗时：$duration 秒";
            if ($useHistory) {
                $rounds = count($history);
                $expires = $expiresAt->format('Y-m-d H:i:s');
                $text .= "\n上下文：$rounds/5 轮，$length/512 字符";
                $text .= "\n到期：$expires";
            }
        }
        $this->data['text'] = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        EditMessageTextWithKeyJob::dispatch($this->data, $this->key)->onQueue('model-messages');
    }
}
