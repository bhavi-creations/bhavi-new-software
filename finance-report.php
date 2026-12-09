<?php
// Profit & loss report (Managing Director Login 1): how much came in, how much went to employees and others,
// what is left (profit or loss), and how this month compares with last month.
require_once __DIR__ . '/includes/finance-report.php';

$user = require_roles(['admin']);
if (!empty($user['real_role'])) fail(403, 'Only the Managing Director can open this report.');
$month = salary_month_input($_GET['month'] ?? null);
$previousMonth = (new DateTimeImmutable($month . '-01'))->modify('-1 month')->format('Y-m');
$now = finance_month($month);
$before = finance_month($previousMonth, false);
$trend = [];
for ($i = 5; $i >= 0; $i--) {
    $m = (new DateTimeImmutable($month . '-01'))->modify('-' . $i . ' month')->format('Y-m');
    $trend[] = $m === $month ? $now : ($m === $previousMonth ? $before : finance_month($m, false));
}
$pending = array_sum(array_map(static fn($c) => money_cents((string) $c['remaining_amount']), rows('SELECT remaining_amount FROM clients WHERE deleted_at IS NULL AND is_active=1 AND remaining_amount>0')));
$change = static function (int $nowValue, int $beforeValue): string {
    if ($beforeValue === 0) return $nowValue === 0 ? 'Same as last month' : 'Last month: ₹0';
    $percent = (int) round(($nowValue - $beforeValue) / abs($beforeValue) * 100);
    return ($percent >= 0 ? '▲ ' : '▼ ') . abs($percent) . '% vs last month (' . finance_rupees($beforeValue) . ')';
};
$monthLabel = date('F Y', strtotime($month . '-01'));
$maxTrend = max(1, ...array_map(static fn($t) => max($t['income'], $t['expense']), $trend));
$rowsTable = static function (string $title, array $list, string $empty): void { ?>
    <div class="fr-table">
        <h3><?= h($title) ?><span><?= h(finance_rupees(array_sum(array_column($list, 'amount')))) ?></span></h3>
        <?php if (!$list): ?><p class="muted"><?= h($empty) ?></p><?php else: ?>
            <ul><?php foreach ($list as $row): ?><li><span><?= h($row['name']) ?><?php if (!empty($row['sub'])): ?><small><?= h($row['sub']) ?></small><?php endif; ?></span><strong><?= h(finance_rupees($row['amount'])) ?></strong></li><?php endforeach; ?></ul>
        <?php endif; ?>
    </div>
<?php };

page_start('Profit & loss', 'finance-report.php', false);
?>
<div class="fr-page">
    <header class="fr-head">
        <div>
            <p class="ot-crumb">Dashboard / Profit &amp; loss</p>
            <h1 class="ot-title">Profit &amp; loss · <?= h($monthLabel) ?></h1>
            <p class="ot-sub">Money that came in from clients, money paid to employees and others, and what is left.</p>
        </div>
        <form method="get" class="fr-month"><label>Month<input type="month" name="month" value="<?= h($month) ?>" max="<?= h(date('Y-m')) ?>" onchange="this.form.submit()"></label><noscript><button type="submit">Show</button></noscript></form>
    </header>

    <section class="fr-cards">
        <article class="fr-card is-in"><span>Money came in</span><strong><?= h(finance_rupees($now['income'])) ?></strong><small><?= h($change($now['income'], $before['income'])) ?></small></article>
        <article class="fr-card is-salary"><span>Paid to employees</span><strong><?= h(finance_rupees($now['expense_parts']['salaries'])) ?></strong><small><?= h($change($now['expense_parts']['salaries'], $before['expense_parts']['salaries'])) ?></small></article>
        <article class="fr-card is-out"><span>Other expenses</span><strong><?= h(finance_rupees($now['expense'] - $now['expense_parts']['salaries'])) ?></strong><small>Vendors, office, printing</small></article>
        <article class="fr-card <?= $now['profit'] >= 0 ? 'is-profit' : 'is-loss' ?>"><span><?= $now['profit'] >= 0 ? 'Profit (left with us)' : 'Loss' ?></span><strong><?= h(finance_rupees(abs($now['profit']))) ?></strong><small><?= h($change($now['profit'], $before['profit'])) ?></small></article>
    </section>

    <p class="fr-compare <?= $now['profit'] >= $before['profit'] ? 'is-up' : 'is-down' ?>"><?= h(finance_compare_sentence($now, $before)) ?></p>

    <section class="fr-grid">
        <div class="ot-card">
            <h2>Money came in · <?= h(finance_rupees($now['income'])) ?></h2>
            <?php $rowsTable('Client payments', $now['rows']['clients'], 'No client payments this month.'); ?>
            <?php if ($now['rows']['printing_in']) $rowsTable('Printing — received from clients', $now['rows']['printing_in'], ''); ?>
            <p class="fr-note">Still to receive from active clients (all months): <strong><?= h(finance_rupees($pending)) ?></strong></p>
        </div>
        <div class="ot-card">
            <h2>Money went out · <?= h(finance_rupees($now['expense'])) ?></h2>
            <?php $rowsTable('Employee salaries', $now['rows']['salaries'], 'No salaries for this month.'); ?>
            <?php if ($now['rows']['vendors']) $rowsTable('Vendors', $now['rows']['vendors'], ''); ?>
            <?php if ($now['rows']['office']) $rowsTable('Office expenses (paid)', $now['rows']['office'], ''); ?>
            <?php if ($now['rows']['printing_out']) $rowsTable('Printing — paid to printers', $now['rows']['printing_out'], ''); ?>
        </div>
    </section>

    <section class="ot-card fr-trend">
        <h2>Last 6 months</h2>
        <div class="table-scroll"><table>
            <thead><tr><th>Month</th><th>Came in</th><th>Went out</th><th>Profit / loss</th><th class="fr-bar-col">In vs out</th></tr></thead>
            <tbody>
                <?php foreach (array_reverse($trend) as $t): ?>
                    <tr<?= $t['month'] === $month ? ' class="is-current"' : '' ?>>
                        <td><a href="finance-report.php?month=<?= h($t['month']) ?>"><?= h(date('M Y', strtotime($t['month'] . '-01'))) ?></a></td>
                        <td><?= h(finance_rupees($t['income'])) ?></td>
                        <td><?= h(finance_rupees($t['expense'])) ?></td>
                        <td class="<?= $t['profit'] >= 0 ? 'fr-pos' : 'fr-neg' ?>"><?= $t['profit'] >= 0 ? 'Profit ' : 'Loss ' ?><?= h(finance_rupees(abs($t['profit']))) ?></td>
                        <td class="fr-bar-col"><span class="fr-bar is-in" style="width:<?= round($t['income'] / $maxTrend * 100, 1) ?>%"></span><span class="fr-bar is-out" style="width:<?= round($t['expense'] / $maxTrend * 100, 1) ?>%"></span></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
        <p class="fr-note">Salaries are worked out from attendance like on the Salary page (net pay). For the current month it is the full month's salary less leave cuts so far.</p>
    </section>
</div>
<?php page_end(); ?>
