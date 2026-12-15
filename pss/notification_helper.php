<?php
function aim_notify(PDO $db, int $userId, string $title, string $message, string $type = 'info'): void {
    if ($userId < 1 || !in_array($type, ['info','success','warning'], true)) throw new InvalidArgumentException('Invalid notification');
    $q = $db->prepare('INSERT INTO notifications (user_id,title,message,type) SELECT id,?,?,? FROM users WHERE id = ?');
    if (!$q->execute([$title,$message,$type,$userId]) || $q->rowCount() !== 1) throw new RuntimeException('Notification recipient unavailable');
}
