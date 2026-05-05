<?php
use Bitrix\Crm\LeadTable;
use Bitrix\Crm\Timeline\CommentEntry;
use Bitrix\Main\Diag\Debug;

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../core/openai.php';

if (empty($leadId)) return;

// Проверяем есть ли уже перевод в таймлайне
$existingComments = \CCrmTimelineEntry::GetList(
    ['ID' => 'DESC'],
    [
        'ENTITY_TYPE_ID' => \CCrmOwnerType::Lead,
        'ENTITY_ID'      => $leadId,
    ]
);

while ($comment = $existingComments->Fetch()) {
    $text = $comment['COMMENT'] ?? '';
    if (
        strpos($text, 'Перевод (RU):')     !== false ||
        strpos($text, 'Translation (EN):') !== false
    ) {
        return;
    }
}

// Получаем данные лида
$lead = LeadTable::getList([
    'filter' => ['=ID' => $leadId],
    'select' => ['ID', 'TITLE', 'NAME', 'COMMENTS'],
])->fetch();

if (empty($lead)) return;

// Собираем текст из значимых полей
$parts = array_filter([
    $lead['TITLE']    ?? '',
    $lead['NAME']     ?? '',
    $lead['COMMENTS'] ?? '',
]);

$text = trim(implode("\n", $parts));

if (empty($text)) return;

// Переводим
$ai      = new OpenAI(OPENAI_API_KEY, OPENAI_MODEL);
$comment = $ai->translateForCRM($text);

if ($comment === null) return;

// Пишем в таймлайн
CommentEntry::create([
    'ENTITY_TYPE_ID' => \CCrmOwnerType::Lead,
    'ENTITY_ID'      => (int)$leadId,
    'COMMENT'        => $comment,
    'AUTHOR_ID'      => 1,
]);

Debug::writeToFile(
    '[AI Support] Lead ' . $leadId . ' translated successfully',
    '',
    '/local/tools/ai_support/logs/ai_support.txt'
);