<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/salary-calc.php';
require_once __DIR__ . '/wishes.php';

/** Role name shown on screen: the admin is the Managing Director. */
function role_label(string $role): string
{
    return ['admin' => 'Managing Director', 'manager' => 'Manager', 'employee' => 'Employee', 'client' => 'Client'][$role] ?? ucfirst($role);
}

function icon(string $name): string
{
    $paths = [
        'dashboard' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
        'people' => '<circle cx="9" cy="8" r="3"/><path d="M3 21v-3a6 6 0 0 1 12 0v3M16 5a3 3 0 0 1 0 6m2 4a5 5 0 0 1 3 4v2"/>',
        'briefcase' => '<rect x="3" y="7" width="18" height="14" rx="2"/><path d="M8 7V3h8v4M3 12a23 23 0 0 0 18 0M12 11v4"/>',
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 11h18m-13 4h2m4 0h2"/>',
        'bell' => '<path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/>',
        'lock' => '<rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V6a4 4 0 0 1 8 0v4m-4 5v2"/>',
        'document' => '<path d="M14 3H5v18h14V8Zm0 0v5h5M8 12h8m-8 4h6"/>',
        'logout' => '<path d="M9 3H4v18h5m5-14 5 5-5 5M9 12h12"/>',
        'eye' => '<path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>',
        'edit' => '<path d="m16 3 5 5-12 12-6 1 1-6L16 3Z"/><path d="m14 5 5 5"/>',
        'delete' => '<path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7m4-7v7"/>',
        'download' => '<path d="M12 3v12m-5-5 5 5 5-5M4 16v5h16v-5"/>',
        'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'tasks' => '<path d="M10 6h11M10 12h11M10 18h11M3 6l1.5 1.5L7 5M3 12l1.5 1.5L7 11M3 18l1.5 1.5L7 17"/>',
        'folder' => '<path d="M3 6a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2Z"/>',
        'megaphone' => '<path d="M3 10v4h4l7 4V6L7 10H3Zm14-1a4 4 0 0 1 0 6"/>',
        'chart' => '<path d="M3 21h18M6 17v-5m5 5V7m5 10v-8m4 8V4"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1Z"/>',
        'chat' => '<path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12Z"/>',
        'card' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18M7 15h4"/>',
        'money' => '<rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/><path d="M6 10v4m12-4v4"/>',
        'inbox' => '<path d="M22 13h-6l-2 3h-4l-2-3H2M5 5h14l3 8v6H2v-6Z"/>',
        'chevron' => '<path d="m6 9 6 6 6-6"/>',
        'pen' => '<path d="m12 19 7-7 3 3-7 7-3-3Z"/><path d="m18 13-1.5-7.5L2 2l3.5 14.5L13 18l5-5ZM2 2l7.6 7.6"/><circle cx="11" cy="11" r="2"/>',
        'camera' => '<path d="M4 8h3l2-3h6l2 3h3a1 1 0 0 1 1 1v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V9a1 1 0 0 1 1-1z"/><circle cx="12" cy="13.5" r="3.5"/>',
        'video' => '<rect x="2" y="6" width="14" height="12" rx="2"/><path d="m16 10 6-3v10l-6-3"/>',
        'code' => '<path d="m8 8-5 4 5 4m8-8 5 4-5 4M14 4l-4 16"/>',
        'search' => '<circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/>',
        'printer' => '<path d="M6 9V3h12v6M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="7"/>',
        'phone' => '<path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1.9.4 1.8.7 2.7a2 2 0 0 1-.5 2.1L8 9.8a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.7.7a2 2 0 0 1 1.7 2Z"/>',
        'more' => '<circle cx="5" cy="12" r="1.3"/><circle cx="12" cy="12" r="1.3"/><circle cx="19" cy="12" r="1.3"/>',
        'kebab' => '<circle cx="12" cy="5" r="1.3"/><circle cx="12" cy="12" r="1.3"/><circle cx="12" cy="19" r="1.3"/>',
        'paperclip' => '<path d="m21.4 11.1-9.2 9.2a6 6 0 0 1-8.5-8.5l9.2-9.2a4 4 0 0 1 5.7 5.7l-9.2 9.2a2 2 0 0 1-2.8-2.8l8.5-8.5"/>',
        'smile' => '<circle cx="12" cy="12" r="10"/><path d="M8.5 9h.01M15.5 9h.01M8 14a5 5 0 0 0 8 0"/>',
        'mic' => '<rect x="8.5" y="2" width="7" height="13" rx="3.5"/><path d="M5 11.5a7 7 0 0 0 14 0M12 18.5V22M9 22h6"/>',
        'send' => '<path d="M22 2 11 13M22 2l-7 20-4-9-9-4Z"/>',
        'plus' => '<path d="M12 5v14M5 12h14"/>',
        'check' => '<path d="m5 12.5 4.5 4.5L19 7"/>',
        'image' => '<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-5-5L5 21"/>',
        'user' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'list' => '<path d="M9 6h11M9 12h11M9 18h11M4 6h.01M4 12h.01M4 18h.01"/>',
        'carousel' => '<rect x="6" y="4" width="12" height="16" rx="2"/><path d="M3 7v10M21 7v10"/>',
        'gift' => '<rect x="3" y="8" width="18" height="4" rx="1"/><path d="M12 8v13M5 12v9h14v-9M12 8S10.5 3 7.5 4 9 8 12 8Zm0 0s1.5-5 4.5-4S15 8 12 8Z"/>',
        'key' => '<circle cx="8" cy="15" r="4"/><path d="m11 12 9-9m-4 4 3 3m-6 0 2 2"/>',
        'store' => '<path d="M3 9l1.5-5h15L21 9M3 9v11h18V9M3 9a3 3 0 0 0 6 0 3 3 0 0 0 6 0 3 3 0 0 0 6 0M9 20v-6h6v6"/>',
    ];
    return '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($paths[$name] ?? '') . '</svg>';
}
/** Chat messages from others that this user has not read yet (sidebar badge). */
function chat_unread_count(int $userId): int
{
    try {
        return count_value('SELECT COUNT(*) FROM chat_messages m JOIN chat_participants p ON p.conversation_id=m.conversation_id AND p.user_id=? WHERE m.id>p.last_read_message_id AND m.sender_id<>? AND m.deleted_at IS NULL', [$userId, $userId]);
    } catch (Throwable $e) { return 0; }
}
function page_start(string $title, string $active = '', bool $showHeading = true): void
{
    $user = require_roles(['admin','manager','employee','client']);
    if (!empty($user['real_role'])) $user['role'] = $user['real_role']; // employee using a page given by the Managing Director
    try { query('UPDATE users SET last_seen_at=NOW() WHERE id=? AND (last_seen_at IS NULL OR last_seen_at<NOW()-INTERVAL 30 SECOND)', [$user['id']]); } catch (Throwable $e) { /* presence is best-effort */ }
    require_once __DIR__.'/content-schedule.php';
    content_schedule_send_reminders(); // scheduled reels/posts: reminders go out on page loads (no cron needed)
    $dashboard = dashboard_path($user);
    if ($user['role'] === 'admin') {
        $nav = [$dashboard => 'Dashboard', 'departments.php' => 'Department', 'admin-employees.php' => 'Employee', 'manager-assign-work.php' => 'Assign work', 'add-client.php' => 'Client'];
    } else {
        $nav = [$dashboard => 'Dashboard', 'admin-employees.php' => is_staff()?'Employees':'My details', 'add-client.php' => 'Clients'];
    }
    if ($user['role']==='employee') { unset($nav['add-client.php']); $nav['employee-brands-assets.php']='Brand assets'; }
    if (is_staff()) {
        $nav['website-details.php'] = 'Website Details';
        $nav += ['admin-client-work-report.php' => 'Client work report', 'manager-assign-work.php' => 'Assign work', 'manager-dailywork.php' => 'Daily work reports', 'manager-monthly-design-report.php' => 'Work report', 'client-reuirement.php' => 'Client requests', 'paid-ads.php' => 'Paid ads', 'manager-assigned-status.php' => 'Assigned work status'];
    } else {
        $nav += ['employee-brands-assets.php' => 'Brand assets'];
    }
    if (!is_staff()) {
        $nav['employee-daily-work.php'] = 'Update daily work';
        $nav['employee-assigned-work.php'] = 'My assigned work';
    }
    if ($user['role']==='admin') $nav['employee-attendance.php']='Employee attendance';
    if (is_staff()) $nav['manager-leave-requist.php']='Leave requests';
    if (!is_staff()) $nav['employee-work-history.php']='My submitted work';
    if (!is_staff()) $nav['employee-profile.php']='My profile & salary';
    if (is_staff()) $nav['payslips.php'] = 'Employee payslips';
    if (is_staff()) { $cmChange=count_value("SELECT COUNT(*) FROM client_engagements WHERE deleted_at IS NULL AND status='scheduled' AND client_response='change_requested'"); $nav['client-meetings.php'] = 'Client shoots'.($cmChange?' ('.$cmChange.')':''); $mmPending=count_value("SELECT COUNT(*) FROM client_meeting_changes WHERE status='pending'"); $nav['client-monthly-meeting.php'] = 'Monthly meetings'.($mmPending?' ('.$mmPending.')':''); }
    if (is_staff()) { $reviewCount=pending_review_count(); $nav['attendance-approvals.php']='Attendance approvals'.($reviewCount?' ('.$reviewCount.')':''); $nav['employee-salary.php']='Employee salary'; }
    $nav['admin-holidays.php'] = 'Holidays';
    $unread=count_value('SELECT COUNT(*) FROM notifications WHERE recipient_id=? AND read_at IS NULL AND created_at>=DATE_SUB(NOW(),INTERVAL 1 DAY)',[$user['id']]);
    $nav['manager-notification.php'] = 'Notifications'.($unread?' ('.$unread.')':'');
    $chatUnread=chat_unread_count((int)$user['id']);
    if (in_array($user['role'],['admin','manager','employee'],true)) { $nav['chat.php']='Chat'.($chatUnread?' ('.$chatUnread.')':''); $nav['zoom-meetings.php']='Zoom meetings'; }
    $nav['change-password.php'] = 'Change password';
    if (!is_staff() && $user['role']==='employee') $nav['apply-leaves.php']='Apply leave';
    if ($user['role']==='client') $nav=['client-dashboard.php'=>'Dashboard','client-reuirement.php'=>'Request work','client-monthly-meeting.php'=>'Monthly meeting','client-meetings.php'=>'Shoots','chat.php'=>'Chat'.($chatUnread?' ('.$chatUnread.')':''),'manager-notification.php'=>'Notifications'.($unread?' ('.$unread.')':''),'client-details.php'=>'Details','client-payments.php'=>'Payments','client-paid-ads.php'=>'Paid Ads Reports','client-reports.php'=>'Reports','change-password.php'=>'Change password'];
    $adminNav = null;
    if ($user['role'] === 'admin') {
        // New work reports the admin has not seen yet (cleared when the Daily Work Report page is opened).
        $todayReports = count_value("SELECT COUNT(*) FROM notifications WHERE recipient_id=? AND notification_type='work_submitted' AND read_at IS NULL AND created_at>=DATE_SUB(NOW(),INTERVAL 1 DAY)", [$user['id']]);
        $pendingLeaves = count_value("SELECT COUNT(*) FROM leave_requests WHERE status='pending'");
        $pendingReviews = pending_review_count();
        $deskDue = count_value("SELECT COUNT(*) FROM todo_tasks WHERE user_id=? AND status='open' AND expected_date<=CURDATE()", [$user['id']]);
        // Managing Director sidebar, grouped by what the MD looks after (same pages as before, clearer order).
        $adminNav = [
            '' => [
                ['href' => $dashboard, 'label' => 'Dashboard', 'icon' => 'dashboard'],
                ['href' => 'admin-desk.php', 'label' => 'To-do', 'icon' => 'check', 'badge' => $deskDue, 'match' => ['admin-desk.php', 'admin-todo.php']],
                ['href' => 'finance-report.php', 'label' => 'Profit & loss', 'icon' => 'chart'],
            ],
            'Clients' => [
                ['href' => 'ongoing-work.php', 'label' => 'Ongoing Work', 'icon' => 'tasks'],
                ['href' => 'add-client.php', 'label' => 'Projects & Clients', 'icon' => 'folder'],
                ['href' => 'website-details.php', 'label' => 'Website Details', 'icon' => 'code'],
                ['href' => 'client-reuirement.php', 'label' => 'Client Requests', 'icon' => 'inbox'],
                ['href' => 'seo-client-briefs.php', 'label' => 'SEO Client Briefs', 'icon' => 'list'],
                ['href' => 'seo-reports.php', 'label' => 'SEO Reports', 'icon' => 'chart', 'badge' => count_value("SELECT COUNT(*) FROM seo_monthly_reports r JOIN clients c ON c.id=r.client_id WHERE r.sent_at IS NULL AND c.deleted_at IS NULL")],
                ['href' => 'paid-ads.php', 'label' => 'Paid Ads', 'icon' => 'megaphone', 'badge' => count_value("SELECT COUNT(*) FROM client_paid_ads WHERE deleted_at IS NULL AND payment_status='pending' AND schedule_id IS NULL")],
                ['href' => 'client-follow-ups.php?view=clients&section=reviews', 'label' => 'Client Payments & Reviews', 'icon' => 'tasks', 'match' => ['client-follow-ups.php']],
                ['href' => 'client-monthly-meeting.php', 'label' => 'Monthly meetings', 'icon' => 'people', 'badge' => count_value("SELECT COUNT(*) FROM client_meeting_changes WHERE status='pending'")],
                ['href' => 'client-extra-meetings.php', 'label' => 'Extra meetings', 'icon' => 'calendar'],
                ['href' => 'client-meetings.php', 'label' => 'Shoots', 'icon' => 'camera', 'badge' => count_value("SELECT COUNT(*) FROM client_engagements WHERE deleted_at IS NULL AND status='scheduled' AND client_response='change_requested'"), 'match' => ['client-meetings.php', 'client-meeting-form.php', 'client-meeting-view.php']],
            ],
            'Team & HR' => [
                ['href' => 'departments.php', 'label' => 'Departments', 'icon' => 'briefcase'],
                ['href' => 'admin-employees.php', 'label' => 'Employees', 'icon' => 'people'],
                ['href' => 'employee-attendance.php', 'label' => 'Attendance', 'icon' => 'clock'],
                ['href' => 'whatsapp-attendance.php', 'label' => 'WhatsApp Attendance', 'icon' => 'calendar'],
                ['href' => 'attendance-approvals.php', 'label' => 'Attendance Approvals', 'icon' => 'check', 'badge' => $pendingReviews],
                ['href' => 'manager-leave-requist.php', 'label' => 'Leave Requests', 'icon' => 'calendar', 'badge' => $pendingLeaves],
                ['href' => 'admin-holidays.php', 'label' => 'Holidays', 'icon' => 'calendar'],
                ['href' => 'office-timings.php', 'label' => 'Office Timings', 'icon' => 'clock'],
                ['href' => 'page-access.php', 'label' => 'Employee Page Access', 'icon' => 'lock'],
                ['href' => 'md-logins.php', 'label' => 'MD logins', 'icon' => 'key'],
            ],
            'Salary' => [
                ['href' => 'employee-salary.php', 'label' => 'Salary & Increments', 'icon' => 'money'],
                ['href' => 'payslips.php', 'label' => 'Employee Payslips', 'icon' => 'money'],
            ],
            'Work & Tasks' => [
                ['href' => 'manager-assign-work.php', 'label' => 'Assign Work', 'icon' => 'tasks'],
                ['href' => 'manager-assigned-status.php', 'label' => 'Work Status', 'icon' => 'tasks'],
                ['href' => 'manager-dailywork.php', 'label' => 'Daily Work Report', 'icon' => 'document', 'badge' => $todayReports],
                ['href' => 'admin-client-work-report.php', 'label' => 'Client Work Report', 'icon' => 'document'],
                ['href' => 'content-schedule.php', 'label' => 'Content schedule', 'icon' => 'calendar', 'badge' => count_value("SELECT COUNT(*) FROM content_schedule WHERE status='scheduled' AND deleted_at IS NULL AND scheduled_at<=?", [date('Y-m-d H:i:s', time() + SCHEDULE_REMIND_BEFORE_MIN * 60)])],
                ['href' => 'manager-monthly-design-report.php', 'label' => 'Monthly Work Report', 'icon' => 'chart'],
            ],
            'Accounts' => [
                ['href' => 'invoices.php', 'label' => 'Invoices & quotations', 'icon' => 'document', 'match' => ['invoices.php', 'bank-accounts.php', 'invoice-services.php']],
                ['href' => 'vendors.php', 'label' => 'Vendors', 'icon' => 'store'],
            ],
            'Communication' => [
                ['href' => 'manager-notification.php', 'label' => 'Announcements', 'icon' => 'megaphone', 'badge' => $unread],
                ['href' => 'chat.php', 'label' => 'Chat', 'icon' => 'chat', 'badge' => $chatUnread],
                ['href' => 'zoom-meetings.php', 'label' => 'Zoom meetings', 'icon' => 'video'],
                ['href' => 'wishes.php', 'label' => 'Wishes', 'icon' => 'gift'],
            ],
            'Settings & Tools' => [
                ['href' => 'tools.php', 'label' => 'Tools / Apps', 'icon' => 'key'],
                ['href' => 'references.php', 'label' => 'Client References', 'icon' => 'people'],
                ['href' => 'change-password.php', 'label' => 'Change password', 'icon' => 'lock'],
            ],
        ];
        // Login 1 / Login 2: show only the links that login can open.
        $adminScope = admin_scope(current_user());
        if ($adminScope === 'records') array_shift($adminNav['']); // its home is the Profit & loss report
        $adminNav = admin_scope_filter_nav($adminNav, $adminScope);
    }
    $employeeCard = null;
    if ($user['role'] === 'employee') {
        // Employee sidebar: same sectioned style as admin, extra links under "More".
        $pendingTasks = count_value("SELECT COUNT(*) FROM work_assignments WHERE employee_id=? AND deleted_at IS NULL AND status<>'completed'", [$user['id']]);
        $holidaySoon = count_value('SELECT COUNT(*) FROM holidays WHERE is_published=1 AND holiday_date BETWEEN CURDATE() AND CURDATE()+INTERVAL 7 DAY');
        $profileRow = one('SELECT designation FROM employee_profiles WHERE user_id=?', [$user['id']]);
        $nameParts = array_slice(preg_split('/\s+/', trim((string) $user['full_name'])) ?: [], 0, 2);
        $employeeCard = [
            'initials' => strtoupper(implode('', array_map(static fn($p) => mb_substr($p, 0, 1), $nameParts))) ?: '?',
            'name' => $user['full_name'],
            'sub' => implode(' · ', array_filter([$profileRow['designation'] ?? '', $user['department_name'] ?? ''])),
        ];
        $adminNav = [
            '' => [
                ['href' => $dashboard, 'label' => 'Dashboard', 'icon' => 'dashboard'],
                ['href' => 'chat.php', 'label' => 'Chat', 'icon' => 'chat', 'badge' => $chatUnread],
                ['href' => 'manager-notification.php', 'label' => 'Notifications', 'icon' => 'bell', 'badge' => $unread],
            ],
            'My work' => [
                ['href' => 'employee-assigned-work.php', 'label' => 'My tasks', 'icon' => 'list', 'badge' => $pendingTasks],
                ['href' => 'content-schedule.php', 'label' => 'Content schedule', 'icon' => 'calendar', 'badge' => content_schedule_due_count((int) $user['id'])],
                ['href' => 'employee-daily-work.php', 'label' => 'Update daily work', 'icon' => 'plus'],
                ['href' => 'employee-work-history.php', 'label' => 'My submitted work', 'icon' => 'document'],
                ['href' => 'seo-client-briefs.php', 'label' => 'SEO client briefs', 'icon' => 'list', 'show' => is_seo_employee($user)],
                ['href' => 'seo-reports.php', 'label' => 'SEO reports', 'icon' => 'chart', 'show' => is_seo_employee($user)],
                ['href' => 'employee-client-details.php', 'label' => 'Client details', 'icon' => 'briefcase'],
                ['href' => 'employee-brands-assets.php', 'label' => 'Brand assets', 'icon' => 'image'],
            ],
            'Salary & leave' => [
                ['href' => 'employee-profile.php', 'label' => 'Profile & salary', 'icon' => 'user'],
                ['href' => 'employee-attendance.php', 'label' => 'My attendance', 'icon' => 'clock'],
                ['href' => 'employee-salary.php', 'label' => 'My salary', 'icon' => 'money'],
                ['href' => 'apply-leaves.php', 'label' => 'Leave & holidays', 'icon' => 'calendar', 'dot' => $holidaySoon > 0, 'match' => ['apply-leaves.php', 'my-leave-requests.php', 'check-leave.php', 'employee-leave-calendar.php']],
            ],
            'Access given' => array_map(static fn($key) => ['href' => page_access_features()[$key][1], 'label' => page_access_features()[$key][0], 'icon' => 'key', 'match' => page_access_features()[$key][2]], employee_access_list((int) $user['id'])),
            'More' => [
                ['href' => 'zoom-meetings.php', 'label' => 'Zoom meetings', 'icon' => 'video'],
                ['href' => 'admin-employees.php', 'label' => 'My details', 'icon' => 'people'],
                ['href' => 'admin-holidays.php', 'label' => 'Holiday calendar', 'icon' => 'calendar'],
                ['href' => 'change-password.php', 'label' => 'Change password', 'icon' => 'lock'],
            ],
        ];
    }
    // Announcements scroll across the top bar for 24 hours (same window as the Notifications page).
    // Employees see the ones sent to them; admins and managers see every announcement sent.
    $tickerItems = [];
    if ($user['role'] === 'employee') {
        // Only notifications that came from an announcement (other alerts such as work reviews use the same type).
        $tickerItems = rows("SELECT n.title,n.message FROM notifications n WHERE n.recipient_id=? AND n.notification_type='general' AND n.created_at>=NOW()-INTERVAL 1 DAY AND EXISTS (SELECT 1 FROM announcements a WHERE a.title=n.title AND a.message=n.message AND a.sender_id<=>n.sender_id AND a.created_at BETWEEN n.created_at-INTERVAL 5 MINUTE AND n.created_at+INTERVAL 5 MINUTE) ORDER BY n.created_at DESC,n.id DESC LIMIT 5", [$user['id']]);
    } elseif (is_staff()) {
        $tickerItems = rows('SELECT title,message FROM announcements WHERE created_at>=NOW()-INTERVAL 1 DAY ORDER BY created_at DESC,id DESC LIMIT 5');
    }
    $clientCard = null;
    if ($user['role'] === 'client') {
        // Client sidebar: business card on top, then the client pages.
        $clientRow = one('SELECT id,client_name,client_type,package,logo_path FROM clients WHERE user_id=? AND deleted_at IS NULL ORDER BY id LIMIT 1', [$user['id']]);
        $clientName = (string) ($clientRow['client_name'] ?? $user['full_name']);
        $clientWords = array_slice(preg_split('/\s+/', trim((string) preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $clientName))) ?: [], 0, 2);
        $clientCard = [
            'initials' => strtoupper(implode('', array_map(static fn($p) => mb_substr($p, 0, 1), $clientWords))) ?: 'B',
            'name' => $clientName,
            'plan' => client_visible_package($clientRow ?? []),
            'logo' => !empty($clientRow['logo_path']) ? 'client-logo.php?id=' . (int) $clientRow['id'] : null,
        ];
        // Gold dot on Work reports when something was delivered in the last 3 days.
        $newDeliveries = $clientRow ? count_value('SELECT COUNT(*) FROM client_work_reports WHERE client_id=? AND uploaded_at>=NOW()-INTERVAL 3 DAY', [$clientRow['id']]) : 0;
        $adminNav = [
            '' => [
                ['href' => 'client-dashboard.php', 'label' => 'Dashboard', 'icon' => 'dashboard'],
                ['href' => 'client-reuirement.php', 'label' => 'Request work', 'icon' => 'plus'],
                ['href' => 'client-payments.php', 'label' => 'Payments', 'icon' => 'card'],
                ['href' => 'chat.php', 'label' => 'Chat', 'icon' => 'chat', 'badge' => $chatUnread],
                ['href' => 'manager-notification.php', 'label' => 'Notifications', 'icon' => 'bell', 'badge' => $unread],
            ],
            'My work' => [
                ['href' => 'client-reports.php', 'label' => 'Work reports', 'icon' => 'calendar', 'dot' => $newDeliveries > 0, 'dotTitle' => 'New work delivered'],
                ['href' => 'content-schedule.php', 'label' => 'Posts & reels schedule', 'icon' => 'video'],
                ['href' => 'client-meetings.php', 'label' => 'Shoots', 'icon' => 'camera', 'badge' => $clientRow ? count_value("SELECT COUNT(*) FROM client_engagements WHERE client_id=? AND deleted_at IS NULL AND status='scheduled' AND client_response='pending'", [$clientRow['id']]) : 0],
                ['href' => 'client-monthly-meeting.php', 'label' => 'Monthly meeting', 'icon' => 'people'],
            ],
            'Reports & review' => [
                ['href' => 'client-paid-ads.php', 'label' => 'Paid Ads Reports', 'icon' => 'megaphone'],
                ['href' => 'seo-reports.php', 'label' => 'SEO reports', 'icon' => 'chart'],
                ['href' => 'client-review.php', 'label' => 'Give a review', 'icon' => 'check'],
            ],
            'Account' => [
                ['href' => 'client-details.php', 'label' => 'Project details', 'icon' => 'briefcase'],
                ['href' => 'change-password.php', 'label' => 'Change password', 'icon' => 'lock'],
            ],
        ];
    }
    // Links marked 'show' => false stay hidden.
    if ($adminNav) foreach ($adminNav as $section => $items) $adminNav[$section] = array_values(array_filter($items, static fn($item) => !array_key_exists('show', $item) || $item['show']));
    // Sidebar sections open and close, one at a time: the section of the current page is open, otherwise the
    // everyday "My work" one. A short menu (a limited login) keeps every section open.
    $navIcons = ['Clients' => 'briefcase', 'Team & HR' => 'people', 'Salary' => 'money', 'Work & Tasks' => 'tasks', 'Accounts' => 'document', 'Communication' => 'megaphone', 'Settings & Tools' => 'settings', 'My work' => 'tasks', 'Salary & leave' => 'user', 'Access given' => 'key', 'More' => 'more', 'Reports & review' => 'chart', 'Account' => 'user'];
    // One short line under each section name saying what is inside.
    $navHints = [
        'Clients' => 'List & requests', 'Team & HR' => 'Staff & leave', 'Salary' => 'Pay & payslips',
        'Work & Tasks' => 'Give & check', 'Accounts' => 'Invoices, vendors', 'Communication' => 'Messages, Zoom',
        'Settings & Tools' => 'Apps, password', 'Salary & leave' => 'Attendance, profile', 'Access given' => 'Extra pages',
        'More' => 'Zoom, password', 'Reports & review' => 'Ads, SEO, review', 'Account' => 'Details, password',
    ];
    $navHints['My work'] = $user['role'] === 'client' ? 'Reports & shoots' : 'Tasks, daily work';
    $navCollapses = $adminNav && array_sum(array_map('count', $adminNav)) > 10;
    $navOpen = null;
    foreach ($adminNav ?? [] as $section => $items) foreach ($items as $item) if (in_array($active, $item['match'] ?? [$item['href']], true)) $navOpen ??= $section;
    if ($navOpen === null || $navOpen === '') $navOpen = 'My work';
    $attendance = null;
    if ($user['role'] === 'employee') {
        $attendance = one('SELECT id,login_at FROM employee_attendance_sessions WHERE employee_id=? AND logout_at IS NULL AND login_at>=CURDATE() AND login_at<CURDATE()+INTERVAL 1 DAY ORDER BY login_at DESC LIMIT 1',[$user['id']]);
    }
    ?><!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= h($title) ?> | Bhavi</title><link rel="icon" type="image/svg+xml" href="assets/img/favicon.svg"><link rel="apple-touch-icon" href="assets/img/favicon.svg"><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600;700&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap"><link rel="stylesheet" href="assets/css/portal.css?v=<?= filemtime(__DIR__.'/../assets/css/portal.css') ?>"><?php if ($user['role']==='client'): ?><link rel="stylesheet" href="assets/css/client-portal.css?v=<?= filemtime(__DIR__.'/../assets/css/client-portal.css') ?>"><?php endif; ?></head>
<body data-role="<?= h($user['role']) ?>" data-live-poll="notifications-poll.php" data-chunk-bytes="<?= chunk_upload_piece_bytes() ?>"><div class="portal-layout">
<aside class="portal-sidebar" id="portalSidebar"><button type="button" class="sidebar-close" aria-label="Close menu" title="Close menu">×</button><?php if ($employeeCard): ?><a class="emp-side-card" href="employee-profile.php" title="My profile"><span class="emp-side-avatar"><?= h($employeeCard['initials']) ?></span><span class="emp-side-text"><strong><?= h($employeeCard['name']) ?></strong><small><?= h($employeeCard['sub'] ?: 'Team member') ?></small></span></a><?php elseif ($clientCard): ?><a class="emp-side-card client-side-card" href="client-details.php" title="Project details"><span class="client-side-logo"><?= h($clientCard['initials']) ?><?php if ($clientCard['logo']): ?><img src="<?= h($clientCard['logo']) ?>" alt="" onerror="this.remove()"><?php endif; ?></span><span class="emp-side-text"><strong><?= h($clientCard['name']) ?></strong><?php if ($clientCard['plan'] !== ''): ?><small class="client-side-plan"><?= h($clientCard['plan']) ?></small><?php endif; ?></span></a><?php else: ?><a class="portal-brand portal-brand-logo" href="<?= h($dashboard) ?>" aria-label="Bhavi Creations — Dashboard"><img src="assets/img/best_digital_marketing_white_logo_bhavi_creations.webp" alt="Bhavi Creations" width="554" height="279"></a><?php endif; ?>
<?php if ($user['role']==='employee'): ?><form class="attendance-control sidebar-attendance" data-attendance-date="<?= today() ?>" method="post" action="attendance.php"><?= csrf_field() ?><input type="hidden" name="action" value="<?= $attendance?'logout':'login' ?>"><?php if ($attendance): ?><span data-attendance-time>Login saved at <?= h(date('g:i A',strtotime($attendance['login_at']))) ?></span><button class="attendance-button" type="submit"><?= icon('logout') ?>Attendance logout</button><?php else: ?><button class="attendance-button" type="submit"><?= icon('clock') ?>Attendance login</button><?php endif; ?></form><?php endif; ?>
<?php if ($adminNav): ?><nav aria-label="Main navigation" class="sectioned-nav"><?php foreach ($adminNav as $section => $items): if (!$items) continue; $sectionBadge = array_sum(array_column($items, 'badge')); ?><?php if ($section !== ''): ?><details class="nav-section"<?= $navCollapses ? ' name="portal-nav"' : '' ?><?= !$navCollapses || $navOpen === $section ? ' open' : '' ?>><summary><?= icon($navIcons[$section] ?? 'folder') ?><span><?= h($section) ?><?php if (isset($navHints[$section])): ?><small><?= h($navHints[$section]) ?></small><?php endif; ?></span><?php if ($sectionBadge): ?><em class="nav-section-badge" title="New items inside"><?= $sectionBadge > 99 ? '99+' : $sectionBadge ?></em><?php elseif (array_filter(array_column($items, 'dot'))): ?><i class="nav-section-badge is-dot" title="Something new inside"></i><?php endif; ?><i class="nav-chevron"><?= icon('chevron') ?></i></summary><div class="nav-section-links"><?php endif; ?><?php foreach ($items as $item): $badge=(int)($item['badge'] ?? 0); $isActive=in_array($active, $item['match'] ?? [$item['href']], true); ?><a href="<?= h($item['href']) ?>" class="<?= $isActive ? 'active' : '' ?>" <?= $isActive ? 'aria-current="page"' : '' ?>><?= icon($item['icon']) ?><span><?= h($item['label']) ?></span><?php if ($badge): ?><em class="nav-badge"><?= $badge ?></em><?php elseif (!empty($item['dot'])): ?><i class="nav-dot" title="<?= h($item['dotTitle'] ?? 'Holiday this week') ?>"></i><?php endif; ?></a><?php endforeach; ?><?php if ($section !== ''): ?></div></details><?php endif; ?><?php endforeach; ?></nav><?php else: ?>
<nav aria-label="Main navigation"><?php foreach ($nav as $href => $label): ?><a href="<?= h($href) ?>" class="<?= $active === $href || str_starts_with($active,explode('#',$href)[0]) && str_contains($href,'#') ? 'active' : '' ?>" <?= $active === $href ? 'aria-current="page"' : '' ?>><?= icon(str_contains($href,'dashboard')?'dashboard':(str_contains($href,'employee') && !str_contains($href,'work') && !str_contains($href,'brands')?'people':(str_contains($href,'notification')?'bell':(str_contains($href,'password')?'lock':(str_contains($href,'leave') || str_contains($href,'holiday')?'calendar':(str_contains($href,'client') || str_contains($href,'department')?'briefcase':'document')))))) ?><span><?= h($label) ?></span></a><?php endforeach; ?></nav><?php endif; ?>
<form class="signout" method="post" action="logout.php"><?= csrf_field() ?><button type="submit"><?= icon('logout') ?>Sign out</button></form></aside>
<div class="portal-main"><header class="portal-topbar"><div class="topbar-left"><button type="button" class="menu-toggle" aria-label="Toggle menu" aria-controls="portalSidebar" aria-expanded="false">☰</button><span>Bhavi <span class="muted">/ <?= h($title) ?></span></span></div><?php if ($tickerItems): $tickerParts=array_map(static fn($a)=>trim($a["title"])." — ".trim(preg_replace('/\s+/u'," ",$a["message"])),$tickerItems); $tickerText=implode(' ',$tickerParts); $tickerHtml=implode('',array_map(static fn($t)=>'<span class="ticker-item">'.h($t).'</span>',$tickerParts)); ?><a class="topbar-ticker" href="manager-notification.php" title="Open announcements" style="--ticker-duration:<?= max(15,min(90,(int)ceil((mb_strlen($tickerText)+count($tickerParts)*18)/6))) ?>s"><span class="ticker-label"><?= icon("megaphone") ?></span><span class="ticker-window"><span class="ticker-track"><span><?= $tickerHtml ?></span><span aria-hidden="true"><?= $tickerHtml ?></span></span></span></a><?php endif; ?><div class="topbar-account"><time datetime="<?= today() ?>"><?= date('d M Y') ?></time><div class="account-name"><strong><?= h($user['full_name']) ?></strong><?php if (!empty($user['department_name'])): ?><small><?= h($user['department_name']) ?></small><?php endif; ?></div><span class="badge role-badge"><?= h(role_label($user['role'])) ?><?= ['records' => ' · Login 1', 'work' => ' · Login 2'][admin_scope(current_user())] ?? '' ?></span></div></header>
<main class="portal-content<?= $user['role']==='admin' && $title==='Managing Director dashboard'?' admin-dashboard-shell':'' ?>"><?php if ($showHeading && !($user['role']==='admin' && in_array($title,['Managing Director dashboard','Departments'],true)) && !in_array($title,['Add employee','Edit employee','Add client','Edit client','New assignment','Assigned work status','Employee attendance','Leave requests','Chat','Brand assets','Update daily work','My assigned work','My submitted work','Holidays','Request work','Project details','Payments','Work reports','Office timings','My attendance','My salary','Employee salary','Attendance approvals','My desk','Invoices','New invoice','Edit invoice','Content schedule','New schedule','Edit schedule','Meetings & shoots','New meeting & shoot','Edit meeting & shoot','Meeting & shoot details','Shoots','New shoot','Edit shoot','Shoot details','Monthly meetings','Monthly meeting','Paid ads','Monthly paid ads report','Quotations','New quotation','Edit quotation','Bank accounts'],true) && !str_ends_with($title,' · Attendance') && !($user['role']==='employee' && str_ends_with($title,' dashboard')) && !($user['role']==='client' && $title==='Dashboard')): ?><div class="page-heading"><h1><?= h($title) ?></h1></div><?php endif; ?>
<?php foreach ($_SESSION['flash'] ?? [] as $message): ?><div class="alert <?= h($message['type']) ?>" role="status"><?= h($message['message']) ?></div><?php endforeach; unset($_SESSION['flash']);
}
function page_end(): void
{
    $user = current_user();
    if ($user && !empty($user['real_role'])) $user['role'] = $user['real_role'];
    ?></main><footer class="portal-footer">Bhavi Creations</footer></div></div><?= $user ? wish_popup_html($user) : '' ?><script src="assets/js/portal.js?v=<?= filemtime(__DIR__.'/../assets/js/portal.js') ?>" defer></script></body></html><?php
}
function error_message(?string $error): void { if ($error): ?><div class="alert error" role="alert"><?= h($error) ?></div><?php endif; }
function empty_row(int $columns, string $message = 'No records yet.'): void { echo '<tr><td colspan="' . $columns . '" class="empty">' . h($message) . '</td></tr>'; }
function status_badge(string $status): string { return '<span class="badge status-' . h($status) . '">' . h(ucfirst(str_replace('_', ' ', $status))) . '</span>'; }
function detail_button(string $id): void { ?><button class="icon-button" type="button" data-dialog="<?= h($id) ?>" title="View details" aria-label="View details"><?= icon('eye') ?></button><?php }
function detail_dialog(string $id, string $title, array $fields): void
{
    ?><dialog id="<?= h($id) ?>" class="detail-dialog"><div class="dialog-heading"><h2><?= h($title) ?></h2><button type="button" data-close-dialog aria-label="Close details">×</button></div><dl class="details-list"><?php foreach ($fields as $label => $value): ?><dt><?= h($label) ?></dt><dd><?= h($value ?: '—') ?></dd><?php endforeach; ?></dl></dialog><?php
}
function delete_button(int $id, string $action, string $message): void
{
    $class=$action==='delete_assignment'?'inline-form assignment-delete':'inline-form';
    ?><form method="post" class="<?= h($class) ?>" data-confirm="<?= h($message) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="<?= h($action) ?>"><input type="hidden" name="id" value="<?= $id ?>"><button type="submit" class="icon-button danger" title="Delete" aria-label="Delete"><?= icon('delete') ?></button></form><?php
}
function mutation_error(Throwable $e): string
{
    if ($e instanceof InvalidArgumentException || $e instanceof CredentialStorageException) { return $e->getMessage(); }
    error_log($e->getMessage());
    if ($e instanceof PDOException) {
        $code=(int)($e->errorInfo[1]??0);
        if ($code===1062) return 'This username, email or employee ID is already in use. Please choose another.';
        if (in_array($code,[1054,1146,1364],true)) return 'Hosting database schema is out of date or incomplete. Upload the matching database/install.php and run the database update through setup.php before retrying.';
        if (in_array($code,[1044,1045,1142,1143],true)) return 'Hosting database permission denied. Give the configured database user access to the portal tables and retry.';
        if (in_array($code,[1205,1213],true)) return 'Another request is updating this record. Please retry saving.';
        if (in_array($code,[1114,1021],true)) return 'Hosting database storage is full. Ask hosting support to check the database quota and disk space.';
    }
    return 'Unable to save this change. Please check the PHP error log for this request, or contact the administrator.';
}
