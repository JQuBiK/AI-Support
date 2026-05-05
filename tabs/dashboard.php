<div class="dashboard-container">

    <!-- Фильтр периода -->
    <div class="dashboard-filters">
        <div class="period-presets">
            <button class="period-btn active" data-period="30">30 дней</button>
            <button class="period-btn" data-period="7">7 дней</button>
            <button class="period-btn" data-period="1">Вчера</button>
            <button class="period-btn" data-period="0">Сегодня</button>
            <button class="period-btn" data-period="365">Год</button>
            <button class="period-btn" data-period="custom">Период</button>
        </div>
        <div class="period-custom" id="period_custom" style="display:none;">
            <input type="date" id="dashboard_date_from">
            <span>—</span>
            <input type="date" id="dashboard_date_to">
            <button class="btn-primary" id="dashboard_apply_btn">Применить</button>
        </div>
    </div>

    <!-- Лоадер -->
    <div id="dashboard_loader" class="dashboard-loader">
        <div class="loader"></div>
        <span>Загружаем данные...</span>
    </div>

    <!-- Контент -->
    <div id="dashboard_content" style="display:none;">

        <!-- ===================== ЛИДЫ ===================== -->
        <div class="dashboard-section">
            <div class="dashboard-section-header">
                <h4 class="dashboard-section-title">Лиды</h4>
                <div class="dashboard-section-meta" id="leads_total_badge"></div>
            </div>
            <div class="dashboard-cards" id="leads_cards"></div>
            <div class="dashboard-charts-row">
                <div class="dashboard-chart-wrap">
                    <div class="dashboard-chart-title">По статусам</div>
                    <div id="chart_leads_status"></div>
                </div>
                <div class="dashboard-chart-wrap">
                    <div class="dashboard-chart-title">По источникам</div>
                    <div id="chart_leads_source"></div>
                </div>
            </div>
            <div class="dashboard-gpt">
                <div class="gpt-summary-title">Анализ</div>
                <div class="gpt-summary-text" id="leads_gpt"></div>
            </div>
        </div>

        <!-- ===================== СДЕЛКИ ===================== -->
        <div class="dashboard-section">
            <div class="dashboard-section-header">
                <h4 class="dashboard-section-title">Сделки</h4>
                <div class="dashboard-section-meta" id="deals_total_badge"></div>
            </div>
            <div class="dashboard-cards" id="deals_cards"></div>
            <div class="dashboard-charts-row">
                <div class="dashboard-chart-wrap">
                    <div class="dashboard-chart-title">По стадиям</div>
                    <div id="chart_deals_stage"></div>
                </div>
                <div class="dashboard-chart-wrap">
                    <div class="dashboard-chart-title">Открытые vs Закрытые</div>
                    <div id="chart_deals_closed"></div>
                </div>
            </div>
            <div class="dashboard-gpt">
                <div class="gpt-summary-title">Анализ</div>
                <div class="gpt-summary-text" id="deals_gpt"></div>
            </div>
        </div>

        <!-- ===================== МЕНЕДЖЕРЫ ===================== -->
        <div class="dashboard-section">
            <div class="dashboard-section-header">
                <h4 class="dashboard-section-title">Менеджеры</h4>
            </div>
            <div class="dashboard-charts-row">
                <div class="dashboard-chart-wrap">
                    <div class="dashboard-chart-title">Топ по лидам</div>
                    <div id="chart_managers_leads"></div>
                </div>
                <div class="dashboard-chart-wrap">
                    <div class="dashboard-chart-title">Топ по сумме сделок</div>
                    <div id="chart_managers_deals"></div>
                </div>
            </div>
            <div class="dashboard-gpt">
                <div class="gpt-summary-title">Анализ</div>
                <div class="gpt-summary-text" id="managers_gpt"></div>
            </div>
        </div>

        <!-- ===================== АКТИВНОСТИ ===================== -->
        <div class="dashboard-section">
            <div class="dashboard-section-header">
                <h4 class="dashboard-section-title">Активности</h4>
                <div class="dashboard-section-meta" id="activities_total_badge"></div>
            </div>
            <div class="dashboard-cards" id="activities_cards"></div>
            <div class="dashboard-charts-row">
                <div class="dashboard-chart-wrap">
                    <div class="dashboard-chart-title">По типам</div>
                    <div id="chart_activities_type"></div>
                </div>
                <div class="dashboard-chart-wrap">
                    <div class="dashboard-chart-title">Завершённые vs Незавершённые</div>
                    <div id="chart_activities_completed"></div>
                </div>
            </div>
            <div class="dashboard-gpt">
                <div class="gpt-summary-title">Анализ</div>
                <div class="gpt-summary-text" id="activities_gpt"></div>
            </div>
        </div>

    </div>

    <div id="dashboard_error" style="display:none;" class="error-text"></div>

</div>

<script>
(function($){

    // ApexCharts
    if (typeof ApexCharts === 'undefined') {
        const script = document.createElement('script');
        script.src = 'https://cdn.jsdelivr.net/npm/apexcharts';
        document.head.appendChild(script);
        script.onload = function() { initDashboard(); };
    } else {
        initDashboard();
    }

    let currentDateFrom = '';
    let currentDateTo   = '';
    let charts          = {};

    function initDashboard() {
        setPreset(30);
    }

    function setPreset(period) {
        const today = new Date();
        let from, to;

        to = formatDate(today);

        if (period === 0) {
            from = formatDate(today);
        } else if (period === 1) {
            const yesterday = new Date(today);
            yesterday.setDate(yesterday.getDate() - 1);
            from = formatDate(yesterday);
            to   = formatDate(yesterday);
        } else {
            const fromDate = new Date(today);
            fromDate.setDate(fromDate.getDate() - period);
            from = formatDate(fromDate);
        }

        currentDateFrom = from;
        currentDateTo   = to;

        $('#dashboard_date_from').val(from);
        $('#dashboard_date_to').val(to);

        loadDashboard();
    }

    function formatDate(d) {
        const y = d.getFullYear();
        const m = String(d.getMonth() + 1).padStart(2, '0');
        const day = String(d.getDate()).padStart(2, '0');
        return y + '-' + m + '-' + day;
    }

    function loadDashboard() {
        $('#dashboard_error').hide();
        $('#dashboard_content').hide();
        $('#dashboard_loader').show();

        destroyCharts();

        $.post(APP_URL + '/ajax.php', {
            action:    'dashboard',
            date_from: currentDateFrom,
            date_to:   currentDateTo,
        }, function(res) {
            $('#dashboard_loader').hide();

            if (res.error) {
                $('#dashboard_error').text(res.error).show();
                return;
            }

            renderLeads(res.leads);
            renderDeals(res.deals);
            renderManagers(res.managers);
            renderActivities(res.activities);

            $('#dashboard_content').show();

        }).fail(function() {
            $('#dashboard_loader').hide();
            $('#dashboard_error').text('Ошибка запроса.').show();
        });
    }

    // ===================== ЛИДЫ =====================
    function renderLeads(data) {
        $('#leads_total_badge').text('Всего: ' + data.total);

        let cards = '';
        cards += statCard(data.total, 'Лидов');
        cards += statCard(data.avg_processing_days !== null ? data.avg_processing_days + ' дн.' : 'н/д', 'Среднее время обработки');
        $('#leads_cards').html(cards);

        if (data.total > 0) {
            renderDonut('chart_leads_status', Object.keys(data.by_status), Object.values(data.by_status));
            renderDonut('chart_leads_source', Object.keys(data.by_source), Object.values(data.by_source));
        } else {
            $('#chart_leads_status').html('<div class="no-data">Нет данных</div>');
            $('#chart_leads_source').html('<div class="no-data">Нет данных</div>');
        }

        $('#leads_gpt').text(data.gpt_summary);
    }

    // ===================== СДЕЛКИ =====================
    function renderDeals(data) {
        $('#deals_total_badge').text('Всего: ' + data.total);

        let cards = '';
        cards += statCard(data.total, 'Сделок');
        cards += statCard(data.closed_count, 'Закрыто');
        cards += statCard(data.total_amount + ' ' + data.currency, 'Общая сумма');
        cards += statCard(data.avg_amount + ' ' + data.currency, 'Средний чек');
        cards += statCard(data.avg_closing_days !== null ? data.avg_closing_days + ' дн.' : 'н/д', 'Среднее закрытие');
        $('#deals_cards').html(cards);

        if (data.total > 0) {
            renderDonut('chart_deals_stage', Object.keys(data.by_stage), Object.values(data.by_stage));
            renderDonut('chart_deals_closed',
                ['Закрытые', 'Открытые'],
                [data.closed_count, data.total - data.closed_count]
            );
        } else {
            $('#chart_deals_stage').html('<div class="no-data">Нет данных</div>');
            $('#chart_deals_closed').html('<div class="no-data">Нет данных</div>');
        }

        $('#deals_gpt').text(data.gpt_summary);
    }

    // ===================== МЕНЕДЖЕРЫ =====================
    function renderManagers(data) {
        if (data.top_leads && data.top_leads.length) {
            renderBar(
                'chart_managers_leads',
                data.top_leads.map(m => m.name),
                data.top_leads.map(m => m.count),
                'Лидов'
            );
        } else {
            $('#chart_managers_leads').html('<div class="no-data">Нет данных</div>');
        }

        if (data.top_deals && data.top_deals.length) {
            renderBar(
                'chart_managers_deals',
                data.top_deals.map(m => m.name),
                data.top_deals.map(m => m.amount),
                data.currency || ''
            );
        } else {
            $('#chart_managers_deals').html('<div class="no-data">Нет данных</div>');
        }

        $('#managers_gpt').text(data.gpt_summary);
    }

    // ===================== АКТИВНОСТИ =====================
    function renderActivities(data) {
        $('#activities_total_badge').text('Всего: ' + data.total);

        const pending = data.total - data.completed;
        let cards = '';
        cards += statCard(data.total, 'Всего активностей');
        cards += statCard(data.completed, 'Завершено');
        cards += statCard(pending, 'В процессе');
        $('#activities_cards').html(cards);

        if (data.total > 0) {
            renderDonut('chart_activities_type', Object.keys(data.by_type), Object.values(data.by_type));
            renderDonut('chart_activities_completed',
                ['Завершённые', 'Незавершённые'],
                [data.completed, pending]
            );
        } else {
            $('#chart_activities_type').html('<div class="no-data">Нет данных</div>');
            $('#chart_activities_completed').html('<div class="no-data">Нет данных</div>');
        }

        $('#activities_gpt').text(data.gpt_summary);
    }

    // ===================== ГРАФИКИ =====================
    function renderDonut(id, labels, series) {
        if (charts[id]) { charts[id].destroy(); }

        charts[id] = new ApexCharts(document.getElementById(id), {
            chart: {
                type:    'donut',
                height:  300,
                toolbar: { show: false },
            },
            series:   series,
            labels:   labels,
            colors:   ['#1e2a3a', '#2d3e52', '#4a6080', '#6b8cae', '#8fafc9', '#b3cce0', '#d6e6f0'],
            legend: {
                position: 'bottom',
                fontSize: '12px',
            },
            dataLabels: {
                enabled: true,
                formatter: function(val) {
                    return Math.round(val) + '%';
                },
            },
            plotOptions: {
                pie: {
                    donut: {
                        size: '60%',
                    },
                },
            },
            tooltip: {
                y: {
                    formatter: function(val) { return val; },
                },
            },
        });

        charts[id].render();
    }

    function renderBar(id, categories, data, unit) {
        if (charts[id]) { charts[id].destroy(); }

        charts[id] = new ApexCharts(document.getElementById(id), {
            chart: {
                type:    'bar',
                height:  300,
                toolbar: { show: false },
            },
            series: [{
                name: unit,
                data: data,
            }],
            xaxis: {
                categories: categories,
                labels: {
                    style: { fontSize: '12px' },
                    trim:  true,
                    maxHeight: 80,
                },
            },
            colors:      ['#1e2a3a'],
            plotOptions: {
                bar: {
                    borderRadius:  4,
                    horizontal:    true,
                    dataLabels: { position: 'top' },
                },
            },
            dataLabels: {
                enabled:  true,
                offsetX:  8,
                style: {
                    fontSize: '12px',
                    colors:   ['#333'],
                },
            },
            grid: {
                borderColor: '#f0f4f8',
            },
            tooltip: {
                y: {
                    formatter: function(val) { return val + ' ' + unit; },
                },
            },
        });

        charts[id].render();
    }

    function statCard(value, label) {
        return '<div class="stat-card"><div class="stat-value">' + value + '</div><div class="stat-label">' + label + '</div></div>';
    }

    function destroyCharts() {
        Object.values(charts).forEach(function(c) {
            try { c.destroy(); } catch(e) {}
        });
        charts = {};
    }

    // ===================== СОБЫТИЯ =====================
    $('html').on('click', '.period-btn', function() {
        $('.period-btn').removeClass('active');
        $(this).addClass('active');

        const period = $(this).data('period');

        if (period === 'custom') {
            $('#period_custom').show();
            return;
        }

        $('#period_custom').hide();
        setPreset(parseInt(period));
    });

    $('#dashboard_apply_btn').on('click', function() {
        const from = $('#dashboard_date_from').val();
        const to   = $('#dashboard_date_to').val();

        if (!from || !to) return;

        currentDateFrom = from;
        currentDateTo   = to;
        loadDashboard();
    });

})(jQuery);
</script>