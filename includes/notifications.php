<?php
/**
 * In-app notifications for signed-in site members.
 * This module provides the private inbox and read-state layer only. It does
 * not claim to send email or browser push notifications.
 */
declare(strict_types=1);

function jhd_notification_unread_count(PDO $db, int $userId): int {
    if ($userId < 1) return 0;
    $stmt = $db->prepare('SELECT COUNT(*) FROM notification_recipients WHERE user_id=? AND read_at IS NULL');
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

function jhd_notification_total_count(PDO $db, int $userId, bool $unreadOnly = false): int {
    if ($userId < 1) return 0;
    $sql = 'SELECT COUNT(*) FROM notification_recipients WHERE user_id=?';
    if ($unreadOnly) $sql .= ' AND read_at IS NULL';
    $stmt = $db->prepare($sql);
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

function jhd_notification_list(PDO $db, int $userId, int $limit = 25, int $offset = 0, bool $unreadOnly = false): array {
    if ($userId < 1) return [];
    $limit = max(1, min(50, $limit));
    $offset = max(0, min(1000000, $offset));
    $sql = 'SELECT r.id AS recipient_id, r.read_at, r.created_at AS received_at,
                   n.id AS notification_id, n.title, n.body, n.link, n.type, n.created_at,
                   creator.full_name AS sender_name
            FROM notification_recipients r
            INNER JOIN notifications n ON n.id=r.notification_id
            LEFT JOIN users creator ON creator.id=n.created_by
            WHERE r.user_id=?';
    if ($unreadOnly) $sql .= ' AND r.read_at IS NULL';
    $sql .= ' ORDER BY r.created_at DESC, r.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset;
    $stmt = $db->prepare($sql);
    $stmt->execute([$userId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function jhd_notification_mark_read(PDO $db, int $userId, int $recipientId): bool {
    if ($userId < 1 || $recipientId < 1) return false;
    $stmt = $db->prepare('UPDATE notification_recipients SET read_at=COALESCE(read_at, CURRENT_TIMESTAMP) WHERE id=? AND user_id=?');
    $stmt->execute([$recipientId, $userId]);
    if ($stmt->rowCount() > 0) return true;
    $exists = $db->prepare('SELECT 1 FROM notification_recipients WHERE id=? AND user_id=? LIMIT 1');
    $exists->execute([$recipientId, $userId]);
    return (bool)$exists->fetchColumn();
}

function jhd_notification_mark_all_read(PDO $db, int $userId): int {
    if ($userId < 1) return 0;
    $stmt = $db->prepare('UPDATE notification_recipients SET read_at=CURRENT_TIMESTAMP WHERE user_id=? AND read_at IS NULL');
    $stmt->execute([$userId]);
    return $stmt->rowCount();
}

/**
 * @return array{ok:bool,id?:int,recipients?:int,error?:string}
 */
function jhd_notification_create(
    PDO $db,
    int $createdBy,
    string $title,
    string $body,
    string $link = '',
    string $type = 'info',
    ?int $targetUserId = null
): array {
    $title = trim(strip_tags($title));
    $body = trim(strip_tags($body));
    $link = trim($link);
    $allowedTypes = ['info', 'success', 'warning', 'urgent'];

    if ($createdBy < 1) return ['ok' => false, 'error' => 'شناسهٔ مدیر معتبر نیست.'];
    if (mb_strlen($title, 'UTF-8') < 3 || mb_strlen($title, 'UTF-8') > 180) {
        return ['ok' => false, 'error' => 'عنوان اعلان باید بین ۳ تا ۱۸۰ نویسه باشد.'];
    }
    if (mb_strlen($body, 'UTF-8') < 5 || mb_strlen($body, 'UTF-8') > 3000) {
        return ['ok' => false, 'error' => 'متن اعلان باید بین ۵ تا ۳۰۰۰ نویسه باشد.'];
    }
    if (!in_array($type, $allowedTypes, true)) return ['ok' => false, 'error' => 'نوع اعلان معتبر نیست.'];
    if ($targetUserId !== null && $targetUserId < 1) return ['ok' => false, 'error' => 'عضو انتخاب‌شده معتبر نیست.'];
    if ($link !== '' && (
        strlen($link) > 500
        || !str_starts_with($link, '/')
        || str_starts_with($link, '//')
        || str_contains($link, chr(92))
        || preg_match('/[\x00-\x20<>"]/', $link)
        || preg_match('~^[a-z][a-z0-9+.-]*:~i', $link)
    )) {
        return ['ok' => false, 'error' => 'پیوند باید یک نشانی داخلی معتبر از همین وب‌سایت باشد.'];
    }

    $ownsTransaction = !$db->inTransaction();
    try {
        if ($ownsTransaction) $db->beginTransaction();
        if ((string)$db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            $insert = $db->prepare(
                'INSERT INTO notifications (title, body, link, type, audience, target_user_id, created_by, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP) RETURNING id'
            );
            $insert->execute([$title, $body, $link !== '' ? $link : null, $type, $targetUserId === null ? 'all' : 'member', $targetUserId, $createdBy]);
            $notificationId = (int)$insert->fetchColumn();
        } else {
            $insert = $db->prepare(
                'INSERT INTO notifications (title, body, link, type, audience, target_user_id, created_by, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)'
            );
            $insert->execute([$title, $body, $link !== '' ? $link : null, $type, $targetUserId === null ? 'all' : 'member', $targetUserId, $createdBy]);
            $notificationId = (int)$db->lastInsertId();
        }
        if ($notificationId < 1) throw new RuntimeException('Notification insert did not return an ID.');

        if ($targetUserId === null) {
            $recipients = $db->prepare(
                "INSERT INTO notification_recipients (notification_id, user_id, created_at)
                 SELECT ?, id, CURRENT_TIMESTAMP FROM users WHERE is_active=1 AND role='user'"
            );
            $recipients->execute([$notificationId]);
        } else {
            $recipients = $db->prepare(
                "INSERT INTO notification_recipients (notification_id, user_id, created_at)
                 SELECT ?, id, CURRENT_TIMESTAMP FROM users WHERE id=? AND is_active=1 AND role='user'"
            );
            $recipients->execute([$notificationId, $targetUserId]);
        }
        $recipientCount = (int)$recipients->rowCount();
        if ($recipientCount < 1) {
            if ($ownsTransaction && $db->inTransaction()) $db->rollBack();
            return ['ok' => false, 'error' => 'هیچ عضو فعال واجد شرایطی برای دریافت اعلان پیدا نشد.'];
        }
        if ($ownsTransaction) $db->commit();
        return ['ok' => true, 'id' => $notificationId, 'recipients' => $recipientCount];
    } catch (Throwable $e) {
        if ($ownsTransaction && $db->inTransaction()) $db->rollBack();
        error_log('Notification create failed: ' . get_class($e));
        return ['ok' => false, 'error' => 'ثبت اعلان انجام نشد؛ ساختار دیتابیس و دسترسی‌ها را بررسی کنید.'];
    }
}

function jhd_notification_admin_history(PDO $db, int $limit = 30): array {
    $limit = max(1, min(100, $limit));
    $sql = 'SELECT n.id, n.title, n.body, n.link, n.type, n.audience, n.target_user_id,
                   n.created_at, creator.full_name AS creator_name,
                   (SELECT COUNT(*) FROM notification_recipients r WHERE r.notification_id=n.id) AS recipient_count,
                   (SELECT COUNT(*) FROM notification_recipients r WHERE r.notification_id=n.id AND r.read_at IS NOT NULL) AS read_count
            FROM notifications n
            LEFT JOIN users creator ON creator.id=n.created_by
            ORDER BY n.created_at DESC, n.id DESC LIMIT ' . $limit;
    return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
}
