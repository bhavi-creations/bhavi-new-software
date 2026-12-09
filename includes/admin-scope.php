<?php
// Managing Director logins:
//   Login 1 ("records") — only Employee details, Client details, Client payments and the Profit & loss report.
//   Main MD account ("full") — all the remaining Managing Director work, plus the MD logins page
//                              (to create Login 1 and reset its password). It does not open Login 1's pages.
//   Login 2 ("work")    — the same remaining work as the main account, without the MD logins page.
// "any" is not a login: it is an employee using a page given on Employee access (not limited here).

const ADMIN_SCOPES = [
    'full' => 'Managing Director (main) · all other work',
    'records' => 'Login 1 · Employees, clients & payments',
    'work' => 'Login 2 · Work',
];

/** Pages that belong only to Login 1 (employee details, client details, payments). */
function admin_records_pages(): array
{
    return [
        // Employee details
        'admin-employees.php', 'admin-add-employee.php', 'employee-profile.php', 'download-employee-document.php',
        // Client details
        'add-client.php', 'admin-add-client.php', 'client-profile.php', 'download-all-logos.php',
        // Client payments
        'client-follow-ups.php', 'client-payment-image.php',
        // Profit & loss report: only Login 1
        'finance-report.php',
    ];
}

/** Pages every Managing Director login can open (account, notifications, pictures used in lists). */
function admin_common_pages(): array
{
    return [
        'index.php', 'login.php', 'authenticate.php', 'logout.php', 'change-password.php',
        'notifications-poll.php', 'notifications-mark-read.php', 'notification-open.php', 'manager-notification.php',
        'wish-seen.php', 'employee-photo.php', 'client-logo.php', 'download-asset.php',
    ];
}

/** Pages only the full Managing Director account can open. */
function admin_full_only_pages(): array
{
    return ['md-logins.php', 'setup.php'];
}

/** Scope of a signed-in admin: full (main), records (Login 1) or work (Login 2); "any" for everyone else. */
function admin_scope(?array $user): string
{
    if (!$user || ($user['role'] ?? '') !== 'admin' || !empty($user['real_role'])) return 'any';
    $scope = (string) ($user['admin_scope'] ?? 'full');
    return isset(ADMIN_SCOPES[$scope]) ? $scope : 'full';
}

function admin_scope_allows(string $scope, string $script): bool
{
    $script = basename(strtok($script, '?#') ?: '');
    if ($scope === 'any' || $script === '') return true;
    if (in_array($script, admin_full_only_pages(), true)) return $scope === 'full';
    if (in_array($script, admin_common_pages(), true)) return true;
    $records = in_array($script, admin_records_pages(), true);
    return $scope === 'records' ? $records : !$records;
}

/** First page after sign-in for a limited Managing Director login. */
function admin_scope_home(string $scope): ?string
{
    return $scope === 'records' ? 'finance-report.php' : null;
}

/** Sidebar sections with only the links this login can open (empty sections and repeats removed). */
function admin_scope_filter_nav(array $nav, string $scope): array
{
    if ($scope === 'any') return $nav;
    $seen = [];
    $keep = static function (array $item) use ($scope, &$seen): bool {
        $href = (string) ($item['href'] ?? '');
        $path = strtok($href, '?#') ?: '';
        if (!admin_scope_allows($scope, $path) || isset($seen[$path])) return false;
        $seen[$path] = true;
        return true;
    };
    $out = [];
    foreach ($nav as $section => $items) {
        $list = [];
        foreach ($items as $item) {
            if (isset($item['children'])) {
                $item['children'] = array_values(array_filter($item['children'], $keep));
                if ($item['children']) $list[] = $item;
            } elseif ($keep($item)) {
                $list[] = $item;
            }
        }
        if ($list) $out[$section] = $list;
    }
    return $out;
}
