<?php
require_once __DIR__ . '/layout.php';
require_once __DIR__.'/finance.php';
require_once __DIR__.'/employee-accounts.php';
require_once __DIR__.'/employee-marketing.php';
$user = require_roles();
$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_roles(['admin','manager']); check_csrf();
    try {
        if (($_POST['action'] ?? '') !== 'delete_employee') { throw new InvalidArgumentException('Invalid action.'); }
        $id = positive_id($_POST['id'] ?? null);
        db()->beginTransaction();
        $target = one('SELECT id,role FROM users WHERE id=? AND deleted_at IS NULL FOR UPDATE', [$id]);
        if (!$target || !in_array($target['role'], ['employee'], true)) { db()->rollBack(); fail(403,'You cannot delete this account.'); }
        query("UPDATE users SET deleted_at=NOW(),account_status='inactive' WHERE id=?",[$id]);
        release_deleted_employee_identifiers($id);
        query('UPDATE employee_attendance_sessions SET logout_at=NOW() WHERE employee_id=? AND logout_at IS NULL',[$id]);
        db()->commit();
        flash('Employee deleted. You can add a new employee using the same username, email and employee ID.'); redirect('admin-employees.php');
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); $error = mutation_error($e); }
}
$department = (int) ($_GET['department'] ?? 0);
$search=is_string($_GET['search']??null)?trim($_GET['search']):'';
if (mb_strlen($search)>100) fail(422,'Employee search must be 100 characters or fewer.');
$staff=is_staff();
$directory = array_values(array_filter(employees(), static fn($employee) => $staff?(!$department || (int)$employee['department_id']===$department):(int)$employee['id']===(int)$user['id']));
$profiles=[];
foreach (rows('SELECT user_id,employee_code,phone,benefit_pf,benefit_esi,benefit_other,other_benefits,is_marketing,marketing_target_leads,marketing_target_amount,marketing_allowance_amount,marketing_extra_fields FROM employee_profiles') as $profile) $profiles[$profile['user_id']]=$profile;
$marketingTargetLabel=static function(array $profile): string {
    if (empty($profile['is_marketing'])) return '—';
    $parts=[];
    if (!empty($profile['marketing_target_leads'])) $parts[]=(int)$profile['marketing_target_leads'].' leads / month';
    if ($profile['marketing_target_amount']!==null && (float)$profile['marketing_target_amount']>0) $parts[]=rupees_label($profile['marketing_target_amount']).' / month';
    if ($profile['marketing_allowance_amount']!==null && (float)$profile['marketing_allowance_amount']>0) $parts[]='Allowance '.rupees_label($profile['marketing_allowance_amount']).' / month';
    $extra=employee_marketing_extra_fields_summary($profile['marketing_extra_fields']??null);
    if ($extra!=='') $parts[]=$extra;
    return $parts ? implode(' · ',$parts) : 'Marketing · no details set';
};
if ($search!=='') $directory=array_values(array_filter($directory,static fn($employee): bool => stripos($employee['full_name'],$search)!==false || stripos($employee['username'],$search)!==false || stripos($employee['email'],$search)!==false || stripos($employee['department_name'],$search)!==false));
page_start($staff?'Employees':'My details','admin-employees.php'); error_message($error);
?><div class="toolbar"><p class="muted"><?= $staff?count($directory).' employees':'Your saved employee details' ?></p><?php if ($user['role']==='admin'): ?><a class="button" href="admin-add-employee.php">+ Add employee</a><?php endif; ?></div>
<?php if ($staff): ?><form method="get" class="filters"><div class="field"><label for="employee-search">Search employee</label><input id="employee-search" type="search" name="search" maxlength="100" value="<?= h($search) ?>" placeholder="Name, username, email or department"></div><div class="field"><label for="department">Department</label><select id="department" name="department"><option value="">All departments</option><?= options(departments(),'name',$department) ?></select></div><button class="primary" type="submit">Search</button><?php if ($search!==''||$department): ?><a class="button secondary" href="admin-employees.php">Clear</a><?php endif; ?></form><?php endif; ?>
<section class="panel"><div class="table-scroll"><table><thead><tr><th>Name</th><th>Employee ID</th><th>Phone</th><th>Benefits</th><th>Department</th><th>Designation</th><th>Marketing details</th><th>Added on</th><th>Username</th><th>Status</th><th>Actions</th></tr></thead><tbody>
<?php if (!$directory) empty_row(11); foreach ($directory as $employee): $profile=$profiles[$employee['id']]??[]; ?><tr><td><?php if (!empty($employee['avatar_path'])): ?><img class="client-logo" loading="lazy" src="employee-photo.php?id=<?= $employee['id'] ?>" alt="<?= h($employee['full_name']) ?> photo"> <?php endif; ?><?= h($employee['full_name']) ?></td><td><?= h($profile['employee_code']??'') ?></td><td><?= h($profile['phone']??'') ?></td><td><?= h(benefit_label($profile)) ?></td><td><?= h($employee['department_name']) ?></td><td><?= h($employee['designation']) ?></td><td><?= h($marketingTargetLabel($profile)) ?></td><td><?= h($employee['created_at']) ?></td><td><?= h($employee['username']) ?></td><td><?= status_badge($employee['account_status']) ?></td><td><div class="actions"><?php detail_button('employee-'.$employee['id']); ?><a class="button secondary" href="employee-profile.php?id=<?= $employee['id'] ?>">Profile &amp; salary</a><?php if (is_staff()): ?><a class="icon-button" href="admin-add-employee.php?id=<?= $employee['id'] ?>" title="Edit employee" aria-label="Edit employee"><?= icon('edit') ?></a><?php delete_button((int)$employee['id'],'delete_employee','Delete this employee account?'); endif; ?></div></td></tr><?php endforeach; ?></tbody></table></div></section>
<?php foreach ($directory as $employee) { $profile=$profiles[$employee['id']]??[]; detail_dialog('employee-'.$employee['id'],$employee['full_name'],['Name'=>$employee['full_name'],'Employee ID'=>$profile['employee_code']??'','Phone'=>$profile['phone']??'','Benefits'=>benefit_label($profile),'Department'=>$employee['department_name'],'Designation'=>$employee['designation'],'Marketing details'=>$marketingTargetLabel($profile),'Email'=>$employee['email'],'Username'=>$employee['username'],'Joining date'=>$employee['joining_date'],'Status'=>$employee['account_status']]); } ?>
<?php page_end(); ?>
