<?php
// MD logins: the main Managing Director account creates Login 1 (employees, clients, payments)
// and Login 2 (all other work), resets their passwords and turns them on or off.
require_once __DIR__ . '/includes/layout.php';
$user = require_roles(['admin']);
if (!empty($user['real_role']) || admin_scope($user) !== 'full') fail(403, 'Only the main Managing Director login can manage MD logins.');
$error = null;
$scopes = ['records' => ADMIN_SCOPES['records'], 'work' => ADMIN_SCOPES['work']];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    try {
        $action = (string) ($_POST['action'] ?? '');
        $scope = (string) ($_POST['admin_scope'] ?? '');
        if (!isset($scopes[$scope])) throw new InvalidArgumentException('Choose Login 1 or Login 2.');
        if ($action === 'create') {
            $name = text_input('full_name', 150);
            $username = text_input('username', 100);
            $password = password_input('password');
            if (one('SELECT id FROM users WHERE username=?', [$username])) throw new InvalidArgumentException('This username is already in use. Please choose another.');
            query("INSERT INTO users (full_name,username,password_hash,role,account_status,must_change_password,created_by,admin_scope) VALUES (?,?,?,'admin','active',0,?,?)", [$name, $username, password_hash($password, PASSWORD_DEFAULT), $user['id'], $scope]);
            flash($name . ' can now sign in as ' . $scopes[$scope] . '.');
        } elseif ($action === 'update') {
            $id = positive_id($_POST['id'] ?? null);
            if ($id === (int) $user['id']) throw new InvalidArgumentException('You cannot change your own login here.');
            $account = one("SELECT id,full_name FROM users WHERE id=? AND role='admin' AND admin_scope<>'full' AND deleted_at IS NULL", [$id]);
            if (!$account) throw new InvalidArgumentException('Choose an MD login from the list.');
            $status = ($_POST['account_status'] ?? '') === 'inactive' ? 'inactive' : 'active';
            query('UPDATE users SET admin_scope=?,account_status=? WHERE id=?', [$scope, $status, $id]);
            // A new password or "Off" signs that login out everywhere (checked on every page load).
            if (trim((string) ($_POST['password'] ?? '')) !== '') {
                query('UPDATE users SET password_hash=?,must_change_password=0 WHERE id=?', [password_hash(password_input('password'), PASSWORD_DEFAULT), $id]);
            }
            flash('Saved ' . $account['full_name'] . '.');
        } else {
            throw new InvalidArgumentException('Unknown action.');
        }
        redirect('md-logins.php');
    } catch (Throwable $e) {
        $error = mutation_error($e);
    }
}

$accounts = rows("SELECT id,full_name,username,account_status,admin_scope,last_login_at FROM users WHERE role='admin' AND deleted_at IS NULL ORDER BY admin_scope='full' DESC, admin_scope, full_name");

page_start('MD logins', 'md-logins.php');
error_message($error);
?>
<div class="ot-page">
    <header class="ot-head">
        <p class="ot-crumb">Dashboard / MD logins</p>
        <h1 class="ot-title">MD logins</h1>
        <p class="ot-sub"><strong>Login 1</strong> opens only Employees, Projects &amp; Clients, Client Payments and the Profit &amp; loss report. <strong>Login 2</strong> opens all the other Managing Director work (tasks, reports, attendance, salary, invoices, chat…). Your own (main) login has all the remaining work and this page — it does not open Login 1's pages.</p>
    </header>

    <div class="ot-grid pa-grid">
        <section class="ot-card">
            <h2>New MD login</h2>
            <form method="post" class="ot-form" autocomplete="off"><?= csrf_field() ?><input type="hidden" name="action" value="create">
                <label><span>Login type</span><select name="admin_scope" required><?php foreach ($scopes as $key => $label): ?><option value="<?= h($key) ?>" <?= ($_POST['admin_scope'] ?? '') === $key ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select></label>
                <label><span>Name</span><input name="full_name" maxlength="150" required value="<?= ($_POST['action'] ?? '') === 'create' && is_string($_POST['full_name'] ?? null) ? h($_POST['full_name']) : '' ?>"></label>
                <label><span>Username</span><input name="username" maxlength="100" required autocomplete="off"></label>
                <label><span>Password (8 or more characters)</span><input type="password" name="password" minlength="8" maxlength="72" required autocomplete="new-password"></label>
                <div class="ot-actions"><button class="ot-gold" type="submit">Create login</button></div>
            </form>
        </section>

        <section class="ot-card">
            <div class="ot-card-head"><h2>Managing Director logins</h2><span><?= count($accounts) ?></span></div>
            <div class="ot-list">
                <?php foreach ($accounts as $a): $scope = isset(ADMIN_SCOPES[$a['admin_scope']]) ? $a['admin_scope'] : 'full'; ?>
                    <?php $who = '<span class="ot-who"><strong>' . h($a['full_name']) . '</strong><small>' . h($a['username']) . ' · ' . h(ADMIN_SCOPES[$scope]) . ($a['account_status'] !== 'active' ? ' · Off' : '') . '</small></span>'; ?>
                    <?php if ($scope !== 'full' && (int) $a['id'] !== (int) $user['id']): ?>
                        <details class="ml-row"<?= (int) ($_POST['id'] ?? 0) === (int) $a['id'] ? ' open' : '' ?>>
                            <summary class="ml-head"><?= $who ?><span class="ml-toggle">Change</span></summary>
                            <form method="post" class="ot-form ml-form" autocomplete="off"><?= csrf_field() ?><input type="hidden" name="action" value="update"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
                                <label><span>Login type</span><select name="admin_scope"><?php foreach ($scopes as $key => $label): ?><option value="<?= h($key) ?>" <?= $scope === $key ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select></label>
                                <label><span>Status</span><select name="account_status"><option value="active" <?= $a['account_status'] === 'active' ? 'selected' : '' ?>>On</option><option value="inactive" <?= $a['account_status'] !== 'active' ? 'selected' : '' ?>>Off</option></select></label>
                                <label class="ml-full"><span>New password <small>(leave empty to keep the current password)</small></span><input type="password" name="password" minlength="8" maxlength="72" autocomplete="new-password"></label>
                                <div class="ot-actions ml-full"><button class="ot-dark" type="submit">Save</button></div>
                            </form>
                        </details>
                    <?php else: ?>
                        <div class="ot-row is-custom"><?= $who ?></div>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
        </section>
    </div>
</div>
<?php page_end(); ?>
