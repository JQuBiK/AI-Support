<?php
use Bitrix\Crm\LeadTable;
use Bitrix\Crm\DealTable;
use Bitrix\Crm\ActivityTable;
use Bitrix\Crm\StatusTable;
use Bitrix\Main\UserTable;
use Bitrix\Main\Type\DateTime;

class Analytics {
    private OpenAI $ai;
    private array  $stageNames  = [];
    private array  $statusNames = [];
    private array  $sourceNames = [];

    //Конструктор класса, инициализация AI и загрузка справочников
    public function __construct(OpenAI $ai) {
        $this->ai = $ai;
        \Bitrix\Main\Loader::includeModule('crm');
        $this->loadDictionaries();
    }

    //Загрузка справочников стадий, статусов и источников из CRM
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

    //Получение названия стадии сделки по коду
    private function stageName(string $code): string {
        return $this->stageNames[$code] ?? $code;
    }

    //Получение названия статуса лида по коду
    private function statusName(string $code): string {
        return $this->statusNames[$code] ?? $code;
    }

    //Получение названия источника по коду
    private function sourceName(string $code): string {
        return $this->sourceNames[$code] ?? $code;
    }

    //Формирование объекта DateTime для начала дня
    private function makeDateFrom(string $date): DateTime {
        return new DateTime($date . ' 00:00:00', 'Y-m-d H:i:s');
    }

    //Формирование объекта DateTime для конца дня
    private function makeDateTo(string $date): DateTime {
        return new DateTime($date . ' 23:59:59', 'Y-m-d H:i:s');
    }

    //Точка входа — выбор раздела аналитики
    public function get(string $section, string $dateFrom, string $dateTo, ?string $userId = null): array {
        switch ($section) {
            case 'managers':
                return $this->getManagersStats($dateFrom, $dateTo, $userId);
            case 'leads':
                return $this->getLeadsStats($dateFrom, $dateTo, $userId);
            case 'deals':
                return $this->getDealsStats($dateFrom, $dateTo, $userId);
            default:
                return ['error' => 'Unknown section'];
        }
    }

    //Получение времени первой реакции менеджера по лиду через таймлайн
    private function getFirstReactionTime(int $leadId, int $leadCreateTimestamp): ?float {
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

        if (!$firstReaction) return null;

        $diffHours = round(($firstReaction['CREATED']->getTimestamp() - $leadCreateTimestamp) / 3600, 1);
        return $diffHours >= 0 ? $diffHours : null;
    }

    //Статистика по менеджерам — лиды, активности, время реакции
    private function getManagersStats(string $dateFrom, string $dateTo, ?string $userId): array {
        $filter = [
            '>=DATE_CREATE' => $this->makeDateFrom($dateFrom),
            '<=DATE_CREATE' => $this->makeDateTo($dateTo),
        ];
        if ($userId) $filter['ASSIGNED_BY_ID'] = $userId;

        $leads = LeadTable::getList([
            'filter' => $filter,
            'select' => ['ID', 'ASSIGNED_BY_ID', 'DATE_CREATE', 'STATUS_ID'],
        ])->fetchAll();

        if (empty($leads)) {
            return ['stats' => [], 'gpt_summary' => 'Нет данных за выбранный период.'];
        }

        $byManager = [];
        foreach ($leads as $lead) {
            $mid = $lead['ASSIGNED_BY_ID'];
            if (!isset($byManager[$mid])) {
                $byManager[$mid] = ['leads' => []];
            }
            $byManager[$mid]['leads'][] = $lead;
        }

        $managerIds  = array_keys($byManager);
        $usersResult = UserTable::getList([
            'filter' => ['ID' => $managerIds],
            'select' => ['ID', 'NAME', 'LAST_NAME'],
        ])->fetchAll();

        $userNames = [];
        foreach ($usersResult as $user) {
            $userNames[$user['ID']] = trim($user['NAME'] . ' ' . $user['LAST_NAME']);
        }

        $stats = [];
        foreach ($byManager as $mid => $data) {
            $activitiesCount = 0;
            $reactionTimes   = [];

            foreach ($data['leads'] as $lead) {
                $activities = ActivityTable::getList([
                    'filter' => [
                        'OWNER_TYPE_ID' => \CCrmOwnerType::Lead,
                        'OWNER_ID'      => $lead['ID'],
                    ],
                    'select' => ['ID'],
                ])->fetchAll();

                $activitiesCount += count($activities);

                $reactionHours = $this->getFirstReactionTime(
                    (int)$lead['ID'],
                    $lead['DATE_CREATE']->getTimestamp()
                );
                if ($reactionHours !== null) {
                    $reactionTimes[] = $reactionHours;
                }
            }

            $avgReaction = count($reactionTimes)
                ? round(array_sum($reactionTimes) / count($reactionTimes), 1)
                : null;

            $stats[] = [
                'manager_id'         => $mid,
                'manager_name'       => $userNames[$mid] ?? "ID {$mid}",
                'leads_count'        => count($data['leads']),
                'activities_count'   => $activitiesCount,
                'avg_reaction_hours' => $avgReaction,
            ];
        }

        usort($stats, fn($a, $b) => $b['leads_count'] - $a['leads_count']);

        $gptInput = "Статистика менеджеров за период {$dateFrom} — {$dateTo}:\n\n";
        foreach ($stats as $s) {
            $reaction  = $s['avg_reaction_hours'] !== null
                ? $s['avg_reaction_hours'] . ' ч.'
                : 'нет данных';
            $gptInput .= "- {$s['manager_name']}: лидов {$s['leads_count']}, ";
            $gptInput .= "активностей {$s['activities_count']}, ";
            $gptInput .= "среднее время реакции {$reaction}\n";
        }

        $gptSummary = $this->ai->ask(
            'Ты аналитик CRM. Тебе дана статистика менеджеров. ' .
            'Дай краткий анализ (3-5 предложений) и 2-3 конкретные рекомендации. ' .
            'Без лишних вступлений, только по делу.',
            $gptInput
        );

        return [
            'stats'       => $stats,
            'gpt_summary' => $gptSummary,
            'period'      => ['from' => $dateFrom, 'to' => $dateTo],
        ];
    }

    //Статистика по лидам — количество, источники, статусы, время обработки
    private function getLeadsStats(string $dateFrom, string $dateTo, ?string $userId): array {
        $filter = [
            '>=DATE_CREATE' => $this->makeDateFrom($dateFrom),
            '<=DATE_CREATE' => $this->makeDateTo($dateTo),
        ];
        if ($userId) $filter['ASSIGNED_BY_ID'] = $userId;

        $leads = LeadTable::getList([
            'filter' => $filter,
            'select' => ['ID', 'STATUS_ID', 'SOURCE_ID', 'DATE_CREATE', 'DATE_CLOSED', 'ASSIGNED_BY_ID'],
        ])->fetchAll();

        if (empty($leads)) {
            return ['stats' => [], 'gpt_summary' => 'Нет данных за выбранный период.'];
        }

        $bySource = [];
        foreach ($leads as $lead) {
            $src            = $this->sourceName($lead['SOURCE_ID'] ?: 'Не указан');
            $bySource[$src] = ($bySource[$src] ?? 0) + 1;
        }
        arsort($bySource);

        $byStatus = [];
        foreach ($leads as $lead) {
            $status            = $this->statusName($lead['STATUS_ID'] ?: 'Не указан');
            $byStatus[$status] = ($byStatus[$status] ?? 0) + 1;
        }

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

        $stats = [
            'total'               => count($leads),
            'by_source'           => $bySource,
            'by_status'           => $byStatus,
            'avg_processing_days' => $avgProcessing,
        ];

        $gptInput  = "Статистика лидов за период {$dateFrom} — {$dateTo}:\n";
        $gptInput .= "Всего лидов: {$stats['total']}\n";
        $gptInput .= "Среднее время обработки: " . ($avgProcessing ?? 'нет данных') . " дней\n\n";
        $gptInput .= "По источникам:\n";
        foreach ($bySource as $src => $cnt) {
            $gptInput .= "- {$src}: {$cnt}\n";
        }
        $gptInput .= "\nПо статусам:\n";
        foreach ($byStatus as $status => $cnt) {
            $gptInput .= "- {$status}: {$cnt}\n";
        }

        $gptSummary = $this->ai->ask(
            'Ты аналитик CRM. Тебе дана статистика по лидам. ' .
            'Дай краткий анализ (3-5 предложений) и 2-3 конкретные рекомендации. ' .
            'Без лишних вступлений, только по делу.',
            $gptInput
        );

        return [
            'stats'       => $stats,
            'gpt_summary' => $gptSummary,
            'period'      => ['from' => $dateFrom, 'to' => $dateTo],
        ];
    }

    //Статистика по сделкам — количество, стадии, суммы, время закрытия
    private function getDealsStats(string $dateFrom, string $dateTo, ?string $userId): array {
        $filter = [
            '>=DATE_CREATE' => $this->makeDateFrom($dateFrom),
            '<=DATE_CREATE' => $this->makeDateTo($dateTo),
        ];
        if ($userId) $filter['ASSIGNED_BY_ID'] = $userId;

        $deals = DealTable::getList([
            'filter' => $filter,
            'select' => ['ID', 'STAGE_ID', 'OPPORTUNITY', 'CURRENCY_ID', 'DATE_CREATE', 'CLOSEDATE', 'ASSIGNED_BY_ID', 'CLOSED'],
        ])->fetchAll();

        if (empty($deals)) {
            return ['stats' => [], 'gpt_summary' => 'Нет данных за выбранный период.'];
        }

        $byStage = [];
        foreach ($deals as $deal) {
            $stage           = $this->stageName($deal['STAGE_ID'] ?: 'Не указана');
            $byStage[$stage] = ($byStage[$stage] ?? 0) + 1;
        }

        $totalAmount  = round(array_sum(array_column($deals, 'OPPORTUNITY')), 2);
        $closedDeals  = array_filter($deals, fn($d) => $d['CLOSED'] === 'Y');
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

        $stats = [
            'total'            => count($deals),
            'closed_count'     => count($closedDeals),
            'total_amount'     => $totalAmount,
            'closed_amount'    => $closedAmount,
            'avg_amount'       => $avgAmount,
            'avg_closing_days' => $avgClosingDays,
            'currency'         => $currency,
            'by_stage'         => $byStage,
        ];

        $gptInput  = "Статистика сделок за период {$dateFrom} — {$dateTo}:\n";
        $gptInput .= "Всего сделок: {$stats['total']}\n";
        $gptInput .= "Закрыто: {$stats['closed_count']}\n";
        $gptInput .= "Общая сумма: {$totalAmount} {$currency}\n";
        $gptInput .= "Сумма закрытых: {$closedAmount} {$currency}\n";
        $gptInput .= "Средний чек: {$avgAmount} {$currency}\n";
        $gptInput .= "Среднее время закрытия: " . ($avgClosingDays ?? 'нет данных') . " дней\n\n";
        $gptInput .= "По стадиям:\n";
        foreach ($byStage as $stage => $cnt) {
            $gptInput .= "- {$stage}: {$cnt}\n";
        }

        $gptSummary = $this->ai->ask(
            'Ты аналитик CRM. Тебе дана статистика по сделкам. ' .
            'Дай краткий анализ (3-5 предложений) и 2-3 конкретные рекомендации. ' .
            'Без лишних вступлений, только по делу.',
            $gptInput
        );

        return [
            'stats'       => $stats,
            'gpt_summary' => $gptSummary,
            'period'      => ['from' => $dateFrom, 'to' => $dateTo],
        ];
    }
}