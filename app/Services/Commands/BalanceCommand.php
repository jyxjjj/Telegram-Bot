<?php

namespace App\Services\Commands;

use App\Common\RequestHelper;
use App\Jobs\SendMessageJob;
use App\Services\Base\BaseCommand;
use Longman\TelegramBot\Entities\Message;
use Longman\TelegramBot\Telegram;
use Throwable;

class BalanceCommand extends BaseCommand
{
    public string $name = 'balance';
    public string $description = 'Show the DeepSeek account balance';
    public string $usage = '/balance';
    public bool $admin = true;
    public bool $private = true;

    public function execute(Message $message, Telegram $telegram, int $updateId): void
    {
        $data = [
            'chat_id' => $message->getChat()->getId(),
            'reply_to_message_id' => $message->getMessageId(),
            'parse_mode' => '',
        ];
        $baseUrl = config('openai.base_url');
        $apiKey = config('openai.api_key');
        if ($baseUrl === '/' || !$apiKey) {
            $data['text'] = 'API base URL or key not configured.';
            SendMessageJob::dispatch($data);
            return;
        }
        try {
            $response = RequestHelper::getInstance(retry: 1)
                ->baseUrl($baseUrl)
                ->withToken($apiKey)
                ->get('user/balance');
            $result = $response->successful() ? $response->json() : null;
        } catch (Throwable) {
            $result = null;
        }
        if (!isset($result['is_available'], $result['balance_infos'])) {
            $data['text'] = 'DeepSeek 余额查询失败';
        } else {
            $data['text'] = 'DeepSeek 余额状态：' . ($result['is_available'] ? '可用' : '不可用');
            foreach ($result['balance_infos'] as $balance) {
                $data['text'] .= "\n\n可用余额：{$balance['total_balance']} {$balance['currency']}";
                $data['text'] .= "\n充值余额：{$balance['topped_up_balance']} {$balance['currency']}";
                $data['text'] .= "\n赠金余额：{$balance['granted_balance']} {$balance['currency']}";
            }
        }
        SendMessageJob::dispatch($data);
    }
}
