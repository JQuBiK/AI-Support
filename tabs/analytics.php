<div class="analytics-container">

    <div class="filter-block">
        <div class="filter-row">
            <div class="filter-field">
                <label class="filter-label">РАЗДЕЛ</label>
                <select id="analytics_section" class="filter-select">
                    <option value="managers">Менеджеры</option>
                    <option value="leads">Лиды</option>
                    <option value="deals">Сделки</option>
                </select>
            </div>
            <div class="filter-field">
                <label class="filter-label">ДАТА ОТ</label>
                <input type="date" id="analytics_date_from" class="filter-input">
            </div>
            <div class="filter-field">
                <label class="filter-label">ДАТА ДО</label>
                <input type="date" id="analytics_date_to" class="filter-input">
            </div>
            <div class="filter-field" id="manager_filter_wrap">
                <label class="filter-label">МЕНЕДЖЕР</label>
                <div class="autocomplete-wrap">
                    <input type="text" id="manager_input" class="autocomplete-input filter-input" placeholder="Выберите менеджера" autocomplete="off">
                    <input type="hidden" id="manager_id">
                    <div class="autocomplete-list" id="manager_list"></div>
                </div>
            </div>
        </div>

        <div class="filter-actions">
            <button id="analytics_show_btn" class="btn-primary">Показать</button>
        </div>
    </div>

    <div id="analytics_result"></div>

</div>

<script>
(function($) {

    const dateFrom = new Date();
    dateFrom.setDate(dateFrom.getDate() - 30);
    $('#analytics_date_from').val(dateFrom.toISOString().split('T')[0]);
    $('#analytics_date_to').val(new Date().toISOString().split('T')[0]);

    let allManagers  = [];
    let managerLeads = [];

    //Загрузка списка менеджеров для автокомплита
    function loadManagers() {
        $.get(APP_URL + '/ajax.php', { action: 'getManagers' }, function(res) {
            if (res.users) {
                allManagers = res.users;
            }
        });
    }

    //Фильтрация и отображение выпадающего списка менеджеров
    function renderManagerList(query) {
        const q = query.toLowerCase();
        const filtered = allManagers.filter(function(u) {
            return u.name.toLowerCase().indexOf(q) !== -1;
        });

        $('#manager_list').empty();

        if (!filtered.length) {
            $('#manager_list').hide();
            return;
        }

        filtered.forEach(function(u) {
            const highlighted = u.name.replace(new RegExp('(' + q + ')', 'gi'), '<mark>$1</mark>');
            const item = $('<div class="autocomplete-item"></div>').html(highlighted);
            item.on('click', function() {
                $('#manager_input').val(u.name);
                $('#manager_id').val(u.id);
                $('#manager_list').hide();
            });
            $('#manager_list').append(item);
        });

        $('#manager_list').show();
    }

    //Обработка ввода в поле менеджера
    $('#manager_input').on('input', function() {
        $('#manager_id').val('');
        renderManagerList($(this).val());
    }).on('focus', function() {
        if ($(this).val() === '') renderManagerList('');
    });

    $(document).on('click', function(e) {
        if (!$(e.target).closest('.autocomplete-wrap').length) {
            $('#manager_list').hide();
        }
    });

    //Обработка нажатия кнопки Показать
    $('#analytics_show_btn').on('click', function() {
        const section  = $('#analytics_section').val();
        const dateFrom = $('#analytics_date_from').val();
        const dateTo   = $('#analytics_date_to').val();
        const userId   = $('#manager_id').val() || null;

        if (section === 'managers') {
            if (!userId) {
                $('#analytics_result').html('<div class="error-text">Выберите менеджера из списка.</div>');
                return;
            }
            loadManagerLeads(userId, dateFrom, dateTo);
        } else {
            loadAnalytics(section, dateFrom, dateTo, userId);
        }
    });

    //Загрузка лидов выбранного менеджера
    function loadManagerLeads(userId, dateFrom, dateTo) {
        $('#analytics_result').html('<div class="loader-wrap"><div class="loader"></div></div>');

        $.post(APP_URL + '/ajax.php', {
            action:    'getManagerLeads',
            user_id:   userId,
            date_from: dateFrom,
            date_to:   dateTo,
        }, function(res) {
            if (res.error) {
                $('#analytics_result').html('<div class="error-text">' + res.error + '</div>');
                return;
            }

            managerLeads = res.leads;
            renderManagerLeads(userId, dateFrom, dateTo);

        }).fail(function() {
            $('#analytics_result').html('<div class="error-text">Ошибка запроса.</div>');
        });
    }

    //Отрисовка таблицы лидов менеджера с чекбоксами
    function renderManagerLeads(userId, dateFrom, dateTo) {
        if (!managerLeads.length) {
            $('#analytics_result').html('<div class="error-text">Нет лидов за выбранный период.</div>');
            return;
        }

        let html = '<div class="manager-leads-block">';
        html += '<div class="manager-leads-header">';
        html += '<span>Лидов найдено: ' + managerLeads.length + '</span>';
        html += '<div class="manager-leads-actions">';
        html += '<button class="btn-secondary" id="select_all_btn">Выбрать все</button>';
        html += '<button class="btn-secondary" id="deselect_all_btn">Снять все</button>';
        html += '<button class="btn-primary" id="calc_reaction_btn">Рассчитать</button>';
        html += '</div></div>';

        html += '<table class="analytics-table">';
        html += '<thead><tr>';
        html += '<th><input type="checkbox" id="check_all" checked></th>';
        html += '<th>ЛИД</th>';
        html += '<th>ДАТА СОЗДАНИЯ</th>';
        html += '<th>СТАТУС</th>';
        html += '<th>ИСТОЧНИК</th>';
        html += '<th>ПЕРВАЯ РЕАКЦИЯ</th>';
        html += '<th>ВРЕМЯ РЕАКЦИИ</th>';
        html += '</tr></thead><tbody>';

        managerLeads.forEach(function(lead) {
            const reactionHours = lead.reaction_hours !== null ? lead.reaction_hours + ' ч.' : '<span class="muted">нет данных</span>';
            const reactionTime  = lead.reaction_time || '<span class="muted">—</span>';

            html += '<tr>';
            html += '<td><input type="checkbox" class="lead-check" data-id="' + lead.id + '" checked></td>';
            html += '<td><a href="/crm/lead/details/' + lead.id + '/" target="_blank">' + lead.title + '</a></td>';
            html += '<td>' + lead.date_create + '</td>';
            html += '<td>' + lead.status + '</td>';
            html += '<td>' + lead.source + '</td>';
            html += '<td>' + reactionTime + '</td>';
            html += '<td>' + reactionHours + '</td>';
            html += '</tr>';
        });

        html += '</tbody></table>';
        html += '<div id="reaction_result"></div>';
        html += '</div>';

        $('#analytics_result').html(html);

        //Обработка чекбокса "выбрать все"
        $('#check_all').on('change', function() {
            $('.lead-check').prop('checked', $(this).is(':checked'));
        });

        $('#select_all_btn').on('click', function() {
            $('.lead-check, #check_all').prop('checked', true);
        });

        $('#deselect_all_btn').on('click', function() {
            $('.lead-check, #check_all').prop('checked', false);
        });

        //Расчёт времени реакции по выбранным лидам
        $('#calc_reaction_btn').on('click', function() {
            const selectedIds = [];
            $('.lead-check:checked').each(function() {
                selectedIds.push($(this).data('id'));
            });

            if (!selectedIds.length) {
                $('#reaction_result').html('<div class="error-text">Выберите хотя бы один лид.</div>');
                return;
            }

            $('#reaction_result').html('<div class="loader-wrap"><div class="loader"></div></div>');

            $.post(APP_URL + '/ajax.php', {
                action:    'calcManagerReaction',
                user_id:   userId,
                lead_ids:  selectedIds,
                date_from: dateFrom,
                date_to:   dateTo,
            }, function(res) {
                if (res.error) {
                    $('#reaction_result').html('<div class="error-text">' + res.error + '</div>');
                    return;
                }

                let html = '<div class="reaction-result-block">';
                html += '<div class="reaction-result-cards">';
                html += '<div class="stat-card"><div class="stat-value">' + res.avg + ' ч.</div><div class="stat-label">Среднее время реакции</div></div>';
				//html += '<div class="stat-card"><div class="stat-value">' + res.median + ' ч.</div><div class="stat-label">Медиана</div></div>';
                html += '<div class="stat-card"><div class="stat-value">' + res.count + '</div><div class="stat-label">Учтено лидов</div></div>';
                html += '</div>';

                if (res.gpt_summary) {
                    html += '<div class="analytics-gpt-block">';
                    html += '<div class="gpt-label">АНАЛИЗ И РЕКОМЕНДАЦИИ</div>';
                    html += '<div class="gpt-summary">' + res.gpt_summary + '</div>';
                    html += '</div>';
                }

                html += '</div>';
                $('#reaction_result').html(html);

            }).fail(function() {
                $('#reaction_result').html('<div class="error-text">Ошибка запроса.</div>');
            });
        });
    }

    //Загрузка аналитики по лидам и сделкам
    function loadAnalytics(section, dateFrom, dateTo, userId) {
        $('#analytics_result').html('<div class="loader-wrap"><div class="loader"></div></div>');

        $.post(APP_URL + '/ajax.php', {
            action:    'analytics',
            section:   section,
            date_from: dateFrom,
            date_to:   dateTo,
            user_id:   userId,
        }, function(res) {
            if (res.error) {
                $('#analytics_result').html('<div class="error-text">' + res.error + '</div>');
                return;
            }

            if (!res.stats || (Array.isArray(res.stats) && !res.stats.length) ||
                (typeof res.stats === 'object' && !Array.isArray(res.stats) && !res.stats.total)) {
                $('#analytics_result').html('<div class="error-text">Нет данных за выбранный период.</div>');
                return;
            }

            if (section === 'leads')  renderLeads(res);
            if (section === 'deals')  renderDeals(res);

        }).fail(function() {
            $('#analytics_result').html('<div class="error-text">Ошибка запроса.</div>');
        });
    }

    //Отрисовка результатов по лидам
    function renderLeads(res) {
        const s = res.stats;
        let html = '';

        html += '<div class="stat-cards-row">';
        html += statCard(s.total, 'Всего лидов');
        html += statCard(s.avg_processing_days !== null ? s.avg_processing_days + ' дн.' : 'н/д', 'Среднее время обработки');
        html += '</div>';

        html += '<div class="analytics-tables-row">';

        html += '<div class="analytics-table-block">';
        html += '<div class="table-label">ПО ИСТОЧНИКАМ</div>';
        html += '<table class="analytics-table"><thead><tr><th>ИСТОЧНИК</th><th>КОЛ-ВО</th></tr></thead><tbody>';
        Object.entries(s.by_source).forEach(function([src, cnt]) {
            html += '<tr><td>' + src + '</td><td>' + cnt + '</td></tr>';
        });
        html += '</tbody></table></div>';

        html += '<div class="analytics-table-block">';
        html += '<div class="table-label">ПО СТАТУСАМ</div>';
        html += '<table class="analytics-table"><thead><tr><th>СТАТУС</th><th>КОЛ-ВО</th></tr></thead><tbody>';
        Object.entries(s.by_status).forEach(function([status, cnt]) {
            html += '<tr><td>' + status + '</td><td>' + cnt + '</td></tr>';
        });
        html += '</tbody></table></div>';

        html += '</div>';

        if (res.gpt_summary) {
            html += '<div class="analytics-gpt-block">';
            html += '<div class="gpt-label">АНАЛИЗ И РЕКОМЕНДАЦИИ</div>';
            html += '<div class="gpt-summary">' + res.gpt_summary + '</div>';
            html += '</div>';
        }

        $('#analytics_result').html(html);
    }

    //Отрисовка результатов по сделкам
    function renderDeals(res) {
        const s = res.stats;
        let html = '';

        html += '<div class="stat-cards-row">';
        html += statCard(s.total, 'Всего сделок');
        html += statCard(s.closed_count, 'Закрыто');
        html += statCard(s.total_amount + ' ' + s.currency, 'Общая сумма');
        html += statCard(s.avg_amount + ' ' + s.currency, 'Средний чек');
        html += statCard(s.avg_closing_days !== null ? s.avg_closing_days + ' дн.' : 'н/д', 'Среднее закрытие');
        html += '</div>';

        html += '<div class="analytics-table-block">';
        html += '<div class="table-label">ПО СТАДИЯМ</div>';
        html += '<table class="analytics-table"><thead><tr><th>СТАДИЯ</th><th>КОЛ-ВО</th></tr></thead><tbody>';
        Object.entries(s.by_stage).forEach(function([stage, cnt]) {
            html += '<tr><td>' + stage + '</td><td>' + cnt + '</td></tr>';
        });
        html += '</tbody></table></div>';

        if (res.gpt_summary) {
            html += '<div class="analytics-gpt-block">';
            html += '<div class="gpt-label">АНАЛИЗ И РЕКОМЕНДАЦИИ</div>';
            html += '<div class="gpt-summary">' + res.gpt_summary + '</div>';
            html += '</div>';
        }

        $('#analytics_result').html(html);
    }

    //Вспомогательная функция для генерации карточки с цифрой
    function statCard(value, label) {
        return '<div class="stat-card"><div class="stat-value">' + value + '</div><div class="stat-label">' + label + '</div></div>';
    }

    loadManagers();

})(jQuery);
</script>