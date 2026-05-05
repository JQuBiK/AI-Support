<?php
use Bitrix\Main\Type\DateTime;

class Documents {
    private OpenAI $ai;

    //Конструктор класса
    public function __construct(OpenAI $ai) {
        $this->ai = $ai;
        \Bitrix\Main\Loader::includeModule('crm');
    }

    //Поиск сущностей по запросу и типу
    public function searchEntities(string $type, string $query): array {
        $query = trim($query);
        $isId  = is_numeric($query);

        switch ($type) {
            case 'lead':    return $this->searchLeads($query, $isId);
            case 'deal':    return $this->searchDeals($query, $isId);
            case 'contact': return $this->searchContacts($query, $isId);
            case 'company': return $this->searchCompanies($query, $isId);
            default:        return [];
        }
    }

    //Поиск лидов
    private function searchLeads(string $query, bool $isId): array {
        $filter = $isId ? ['ID' => (int)$query] : ['%TITLE' => $query];

        $rows = \Bitrix\Crm\LeadTable::getList([
            'filter' => $filter,
            'select' => ['ID', 'TITLE', 'NAME', 'LAST_NAME', 'STATUS_ID'],
            'order'  => ['ID' => 'DESC'],
            'limit'  => 10,
        ])->fetchAll();

        $result = [];
        foreach ($rows as $row) {
            $name = trim(($row['NAME'] ?? '') . ' ' . ($row['LAST_NAME'] ?? ''));
            $result[] = [
                'id'    => $row['ID'],
                'type'  => 'lead',
                'label' => 'Лид',
                'title' => $row['TITLE'] ?: ($name ?: 'Лид #' . $row['ID']),
                'url'   => '/crm/lead/details/' . $row['ID'] . '/',
            ];
        }
        return $result;
    }

    //Поиск сделок
    private function searchDeals(string $query, bool $isId): array {
        $filter = $isId ? ['ID' => (int)$query] : ['%TITLE' => $query];

        $rows = \Bitrix\Crm\DealTable::getList([
            'filter' => $filter,
            'select' => ['ID', 'TITLE', 'STAGE_ID'],
            'order'  => ['ID' => 'DESC'],
            'limit'  => 10,
        ])->fetchAll();

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'id'    => $row['ID'],
                'type'  => 'deal',
                'label' => 'Сделка',
                'title' => $row['TITLE'] ?: 'Сделка #' . $row['ID'],
                'url'   => '/crm/deal/details/' . $row['ID'] . '/',
            ];
        }
        return $result;
    }

    //Поиск контактов
    private function searchContacts(string $query, bool $isId): array {
        $filter = $isId
            ? ['ID' => (int)$query]
            : ['%NAME' => $query];

        $rows = \Bitrix\Crm\ContactTable::getList([
            'filter' => $filter,
            'select' => ['ID', 'NAME', 'LAST_NAME', 'SECOND_NAME'],
            'order'  => ['ID' => 'DESC'],
            'limit'  => 10,
        ])->fetchAll();

        $result = [];
        foreach ($rows as $row) {
            $name = trim(($row['NAME'] ?? '') . ' ' . ($row['LAST_NAME'] ?? ''));
            $result[] = [
                'id'    => $row['ID'],
                'type'  => 'contact',
                'label' => 'Контакт',
                'title' => $name ?: 'Контакт #' . $row['ID'],
                'url'   => '/crm/contact/details/' . $row['ID'] . '/',
            ];
        }
        return $result;
    }

    //Поиск компаний
    private function searchCompanies(string $query, bool $isId): array {
        $filter = $isId ? ['ID' => (int)$query] : ['%TITLE' => $query];

        $rows = \Bitrix\Crm\CompanyTable::getList([
            'filter' => $filter,
            'select' => ['ID', 'TITLE'],
            'order'  => ['ID' => 'DESC'],
            'limit'  => 10,
        ])->fetchAll();

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'id'    => $row['ID'],
                'type'  => 'company',
                'label' => 'Компания',
                'title' => $row['TITLE'] ?: 'Компания #' . $row['ID'],
                'url'   => '/crm/company/details/' . $row['ID'] . '/',
            ];
        }
        return $result;
    }

    //Получение файловых полей сущности
    public function getEntityFiles(string $type, int $id): array {
        $entityMap = [
            'lead'    => 'CRM_LEAD',
            'deal'    => 'CRM_DEAL',
            'contact' => 'CRM_CONTACT',
            'company' => 'CRM_COMPANY',
        ];

        $entityId = $entityMap[$type] ?? null;
        if (!$entityId) return ['error' => 'Неизвестный тип сущности'];

        $fileFields = \Bitrix\Main\UserFieldTable::getList([
            'filter' => [
                'ENTITY_ID'    => $entityId,
                'USER_TYPE_ID' => 'file',
            ],
            'select' => ['ID', 'FIELD_NAME'],
        ])->fetchAll();

        if (empty($fileFields)) return ['files' => [], 'entity' => $this->getEntityInfo($type, $id)];

        $fieldNames   = array_column($fileFields, 'FIELD_NAME');
        $fieldNames[] = 'ID';
        $fieldNames[] = 'TITLE';

        $entity = $this->getEntityRow($type, $id, $fieldNames);
        if (!$entity) return ['error' => 'Сущность не найдена'];

        $files = [];
        foreach ($fileFields as $field) {
            $fieldName = $field['FIELD_NAME'];
            $value     = $entity[$fieldName] ?? null;

            if (empty($value)) continue;

            $fileIds = is_array($value) ? $value : [$value];

            foreach ($fileIds as $fileId) {
                if (empty($fileId)) continue;

                $fileInfo = \CFile::GetByID($fileId)->Fetch();
                if (!$fileInfo) continue;

                $path    = \CFile::GetPath($fileId);
                $absPath = $_SERVER['DOCUMENT_ROOT'] . $path;
                $ext     = strtolower(pathinfo($fileInfo['ORIGINAL_NAME'], PATHINFO_EXTENSION));

                $files[] = [
                    'field_name' => $fieldName,
                    'file_id'    => $fileId,
                    'name'       => $fileInfo['ORIGINAL_NAME'],
                    'size'       => (int)$fileInfo['FILE_SIZE'],
                    'ext'        => $ext,
                    'url'        => $path,
                    'abs_path'   => $absPath,
                    'exists'     => file_exists($absPath),
                    'is_image'   => in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp']),
                    'is_pdf'     => $ext === 'pdf',
                ];
            }
        }

        return [
            'entity' => $this->getEntityInfo($type, $id),
            'files'  => $files,
        ];
    }

    //Получение строки сущности с нужными полями
    private function getEntityRow(string $type, int $id, array $fields): ?array {
        switch ($type) {
            case 'lead':
                return \Bitrix\Crm\LeadTable::getList([
                    'filter' => ['ID' => $id],
                    'select' => $fields,
                ])->fetch() ?: null;
            case 'deal':
                return \Bitrix\Crm\DealTable::getList([
                    'filter' => ['ID' => $id],
                    'select' => $fields,
                ])->fetch() ?: null;
            case 'contact':
                return \Bitrix\Crm\ContactTable::getList([
                    'filter' => ['ID' => $id],
                    'select' => $fields,
                ])->fetch() ?: null;
            case 'company':
                return \Bitrix\Crm\CompanyTable::getList([
                    'filter' => ['ID' => $id],
                    'select' => $fields,
                ])->fetch() ?: null;
        }
        return null;
    }

    //Получение базовой информации о сущности
    private function getEntityInfo(string $type, int $id): array {
        $labelMap = [
            'lead'    => 'Лид',
            'deal'    => 'Сделка',
            'contact' => 'Контакт',
            'company' => 'Компания',
        ];

        $urlMap = [
            'lead'    => '/crm/lead/details/',
            'deal'    => '/crm/deal/details/',
            'contact' => '/crm/contact/details/',
            'company' => '/crm/company/details/',
        ];

        $title = '';
        switch ($type) {
            case 'lead':
                $row   = \Bitrix\Crm\LeadTable::getList(['filter' => ['ID' => $id], 'select' => ['TITLE', 'NAME', 'LAST_NAME']])->fetch();
                $title = $row['TITLE'] ?: trim(($row['NAME'] ?? '') . ' ' . ($row['LAST_NAME'] ?? ''));
                break;
            case 'deal':
                $row   = \Bitrix\Crm\DealTable::getList(['filter' => ['ID' => $id], 'select' => ['TITLE']])->fetch();
                $title = $row['TITLE'] ?? '';
                break;
            case 'contact':
                $row   = \Bitrix\Crm\ContactTable::getList(['filter' => ['ID' => $id], 'select' => ['NAME', 'LAST_NAME']])->fetch();
                $title = trim(($row['NAME'] ?? '') . ' ' . ($row['LAST_NAME'] ?? ''));
                break;
            case 'company':
                $row   = \Bitrix\Crm\CompanyTable::getList(['filter' => ['ID' => $id], 'select' => ['TITLE']])->fetch();
                $title = $row['TITLE'] ?? '';
                break;
        }

        return [
            'id'    => $id,
            'type'  => $type,
            'label' => $labelMap[$type] ?? $type,
            'title' => $title ?: ($labelMap[$type] . ' #' . $id),
            'url'   => ($urlMap[$type] ?? '/crm/') . $id . '/',
        ];
    }

    //Извлечение текста из docx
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

    //Извлечение текста из xlsx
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

    //Конвертация PDF в изображение и анализ
    private function analyzePdfAsImage(string $pdfPath, string $systemPrompt, string $userPrompt): string {
        $outPath = '/tmp/ai_support_pdf_' . md5($pdfPath);
        shell_exec('pdftoppm -png -r 150 -f 1 -l 1 ' . escapeshellarg($pdfPath) . ' ' . escapeshellarg($outPath) . ' 2>&1');
        $files = glob($outPath . '*.png');
        if (empty($files)) return 'Не удалось конвертировать PDF в изображение.';
        $imageContent = file_get_contents($files[0]);
        @unlink($files[0]);
        if (!$imageContent) return 'Не удалось прочитать изображение PDF.';
        $base64 = base64_encode($imageContent);
        return $this->ai->askWithImage($systemPrompt, $userPrompt, $base64, 'image/png', 1000);
    }

    //Анализ файлов сущности через GPT
    public function analyzeEntityFiles(string $type, int $id, string $userRequest = ''): array {
        $data = $this->getEntityFiles($type, $id);

        if (isset($data['error'])) return $data;
        if (empty($data['files'])) return ['error' => 'Нет файлов для анализа'];

        $entity  = $data['entity'];
        $results = [];

        foreach ($data['files'] as $file) {
            $fileResult = [
                'name'       => $file['name'],
                'url'        => $file['url'],
                'ext'        => $file['ext'],
                'field_name' => $file['field_name'],
                'exists'     => $file['exists'],
                'gpt'        => '',
            ];

            if (!$file['exists']) {
                $fileResult['gpt'] = 'Файл не найден на сервере.';
                $results[] = $fileResult;
                continue;
            }

            $systemPrompt = 'Ты помощник менеджера по продажам в CRM. ' .
                'Тебе дан файл из карточки ' . $entity['label'] . ' "' . $entity['title'] . '". ' .
                'Проанализируй документ максимально подробно. ' .
                'Не игнорируй ни одну деталь. ' .
                'Укажи: тип документа, все ключевые данные, суммы, даты, имена, условия. ' .
                'Отвечай plain text без markdown, без звёздочек, без решёток, без тире в начале строк. ' .
                'Используй обычные переносы строк для структуры. ';

            if (!empty($userRequest)) {
                $systemPrompt .= 'Дополнительное задание от менеджера: ' . $userRequest . ' ';
            }

            $systemPrompt .= 'Без лишних вступлений, только по делу.';

            $userPrompt = "Сущность: {$entity['label']} #{$entity['id']} \"{$entity['title']}\"\n";
            if (!empty($userRequest)) {
                $userPrompt .= "Запрос менеджера: {$userRequest}\n";
            }

            if ($file['is_pdf']) {
                $text = shell_exec('pdftotext ' . escapeshellarg($file['abs_path']) . ' -');
                $text = trim($text ?? '');

                if (strlen($text) > 100) {
                    $text = mb_substr($text, 0, 8000);
                    $fileResult['gpt'] = $this->ai->ask(
                        $systemPrompt,
                        $userPrompt . "\nСодержимое документа:\n{$text}",
                        1000
                    );
                } else {
                    $userPrompt .= "\nОпиши содержимое этого документа максимально подробно.";
                    $fileResult['gpt'] = $this->analyzePdfAsImage($file['abs_path'], $systemPrompt, $userPrompt);
                }

            } elseif ($file['is_image']) {
                $imageContent = file_get_contents($file['abs_path']);
                $base64       = base64_encode($imageContent);
                $mimeType     = in_array($file['ext'], ['jpg', 'jpeg']) ? 'image/jpeg' : 'image/' . $file['ext'];
                $userPrompt  .= "\nОпиши изображение максимально подробно.";
                $fileResult['gpt'] = $this->ai->askWithImage($systemPrompt, $userPrompt, $base64, $mimeType, 1000);

            } elseif ($file['ext'] === 'docx') {
                $text = $this->extractDocxText($file['abs_path']);
                if (empty($text)) {
                    $fileResult['gpt'] = 'Не удалось извлечь текст из документа.';
                } else {
                    $text = mb_substr($text, 0, 8000);
                    $fileResult['gpt'] = $this->ai->ask(
                        $systemPrompt,
                        $userPrompt . "\nСодержимое документа:\n{$text}",
                        1000
                    );
                }

            } elseif (in_array($file['ext'], ['xlsx', 'xls'])) {
                $text = $this->extractXlsxText($file['abs_path']);
                if (empty($text)) {
                    $fileResult['gpt'] = 'Не удалось извлечь данные из таблицы. Формат xls не поддерживается, только xlsx.';
                } else {
                    $text = mb_substr($text, 0, 8000);
                    $fileResult['gpt'] = $this->ai->ask(
                        $systemPrompt,
                        $userPrompt . "\nСодержимое таблицы:\n{$text}",
                        1000
                    );
                }

            } else {
                $fileResult['gpt'] = 'Тип файла не поддерживается для анализа (' . $file['ext'] . ').';
            }

            $results[] = $fileResult;
        }

        return [
            'entity'  => $entity,
            'results' => $results,
        ];
    }
}