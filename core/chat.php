<?php
use Bitrix\Crm\LeadTable;
use Bitrix\Crm\DealTable;
use Bitrix\Crm\ActivityTable;
use Bitrix\Main\UserTable;
use Bitrix\Main\Type\DateTime;

class AIChat {
    private OpenAI $ai;

    private string $systemPrompt = 'Ты AI-ассистент для работы с CRM Bitrix24.
Ты получаешь данные из CRM в виде готовых структур и отвечаешь на вопросы пользователя на основе этих данных.
Отвечай кратко и по делу. Без лишних вступлений.
Если данных недостаточно для ответа — так и скажи.
Никогда не придумывай данные которых нет.';

    public function __construct(OpenAI $ai) {
        $this->ai = $ai;
        \Bitrix\Main\Loader::includeModule('crm');
    }

    public function answer(string $message, array $history = []): string {
        $context = $this->buildContext($message);

        $messages = [];

        foreach ($history as $entry) {
            if (!empty($entry['role']) && !empty($entry['content'])) {
                $messages[] = [
                    'role'    => $entry['role'],
                    'content' => $entry['content'],
                ];
            }
        }

        $userMessage = $message;
        if (!empty($context)) {
            $userMessage .= "\n\nДанные из CRM:\n" . $context;
        }

        $messages[] = [
            'role'    => 'user',
            'content' => $userMessage,
        ];

        return $this->ai->askWithMessages($this->systemPrompt, $messages);
    }

    private function buildContext(string $message): string {
        $message = mb_strtolower($message);
        $context = '';

        if ($this->containsAny($message, ['лид', 'заявк', 'lead'])) {
            $context .= $this->getLeadsContext();
        }

        if ($this->containsAny($message, ['сделк', 'deal', 'продаж'])) {
            $context .= $this->getDealsContext();
        }

        if ($this->containsAny($message, ['менеджер', 'сотрудник', 'manager'])) {
            $context .= $this->getManagersContext();
        }

        if ($this->containsAny($message, ['активност', 'звонк', 'письм', 'встреч', 'activity'])) {
            $context .= $this->getActivitiesContext();
        }

        if (empty($context)) {
            $context .= $this->getGeneralContext();
        }

        return $context;
    }

    private function getLeadsContext(): string {
        $dateFrom = new DateTime(date('Y-m-d', strtotime('-30 days')) . ' 00:00:00', 'Y-m-d H:i:s');
        $dateTo   = new DateTime(date('Y-m-d') . ' 23:59:59', 'Y-m-d H:i:s');

        $leads = LeadTable::getList([
            'filter' => [
                '>=DATE_CREATE' => $dateFrom,
                '<=DATE_CREATE' => $dateTo,
            ],
            'select' => ['ID', 'TITLE', 'STATUS_ID', 'SOURCE_ID', 'ASSIGNED_BY_ID', 'DATE_CREATE'],
            'order'  => ['DATE_CREATE' => 'DESC'],
        ])->fetchAll();

        if (empty($leads)) return "Лиды за последние 30 дней: нет данных.\n";

        $byStatus = [];
        foreach ($leads as $lead) {
            $s            = $lead['STATUS_ID'] ?: 'Не указан';
            $byStatus[$s] = ($byStatus[$s] ?? 0) + 1;
        }

        $out  = "Лиды за последние 30 дней:\n";
        $out .= "Всего: " . count($leads) . "\n";
        $out .= "По статусам:\n";
        foreach ($byStatus as $status => $cnt) {
            $out .= "  {$status}: {$cnt}\n";
        }

        $out .= "Последние 5 лидов:\n";
        foreach (array_slice($leads, 0, 5) as $lead) {
            $date = $lead['DATE_CREATE']->format('d.m.Y H:i');
            $out .= "  [{$lead['ID']}] {$lead['TITLE']} — {$lead['STATUS_ID']} ({$date})\n";
        }

        return $out . "\n";
    }

    private function getDealsContext(): string {
        $dateFrom = new DateTime(date('Y-m-d', strtotime('-30 days')) . ' 00:00:00', 'Y-m-d H:i:s');
        $dateTo   = new DateTime(date('Y-m-d') . ' 23:59:59', 'Y-m-d H:i:s');

        $deals = DealTable::getList([
            'filter' => [
                '>=DATE_CREATE' => $dateFrom,
                '<=DATE_CREATE' => $dateTo,
            ],
            'select' => ['ID', 'TITLE', 'STAGE_ID', 'OPPORTUNITY', 'CURRENCY_ID', 'CLOSED', 'DATE_CREATE'],
            'order'  => ['DATE_CREATE' => 'DESC'],
        ])->fetchAll();

        if (empty($deals)) return "Сделки за последние 30 дней: нет данных.\n";

        $total       = count($deals);
        $closed      = count(array_filter($deals, fn($d) => $d['CLOSED'] === 'Y'));
        $totalAmount = array_sum(array_column($deals, 'OPPORTUNITY'));
        $currency    = $deals[0]['CURRENCY_ID'] ?? '';

        $byStage = [];
        foreach ($deals as $deal) {
            $s           = $deal['STAGE_ID'] ?: 'Не указана';
            $byStage[$s] = ($byStage[$s] ?? 0) + 1;
        }

        $out  = "Сделки за последние 30 дней:\n";
        $out .= "Всего: {$total}, закрыто: {$closed}\n";
        $out .= "Общая сумма: {$totalAmount} {$currency}\n";
        $out .= "По стадиям:\n";
        foreach ($byStage as $stage => $cnt) {
            $out .= "  {$stage}: {$cnt}\n";
        }

        return $out . "\n";
    }

    private function getManagersContext(): string {
        $users = UserTable::getList([
            'filter' => ['ACTIVE' => 'Y'],
            'select' => ['ID', 'NAME', 'LAST_NAME'],
            'order'  => ['LAST_NAME' => 'ASC'],
        ])->fetchAll();

        if (empty($users)) return "Менеджеры: нет данных.\n";

        $out = "Активные менеджеры (" . count($users) . "):\n";
        foreach ($users as $user) {
            $name = trim($user['NAME'] . ' ' . $user['LAST_NAME']);
            $out .= "  [{$user['ID']}] {$name}\n";
        }

        return $out . "\n";
    }

    private function getActivitiesContext(): string {
        $dateFrom = new DateTime(date('Y-m-d', strtotime('-7 days')) . ' 00:00:00', 'Y-m-d H:i:s');
        $dateTo   = new DateTime(date('Y-m-d') . ' 23:59:59', 'Y-m-d H:i:s');

        $activities = ActivityTable::getList([
            'filter' => [
                '>=CREATED' => $dateFrom,
                '<=CREATED' => $dateTo,
            ],
            'select' => ['ID', 'TYPE_ID', 'SUBJECT', 'RESPONSIBLE_ID', 'CREATED', 'COMPLETED'],
        ])->fetchAll();

        if (empty($activities)) return "Активности за последние 7 дней: нет данных.\n";

        $types = [
            1 => 'Звонок',
            2 => 'Встреча',
            4 => 'Задача',
            6 => 'Email',
        ];

        $byType    = [];
        $completed = 0;
        foreach ($activities as $act) {
            $t          = $types[$act['TYPE_ID']] ?? "Тип {$act['TYPE_ID']}";
            $byType[$t] = ($byType[$t] ?? 0) + 1;
            if ($act['COMPLETED'] === 'Y') $completed++;
        }

        $out  = "Активности за последние 7 дней:\n";
        $out .= "Всего: " . count($activities) . ", завершено: {$completed}\n";
        $out .= "По типам:\n";
        foreach ($byType as $type => $cnt) {
            $out .= "  {$type}: {$cnt}\n";
        }

        return $out . "\n";
    }

    private function getGeneralContext(): string {
        $dateFrom = new DateTime(date('Y-m-d', strtotime('-30 days')) . ' 00:00:00', 'Y-m-d H:i:s');
        $dateTo   = new DateTime(date('Y-m-d') . ' 23:59:59', 'Y-m-d H:i:s');

        $leads = LeadTable::getList([
            'filter' => ['>=DATE_CREATE' => $dateFrom, '<=DATE_CREATE' => $dateTo],
            'select' => ['ID'],
        ])->fetchAll();

        $deals = DealTable::getList([
            'filter' => ['>=DATE_CREATE' => $dateFrom, '<=DATE_CREATE' => $dateTo],
            'select' => ['ID', 'CLOSED'],
        ])->fetchAll();

        $leadsCount  = count($leads);
        $dealsTotal  = count($deals);
        $dealsClosed = count(array_filter($deals, fn($d) => $d['CLOSED'] === 'Y'));

        $out  = "Общая сводка за последние 30 дней:\n";
        $out .= "Лидов: {$leadsCount}\n";
        $out .= "Сделок всего: {$dealsTotal}, закрыто: {$dealsClosed}\n";

        return $out . "\n";
    }

    private function containsAny(string $haystack, array $needles): bool {
        foreach ($needles as $needle) {
            if (mb_strpos($haystack, $needle) !== false) return true;
        }
        return false;
    }
}