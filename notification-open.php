<?php
// Opens a notification: marks it read and goes to the page it is about (task, leave, report, request…).
require_once __DIR__ . '/includes/bootstrap.php';
$user=require_roles(['admin','manager','employee','client']);
$notificationId=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if (!$notificationId) fail(404,'Notification not found or expired.');
$notificationId=(int)$notificationId;
$notification=one(
    'SELECT id,sender_id,notification_type,title,message,submission_id,leave_request_id,holiday_id,requirement_id,chat_conversation_id,seo_report_id FROM notifications WHERE id=? AND recipient_id=? AND created_at>=DATE_SUB(NOW(),INTERVAL 1 DAY)',
    [$notificationId,$user['id']]
);
if (!$notification) fail(404,'Notification not found or expired.');
query('UPDATE notifications SET read_at=COALESCE(read_at,NOW()) WHERE id=? AND recipient_id=?',[$notificationId,$user['id']]);

$title=strtolower((string)$notification['title']);
$message=(string)$notification['message'];
$isTaskNotice=$notification['notification_type']==='general'
    && (preg_match('/\b(?:\d+\s+)?tasks?\s+assigned\b|\bwork assignment updated\b|\breminder: task pending\b/i',$title)===1);

/** The employee's task this notification is about (its title appears in the message), newest first. */
$findTask=static function (int $employeeId) use ($message): ?int {
    foreach (rows('SELECT id,title FROM work_assignments WHERE employee_id=? AND deleted_at IS NULL ORDER BY id DESC LIMIT 300',[$employeeId]) as $task) {
        if ($task['title']!=='' && str_contains($message,$task['title'])) return (int)$task['id'];
    }
    return null;
};

if ($notification['submission_id']) {
    $destination=is_staff()
        ? 'manager-work-details.php?id='.(int)$notification['submission_id']
        : 'employee-work-history.php';
} elseif ($notification['seo_report_id']) {
    $destination='seo-reports.php?report_id='.(int)$notification['seo_report_id'];
} elseif (!empty($notification['chat_conversation_id'])) {
    // New chat message: open that conversation.
    $destination='chat.php?id='.(int)$notification['chat_conversation_id'].'#chat-latest';
} elseif ($notification['leave_request_id']) {
    $destination=is_staff()?'manager-leave-requist.php':'my-leave-requests.php';
} elseif ($notification['holiday_id']) {
    $destination='admin-holidays.php';
} elseif ($notification['requirement_id']) {
    $destination=$user['role']==='client'?'client-reuirement.php':'client-reuirement.php#request-'.(int)$notification['requirement_id'];
} elseif ($user['role']==='employee' && $isTaskNotice) {
    // Open the exact task on "My assigned work".
    $taskId=$findTask((int)$user['id']);
    $destination='employee-assigned-work.php'.($taskId?'?task='.$taskId:'');
} elseif (
    is_staff()
    && $notification['notification_type']==='general'
    && str_contains($title,'submitted an assigned task update')
) {
    $destination='manager-assigned-status.php?employee='.(int)$notification['sender_id'];
} elseif ($user['role']==='admin' && $notification['notification_type']==='general' && str_starts_with($title,'client review ·')) {
    $reviewClient = one('SELECT id FROM clients WHERE user_id=? AND deleted_at IS NULL', [$notification['sender_id']]);
    $destination = 'client-follow-ups.php'.($reviewClient ? '?client='.(int) $reviewClient['id'].'&section=reviews#reviews' : '?view=clients&section=reviews');
} elseif ($notification['notification_type']==='general' && (str_starts_with($title,'send to client now') || str_starts_with($title,'scheduled post due'))) {
    // Content schedule reminder: open the posts that are due now.
    $destination='content-schedule.php?tab=due';
} elseif ($notification['notification_type']==='general' && str_starts_with($title,'client approved posting')) {
    $destination='content-schedule.php?purpose=publish&tab=all';
} elseif ($notification['notification_type']==='general' && str_starts_with($title,'content sent')) {
    // Client: a reel / post was sent to them — open their Content page.
    $destination='content-schedule.php';
} elseif ($user['role']==='client' && $notification['notification_type']==='general' && $title==='extra meeting added') {
    $destination='client-monthly-meeting.php#extra-meetings';
} elseif ($notification['notification_type']==='general' && str_starts_with($title,'monthly meeting')) {
    // Monthly client meeting: change requested (staff) or approved / moved (client).
    $destination='client-monthly-meeting.php';
} elseif ($notification['notification_type']==='general' && str_starts_with($title,'quotation')) {
    $destination=is_staff()?'invoices.php?type=quotation':'client-payments.php#quotations';
} elseif ($notification['notification_type']==='general' && (str_starts_with($title,'meeting & shoot') || str_starts_with($title,'shoot '))) {
    // Client meetings & shoots: client confirmed / asked for a change (staff), or a new / updated plan (client).
    $destination=is_staff()
        ? 'client-meetings.php?tab='.(str_contains($title,'change requested')?'change':(str_contains($title,'confirmed')?'confirmed':'all'))
        : 'client-meetings.php';
} elseif ($notification['notification_type']==='general' && $title==='paid ad link ready') {
    $adId = preg_match('/Open ad #(\d+)/', $message, $adLinkMatch) ? (int) $adLinkMatch[1] : 0;
    $ad = one("SELECT a.ad_date FROM client_paid_ads a JOIN clients c ON c.id=a.client_id JOIN client_report_feedback f ON f.client_id=c.id
        AND f.report_kind='paid_ads' AND f.report_month=DATE_FORMAT(a.ad_date,'%Y-%m-01') AND f.paid_ads_snapshot IS NOT NULL
        WHERE a.id=? AND a.deleted_at IS NULL AND c.user_id=? AND c.deleted_at IS NULL AND c.is_active=1", [$adId, $user['id']]);
    $destination = $ad ? 'client-paid-ads.php?month=' . substr($ad['ad_date'], 0, 7) . '#ad-' . $adId : 'client-paid-ads.php';
} elseif ($notification['notification_type']==='general' && preg_match('/^(work report ready|paid ads report ready|payment pending · paid ads|payment received · paid ads|paid ads installment received|next payment · paid ads|paid ads plan ·|client feedback ·)/u',$title,$paidAdsMatch)) {
    // Monthly reports, paid ads payments and the client's answer (Satisfied / Okay / Not satisfied).
    $noticeMonth=preg_match('/\((\d{4}-\d{2})/',$message,$m)?$m[1]:date('Y-m');
    if ($paidAdsMatch[1]==='client feedback ·') {
        $feedbackClient=one('SELECT id FROM clients WHERE user_id=? AND deleted_at IS NULL',[$notification['sender_id']]);
        $clientParam=$feedbackClient?(int)$feedbackClient['id']:0;
        $destination=str_contains($message,'Paid ads report')
            ? 'paid-ads.php?client_id='.$clientParam.'&month='.$noticeMonth.'&tab=report&view=sent#send-report'
            : 'admin-client-work-report.php?client_id='.$clientParam.'&date='.$noticeMonth.'-01#send-report';
    } elseif ($paidAdsMatch[1]==='work report ready') {
        $destination='client-reports.php?month='.$noticeMonth.'#feedback';
    } elseif ($paidAdsMatch[1]==='paid ads report ready') {
        $destination='client-paid-ads.php?month='.$noticeMonth;
    } elseif (in_array($paidAdsMatch[1], ['payment pending · paid ads', 'payment received · paid ads', 'paid ads installment received', 'next payment · paid ads'], true)) {
        $destination='client-payments.php?tab=paid_ads';
    } else {
        $destination='client-paid-ads.php';
    }
} else {
    // Announcements and other messages: show the full message on the Notifications page.
    $destination='manager-notification.php?open='.$notificationId.'#notification-'.$notificationId;
}
redirect($destination);
