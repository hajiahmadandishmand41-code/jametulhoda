<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/notifications.php';

$checks = 0;
$failures = [];
$check = static function (string $name, bool $ok) use (&$checks, &$failures): void {
    $checks++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
    if (!$ok) $failures[] = $name;
};

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, role TEXT NOT NULL, is_active INTEGER NOT NULL, full_name TEXT NOT NULL DEFAULT '')");
$db->exec("CREATE TABLE notifications (
    id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, body TEXT NOT NULL, link TEXT NULL,
    type TEXT NOT NULL, audience TEXT NOT NULL, target_user_id INTEGER NULL, created_by INTEGER NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
)");
$db->exec("CREATE TABLE notification_recipients (
    id INTEGER PRIMARY KEY AUTOINCREMENT, notification_id INTEGER NOT NULL REFERENCES notifications(id) ON DELETE CASCADE,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, read_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(notification_id,user_id)
)");
$db->exec("INSERT INTO users(id,role,is_active,full_name) VALUES
    (1,'user',1,'Member One'),(2,'user',1,'Member Two'),(3,'user',0,'Disabled Member'),
    (4,'admin',1,'Content Admin')");

$sent = jhd_notification_create($db, 4, 'اطلاعیهٔ آزمایشی', 'متن آزمایشی اعلان برای بررسی صندوق داخلی.', '/news', 'info');
$check('broadcast notification is created', !empty($sent['ok']));
$check('broadcast targets active members only', (int)($sent['recipients'] ?? 0) === 2);
$check('two member receipts are created', (int)$db->query('SELECT COUNT(*) FROM notification_recipients')->fetchColumn() === 2);
$check('admin and disabled accounts receive no member notice', (int)$db->query('SELECT COUNT(*) FROM notification_recipients WHERE user_id IN (3,4)')->fetchColumn() === 0);
$check('unread count is scoped to one account', jhd_notification_unread_count($db, 1) === 1 && jhd_notification_unread_count($db, 2) === 1);

$rows1 = jhd_notification_list($db, 1);
$rows2 = jhd_notification_list($db, 2);
$id1 = (int)($rows1[0]['recipient_id'] ?? 0);
$id2 = (int)($rows2[0]['recipient_id'] ?? 0);
$check('inbox is recipient-scoped', count($rows1) === 1 && count($rows2) === 1 && $id1 !== $id2);
$check('member cannot mark another member receipt as read', jhd_notification_mark_read($db, 1, $id2) === false && jhd_notification_unread_count($db, 2) === 1);
$check('member can mark own notice as read', jhd_notification_mark_read($db, 1, $id1) && jhd_notification_unread_count($db, 1) === 0);
$check('mark-all-read changes only the selected account', jhd_notification_mark_all_read($db, 2) === 1 && jhd_notification_unread_count($db, 2) === 0);

$single = jhd_notification_create($db, 4, 'پیام اختصاصی', 'این پیام فقط برای عضو نخست است.', '', 'warning', 1);
$check('single-member send succeeds for active public member', !empty($single['ok']) && (int)($single['recipients'] ?? 0) === 1);
$check('single-member send is not visible to other accounts', jhd_notification_total_count($db, 1) === 2 && jhd_notification_total_count($db, 2) === 1);
$badExternal = jhd_notification_create($db, 4, 'پیوند نامعتبر', 'این پیام نباید ثبت شود.', 'https://example.com', 'info');
$check('external links are rejected', empty($badExternal['ok']));
$badRole = jhd_notification_create($db, 4, 'ارسال نامعتبر', 'مدیر نباید مخاطب عضو باشد.', '', 'info', 4);
$check('staff account cannot be selected as a member recipient', empty($badRole['ok']));
$check('admin history reports recipient and read counts', (int)(jhd_notification_admin_history($db)[0]['recipient_count'] ?? -1) === 1);

echo PHP_EOL . $checks . ' notification checks; ' . count($failures) . ' failures.' . PHP_EOL;
if ($failures) exit(1);
