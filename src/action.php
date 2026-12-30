<?php // what the page asks for; Unraid checks the csrf token before this runs
require_once __DIR__ . '/engine.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); exit; }
set_time_limit(300);
try {
    switch ($_POST['op'] ?? '') {
        case 'check': echo hk_html(hk_check()); break;
        case 'keep': case 'unkeep': hk_set_keep((string)($_POST['id'] ?? ''), $_POST['op'] === 'keep'); echo hk_html(hk_json(HK_LAST)); break;
        case 'save': hk_save($_POST); echo 'Saved.'; break;
        default: http_response_code(400);
    }
} catch (Throwable $e) { http_response_code(500); echo htmlspecialchars($e->getMessage()); }
