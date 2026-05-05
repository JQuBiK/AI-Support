<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/header.php';
if (!$USER->IsAuthorized()) {
    LocalRedirect('/');
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/core/openai.php';
require_once __DIR__ . '/core/analytics.php';
require_once __DIR__ . '/core/chat.php';
require_once __DIR__ . '/core/dashboard.php';
\Bitrix\Main\Loader::includeModule('crm');
$APPLICATION->SetTitle('AI Support');
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="/local/tools/ai_support/css/style.css?<?= rand(1, 99999) ?>">
    <script src="/local/tools/ai_support/js/jquery-3.6.0.min.js"></script>
</head>
<body class="ai-main-container">
<div class="ai-sidebar">
    <div class="ai-logo">
        <span>AI Support</span>
    </div>
    <ul class="ai-nav">
        <li>
            <a href="#" class="ai-menu-btn active" data-tab="dashboard">
                Дашборд
            </a>
        </li>
        <li>
            <a href="#" class="ai-menu-btn" data-tab="analytics">
                Аналитика
            </a>
        </li>
        <li>
            <a href="#" class="ai-menu-btn" data-tab="conversation">
                Переписка
            </a>
        </li>
        <li>
            <a href="#" class="ai-menu-btn" data-tab="documents">
                Документы
            </a>
        </li>
        <li>
            <a href="#" class="ai-menu-btn" data-tab="chat">
                AI Чат
            </a>
        </li>
        <li class="ai-nav-user">
            <span id="current_user_name"><?= htmlspecialchars($USER->GetFullName()) ?></span>
        </li>
    </ul>
</div>
<section class="ai-content">
    <div class="ai-content-header">
        <h3 id="ai-page-title">Дашборд</h3>
    </div>
    <div id="ai-work-area"></div>
</section>
<script>
    const APP_URL = '/local/tools/ai_support';
</script>
<script src="/local/tools/ai_support/js/script.js?<?= rand(1, 99999) ?>"></script>
</body>
</html>
<?php require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/footer.php'; ?>