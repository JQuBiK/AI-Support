<?php
use Bitrix\Crm\ActivityTable;
use Bitrix\Main\Type\DateTime;

class Conversation {
    private OpenAI $ai;

    //Конструктор класса, инициализация AI и модулей
    public function __construct(OpenAI $ai) {
        $this->ai = $ai;
        \Bitrix\Main\Loader::includeModule('crm');
        \Bitrix\Main\Loader::includeModule('im');
        \Bitrix\Main\Loader::includeModule('imopenlines');
        \Bitrix\Main\Loader::includeModule('disk');
    }

    //Получение списка активностей менеджера за период
    public function getActivities(int $userId, string $dateFrom, string $dateTo): array {
        $dateFromObj = new DateTime($dateFrom . ' 00:00:00', 'Y-m-d H:i:s');
        $dateToObj   = new DateTime($dateTo . ' 23:59:59', 'Y-m-d H:i:s');

        $activities = ActivityTable::getList([
            'filter' => [
                'RESPONSIBLE_ID' => $userId,
                'TYPE_ID'        => [4, 6],
                '>=CREATED'      => $dateFromObj,
                '<=CREATED'      => $dateToObj,
            ],
            'select' => ['ID', 'SUBJECT', 'DIRECTION', 'CREATED', 'OWNER_ID', 'OWNER_TYPE_ID', 'DESCRIPTION', 'TYPE_ID', 'SETTINGS', 'STORAGE_ELEMENT_IDS'],
            'order'  => ['CREATED' => 'DESC'],
        ])->fetchAll();

        $result = [];
        foreach ($activities as $act) {
            $isChat  = $act['TYPE_ID'] == 6
                && strpos($act['SUBJECT'], 'Open Channel') !== false
                && (int)$act['DIRECTION'] === 1;

            $isEmail = $act['TYPE_ID'] == 4
                && (int)$act['DIRECTION'] === 1;

            if (!$isChat && !$isEmail) continue;

            $type = $isChat ? 'chat' : 'email';

            if ($isChat) {
                $preview = $this->getChatPreview($act['ID']);
            } else {
                $preview = mb_substr(strip_tags($act['DESCRIPTION']), 0, 100);
                $preview = preg_replace('/\s+/', ' ', $preview);
                $preview = trim($preview);
            }

            $ownerType = $act['OWNER_TYPE_ID'] == \CCrmOwnerType::Lead ? 'Лид' : 'Сделка';

            $storageIds = $act['STORAGE_ELEMENT_IDS'];
            if (is_string($storageIds)) {
                $storageIds = unserialize($storageIds);
            }
            $attachCount = is_array($storageIds) ? count($storageIds) : 0;

            $result[] = [
                'id'           => $act['ID'],
                'type'         => $type,
                'subject'      => $act['SUBJECT'],
                'date'         => $act['CREATED']->format('d.m.Y H:i'),
                'owner_id'     => $act['OWNER_ID'],
                'owner_type'   => $ownerType,
                'preview'      => $preview,
                'attach_count' => $attachCount,
            ];
        }

        return $result;
    }

    //Получение превью сообщений чата по ID активности
    private function getChatPreview(int $activityId): string {
        $conn    = \Bitrix\Main\Application::getConnection();
        $session = $conn->query(
            "SELECT CHAT_ID, START_ID, END_ID, USER_ID
             FROM b_imopenlines_session
             WHERE CRM_ACTIVITY_ID = " . (int)$activityId
        )->fetch();

        if (!$session) return '';

        $messages = $conn->query(
            "SELECT MESSAGE FROM b_im_message
             WHERE CHAT_ID = " . (int)$session['CHAT_ID'] . "
             AND ID BETWEEN " . (int)$session['START_ID'] . " AND " . (int)$session['END_ID'] . "
             AND AUTHOR_ID > 0
             AND MESSAGE NOT LIKE '%===%'
             ORDER BY ID ASC
             LIMIT 1"
        )->fetch();

        return $messages ? mb_substr($messages['MESSAGE'], 0, 100) : '';
    }

    //Получение полного содержимого переписки по ID активности
    public function getConversation(int $activityId): array {
        $activity = ActivityTable::getList([
            'filter' => ['ID' => $activityId],
            'select' => ['ID', 'SUBJECT', 'DESCRIPTION', 'TYPE_ID', 'DIRECTION', 'OWNER_ID', 'OWNER_TYPE_ID', 'RESPONSIBLE_ID', 'CREATED', 'SETTINGS', 'STORAGE_ELEMENT_IDS'],
        ])->fetch();

        if (!$activity) return ['error' => 'Активность не найдена'];

        $isChat = $activity['TYPE_ID'] == 6 && strpos($activity['SUBJECT'], 'Open Channel') !== false;

        if ($isChat) {
            $data       = $this->getChatMessages($activityId);
            $messages   = $data['messages'];
            $chatSource = $data['source'];
        } else {
            $messages   = $this->getEmailMessages($activity);
            $chatSource = 'email';
        }

        $storageIds = $activity['STORAGE_ELEMENT_IDS'];
        if (is_string($storageIds)) {
            $storageIds = unserialize($storageIds);
        }
        $attachments = $this->getAttachments($storageIds);

        return [
            'activity_id'    => $activityId,
            'type'           => $isChat ? 'chat' : 'email',
            'source'         => $chatSource,
            'subject'        => $activity['SUBJECT'],
            'owner_id'       => $activity['OWNER_ID'],
            'owner_type'     => $activity['OWNER_TYPE_ID'] == \CCrmOwnerType::Lead ? 'Лид' : 'Сделка',
            'owner_type_id'  => (int)$activity['OWNER_TYPE_ID'],
            'responsible_id' => (int)$activity['RESPONSIBLE_ID'],
            'messages'       => $messages,
            'attachments'    => $attachments,
        ];
    }

    //Получение списка вложений по массиву Disk ID
    private function getAttachments($storageElementIds): array {
        if (is_string($storageElementIds)) {
            $storageElementIds = unserialize($storageElementIds);
        }
        if (empty($storageElementIds) || !is_array($storageElementIds)) return [];

        $result = [];
        foreach ($storageElementIds as $diskId) {
            $file = \Bitrix\Disk\File::getById($diskId);
            if (!$file) continue;

            $fileId   = $file->getFileId();
            $fileInfo = \CFile::GetByID($fileId)->Fetch();
            if (!$fileInfo) continue;

            $path = \CFile::GetPath($fileId);
            $ext  = strtolower($file->getExtension());

            $result[] = [
                'disk_id'  => $diskId,
                'file_id'  => $fileId,
                'name'     => $file->getName(),
                'size'     => $file->getSize(),
                'ext'      => $ext,
                'url'      => $path,
                'abs_path' => $_SERVER['DOCUMENT_ROOT'] . $path,
                'is_image' => in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp']),
                'is_pdf'   => $ext === 'pdf',
            ];
        }

        return $result;
    }

    //Получение сообщений чата открытых линий по ID активности
    private function getChatMessages(int $activityId): array {
        $conn    = \Bitrix\Main\Application::getConnection();
        $session = $conn->query(
            "SELECT CHAT_ID, START_ID, END_ID, USER_ID, OPERATOR_ID, SOURCE
             FROM b_imopenlines_session
             WHERE CRM_ACTIVITY_ID = " . (int)$activityId
        )->fetch();

        if (!$session) return ['messages' => [], 'source' => ''];

        $rows = $conn->query(
            "SELECT ID, AUTHOR_ID, DATE_CREATE, MESSAGE
             FROM b_im_message
             WHERE CHAT_ID = " . (int)$session['CHAT_ID'] . "
             AND ID BETWEEN " . (int)$session['START_ID'] . " AND " . (int)$session['END_ID'] . "
             AND AUTHOR_ID > 0
             ORDER BY ID ASC"
        )->fetchAll();

        $operatorId = (int)$session['OPERATOR_ID'];
        $messages   = [];

        foreach ($rows as $row) {
            $hasOutgoingPrefix = strpos($row['MESSAGE'], '=== Исходящее') !== false;

            if ($hasOutgoingPrefix) {
                $role = 'manager';
                $text = trim(preg_replace('/===.*===/s', '', $row['MESSAGE']));
            } elseif ($row['AUTHOR_ID'] == $operatorId) {
                $role = 'manager';
                $text = $row['MESSAGE'];
            } else {
                $role = 'unknown';
                $text = $row['MESSAGE'];
            }

            $text = preg_replace('/===\s*SYSTEM.*$/m', '', $text);
            $text = trim($text);

            if (empty($text)) continue;
            if (strpos($text, 'Отправлены гео координаты') !== false) continue;
            if (strpos($text, '>>') === 0) continue;

            $date = '';
            if (!empty($row['DATE_CREATE'])) {
                $date = ($row['DATE_CREATE'] instanceof \Bitrix\Main\Type\DateTime)
                    ? $row['DATE_CREATE']->format('d.m.Y H:i')
                    : $row['DATE_CREATE'];
            }

            $messages[] = [
                'role' => $role,
                'text' => $text,
                'date' => $date,
                'from' => '',
                'to'   => '',
            ];
        }

        return ['messages' => $messages, 'source' => $session['SOURCE'] ?? ''];
    }

    //Получение сообщений email переписки по данным активности
    private function getEmailMessages(array $activity): array {
        $raw  = $activity['DESCRIPTION'];
        $text = strip_tags($raw);
        $text = preg_replace('/\s+/', ' ', $text);
        $text = preg_replace('/===.*===[^\n]*/m', '', $text);
        $text = trim($text);

        if (empty($text)) return [];

        $role = ((int)$activity['DIRECTION'] === 1) ? 'client' : 'manager';

        $meta = $activity['SETTINGS']['EMAIL_META'] ?? [];
        $from = $meta['from'] ?? '';
        $to   = $meta['to']   ?? '';

        $date = '';
        if (!empty($activity['CREATED'])) {
            $date = ($activity['CREATED'] instanceof \Bitrix\Main\Type\DateTime)
                ? $activity['CREATED']->format('d.m.Y H:i')
                : $activity['CREATED'];
        }

        return [[
            'role' => $role,
            'text' => $text,
            'date' => $date,
            'from' => $from,
            'to'   => $to,
        ]];
    }

    //Получение имени клиента из лида или сделки
    private function getClientName(int $ownerId, int $ownerTypeId): string {
        if ($ownerTypeId == \CCrmOwnerType::Lead) {
            $row = \Bitrix\Crm\LeadTable::getList([
                'filter' => ['ID' => $ownerId],
                'select' => ['NAME', 'LAST_NAME', 'TITLE'],
            ])->fetch();

            if (!$row) return '';
            $name = trim(($row['NAME'] ?? '') . ' ' . ($row['LAST_NAME'] ?? ''));
            return $name ?: ($row['TITLE'] ?? '');
        }

        if ($ownerTypeId == \CCrmOwnerType::Deal) {
            $deal = \Bitrix\Crm\DealTable::getList([
                'filter' => ['ID' => $ownerId],
                'select' => ['ID', 'CONTACT_ID', 'TITLE'],
            ])->fetch();

            if (!$deal) return '';

            if (!empty($deal['CONTACT_ID'])) {
                $contact = \Bitrix\Crm\ContactTable::getList([
                    'filter' => ['ID' => $deal['CONTACT_ID']],
                    'select' => ['NAME', 'LAST_NAME'],
                ])->fetch();

                if ($contact) {
                    $name = trim(($contact['NAME'] ?? '') . ' ' . ($contact['LAST_NAME'] ?? ''));
                    if ($name) return $name;
                }
            }

            return $deal['TITLE'] ?? '';
        }

        return '';
    }

    //Получение имени менеджера по ID пользователя
    private function getManagerName(int $userId): string {
        if (!$userId) return '';

        $user = \Bitrix\Main\UserTable::getList([
            'filter' => ['ID' => $userId],
            'select' => ['NAME', 'LAST_NAME'],
        ])->fetch();

        return $user ? trim(($user['NAME'] ?? '') . ' ' . ($user['LAST_NAME'] ?? '')) : '';
    }

    //Анализ переписки через GPT и генерация совета
    public function analyze(int $activityId, string $context = ''): array {
        $conversation = $this->getConversation($activityId);

        if (isset($conversation['error'])) {
            return $conversation;
        }

        if (empty($conversation['messages'])) {
            return ['error' => 'Нет сообщений для анализа'];
        }

        $clientName  = $this->getClientName($conversation['owner_id'], $conversation['owner_type_id']);
        $managerName = $this->getManagerName($conversation['responsible_id']);

        $dialogText = '';
        foreach ($conversation['messages'] as $msg) {
            if ($msg['role'] === 'manager') {
                $label = 'Менеджер' . ($managerName ? " ({$managerName})" : '');
            } elseif ($msg['role'] === 'client') {
                $label = 'Клиент' . ($clientName ? " ({$clientName})" : '');
            } else {
                $label = 'Участник';
            }
            $dialogText .= "{$label}: {$msg['text']}\n\n";
        }

        $systemPrompt = 'Ты помощник менеджера по продажам в CRM. ' .
            'Тебе дана переписка менеджера с клиентом из WhatsApp или email. ' .
            'Некоторые сообщения помечены как "Участник" — определи по контексту кто из них менеджер а кто клиент. ' .
            'Проанализируй диалог и дай конкретный совет менеджеру что ответить дальше. ' .
            'Укажи: 1) Краткое резюме диалога 2) Что хочет клиент 3) Рекомендуемый ответ от лица менеджера. ' .
            'В рекомендуемом ответе используй реальные имена, не пиши [Ваше имя] или [имя клиента]. ' .
            'Без лишних вступлений, только по делу.';

        $userPrompt  = '';
        if ($clientName)  $userPrompt .= "Имя клиента: {$clientName}\n";
        if ($managerName) $userPrompt .= "Имя менеджера: {$managerName}\n";
        $userPrompt .= "\nПереписка:\n\n{$dialogText}";

        if (!empty($context)) {
            $userPrompt .= "\nДополнительный контекст от менеджера: {$context}";
        }

        $gptSummary = $this->ai->ask($systemPrompt, $userPrompt, 1000);

        return [
            'conversation' => $conversation,
            'gpt_summary'  => $gptSummary,
        ];
    }

    //Извлечение текста из docx через ZipArchive
    private function extractDocxText(string $path): string {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) return '';

        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        if (!$xml) return '';

        $text = strip_tags($xml);
        $text = preg_replace('/\s+/', ' ', $text);
        return trim($text);
    }

    //Извлечение текста из xlsx через ZipArchive
    private function extractXlsxText(string $path): string {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) return '';

        $sharedStringsXml = $zip->getFromName('xl/sharedStrings.xml');
        $sheet1Xml        = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();

        $text = '';

        if ($sharedStringsXml) {
            preg_match_all('/<t[^>]*>([^<]+)<\/t>/', $sharedStringsXml, $matches);
            $text .= implode(' ', $matches[1]) . "\n";
        }

        if ($sheet1Xml) {
            preg_match_all('/<v>([^<]+)<\/v>/', $sheet1Xml, $matches);
            $text .= implode(' ', $matches[1]);
        }

        $text = preg_replace('/\s+/', ' ', $text);
        return trim($text);
    }

    //Конвертация первой страницы PDF в PNG и анализ через vision
    private function analyzePdfAsImage(string $pdfPath, string $systemPrompt, string $userPrompt): string {
        $outPath = '/tmp/ai_support_pdf_' . md5($pdfPath);
        shell_exec('pdftoppm -png -r 150 -f 1 -l 1 ' . escapeshellarg($pdfPath) . ' ' . escapeshellarg($outPath) . ' 2>&1');

        $files = glob($outPath . '*.png');
        if (empty($files)) return 'Не удалось конвертировать PDF в изображение.';

        $imageContent = file_get_contents($files[0]);
        @unlink($files[0]);

        if (!$imageContent) return 'Не удалось прочитать изображение PDF.';

        $base64 = base64_encode($imageContent);
        return $this->ai->askWithImage($systemPrompt, $userPrompt, $base64, 'image/png', 800);
    }

    //Анализ вложений через GPT
    public function analyzeAttachments(int $activityId, string $context = ''): array {
        $activity = ActivityTable::getList([
            'filter' => ['ID' => $activityId],
            'select' => ['ID', 'SUBJECT', 'STORAGE_ELEMENT_IDS', 'OWNER_ID', 'OWNER_TYPE_ID', 'RESPONSIBLE_ID'],
        ])->fetch();

        if (!$activity) return ['error' => 'Активность не найдена'];

        $storageIds = $activity['STORAGE_ELEMENT_IDS'];
        if (is_string($storageIds)) {
            $storageIds = unserialize($storageIds);
        }

        $attachments = $this->getAttachments($storageIds);
        if (empty($attachments)) return ['error' => 'Нет вложений'];

        $clientName  = $this->getClientName((int)$activity['OWNER_ID'], (int)$activity['OWNER_TYPE_ID']);
        $managerName = $this->getManagerName((int)$activity['RESPONSIBLE_ID']);

        $results = [];

        foreach ($attachments as $att) {
            $fileResult = [
                'name' => $att['name'],
                'url'  => $att['url'],
                'ext'  => $att['ext'],
                'gpt'  => '',
            ];

            $systemPrompt = 'Ты помощник менеджера по продажам. Тебе дан документ или изображение из письма клиента. ' .
                'Дай краткое резюме содержимого (3-5 предложений). ' .
                'Укажи тип документа и ключевые данные. Без лишних вступлений.';

            $userPrompt = '';
            if ($clientName)  $userPrompt .= "Клиент: {$clientName}\n";
            if ($managerName) $userPrompt .= "Менеджер: {$managerName}\n";
            if ($context)     $userPrompt .= "Контекст: {$context}\n";

            if ($att['is_pdf']) {
                $text = shell_exec('pdftotext ' . escapeshellarg($att['abs_path']) . ' -');
                $text = trim($text ?? '');

                if (strlen($text) > 100) {
                    $text = mb_substr($text, 0, 8000);
                    $fileResult['gpt'] = $this->ai->ask(
                        $systemPrompt,
                        $userPrompt . "\nСодержимое документа:\n{$text}",
                        800
                    );
                } else {
                    $userPrompt .= "\nОпиши содержимое этого документа.";
                    $fileResult['gpt'] = $this->analyzePdfAsImage($att['abs_path'], $systemPrompt, $userPrompt);
                }

            } elseif ($att['is_image']) {
                $imageContent = file_get_contents($att['abs_path']);
                $base64       = base64_encode($imageContent);
                $mimeType     = in_array($att['ext'], ['jpg', 'jpeg']) ? 'image/jpeg' : 'image/' . $att['ext'];
                $userPrompt  .= "\nОпиши что изображено.";

                $fileResult['gpt'] = $this->ai->askWithImage($systemPrompt, $userPrompt, $base64, $mimeType, 800);

            } elseif ($att['ext'] === 'docx') {
                $text = $this->extractDocxText($att['abs_path']);
                if (empty($text)) {
                    $fileResult['gpt'] = 'Не удалось извлечь текст из документа.';
                } else {
                    $text = mb_substr($text, 0, 8000);
                    $fileResult['gpt'] = $this->ai->ask(
                        $systemPrompt,
                        $userPrompt . "\nСодержимое документа:\n{$text}",
                        800
                    );
                }

            } elseif (in_array($att['ext'], ['xlsx', 'xls'])) {
                $text = $this->extractXlsxText($att['abs_path']);
                if (empty($text)) {
                    $fileResult['gpt'] = 'Не удалось извлечь данные из таблицы. Формат xls не поддерживается, только xlsx.';
                } else {
                    $text = mb_substr($text, 0, 8000);
                    $fileResult['gpt'] = $this->ai->ask(
                        $systemPrompt,
                        $userPrompt . "\nСодержимое таблицы:\n{$text}",
                        800
                    );
                }

            } else {
                $fileResult['gpt'] = 'Тип файла не поддерживается для анализа (' . $att['ext'] . ').';
            }

            $results[] = $fileResult;
        }

        return ['results' => $results];
    }
}