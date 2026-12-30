<?php
$sectionIcons = [
    'Clients' => 'briefcase', 'Work & reports' => 'tasks', 'Marketing' => 'megaphone',
    'Meetings & shoots' => 'calendar', 'Team & salary' => 'people', 'Attendance & leave' => 'clock',
    'Finance' => 'money', 'Settings & tools' => 'settings', 'Work & clients' => 'folder',
    'Profile & salary' => 'user', 'Access given' => 'key', 'Schedule' => 'calendar',
    'Reports' => 'chart', 'My account' => 'user',
];
?>
<aside class="portal-sidebar" id="portalSidebar" aria-label="Main menu">
    <button type="button" class="sidebar-close" aria-label="Close menu" title="Close menu">×</button>
    <?php if ($employeeCard): ?>
        <a class="emp-side-card" href="employee-profile.php" title="My profile">
            <span class="emp-side-avatar"><?= h($employeeCard['initials']) ?></span>
            <span class="emp-side-text">
                <strong><?= h($employeeCard['name']) ?></strong>
                <small><?= h($employeeCard['sub'] ?: 'Team member') ?></small>
            </span>
        </a>
        <form class="attendance-control sidebar-attendance" data-attendance-date="<?= today() ?>" method="post" action="attendance.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="<?= $attendance ? 'logout' : 'login' ?>">
            <?php if ($attendance): ?>
                <span data-attendance-time>Login saved at <?= h(date('g:i A', strtotime($attendance['login_at']))) ?></span>
            <?php endif; ?>
            <button class="attendance-button" type="submit"><?= icon('clock') ?><span><?= $attendance ? 'Attendance logout' : 'Attendance login' ?></span></button>
        </form>
    <?php elseif ($clientCard): ?>
        <a class="emp-side-card client-side-card" href="client-details.php" title="Project details">
            <span class="client-side-logo">
                <?= h($clientCard['initials']) ?>
                <?php if ($clientCard['logo']): ?><img src="<?= h($clientCard['logo']) ?>" alt="" onerror="this.remove()"><?php endif; ?>
            </span>
            <span class="emp-side-text">
                <strong><?= h($clientCard['name']) ?></strong>
                <?php if ($clientCard['plan'] !== ''): ?><small class="client-side-plan"><?= h($clientCard['plan']) ?></small><?php endif; ?>
            </span>
        </a>
    <?php else: ?>
        <a class="portal-brand portal-brand-logo" href="<?= h($dashboard) ?>" aria-label="Bhavi Creations — Dashboard">
            <img src="assets/img/best_digital_marketing_white_logo_bhavi_creations.webp" alt="Bhavi Creations" width="554" height="279">
        </a>
    <?php endif; ?>

    <?php if ($sections): ?>
        <?php if (count($sections) > 1): ?>
            <label class="nav-search" hidden>
                <?= icon('search') ?>
                <input type="search" aria-label="Search menu" placeholder="Search menu" autocomplete="off" aria-controls="portalNav">
            </label>
        <?php endif; ?>
        <nav aria-label="Main navigation" class="sectioned-nav" id="portalNav">
            <?php foreach ($sections as $section => $items): ?>
                <?php if ($section !== ''):
                    $total = array_sum(array_column($items, 'badge'));
                    $dots = array_filter($items, static fn($item) => !empty($item['dot']));
                ?>
                    <details class="nav-section" name="portal-nav"<?= $currentSection === $section ? ' open' : '' ?>><summary>
                        <?= icon($sectionIcons[$section] ?? 'folder') ?><span><?= h($section) ?></span>
                        <?php if ($total): ?>
                            <em class="nav-section-badge" title="Pending items"><?= $total > 99 ? '99+' : $total ?></em>
                        <?php elseif ($dots): ?>
                            <i class="nav-section-badge is-dot" title="<?= h(reset($dots)['dotTitle']) ?>"></i>
                        <?php endif; ?>
                        <i class="nav-chevron"><?= icon('chevron') ?></i>
                    </summary>
                    <div class="nav-section-links">
                <?php endif; ?>
                <?php foreach ($items as $item):
                    $badge = (int) ($item['badge'] ?? 0);
                    $isActive = $currentLink === $item['href'];
                    ?><a href="<?= h($item['href']) ?>"<?= $isActive ? ' class="active" aria-current="page"' : '' ?>><?= icon($item['icon']) ?><span><?= h($item['label']) ?></span><?php
                    if ($badge): ?><em class="nav-badge"><?= $badge > 99 ? '99+' : $badge ?></em><?php
                    elseif (!empty($item['dot'])): ?><i class="nav-dot" title="<?= h($item['dotTitle']) ?>"></i><?php
                    endif; ?></a><?php
                endforeach; ?>
                <?php if ($section !== ''): ?></div></details><?php endif; ?>
            <?php endforeach; ?>
            <p class="nav-empty" role="status" hidden>No matching pages</p>
        </nav>
    <?php else: ?>
        <nav aria-label="Main navigation">
            <?php foreach ($nav as $href => $label):
                $icon = match (true) {
                    str_contains($href, 'dashboard') => 'dashboard',
                    str_contains($href, 'employee') => 'people',
                    str_contains($href, 'notification') => 'bell',
                    str_contains($href, 'password') => 'lock',
                    str_contains($href, 'leave'), str_contains($href, 'holiday') => 'calendar',
                    str_contains($href, 'client') => 'briefcase',
                    default => 'document',
                };
            ?>
                <a href="<?= h($href) ?>"<?= $active === $href ? ' class="active" aria-current="page"' : '' ?>>
                    <?= icon($icon) ?><span><?= h($label) ?></span>
                </a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>
    <form class="signout" method="post" action="logout.php">
        <?= csrf_field() ?><button type="submit"><?= icon('logout') ?>Sign out</button>
    </form>
</aside>
