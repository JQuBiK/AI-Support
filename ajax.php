<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

if (!$USER->IsAuthorized()) {
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Unauthorized']);
    die();
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/core/openai.php';
require_once __DIR__ . '/core/analytics.php';
require_once __DIR__ . '/core/chat.php';
require_once __DIR__ . '/core/dashboard.php';

\Bitrix\Main\Loader::includeModule('crm');

header('Content-Type: application/json');

$action = $_REQUEST['action'] ?? '';
$ai = new OpenAI(OPENAI_API_KEY, OPENAI_MODEL);

switch ($action) {

    case 'loadTab':
        $tab     = $_REQUEST['tab'] ?? 'dashboard';
        $allowed = ['dashboard', 'analytics', 'chat', 'conversation', 'documents'];

        if (!in_array($tab, $allowed)) {
            echo json_encode(['error' => 'Unknown tab']);
            exit;
        }

        $tabFile = __DIR__ . "/tabs/{$tab}.php";

        if (!file_exists($tabFile)) {
            echo json_encode(['error' => 'Tab file not found']);
            exit;
        }

        header('Content-Type: text/html');
        include $tabFile;
        break;

    case 'getManagers':
        $users = \Bitrix\Main\UserTable::getList([
            'filter' => ['ACTIVE' => 'Y'],
            'select' => ['ID', 'NAME', 'LAST_NAME'],
            'order'  => ['LAST_NAME' => 'ASC'],
        ])->fetchAll();

        $result = array_map(function($u) {
            return [
                'id'   => $u['ID'],
                'name' => trim($u['NAME'] . ' ' . $u['LAST_NAME']),
            ];
        }, $users);

        echo json_encode(['users' => $result]);
        break;

    case 'getManagerLeads':
        $userId   = $_POST['user_id']   ?? null;
        $dateFrom = $_POST['date_from'] ?? date('Y-m-d', strtotime('-30 days'));
        $dateTo   = $_POST['date_to']   ?? date('Y-m-d');

        if (!$userId) {
            echo json_encode(['error' => 'Не выбран менеджер']);
            exit;
        }

        $dateFromObj = new \Bitrix\Main\Type\DateTime($dateFrom . ' 00:00:00', 'Y-m-d H:i:s');
        $dateToObj   = new \Bitrix\Main\Type\DateTime($dateTo . ' 23:59:59', 'Y-m-d H:i:s');

        $leads = \Bitrix\Crm\LeadTable::getList([
            'filter' => [
                '>=DATE_CREATE'  => $dateFromObj,
                '<=DATE_CREATE'  => $dateToObj,
                'ASSIGNED_BY_ID' => $userId,
            ],
            'select' => ['ID', 'TITLE', 'DATE_CREATE', 'STATUS_ID', 'SOURCE_ID'],
            'order'  => ['DATE_CREATE' => 'ASC'],
        ])->fetchAll();

        $statuses = \Bitrix\Crm\StatusTable::getList([
            'filter' => ['ENTITY_ID' => 'STATUS'],
            'select' => ['STATUS_ID', 'NAME'],
        ])->fetchAll();
        $statusNames = array_column($statuses, 'NAME', 'STATUS_ID');

        $sources = \Bitrix\Crm\StatusTable::getList([
            'filter' => ['ENTITY_ID' => 'SOURCE'],
            'select' => ['STATUS_ID', 'NAME'],
        ])->fetchAll();
        $sourceNames = array_column($sources, 'NAME', 'STATUS_ID');

        $result = [];
        foreach ($leads as $lead) {
            $firstReaction = \Bitrix\Crm\Timeline\Entity\TimelineTable::getList([
                'filter' => [
                    '=BINDINGS.ENTITY_TYPE_ID' => \CCrmOwnerType::Lead,
                    '=BINDINGS.ENTITY_ID'      => $lead['ID'],
                    'TYPE_ID'                  => [1, 3, 7],
                    '>AUTHOR_ID'               => 0,
                ],
                'select' => ['CREATED'],
                'order'  => ['CREATED' => 'ASC'],
                'limit'  => 1,
            ])->fetch();

            $reactionHours = null;
            $reactionTime  = null;

            if ($firstReaction) {
                $diff          = $firstReaction['CREATED']->getTimestamp() - $lead['DATE_CREATE']->getTimestamp();
                $reactionHours = round($diff / 3600, 1);
                $reactionTime  = $firstReaction['CREATED']->format('d.m.Y H:i');
                if ($reactionHours < 0) {
                    $reactionHours = null;
                    $reactionTime  = null;
                }
            }

            $result[] = [
                'id'             => $lead['ID'],
                'title'          => $lead['TITLE'] ?: 'Лид #' . $lead['ID'],
                'date_create'    => $lead['DATE_CREATE']->format('d.m.Y H:i'),
                'status'         => $statusNames[$lead['STATUS_ID']] ?? $lead['STATUS_ID'],
                'source'         => $sourceNames[$lead['SOURCE_ID']] ?? ($lead['SOURCE_ID'] ?: 'Не указан'),
                'reaction_hours' => $reactionHours,
                'reaction_time'  => $reactionTime,
            ];
        }

        echo json_encode(['leads' => $result]);
        break;

    case 'calcManagerReaction':
        $leadIds  = $_POST['lead_ids'] ?? [];
        $userId   = $_POST['user_id']  ?? null;
        $dateFrom = $_POST['date_from'] ?? '';
        $dateTo   = $_POST['date_to']   ?? '';

        if (empty($leadIds)) {
            echo json_encode(['error' => 'Не выбраны лиды']);
            exit;
        }

        $reactionTimes = [];
        foreach ($leadIds as $leadId) {
            $lead = \Bitrix\Crm\LeadTable::getList([
                'filter' => ['ID' => $leadId],
                'select' => ['ID', 'DATE_CREATE'],
            ])->fetch();

            if (!$lead) continue;

            $firstReaction = \Bitrix\Crm\Timeline\Entity\TimelineTable::getList([
                'filter' => [
                    '=BINDINGS.ENTITY_TYPE_ID' => \CCrmOwnerType::Lead,
                    '=BINDINGS.ENTITY_ID'      => $leadId,
                    'TYPE_ID'                  => [1, 3, 7],
                    '>AUTHOR_ID'               => 0,
                ],
                'select' => ['CREATED'],
                'order'  => ['CREATED' => 'ASC'],
                'limit'  => 1,
            ])->fetch();

            if ($firstReaction) {
                $diff = round(($firstReaction['CREATED']->getTimestamp() - $lead['DATE_CREATE']->getTimestamp()) / 3600, 1);
                if ($diff >= 0) $reactionTimes[] = $diff;
            }
        }

        if (empty($reactionTimes)) {
            echo json_encode(['error' => 'Нет данных для расчёта']);
            exit;
        }

        $avg = round(array_sum($reactionTimes) / count($reactionTimes), 1);

        sort($reactionTimes);
        $count  = count($reactionTimes);
        $median = $count % 2 === 0
            ? round(($reactionTimes[$count / 2 - 1] + $reactionTimes[$count / 2]) / 2, 1)
            : $reactionTimes[floor($count / 2)];

        $user = \Bitrix\Main\UserTable::getList([
            'filter' => ['ID' => $userId],
            'select' => ['NAME', 'LAST_NAME'],
        ])->fetch();
        $managerName = $user ? trim($user['NAME'] . ' ' . $user['LAST_NAME']) : "ID {$userId}";

        $ai      = new OpenAI(OPENAI_API_KEY, OPENAI_MODEL);
        $gptText = "Менеджер: {$managerName}\n";
        $gptText .= "Период: {$dateFrom} — {$dateTo}\n";
        $gptText .= "Учтено лидов: " . count($leadIds) . "\n";
        $gptText .= "Среднее время реакции: {$avg} ч.\n";
        $gptText .= "Медиана времени реакции: {$median} ч.\n";
        $gptText .= "Все значения: " . implode(', ', $reactionTimes) . " ч.\n";

        $gptSummary = $ai->ask(
            'Ты аналитик CRM. Оцени время реакции менеджера на лиды. ' .
            'Дай краткий анализ (2-3 предложения) и 1-2 рекомендации. Без вступлений.',
            $gptText
        );

        echo json_encode([
            'avg'         => $avg,
            'median'      => $median,
            'count'       => count($reactionTimes),
            'gpt_summary' => $gptSummary,
        ]);
        break;

    case 'dashboard':
        $dateFrom = $_POST['date_from'] ?? date('Y-m-d', strtotime('-30 days'));
        $dateTo   = $_POST['date_to']   ?? date('Y-m-d');

        $dashboard = new Dashboard($ai);
        echo json_encode($dashboard->get($dateFrom, $dateTo));
        break;

    case 'analytics':
        $section  = $_POST['section']   ?? 'managers';
        $dateFrom = $_POST['date_from'] ?? date('Y-m-d', strtotime('-30 days'));
        $dateTo   = $_POST['date_to']   ?? date('Y-m-d');
        $userId   = $_POST['user_id']   ?? null;

        $analytics = new Analytics($ai);
        echo json_encode($analytics->get($section, $dateFrom, $dateTo, $userId));
        break;

    case 'getConversationActivities':
        $userId   = $_POST['user_id']   ?? null;
        $dateFrom = $_POST['date_from'] ?? date('Y-m-d', strtotime('-30 days'));
        $dateTo   = $_POST['date_to']   ?? date('Y-m-d');

        if (!$userId) {
            echo json_encode(['error' => 'Не выбран менеджер']);
            exit;
        }

        require_once __DIR__ . '/core/conversation.php';
        $conv = new Conversation($ai);
        echo json_encode(['activities' => $conv->getActivities((int)$userId, $dateFrom, $dateTo)]);
        break;

    case 'analyzeConversation':
        $activityId = (int)($_POST['activity_id'] ?? 0);
        $context    = $_POST['context'] ?? '';

        if (!$activityId) {
            echo json_encode(['error' => 'Не указана активность']);
            exit;
        }

        require_once __DIR__ . '/core/conversation.php';
        $conv = new Conversation($ai);
        echo json_encode($conv->analyze($activityId, $context));
        break;

    case 'analyzeAttachments':
        $activityId = (int)($_POST['activity_id'] ?? 0);
        $context    = $_POST['context'] ?? '';

        if (!$activityId) {
            echo json_encode(['error' => 'Не указана активность']);
            exit;
        }

        require_once __DIR__ . '/core/conversation.php';
        $conv = new Conversation($ai);
        echo json_encode($conv->analyzeAttachments($activityId, $context));
        break;

    case 'searchEntities':
        $type  = $_POST['type']  ?? 'deal';
        $query = $_POST['query'] ?? '';

        if (empty($query)) {
            echo json_encode(['items' => []]);
            exit;
        }

        require_once __DIR__ . '/core/documents.php';
        $docs = new Documents($ai);
        echo json_encode(['items' => $docs->searchEntities($type, $query)]);
        break;

    case 'getEntityFiles':
        $type = $_POST['type'] ?? '';
        $id   = (int)($_POST['id'] ?? 0);

        if (!$type || !$id) {
            echo json_encode(['error' => 'Не указан тип или ID']);
            exit;
        }

        require_once __DIR__ . '/core/documents.php';
        $docs = new Documents($ai);
        echo json_encode($docs->getEntityFiles($type, $id));
        break;

    case 'analyzeEntityFiles':
        $type        = $_POST['type']         ?? '';
        $id          = (int)($_POST['id']     ?? 0);
        $userRequest = $_POST['user_request'] ?? '';

        if (!$type || !$id) {
            echo json_encode(['error' => 'Не указан тип или ID']);
            exit;
        }

        require_once __DIR__ . '/core/documents.php';
        $docs = new Documents($ai);
        echo json_encode($docs->analyzeEntityFiles($type, $id, $userRequest));
        break;

    case 'translateMessage':
        $text     = $_POST['text']     ?? '';
        $language = $_POST['language'] ?? 'english';

        if (empty($text)) {
            echo json_encode(['error' => 'Пустой текст']);
            exit;
        }

        $langMap = [
            'english' => 'английский',
            'russian' => 'русский',
            'arabic'  => 'арабский',
        ];
        $langName = $langMap[$language] ?? 'английский';

        $translation = $ai->ask(
            "Переведи текст на {$langName} язык. Верни только перевод без пояснений и комментариев.",
            $text,
            500
        );
        echo json_encode(['translation' => $translation]);
        break;

    case 'chat':
        $message = $_POST['message'] ?? '';
        $history = json_decode($_POST['history'] ?? '[]', true);

        if (empty($message)) {
            echo json_encode(['error' => 'Empty message']);
            exit;
        }

        $chat = new AIChat($ai);
        echo json_encode(['reply' => $chat->answer($message, $history)]);
        break;

    default:
        echo json_encode(['error' => 'Unknown action']);
        break;
}