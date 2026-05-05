<?php
class OpenAI {
    private string $apiKey;
    private string $model;

    //Конструктор класса
    public function __construct(string $apiKey, string $model) {
        $this->apiKey = $apiKey;
        $this->model  = $model;
    }

    //Отправка одиночного запроса к GPT
    public function ask(string $system, string $user, int $maxTokens = 1000): string {
        $response = $this->request([
            'model'      => $this->model,
            'max_tokens' => $maxTokens,
            'messages'   => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user',   'content' => $user],
            ],
        ]);

        return $response['choices'][0]['message']['content'] ?? '';
    }

    //Отправка запроса с историей сообщений
    public function askWithMessages(string $system, array $messages, int $maxTokens = 1000): string {
        $payload = [
            ['role' => 'system', 'content' => $system],
        ];

        foreach ($messages as $msg) {
            $payload[] = [
                'role'    => $msg['role'],
                'content' => $msg['content'],
            ];
        }

        $response = $this->request([
            'model'      => $this->model,
            'max_tokens' => $maxTokens,
            'messages'   => $payload,
        ]);

        return $response['choices'][0]['message']['content'] ?? '';
    }

    //Отправка запроса с изображением через GPT vision
    public function askWithImage(string $system, string $user, string $base64, string $mimeType, int $maxTokens = 800): string {
        $response = $this->request([
            'model'      => $this->model,
            'max_tokens' => $maxTokens,
            'messages'   => [
                ['role' => 'system', 'content' => $system],
                [
                    'role'    => 'user',
                    'content' => [
                        [
                            'type' => 'text',
                            'text' => $user,
                        ],
                        [
                            'type'      => 'image_url',
                            'image_url' => [
                                'url' => 'data:' . $mimeType . ';base64,' . $base64,
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        return $response['choices'][0]['message']['content'] ?? '';
    }

    //Выполнение HTTP запроса к OpenAI API
    private function request(array $payload): array {
        $ch = curl_init('https://api.openai.com/v1/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $this->apiKey,
            ],
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_TIMEOUT    => 60,
        ]);

        $response = curl_exec($ch);
        $error    = curl_error($ch);
        curl_close($ch);

        if ($error) {
            \Bitrix\Main\Diag\Debug::writeToFile(
                '[OpenAI] curl error: ' . $error,
                '',
                '/local/tools/ai_support/logs/ai_support.txt'
            );
            return [];
        }

        $data = json_decode($response, true);

        if (!empty($data['error'])) {
            \Bitrix\Main\Diag\Debug::writeToFile(
                '[OpenAI] API error: ' . json_encode($data['error']),
                '',
                '/local/tools/ai_support/logs/ai_support.txt'
            );
        }

        return $data ?? [];
    }
}