<?php
// Client categories chosen on the Add / Edit client form, and the details each one keeps:
//   Branding          → branding items (type, price, remark) + design guidelines
//   Digital Marketing → services, monthly work, meetings, social media (the old "Normal" client)
//   Website / App / Software → type (from a list the MD can grow), amount, description + their own guidelines
//   Printing          → what to print, total budget, our cost, money received and paid date-wise
//   Other             → free items (name, price, remark)
require_once __DIR__ . '/finance.php';
require_once __DIR__ . '/client-development.php';

const CLIENT_CATEGORIES = [
    'branding' => 'Branding',
    'digital_marketing' => 'Digital Marketing',
    'website' => 'Website',
    'mobile_app' => 'App',
    'software' => 'Software',
    'printing' => 'Printing',
    'other' => 'Other',
];
/** Services with a "type" list the Managing Director manages (Website Details page). */
const CLIENT_TYPE_SERVICES = ['website' => 'Website', 'mobile_app' => 'App', 'software' => 'Software', 'branding' => 'Branding'];
const CLIENT_OTHER_TYPE = '__other';
/** Services that also appear in the old services list, so other pages keep working. */
const CLIENT_CATEGORY_SERVICE_TAGS = ['website' => 'website', 'mobile_app' => 'software_app', 'software' => 'software_app', 'printing' => 'printing'];

const CLIENT_GUIDELINE_FIELDS = [
    'website' => [
        'reference_sites' => ['Reference websites (links)', 1000],
        'pages' => ['Pages / sections needed', 2000],
        'features' => ['Features (contact form, WhatsApp, payment gateway, login…)', 2000],
        'content' => ['Content & images (who gives them, what is ready)', 1000],
        'domain_hosting' => ['Domain & hosting', 1000],
        'colors_fonts' => ['Colours, fonts & style', 1000],
        'notes' => ['Other website guidelines', 3000],
    ],
    'mobile_app' => [
        'reference_apps' => ['Reference apps (links)', 1000],
        'platform' => ['Platform (Android / iOS / both)', 255],
        'screens' => ['Main screens / modules', 2000],
        'features' => ['Features (login, payments, notifications, maps…)', 2000],
        'admin_panel' => ['Admin panel needs', 1000],
        'store_accounts' => ['Play Store / App Store accounts', 1000],
        'notes' => ['Other app guidelines', 3000],
    ],
    'software' => [
        'users_roles' => ['Users & roles', 1000],
        'modules' => ['Modules needed', 2000],
        'reports' => ['Reports / outputs needed', 1000],
        'data_migration' => ['Existing data / system to move', 1000],
        'deployment' => ['Where it runs (online / office PC / server)', 1000],
        'integrations' => ['Integrations (SMS, WhatsApp, Tally, payments…)', 1000],
        'notes' => ['Other software guidelines', 3000],
    ],
];

function client_json(?string $json): array
{
    $value = json_decode((string) $json, true);
    return is_array($value) ? $value : [];
}

/** Categories of a saved client; older clients are worked out from what was saved before categories existed. */
function client_categories(array $client): array
{
    $saved = array_values(array_intersect(explode(',', (string) ($client['client_categories'] ?? '')), array_keys(CLIENT_CATEGORIES)));
    if ($saved) return $saved;
    if (empty($client['id'])) return [];
    $development = array_keys(client_development_services($client));
    if ($development) return $development;
    $legacyServices = explode(',', (string) ($client['services'] ?? ''));
    $inferred = [];
    if (in_array('website', $legacyServices, true)) $inferred[] = 'website';
    if (in_array('software_app', $legacyServices, true)) $inferred[] = 'mobile_app';
    if (in_array('printing', $legacyServices, true)) $inferred[] = 'printing';
    $items = client_json($client['service_items'] ?? null);
    if (!empty($items['branding'])) $inferred[] = 'branding';
    if (!empty($items['other'])) $inferred[] = 'other';
    return $inferred ?: ['digital_marketing'];
}

function client_categories_input($posted): array
{
    $list = is_array($posted) ? array_values(array_intersect(array_keys(CLIENT_CATEGORIES), array_filter($posted, 'is_string'))) : [];
    if (!$list) throw new InvalidArgumentException('Choose at least one client category (Branding, Digital Marketing, Website, App, Software, Printing or Other).');
    return $list;
}

/** Type names per service, in list order: ['website' => ['Basic website', …], …]. */
function client_service_types(): array
{
    $types = array_fill_keys(array_keys(CLIENT_TYPE_SERVICES), []);
    try {
        foreach (rows('SELECT service,name FROM client_service_types ORDER BY sort_order,name') as $row) {
            if (isset($types[$row['service']])) $types[$row['service']][] = $row['name'];
        }
    } catch (Throwable $e) { /* table not created yet */ }
    return $types;
}

/** A type picked from the list, or a new one typed after choosing "Other" (added to the list for next time). */
function client_type_value(string $service, $choice, $otherName, bool $required, string $label): string
{
    $choice = is_string($choice) ? trim($choice) : '';
    $otherName = is_string($otherName) ? trim($otherName) : '';
    if ($choice === CLIENT_OTHER_TYPE) {
        if ($otherName === '' || mb_strlen($otherName) > 100) throw new InvalidArgumentException('Type the ' . $label . ' name (up to 100 characters) after choosing Other.');
        query('INSERT IGNORE INTO client_service_types (service,name,sort_order) VALUES (?,?,1000)', [$service, $otherName]);
        return $otherName;
    }
    if ($choice === '') {
        if ($required) throw new InvalidArgumentException('Choose the ' . $label . '.');
        return '';
    }
    if (mb_strlen($choice) > 100) throw new InvalidArgumentException('Choose a valid ' . $label . '.');
    return $choice;
}

function client_amount_input($value, string $label): ?string
{
    if ($value === null || $value === '') return null;
    if (!is_scalar($value) || !is_numeric((string) $value) || (float) $value < 0 || (float) $value > 9999999999.99) throw new InvalidArgumentException('Enter a valid amount for ' . $label . '.');
    return decimal_money(money_cents((string) $value));
}

function client_text_value($value, int $limit, string $label): string
{
    if ($value === null) return '';
    if (!is_string($value) || mb_strlen(trim($value)) > $limit) throw new InvalidArgumentException($label . ' must be ' . $limit . ' characters or fewer.');
    return trim($value);
}

/** Website / App / Software details: type, amount and description for each chosen one. */
function client_development_category_input(array $categories, array $input): array
{
    $services = [];
    foreach (array_keys(CLIENT_DEVELOPMENT_SERVICES) as $key) {
        if (!in_array($key, $categories, true)) continue;
        $row = is_array($input['development'][$key] ?? null) ? $input['development'][$key] : [];
        $label = strtolower(CLIENT_CATEGORIES[$key]) . ' type';
        $services[$key] = [
            'type' => client_type_value($key, $row['type'] ?? '', $row['other_type'] ?? '', true, $label),
            'rate' => client_amount_input($row['rate'] ?? '', CLIENT_CATEGORIES[$key]),
            'description' => client_text_value($row['description'] ?? '', 2000, CLIENT_CATEGORIES[$key] . ' description'),
        ];
    }
    return $services;
}

/** Rows of item / price / remark (Branding uses the type list, Other is typed by hand). */
function client_line_items_input($rows, string $group): array
{
    if ($rows === null) return [];
    if (!is_array($rows) || count($rows) > 100) throw new InvalidArgumentException('Add up to 100 ' . $group . ' items.');
    $items = [];
    foreach ($rows as $row) {
        if (!is_array($row)) continue;
        $price = $row['price'] ?? '';
        $remark = client_text_value($row['remark'] ?? '', 1000, 'Remark');
        if ($group === 'branding') {
            $choice = $row['item'] ?? '';
            if (($choice === '' || $choice === null) && ($price === '' || $price === null) && $remark === '') continue;
            $name = client_type_value('branding', $choice, $row['other_item'] ?? '', true, 'branding item');
        } else {
            $name = client_text_value($row['item'] ?? '', 150, 'Item name');
            if ($name === '' && ($price === '' || $price === null) && $remark === '') continue;
            if ($name === '') throw new InvalidArgumentException('Type what the client needs for each Other item (e.g. Logo).');
        }
        $items[] = ['item' => $name, 'price' => client_amount_input($price, $name), 'remark' => $remark];
    }
    return $items;
}

function client_service_items(array $client): array
{
    $items = client_json($client['service_items'] ?? null);
    return ['branding' => array_values(array_filter((array) ($items['branding'] ?? []), 'is_array')), 'other' => array_values(array_filter((array) ($items['other'] ?? []), 'is_array'))];
}

/** Date-wise money rows (date, amount, note). */
function client_money_rows_input($rows, string $label): array
{
    if ($rows === null) return [];
    if (!is_array($rows) || count($rows) > 200) throw new InvalidArgumentException('Add up to 200 ' . $label . ' entries.');
    $list = [];
    foreach ($rows as $row) {
        if (!is_array($row)) continue;
        $date = is_string($row['date'] ?? null) ? trim($row['date']) : '';
        $amount = $row['amount'] ?? '';
        $note = client_text_value($row['note'] ?? '', 255, 'Note');
        if ($date === '' && ($amount === '' || $amount === null) && $note === '') continue;
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) throw new InvalidArgumentException('Choose a date for each ' . $label . ' entry.');
        $money = client_amount_input($amount, $label);
        if ($money === null || money_cents($money) <= 0) throw new InvalidArgumentException('Enter an amount for each ' . $label . ' entry.');
        $list[] = ['date' => $date, 'amount' => $money, 'note' => $note];
    }
    usort($list, static fn($a, $b) => strcmp($a['date'], $b['date']));
    return $list;
}

function client_printing_input($input): array
{
    $input = is_array($input) ? $input : [];
    return [
        'work' => client_text_value($input['work'] ?? '', 2000, 'What to print'),
        'vendor' => client_text_value($input['vendor'] ?? '', 150, 'Printer / vendor name'),
        'budget' => client_amount_input($input['budget'] ?? '', 'printing budget') ?? '0.00',
        'cost' => client_amount_input($input['cost'] ?? '', 'printing cost') ?? '0.00',
        'received' => client_money_rows_input($input['received'] ?? null, 'money received from client'),
        'paid' => client_money_rows_input($input['paid'] ?? null, 'money we paid'),
    ];
}

function client_printing(array $client): array
{
    $p = client_json($client['printing_details'] ?? null);
    return [
        'work' => (string) ($p['work'] ?? ''), 'vendor' => (string) ($p['vendor'] ?? ''),
        'budget' => (string) ($p['budget'] ?? '0.00'), 'cost' => (string) ($p['cost'] ?? '0.00'),
        'received' => array_values(array_filter((array) ($p['received'] ?? []), 'is_array')),
        'paid' => array_values(array_filter((array) ($p['paid'] ?? []), 'is_array')),
    ];
}

/** Printing money in paise: budget, received, still to receive, our cost, paid, still to pay, profit. */
function client_printing_summary(array $printing): array
{
    $sum = static fn(array $rows): int => array_sum(array_map(static fn($r) => money_cents((string) ($r['amount'] ?? '0')), $rows));
    $budget = money_cents((string) $printing['budget']);
    $cost = money_cents((string) $printing['cost']);
    $received = $sum($printing['received']);
    $paid = $sum($printing['paid']);
    return ['budget' => $budget, 'received' => $received, 'to_receive' => $budget - $received, 'cost' => $cost, 'paid' => $paid, 'to_pay' => $cost - $paid, 'profit' => $budget - $cost];
}

const CLIENT_AD_PLATFORMS = [
    'meta' => 'Meta (Facebook / Instagram)',
    'google' => 'Google Ads',
    'youtube' => 'YouTube',
    'linkedin' => 'LinkedIn',
    'other' => 'Other',
];

/** Digital marketing paid ads: monthly budget and every day ads were run (date, platform, amount, note). */
function client_paid_ads_input($input): array
{
    $input = is_array($input) ? $input : [];
    $rows = $input['entries'] ?? [];
    if (!is_array($rows) || count($rows) > 500) throw new InvalidArgumentException('Add up to 500 paid ad entries.');
    $entries = [];
    foreach ($rows as $row) {
        if (!is_array($row)) continue;
        $date = is_string($row['date'] ?? null) ? trim($row['date']) : '';
        $amount = $row['amount'] ?? '';
        $platform = is_string($row['platform'] ?? null) ? $row['platform'] : '';
        $note = client_text_value($row['note'] ?? '', 255, 'Paid ad note');
        if ($date === '' && ($amount === '' || $amount === null) && $note === '') continue;
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) throw new InvalidArgumentException('Choose the date for each paid ad entry.');
        $money = client_amount_input($amount, 'paid ads');
        if ($money === null || money_cents($money) <= 0) throw new InvalidArgumentException('Enter the amount for each paid ad entry.');
        if (!isset(CLIENT_AD_PLATFORMS[$platform])) $platform = 'meta';
        $entries[] = ['date' => $date, 'platform' => $platform, 'amount' => $money, 'note' => $note];
    }
    usort($entries, static fn($a, $b) => strcmp($a['date'], $b['date']));
    $count = trim(is_scalar($input['ad_count'] ?? null) ? (string) $input['ad_count'] : '');
    if ($count !== '' && filter_var($count, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100000]]) === false) throw new InvalidArgumentException('Number of ads must be a whole number from 0 to 1,00,000.');
    return ['enabled' => true, 'ad_count' => (int) $count, 'monthly_budget' => client_amount_input($input['monthly_budget'] ?? '', 'monthly paid ads budget') ?? '0.00', 'entries' => $entries];
}

function client_paid_ads(array $client): array
{
    $ads = client_json($client['paid_ads'] ?? null);
    $budget = (string) ($ads['monthly_budget'] ?? '0.00');
    $entries = array_values(array_filter((array) ($ads['entries'] ?? []), 'is_array'));
    // Paid ads are optional: older saves have no "enabled" flag, so they count as on when anything was entered.
    $enabled = array_key_exists('enabled', $ads) ? (bool) $ads['enabled'] : (money_cents($budget) > 0 || $entries);
    return ['enabled' => $enabled, 'ad_count' => max(0, (int) ($ads['ad_count'] ?? 0)), 'monthly_budget' => $budget, 'entries' => $entries];
}

/** Month-wise paid ads (newest first, this month always included): budget, spent, balance in paise. */
function client_paid_ads_months(array $ads): array
{
    $budget = money_cents($ads['monthly_budget']);
    $months = [date('Y-m') => 0];
    foreach ($ads['entries'] as $entry) {
        $month = substr((string) ($entry['date'] ?? ''), 0, 7);
        if ($month === '') continue;
        $months[$month] = ($months[$month] ?? 0) + money_cents((string) ($entry['amount'] ?? '0'));
    }
    krsort($months);
    $list = [];
    foreach ($months as $month => $spent) $list[] = ['month' => $month, 'budget' => $budget, 'spent' => $spent, 'balance' => $budget - $spent];
    return $list;
}

function client_guidelines_input($input, array $categories): array
{
    $input = is_array($input) ? $input : [];
    $saved = [];
    foreach (CLIENT_GUIDELINE_FIELDS as $service => $fields) {
        if (!in_array($service, $categories, true)) continue;
        foreach ($fields as $key => [$label, $limit]) {
            $value = client_text_value($input[$service][$key] ?? '', $limit, $label);
            if ($value !== '') $saved[$service][$key] = $value;
        }
    }
    return $saved;
}

function client_guidelines(array $client): array
{
    return client_json($client['service_guidelines'] ?? null);
}

/** Label for a saved Website / App / Software entry (older entries kept Single / Multiple Page). */
function client_development_type_label(string $key, array $service): string
{
    if (!empty($service['type'])) return (string) $service['type'];
    $old = array_filter([
        CLIENT_WEBSITE_PAGE_TYPES[$service['page_type'] ?? ''] ?? '',
        isset($service['page_count']) ? $service['page_count'] . ((int) $service['page_count'] === 1 ? ' page' : ' pages') : '',
        $service['name'] ?? '',
        CLIENT_APP_PLATFORMS[$service['platform'] ?? ''] ?? '',
    ]);
    return implode(' · ', $old);
}

/** Total of every amount on the form: website/app/software + branding + other + printing budget (in paise). */
function client_services_total(array $development, array $items, array $printing, array $categories): int
{
    $total = 0;
    foreach ($development as $service) $total += money_cents((string) ($service['rate'] ?? '0'));
    foreach (['branding', 'other'] as $group) if (in_array($group, $categories, true)) foreach ($items[$group] ?? [] as $item) $total += money_cents((string) ($item['price'] ?? '0'));
    if (in_array('printing', $categories, true)) $total += money_cents((string) ($printing['budget'] ?? '0'));
    return $total;
}

/** Read-only view of a client's categories, items, printing and guidelines (client profile and employee view). */
function client_services_details(array $client, bool $showMoney): void
{
    $categories = client_categories($client);
    $items = client_service_items($client);
    $printing = client_printing($client);
    $guidelines = client_guidelines($client);
    $development = client_development_services($client);
    if (!$development && in_array('website', explode(',', (string) ($client['services'] ?? '')), true)) {
        $development['website'] = ['rate'=>null];
    }
    $hasPrinting = in_array('printing', $categories, true) && ($printing['work'] !== '' || $printing['budget'] !== '0.00' || $printing['received'] || $printing['paid']);
    $serviceKeys = array_values(array_intersect(explode(',', (string) ($client['services'] ?? '')), array_keys(CLIENT_SERVICES)));
    $marketingServices = array_intersect_key(CLIENT_SERVICES, array_flip(array_values($serviceKeys)));
    $marketingServices = array_diff_key($marketingServices, array_flip(array_values(CLIENT_CATEGORY_SERVICE_TAGS)));
    if (!$categories) return;
    ?>
    <section class="panel cs-view">
        <h2>Client categories</h2>
        <p class="cs-chips"><?php foreach ($categories as $key): ?><span><?= h(CLIENT_CATEGORIES[$key]) ?></span><?php endforeach; ?></p>
        <?php if (!empty($client['status_remark'])): ?><p><strong>Status remark:</strong> <?= nl2br(h($client['status_remark'])) ?></p><?php endif; ?>
        <?php if (in_array('digital_marketing', $categories, true) && $marketingServices): ?>
            <h3>Digital marketing services</h3>
            <ul><?php foreach ($marketingServices as $label): ?><li><?= h($label) ?></li><?php endforeach; ?></ul>
        <?php endif; ?>
        <?php foreach (['website'=>'Website','mobile_app'=>'App','software'=>'Software'] as $serviceKey=>$serviceLabel): if (!in_array($serviceKey, $categories, true)) continue; $service=$development[$serviceKey]??[]; if (!is_array($service)) $service=[]; $typeLabel=client_development_type_label($serviceKey,$service); ?>
            <h3><?= h($serviceLabel) ?></h3>
            <dl class="details-list">
                <dt>Type</dt><dd><?= h($typeLabel ?: 'Not set') ?></dd>
                <?php if (!empty($service['description'])): ?><dt>Description</dt><dd><?= nl2br(h($service['description'])) ?></dd><?php endif; ?>
                <?php if ($showMoney): ?><dt>Amount</dt><dd><?= h(($service['rate']??null)===null?'Rate not set':rupees_label($service['rate'])) ?></dd><?php endif; ?>
            </dl>
        <?php endforeach; ?>
        <?php foreach (['branding' => 'Branding items', 'other' => 'Other items'] as $group => $title): if (!in_array($group, $categories, true) || !$items[$group]) continue; ?>
            <h3><?= h($title) ?></h3>
            <div class="table-scroll"><table><thead><tr><th>Item</th><?php if ($showMoney): ?><th>Price</th><?php endif; ?><th>Remark</th></tr></thead><tbody>
                <?php foreach ($items[$group] as $item): ?><tr><td><?= h($item['item'] ?? '') ?></td><?php if ($showMoney): ?><td><?= h(($item['price'] ?? null) === null ? '—' : rupees_label($item['price'])) ?></td><?php endif; ?><td class="wrap"><?= nl2br(h($item['remark'] ?? '')) ?></td></tr><?php endforeach; ?>
            </tbody></table></div>
        <?php endforeach; ?>
        <?php if ($hasPrinting): $s = client_printing_summary($printing); ?>
            <h3>Printing</h3>
            <?php if ($printing['work'] !== ''): ?><p><strong>What to print:</strong> <?= nl2br(h($printing['work'])) ?></p><?php endif; ?>
            <?php if ($printing['vendor'] !== ''): ?><p><strong>Printer / vendor:</strong> <?= h($printing['vendor']) ?></p><?php endif; ?>
            <?php if ($showMoney): ?>
                <div class="money-summary">
                    <div class="money-card"><span>Client budget</span><strong><?= h(rupees_label($s['budget'] / 100)) ?></strong></div>
                    <div class="money-card"><span>Client paid</span><strong><?= h(rupees_label($s['received'] / 100)) ?></strong></div>
                    <div class="money-card"><span>We paid printer</span><strong><?= h(rupees_label($s['paid'] / 100)) ?></strong></div>
                    <div class="money-card highlight"><span>Profit</span><strong><?= h(rupees_label($s['profit'] / 100)) ?></strong></div>
                </div>
            <?php endif; ?>
        <?php endif; ?>
        <?php $ads = client_paid_ads($client);
        if ($showMoney && in_array('digital_marketing', $categories, true) && $ads['enabled'] && (money_cents($ads['monthly_budget']) > 0 || $ads['ad_count'] || $ads['entries'])): ?>
            <h3>Paid ads · <?= $ads['ad_count'] ? h($ads['ad_count'] . ' ' . ($ads['ad_count'] === 1 ? 'ad' : 'ads') . ' for ') : '' ?><?= h(rupees_label($ads['monthly_budget'])) ?> per month</h3>
            <div class="table-scroll"><table><thead><tr><th>Month</th><th>Budget</th><th>Spent</th><th>Balance</th></tr></thead><tbody>
                <?php foreach (client_paid_ads_months($ads) as $m): ?><tr><td><?= h(date('F Y', strtotime($m['month'] . '-01'))) ?></td><td><?= h(rupees_label($m['budget'] / 100)) ?></td><td><?= h(rupees_label($m['spent'] / 100)) ?></td><td><?= $m['balance'] < 0 ? 'Over by ' : '' ?><?= h(rupees_label(abs($m['balance']) / 100)) ?></td></tr><?php endforeach; ?>
            </tbody></table></div>
            <?php if ($ads['entries']): ?>
                <div class="table-scroll"><table><thead><tr><th>Date</th><th>Platform</th><th>Amount</th><th>Note</th></tr></thead><tbody>
                    <?php foreach (array_reverse($ads['entries']) as $entry): ?><tr><td><?= h(date('d M Y', strtotime((string) $entry['date']))) ?></td><td><?= h(CLIENT_AD_PLATFORMS[$entry['platform'] ?? ''] ?? '—') ?></td><td><?= h(rupees_label($entry['amount'] ?? 0)) ?></td><td class="wrap"><?= h($entry['note'] ?? '') ?></td></tr><?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
        <?php endif; ?>
        <?php foreach (CLIENT_GUIDELINE_FIELDS as $service => $fields): if (!in_array($service, $categories, true) || empty($guidelines[$service])) continue; ?>
            <h3><?= h(CLIENT_CATEGORIES[$service]) ?> guidelines</h3>
            <dl class="details-list">
                <?php foreach ($fields as $key => [$label]): if (empty($guidelines[$service][$key])) continue; ?>
                    <dt><?= h($label) ?></dt><dd><?= nl2br(h($guidelines[$service][$key])) ?></dd>
                <?php endforeach; ?>
            </dl>
        <?php endforeach; ?>
    </section>
    <?php
}
