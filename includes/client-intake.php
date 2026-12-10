<?php
require_once __DIR__.'/finance.php';
require_once __DIR__.'/employee-marketing.php';

const CLIENT_FOLLOW_UP_LEAD_SOURCES = ['client'=>'Client', 'justdial'=>'Justdial', 'reference'=>'Reference', 'walk_in'=>'Walk-in', 'marketing'=>'Marketing person'];
const CLIENT_LEAD_SOURCES = CLIENT_FOLLOW_UP_LEAD_SOURCES + ['other'=>'Other'];

function client_marketing_team(): array
{
    $team = rows("SELECT u.id,u.full_name,ep.marketing_target_leads,ep.marketing_target_amount,ep.marketing_allowance_amount,ep.marketing_extra_fields,
        (SELECT sh.amount FROM employee_salary_history sh WHERE sh.employee_id=u.id AND sh.effective_from<=CURDATE()
            AND (sh.effective_to IS NULL OR sh.effective_to>=CURDATE()) ORDER BY sh.effective_from DESC LIMIT 1) AS current_salary
        FROM users u JOIN employee_profiles ep ON ep.user_id=u.id JOIN departments d ON d.id=ep.department_id
        WHERE u.role='employee' AND u.account_status='active' AND u.deleted_at IS NULL
        AND (ep.is_marketing=1 OR LOWER(CONCAT_WS(' ',d.name,d.code,ep.designation,ep.role_title)) LIKE '%marketing%')
        ORDER BY u.full_name,u.id");
    foreach ($team as &$employee) {
        $details=[];
        if ($employee['current_salary']!==null) $details[]='Salary '.rupees_label($employee['current_salary']);
        if (!empty($employee['marketing_target_leads'])) $details[]=(int)$employee['marketing_target_leads'].' leads / month';
        if ($employee['marketing_target_amount']!==null && (float)$employee['marketing_target_amount']>0) $details[]=rupees_label($employee['marketing_target_amount']).' target / month';
        if ($employee['marketing_allowance_amount']!==null && (float)$employee['marketing_allowance_amount']>0) $details[]='Allowance '.rupees_label($employee['marketing_allowance_amount']).' / month';
        if (($extra=employee_marketing_extra_fields_summary($employee['marketing_extra_fields']??null))!=='') $details[]=$extra;
        $employee['display_name']=$employee['full_name'].($details?' · '.implode(' · ',$details):'');
    }
    unset($employee);
    return $team;
}

function client_save_lead(int $clientId, string $name, string $phone, int $author): void
{
    $source = optional_text('lead_source', 20);
    $existing = one('SELECT * FROM client_references WHERE new_client_id=?', [$clientId]);
    $leadNote = array_key_exists('lead_note', $_POST) ? optional_text('lead_note', 500) : ($existing['note'] ?? '');
    if ($source === '') {
        if ($leadNote !== '') throw new InvalidArgumentException('Choose a lead source before adding lead notes.');
        if ($existing) query('DELETE FROM client_references WHERE id=?', [$existing['id']]);
    } else {
        if (!isset(CLIENT_LEAD_SOURCES[$source])) throw new InvalidArgumentException('Choose a valid lead source.');
        $referrerClient = $referrerEmployee = null;
        $referrer = CLIENT_LEAD_SOURCES[$source];
        if ($source === 'client') {
            $referrerClient = positive_id($_POST['referrer_client_id'] ?? null);
            $match = $referrerClient !== $clientId ? one('SELECT client_name FROM clients WHERE id=? AND deleted_at IS NULL', [$referrerClient]) : null;
            if (!$match && $referrerClient !== (int) ($existing['referrer_client_id'] ?? 0)) throw new InvalidArgumentException('Choose another existing client.');
            $referrer = $match['client_name'] ?? $existing['referrer_name'];
        } elseif ($source === 'marketing') {
            $referrerEmployee = positive_id($_POST['referrer_employee_id'] ?? null);
            $team = array_column(client_marketing_team(), 'full_name', 'id');
            if (!isset($team[$referrerEmployee]) && $referrerEmployee !== (int) ($existing['referrer_employee_id'] ?? 0)) {
                throw new InvalidArgumentException('Choose an active marketing employee.');
            }
            $referrer = $team[$referrerEmployee] ?? $existing['referrer_name'];
        } elseif ($source === 'reference') {
            $referrer = text_input('referrer_name', 150);
        }
        query('INSERT INTO client_references (new_client_id,source,referrer_client_id,referrer_employee_id,referrer_name,client_name,client_phone,note,created_by)
            VALUES (?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE source=VALUES(source),referrer_client_id=VALUES(referrer_client_id),
            referrer_employee_id=VALUES(referrer_employee_id),referrer_name=VALUES(referrer_name),client_name=VALUES(client_name),client_phone=VALUES(client_phone),note=VALUES(note)',
            [$clientId, $source, $referrerClient, $referrerEmployee, $referrer, $name, $phone, $leadNote, $author]);
    }
}

function client_save_intake(int $clientId, string $name, string $phone, int $author): void
{
    client_save_lead($clientId, $name, $phone, $author);
    $quote = optional_text('quoted_price', 13);
    if ($quote !== '' || one('SELECT client_id FROM client_follow_ups WHERE client_id=?', [$clientId])) {
        query('INSERT INTO client_follow_ups (client_id,quoted_price) VALUES (?,?) ON DUPLICATE KEY UPDATE quoted_price=VALUES(quoted_price)',
            [$clientId, $quote === '' ? null : decimal_money(money_cents($quote))]);
    }

    $requested = optional_date('intake_requested_on');
    $visited = optional_date('intake_visited_on');
    $employeeId = optional_text('intake_employee_id', 20);
    $visitor = optional_text('intake_visitor_name', 150);
    if (!$requested && !$visited && ($employeeId !== '' || $visitor !== '')) throw new InvalidArgumentException('Enter a requested or actual visit date.');
    $visit = one('SELECT * FROM client_visits WHERE client_id=? AND initial_visit=1', [$clientId]);
    $employeeId = $employeeId === '' ? null : positive_id($employeeId);
    $employeeName = '';
    if ($employeeId) {
        $employee = one("SELECT full_name FROM users WHERE id=? AND role='employee' AND account_status='active' AND deleted_at IS NULL", [$employeeId]);
        if (!$employee && $employeeId !== (int) ($visit['employee_id'] ?? 0)) throw new InvalidArgumentException('Choose an active employee.');
        $employeeName = $employee['full_name'] ?? $visit['employee_name'];
    }
    if ($requested || $visited || $visit) {
        query('INSERT INTO client_visits (client_id,initial_visit,requested_on,visited_on,employee_id,employee_name,visitor_name,request_key)
            VALUES (?,1,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE requested_on=VALUES(requested_on),visited_on=VALUES(visited_on),
            employee_id=VALUES(employee_id),employee_name=VALUES(employee_name),visitor_name=VALUES(visitor_name)',
            [$clientId, $requested, $visited, $employeeId, $employeeName, $visitor, bin2hex(random_bytes(16))]);
    }
}

function client_follow_up_visit(int $clientId): ?array
{
    return one('SELECT * FROM client_visits WHERE client_id=? ORDER BY initial_visit DESC,id LIMIT 1', [$clientId]);
}

function client_intake_summary(array $client): array
{
    $clientId = (int) $client['id'];
    $lead = one('SELECT source,referrer_client_id,referrer_employee_id,referrer_name,note FROM client_references WHERE new_client_id=?', [$clientId]);
    $visit = client_follow_up_visit($clientId);
    $quote = one('SELECT quoted_price FROM client_follow_ups WHERE client_id=?', [$clientId]);
    $source = $lead['source'] ?? '';
    if ($source === '' && $lead) {
        $source = match (true) {
            !empty($lead['referrer_client_id']) => 'client',
            !empty($lead['referrer_employee_id']) => 'marketing',
            $lead['referrer_name'] !== '' => 'reference',
            default => '',
        };
    }

    $fields = ['Lead source' => CLIENT_LEAD_SOURCES[$source] ?? ''];
    $referrerLabel = match ($source) {
        'client' => 'Referring client',
        'reference' => 'Reference name',
        'marketing' => 'Marketing person',
        default => null,
    };
    if ($referrerLabel !== null) {
        $fields[$referrerLabel] = $lead['referrer_name'] ?? '';
    }

    $dateLabel = static fn(?string $date): string => $date ? date('j M Y', strtotime($date)) : '';
    $visitedOn = $visit['visited_on'] ?? null;
    $meetingOn = $visit['meeting_on'] ?? null;
    $agreedPrice = client_package_amount($client);
    $fields += [
        'Quoted package price' => isset($quote['quoted_price']) ? rupees_label($quote['quoted_price']) : '',
        'Agreed package price' => $agreedPrice > 0 ? rupees_label($agreedPrice) : '',
        'Date client asked us to come' => $dateLabel($visit['requested_on'] ?? null),
        'Date we visited' => $dateLabel($visitedOn),
        'First meeting' => $meetingOn !== $visitedOn ? $dateLabel($meetingOn) : '',
        'Team member who attended' => $visit['employee_name'] ?? '',
        'Visitor name (manual entry)' => $visit['visitor_name'] ?? '',
        'Lead notes' => $lead['note'] ?? '',
    ];

    return array_filter($fields, static fn(string $value): bool => $value !== '');
}

/** Saves the main visit while the caller holds the client row lock. */
function client_save_follow_up_visit(int $clientId): void
{
    $visit = client_follow_up_visit($clientId);
    $requested = optional_date('requested_on');
    $visited = optional_date('visited_on');
    $type = optional_text('attendee_type', 20);
    $employeeId = null;
    $employeeName = '';
    $visitor = optional_text('visitor_name', 150);
    if ($type === 'employee' || $type === 'marketing') {
        $employeeId = positive_id($_POST[$type === 'marketing' ? 'meeting_marketing_id' : 'employee_id'] ?? null);
        if ($type === 'marketing') {
            $team = array_column(client_marketing_team(), 'full_name', 'id');
            $employeeName = $team[$employeeId] ?? '';
        } else {
            $employeeName = one("SELECT full_name FROM users WHERE id=? AND role='employee' AND account_status='active' AND deleted_at IS NULL", [$employeeId])['full_name'] ?? '';
        }
        if ($employeeName === '') {
            if ($employeeId !== (int) ($visit['employee_id'] ?? 0)) {
                throw new InvalidArgumentException($type === 'marketing' ? 'Choose a marketing person who attended.' : 'Choose an employee who attended.');
            }
            $employeeName = $visit['employee_name'];
        }
    } elseif ($type === 'manual') {
        if ($visitor === '') throw new InvalidArgumentException('Enter the name of the person who attended.');
    } elseif ($type !== '') {
        throw new InvalidArgumentException('Choose who attended the meeting.');
    }
    $values = [$requested, $visited, $employeeId, $employeeName, $visitor];
    if ($visit) {
        query('UPDATE client_visits SET requested_on=?,visited_on=?,employee_id=?,employee_name=?,visitor_name=?,initial_visit=1 WHERE id=? AND client_id=?',
            [...$values, $visit['id'], $clientId]);
    } elseif ($requested || $visited || $employeeId || $visitor !== '') {
        query('INSERT INTO client_visits (requested_on,visited_on,employee_id,employee_name,visitor_name,initial_visit,client_id,request_key)
            VALUES (?,?,?,?,?,1,?,?)', [...$values, $clientId, bin2hex(random_bytes(16))]);
    }
}
