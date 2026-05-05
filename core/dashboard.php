<?php
use Bitrix\Crm\LeadTable;
use Bitrix\Crm\DealTable;
use Bitrix\Crm\ActivityTable;
use Bitrix\Crm\StatusTable;
use Bitrix\Main\UserTable;
use Bitrix\Main\Type\DateTime;

class Dashboard {
    private OpenAI $ai;
    private array  $stageNames  = [];
    private array  $statusNames = [];
    private array  $sourceNames = [];

    public function __construct(OpenAI $ai) {
        $this->ai = $ai;
        \Bitrix\Main\Loader::includeModule('crm');
        $this->loadDictionaries();
    }

    private function loadDictionaries(): void {
        $all = StatusTable::getList([
            'select' => ['ENTITY_ID', 'STATUS_ID', 'NAME'],
        ])->fetchAll();

        foreach ($all as $s) {
            if (strpos($s['ENTITY_ID'], 'DEAL_STAGE') === 0) {
                $this->stageNames[$s['STATUS_ID']] = $s['NAME'];
            }
            if ($s['ENTITY_ID'] === 'STATUS') {
                $this->statusNames[$s['STATUS_ID']] = $s['NAME'];
            }
            if ($s['ENTITY_ID'] === 'SOURCE') {
                $this->sourceNames[$s['STATUS_ID']] = $s['NAME'];
            }
        }
    }

    private function makeDateFrom(string $date): DateTime {
        return new DateTime($date . ' 00:00:00', 'Y-m-d H:i:s');
    }

    private function makeDateTo(string $date): DateTime {
        return new DateTime($date . ' 23:59:59', 'Y-m-d H:i:s');
    }

    private function stageName(string $code): string {
        return $this->stageNames[$code] ?? $code;
    }

    private function statusName(string $code): string {
        return $this->statusNames[$code] ?? $code;
    }

    private function sourceName(string $code): string {
        return $this->sourceNames[$code] ?? $code;
    }

    public function get(string $dateFrom, string $dateTo): array {
        return [
            'leads'      => $this->getLeads($dateFrom, $dateTo),
            'deals'      => $this->getDeals($dateFrom, $dateTo),
            'managers'   => $this->getManagers($dateFrom, $dateTo),
            'activities' => $this->getActivities($dateFrom, $dateTo),
        ];
    }

    // -------------------------------------------------------
    // Лиды
    // -------------------------------------------------------
    private function getLeads(string $dateFrom, string $dateTo): array {
        $leads = LeadTable::getList([
            'filter' => [
                '>=DATE_CREATE' => $this->makeDateFrom($dateFrom),
                '<=DATE_CREATE' => $this->makeDateTo($dateTo),
            ],
            'select' => ['ID', 'STATUS_ID', 'SOURCE_ID', 'DATE_CREATE', 'DATE_CLOSED'],
        ])->fetchAll();

        if (empty($leads)) {
            return [
                'total'               => 0,
                'by_status'           => [],
                'by_source'           => [],
                'avg_processing_days' => null,
                'gpt_summary'         => 'Нет данных за выбранный период.',
            ];
        }

        $byStatus = [];
        foreach ($leads as $lead) {
            $s            = $this->statusName($lead['STATUS_ID'] ?: 'Не указан');
            $byStatus[$s] = ($byStatus[$s] ?? 0) + 1;
        }
        arsort($byStatus);

        $bySource = [];
        foreach ($leads as $lead) {
            $s            = $this->sourceName($lead['SOURCE_ID'] ?: 'Не указан');
            $bySource[$s] = ($bySource[$s] ?? 0) + 1;
        }
        arsort($bySource);

        $processingTimes = [];
        foreach ($leads as $lead) {
            if (!empty($lead['DATE_CLOSED'])) {
                $days = round(($lead['DATE_CLOSED']->getTimestamp() - $lead['DATE_CREATE']->getTimestamp()) / 86400, 1);
                if ($days >= 0) $processingTimes[] = $days;
            }
        }
        $avgProcessing = count($processingTimes)
            ? round(array_sum($processingTimes) / count($processingTimes), 1)
            : null;

        $gptInput  = "Лиды за период {$dateFrom} — {$dateTo}:\n";
        $gptInput .= "Всего: " . count($leads) . "\n";
        $gptInput .= "Среднее время обработки: " . ($avgProcessing ?? 'нет данных') . " дней\n";
        $gptInput .= "По статусам:\n";
        foreach ($byStatus as $s => $cnt) $gptInput .= "- {$s}: {$cnt}\n";
        $gptInput .= "По источникам:\n";
        foreach ($bySource as $s => $cnt) $gptInput .= "- {$s}: {$cnt}\n";

        $gptSummary = $this->ai->ask(
            'Ты аналитик CRM. Дай краткий анализ лидов (2-3 предложения) и 1-2 рекомендации. Без вступлений.',
            $gptInput
        );

        return [
            'total'               => count($leads),
            'by_status'           => $byStatus,
            'by_source'           => $bySource,
            'avg_processing_days' => $avgProcessing,
            'gpt_summary'         => $gptSummary,
        ];
    }

    // -------------------------------------------------------
    // Сделки
    // -------------------------------------------------------
    private function getDeals(string $dateFrom, string $dateTo): array {
        $deals = DealTable::getList([
            'filter' => [
                '>=DATE_CREATE' => $this->makeDateFrom($dateFrom),
                '<=DATE_CREATE' => $this->makeDateTo($dateTo),
            ],
            'select' => ['ID', 'STAGE_ID', 'OPPORTUNITY', 'CURRENCY_ID', 'CLOSED', 'DATE_CREATE', 'CLOSEDATE'],
        ])->fetchAll();

        if (empty($deals)) {
            return [
                'total'            => 0,
                'closed_count'     => 0,
                'total_amount'     => 0,
                'closed_amount'    => 0,
                'avg_amount'       => 0,
                'avg_closing_days' => null,
                'currency'         => '',
                'by_stage'         => [],
                'gpt_summary'      => 'Нет данных за выбранный период.',
            ];
        }

        $byStage = [];
        foreach ($deals as $deal) {
            $s           = $this->stageName($deal['STAGE_ID'] ?: 'Не указана');
            $byStage[$s] = ($byStage[$s] ?? 0) + 1;
        }
        arsort($byStage);

        $closedDeals  = array_filter($deals, fn($d) => $d['CLOSED'] === 'Y');
        $totalAmount  = round(array_sum(array_column($deals, 'OPPORTUNITY')), 2);
        $closedAmount = round(array_sum(array_column(array_values($closedDeals), 'OPPORTUNITY')), 2);
        $avgAmount    = count($deals) ? round($totalAmount / count($deals), 2) : 0;
        $currency     = $deals[0]['CURRENCY_ID'] ?? '';

        $closingTimes = [];
        foreach ($closedDeals as $deal) {
            if (!empty($deal['CLOSEDATE'])) {
                $days = round(($deal['CLOSEDATE']->getTimestamp() - $deal['DATE_CREATE']->getTimestamp()) / 86400, 1);
                if ($days >= 0) $closingTimes[] = $days;
            }
        }
        $avgClosingDays = count($closingTimes)
            ? round(array_sum($closingTimes) / count($closingTimes), 1)
            : null;

        $gptInput  = "Сделки за период {$dateFrom} — {$dateTo}:\n";
        $gptInput .= "Всего: " . count($deals) . ", закрыто: " . count($closedDeals) . "\n";
        $gptInput .= "Общая сумма: {$totalAmount} {$currency}, закрытых: {$closedAmount} {$currency}\n";
        $gptInput .= "Средний чек: {$avgAmount} {$currency}\n";
        $gptInput .= "Среднее время закрытия: " . ($avgClosingDays ?? 'нет данных') . " дней\n";
        $gptInput .= "По стадиям:\n";
        foreach ($byStage as $s => $cnt) $gptInput .= "- {$s}: {$cnt}\n";

        $gptSummary = $this->ai->ask(
            'Ты аналитик CRM. Дай краткий анализ сделок (2-3 предложения) и 1-2 рекомендации. Без вступлений.',
            $gptInput
        );

        return [
            'total'            => count($deals),
            'closed_count'     => count($closedDeals),
            'total_amount'     => $totalAmount,
            'closed_amount'    => $closedAmount,
            'avg_amount'       => $avgAmount,
            'avg_closing_days' => $avgClosingDays,
            'currency'         => $currency,
            'by_stage'         => $byStage,
            'gpt_summary'      => $gptSummary,
        ];
    }

    // -------------------------------------------------------
    // Менеджеры
    // -------------------------------------------------------
    private function getManagers(string $dateFrom, string $dateTo): array {
        $leads = LeadTable::getList([
            'filter' => [
                '>=DATE_CREATE' => $this->makeDateFrom($dateFrom),
                '<=DATE_CREATE' => $this->makeDateTo($dateTo),
            ],
            'select' => ['ID', 'ASSIGNED_BY_ID'],
        ])->fetchAll();

        $deals = DealTable::getList([
            'filter' => [
                '>=DATE_CREATE' => $this->makeDateFrom($dateFrom),
                '<=DATE_CREATE' => $this->makeDateTo($dateTo),
            ],
            'select' => ['ID', 'ASSIGNED_BY_ID', 'CLOSED', 'OPPORTUNITY'],
        ])->fetchAll();

        if (empty($leads) && empty($deals)) {
            return ['top_leads' => [], 'top_deals' => [], 'gpt_summary' => 'Нет данных за выбранный период.'];
        }

        // Топ по лидам
        $leadsByManager = [];
        foreach ($leads as $lead) {
            $mid = $lead['ASSIGNED_BY_ID'];
            $leadsByManager[$mid] = ($leadsByManager[$mid] ?? 0) + 1;
        }
        arsort($leadsByManager);

        // Топ по сделкам
        $dealsByManager = [];
        foreach ($deals as $deal) {
            $mid = $deal['ASSIGNED_BY_ID'];
            if (!isset($dealsByManager[$mid])) {
                $dealsByManager[$mid] = ['count' => 0, 'amount' => 0];
            }
            $dealsByManager[$mid]['count']++;
            $dealsByManager[$mid]['amount'] += $deal['OPPORTUNITY'];
        }
        uasort($dealsByManager, fn($a, $b) => $b['amount'] - $a['amount']);

        // Имена пользователей
        $allIds = array_unique(array_merge(array_keys($leadsByManager), array_keys($dealsByManager)));
        $users  = UserTable::getList([
            'filter' => ['ID' => $allIds],
            'select' => ['ID', 'NAME', 'LAST_NAME'],
        ])->fetchAll();

        $userNames = [];
        foreach ($users as $u) {
            $userNames[$u['ID']] = trim($u['NAME'] . ' ' . $u['LAST_NAME']);
        }

        $topLeads = [];
        foreach (array_slice($leadsByManager, 0, 7, true) as $mid => $cnt) {
            $topLeads[] = ['name' => $userNames[$mid] ?? "ID {$mid}", 'count' => $cnt];
        }

        $topDeals = [];
        $currency = $deals[0]['CURRENCY_ID'] ?? '';
        foreach (array_slice($dealsByManager, 0, 7, true) as $mid => $data) {
            $topDeals[] = [
                'name'   => $userNames[$mid] ?? "ID {$mid}",
                'count'  => $data['count'],
                'amount' => $data['amount'],
            ];
        }

        $gptInput  = "Топ менеджеров за период {$dateFrom} — {$dateTo}:\n";
        $gptInput .= "По лидам:\n";
        foreach ($topLeads as $m) $gptInput .= "- {$m['name']}: {$m['count']} лидов\n";
        $gptInput .= "По сделкам:\n";
        foreach ($topDeals as $m) $gptInput .= "- {$m['name']}: {$m['count']} сделок, {$m['amount']} {$currency}\n";

        $gptSummary = $this->ai->ask(
            'Ты аналитик CRM. Дай краткий анализ эффективности менеджеров (2-3 предложения) и 1-2 рекомендации. Без вступлений.',
            $gptInput
        );

        return [
            'top_leads'   => $topLeads,
            'top_deals'   => $topDeals,
            'currency'    => $currency,
            'gpt_summary' => $gptSummary,
        ];
    }

    // -------------------------------------------------------
    // Активности
    // -------------------------------------------------------
    private function getActivities(string $dateFrom, string $dateTo): array {
        $activities = ActivityTable::getList([
            'filter' => [
                '>=CREATED' => $this->makeDateFrom($dateFrom),
                '<=CREATED' => $this->makeDateTo($dateTo),
            ],
            'select' => ['ID', 'TYPE_ID', 'COMPLETED', 'RESPONSIBLE_ID'],
        ])->fetchAll();

        if (empty($activities)) {
            return [
                'total'      => 0,
                'completed'  => 0,
                'by_type'    => [],
                'gpt_summary' => 'Нет данных за выбранный период.',
            ];
        }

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
        arsort($byType);

        $total = count($activities);

        $gptInput  = "Активности за период {$dateFrom} — {$dateTo}:\n";
        $gptInput .= "Всего: {$total}, завершено: {$completed}\n";
        $gptInput .= "По типам:\n";
        foreach ($byType as $t => $cnt) $gptInput .= "- {$t}: {$cnt}\n";

        $gptSummary = $this->ai->ask(
            'Ты аналитик CRM. Дай краткий анализ активностей (2-3 предложения) и 1-2 рекомендации. Без вступлений.',
            $gptInput
        );

        return [
            'total'       => $total,
            'completed'   => $completed,
            'by_type'     => $byType,
            'gpt_summary' => $gptSummary,
        ];
    }
}