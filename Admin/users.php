<?php
session_start();
require '../database/connection.php';

$me = $_SESSION['user'] ?? null;
$db = null;
if ($me) {
    $s = $pdo->prepare("SELECT role, status, session_version FROM users WHERE user_id = ?");
    $s->execute([$me['id']]);
    $db = $s->fetch();
}
if (!$me || !$db || $db['role'] !== 'admin' || $db['status'] !== 'active'
    || (isset($me['version']) && (int)$me['version'] !== (int)$db['session_version'])) {
    echo '<pre>';
    echo "SESSION:\n"; print_r($me);
    echo "DATABASE:\n"; print_r($db);
    exit;
}

$meId = (int)$me['id'];
$_SESSION['csrf'] ??= bin2hex(random_bytes(16));
$csrf = $_SESSION['csrf'];

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

function e($v) { return htmlspecialchars((string)$v, ENT_QUOTES); }
function logAction($pdo, $actor, $action, $target, $details = null) {
    $pdo->prepare("INSERT INTO activity_log (user_id, action, target_type, target_id, details) VALUES (?, ?, 'user', ?, ?)")
        ->execute([$actor, $action, $target, $details]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        http_response_code(403);
        exit('Invalid request.');
    }

    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ??0);

    $s = $pdo->prepare("SELECT * FROM users WHERE user_id = ?");
    $s->execute([$id]);
    $t = $s->fetch();

    if (!$t || $t['role'] === 'admin' || $id === $meId) {
        $_SESSION['flash'] = ['type' => 'error', 'text' => 'That account cannot be changed.'];
    }else{
        $name = trim($t['first_name'] . ' ' . $t['last_name']);

        if ($action === 'save_role' && in_array($_POST['role'] ?? '', ['staff', 'customer'], true)) {
            $new = $_POST['role'];
            $pdo->prepare("UPDATE users SET role = ?, session_version = session_version + 1 WHERE user_id = ?")->execute([$new, $id]);
            logAction($pdo, $meId, 'role_changed', $id, "$name: {$t['role']} -> $new");
            $_SESSION['flash'] = ['type' => 'success', 'text' => "$name is now" . ($new === 'staff' ? 'Staff' : 'Reader') . '.'];

        }elseif ($action === 'suspend' || $action === 'restore') {
            $st = $action === 'suspend' ? 'suspended' : 'active';
            $pdo->prepare("UPDATE users SET status = ?, session_version = session_version + 1 WHERE user_id = ?")->execute([$st, $id]);
            logAction($pdo, $meId, $action, $id, $name);
            $_SESSION['flash'] = ['type' => 'success', 'text' => $action === 'suspend' ? 'Access suspended.' : 'Access restored.'];

        }elseif ($action === 'reset_password') {
            $tmp = substr(bin2hex(random_bytes(8)), 0, 10);
            $pdo->prepare("UPDATE users SET password_hash = ?, must_change_password = 1, session_version = session_version + 1 WHERE user_id = ?")
                ->execute([password_hash($tmp, PASSWORD_DEFAULT), $id]);
            logAction($pdo, $meId, 'password_reset', $id, $name);
            $_SESSION['flash'] = ['type' => 'success', 'text' => "Temporary password for $name (shown once): $tmp"];

        } elseif ($action === 'revoke_sessions') {
            $pdo->prepare("UPDATE users SET session_version = session_version + 1 WHERE user_id = ?")->execute([$id]);
            logAction($pdo, $meId, 'sessions_revoked', $id, $name);
            $_SESSION['flash'] = ['type' => 'success', 'text' => "$name was signed out of all devices."];
        }
    }
    header('Location: users.php?manage=' . $id);
    exit;
}

// ---------- Kunin ang lahat ng account sa database ----------
$rows = $pdo->query(
    "SELECT u.*, u.user_id AS id,
            CASE
                WHEN cv.status = 'pending' AND cv.reviewed_at IS NOT NULL AND cv.review_note IS NOT NULL
                    THEN 'changes_requested'
                ELSE cv.status
            END AS verification
     FROM users u
     LEFT JOIN customer_verifications cv ON cv.verification_id = (
        SELECT MAX(cv2.verification_id) FROM customer_verifications cv2 WHERE cv2.customer_id = u.user_id
     )
     ORDER BY u.first_name, u.last_name"
)->fetchAll();

$groups   = ['admin' => [], 'staff' => [], 'customer' => []];
$accounts = [];   // para sa pop-up

foreach ($rows as $r) {
    $r['full']   = trim($r['first_name'] . ' ' . $r['last_name']);
    $r['ini']    = strtoupper(substr($r['first_name'], 0, 1) . substr($r['last_name'], 0, 1));
    $r['lastTx'] = $r['last_login'] ? date('M j, g:i A', strtotime($r['last_login'])) : 'Never signed in';
    $groups[$r['role']][] = $r;

    $accounts[$r['id']] = [
        'name'    => $r['full'],
        'user'    => $r['username'],
        'ini'     => $r['ini'],
        'role'    => $r['role'] === 'customer' ? 'reader' : $r['role'],
        'status'  => $r['status'],
        'last'    => $r['lastTx'],
        'joined'  => date('d M Y', strtotime($r['created_at'])),
        'contact' => $r['phone'] ?: '—',
        'verify'  => $r['verification'],
        'locked'  => $r['role'] === 'admin',
    ];
}

$openId = (int)($_GET['manage'] ?? 0);

$isAdmin     = true;
$currentPage = 'users';
$pageTitle   = 'Users & access';
$extraCss    = '../Styles/Admin/users.css';
include '../includes/header.php';
?>

<div class="layout">
    <?php include '../includes/sidebar.php'; ?>

    <div class="main">
        <?php include '../includes/topbar.php'; ?>

        <main class="content">
            <div class="card-head">
                <div>
                    <h1>Users &amp; access</h1>
                    <p class="sub">Manage sign-in accounts, team permissions and reader access.</p>
                </div>
                <button type="button" class="ua-solid" id="openPicker">Manage access</button>
            </div>

            <?php if ($flash) : ?>
                <p class="ua-alert <?= e($flash['type']) ?>"><?= e($flash['text']) ?></p>
            <?php endif; ?>

            <!-- Role summary -->
            <div class="ua-roles">
                <div class="panel pad">
                    <div class="ua-role-top">
                        <strong class="ua-count"><?= count($groups['admin']) ?></strong>
                        <span class="ua-role-name">Admin</span>  
                        <i class="bx bx-shield-quarter ua-role-icon"></i>
                    </div>
                    <p class="panel-sub">Full shop access and security settings.</p>
                </div>

                <div class="panel pad">
                    <div class="ua-role-top">
                        <strong class="ua-count"><?= count($groups['staff']) ?></strong>
                        <span class="ua-role-name">Staff</span>
                        <i class="bx bx-id-card ua-role-icon"></i>
                    </div>
                    <p class="panel-sub">Books, sales, rentals and returns.</p>
                </div>

                <div class="panel pad">
                    <div class="ua-role-top">
                        <strong class="ua-count"><?= count($groups['customer']) ?></strong>
                        <span class="ua-role-name">Reader</span>
                        <i class="bx bx-book-open ua-role-icon"></i>
                    </div>
                    <p class="panel-sub">Personal reservations and rentals.</p>
                </div>
            </div>

            <!-- Search and filters -->
            <form class="ua-filters" onsubmit="return false">
                <label class="ua-search">
                    <i class="bx bx-search"></i>
                    <input type="search" id="search" placeholder="Search name or username">
                </label>
                <select id="fRole">
                    <option value="">All Roles</option>
                    <option value="admin">Admin</option>
                    <option value="staff">Staff</option>
                    <option value="reader">Reader</option>
                </select>
                <select id="fStatus">
                    <option value="">All statuses</option>
                    <option value="active">Active</option>
                    <option value="suspended">Suspended</option>
                </select>
            </form>

             <!-- Admin -->

            <?php
            $sections = [
                'admin'    => ['Admin',   'admin',  false],
                'staff'    => ['Staff',   'staff',  false],
                'customer' => ['Readers', 'reader', true],
            ];
            foreach ($sections as $key => [$title, $dataRole, $showVerify]) :
                $list = $groups[$key];
            ?>

            <section class="panel ua-card" data-role="<?= $dataRole ?>">
                <div class="ua-card-head">
                    <h2 class="panel-title"><?= $title ?> <span class="ua-badge"><?= count($list) ?></span></h2>
                    <span class="ua-total"><?= count($list) ?> account<?= count($list) === 1 ? '' : 's' ?></span>
                </div>

                <div class="table-wrap">
                    <table class="ua-table">
                        <thead>
                            <tr>
                                <th>Account</th><th>Status</th>
                                <?php if ($showVerify) : ?><th>Verification</th><?php endif; ?>
                                <th>Last sign in</th><th>Access</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (!$list) : ?>
                            <tr><td colspan="5" class="ua-empty">No accounts yet.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($list as $u) : ?>
                            <tr data-row="<?= (int)$u['id'] ?>" data-status="<?= e($u['status']) ?>"
                                class="<?= $openId === (int)$u['id'] ? 'selected' : '' ?>">
                                <td>
                                    <div class="ua-person">
                                        <span class="ua-avatar"><?= e($u['ini']) ?></span>
                                        <div>
                                            <strong><?= e($u['full']) ?><?= (int)$u['id'] === $meId ? ' (you)' : '' ?></strong>
                                            <small>@<?= e($u['username']) ?></small>
                                        </div>
                                    </div>
                                </td>
                                <td><span class="ua-pill <?= e($u['status']) ?>"><?= ucfirst($u['status']) ?></span></td>
                                <?php if ($showVerify) : ?>
                                    <?php $v = $u['verification'] ?? 'pending'; ?>
                                    <td><span class="ua-pill <?= e($v) ?>"><?= ucfirst(str_replace('_', ' ', $v)) ?></span></td>
                                <?php endif; ?>
                                <td><?= e($u['lastTx']) ?></td>
                                <td><button type="button" class="link ua-manage" data-id="<?= (int)$u['id'] ?>">Manage</button></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
            <?php endforeach; ?>

            <p class="note ua-info"><i class="bx bx-info-circle"></i> Account changes are recorded in the activity log. Customer records and borrowing history stay unchanged.</p>
        </main>
    </div>
</div>

<!-- ================= Manage access pop-up ================= -->
<div class="ua-modal" id="uaModal" aria-hidden="true">
    <div class="ua-modal-box" role="dialog" aria-modal="true" aria-labelledby="mName">
        <form method="post" action="users.php">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="id" id="mId" value="">

            <div class="ua-modal-head">
                <span class="ua-avatar ua-avatar-lg" id="mAvatar">--</span>
                <div class="ua-modal-title">
                    <h2 id="mName">Name</h2>
                    <small id="mUser">@username</small>
                </div>
                <span class="ua-pill active" id="mStatus">Active</span>
                <button type="button" class="ua-close" data-close aria-label="Close"><i class="bx bx-x"></i></button>
            </div>

            <!-- galing sa "Manage access" button lang -->
            <div class="ua-field" id="mPickerWrap" hidden>
                <label for="mPicker">Choose account</label>
                <select id="mPicker">
                    <?php foreach (['staff' => 'Staff', 'customer' => 'Readers', 'admin' => 'Admin'] as $k => $label) : ?>
                        <?php if ($groups[$k]) : ?>
                        <optgroup label="<?= $label ?>">
                            <?php foreach ($groups[$k] as $u) : ?>
                                <option value="<?= (int)$u['id'] ?>"><?= e($u['full']) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </select>
            </div>

            <dl class="ua-info-grid">
                <div><dt>Role</dt><dd id="iRole">—</dd></div>
                <div><dt>Last sign in</dt><dd id="iLast">—</dd></div>
                <div><dt>Joined</dt><dd id="iJoined">—</dd></div>
                <div><dt>Contact</dt><dd id="iContact">—</dd></div>
                <div id="iVerifyWrap"><dt>ID verification</dt><dd><span class="ua-pill pending" id="iVerify">Pending</span></dd></div>
            </dl>

            <div class="ua-role-row">
                <div class="ua-field">
                    <label for="mRole">Assigned role</label>
                    <select id="mRole" name="role"></select>
                </div>
                <button type="submit" name="action" value="save_role" class="ua-solid" id="mSave">Save role</button>
            </div>

            <div class="ua-perms">
                <p id="mDesc" class="ua-perm-desc"></p>
                <ul id="mPerms"></ul>
            </div>

            <div id="mActions">
                <div class="ua-actions">
                    <button type="submit" name="action" value="reset_password" class="btn btn-outline"
                            onclick="return confirm('Reset this password? A temporary one will be shown once.')">Reset password</button>
                    <button type="submit" name="action" value="revoke_sessions" class="btn btn-outline"
                            onclick="return confirm('Sign this account out of all devices?')">Revoke sessions</button>
                </div>

                <div class="ua-suspend">
                    <button type="submit" name="action" value="suspend" class="btn ua-danger" id="mSuspend">Suspend access</button>
                    <p id="mSuspendNote">Suspending blocks sign-in without deleting records.</p>
                </div>
            </div>

            <p class="ua-locked" id="mLocked" hidden>
                <i class="bx bx-lock-alt"></i> Admin accounts can't be changed here.
            </p>
        </form>
    </div>
</div>

<script>
const ROLES = {
    admin:  { label: 'Admin',  desc: 'Full shop access and security settings.',
              perms: ['Everything staff can do', 'Manage users and access', 'Verify reader IDs', 'View activity log and settings'] },
    staff:  { label: 'Staff',  desc: 'Can manage books, sales, rentals and returns.',
              perms: ['Books, Sell, Rent and Return', 'Customer records', 'Reports'] },
    reader: { label: 'Reader', desc: 'Can reserve and rent books once their ID is verified.',
              perms: ['Browse and reserve books', 'See their own rentals and history', 'Rent after ID verification'] }
};

// galing sa database
const ACCOUNTS = <?= json_encode($accounts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

const $ = id => document.getElementById(id);
const modal = $('uaModal');

function setPill(el, cls, text) { el.className = 'ua-pill ' + cls; el.textContent = text; }
function cap(s) {
    s = s.replace(/_/g, ' ');
    return s.charAt(0).toUpperCase() + s.slice(1);
}

function fillRoleInfo(roleKey) {
    $('mDesc').textContent = ROLES[roleKey].desc;
    $('mPerms').innerHTML = '';
    ROLES[roleKey].perms.forEach(p => {
        const li = document.createElement('li');
        li.textContent = p;
        $('mPerms').appendChild(li);
    });
}

function render(id) {
    const a = ACCOUNTS[id];
    if (!a) return;
    $('mId').value = id;

    $('mAvatar').textContent = a.ini;
    $('mName').textContent = a.name;
    $('mUser').textContent = '@' + a.user;
    setPill($('mStatus'), a.status, cap(a.status));

    $('iRole').textContent = ROLES[a.role].label;
    $('iLast').textContent = a.last;
    $('iJoined').textContent = a.joined;
    $('iContact').textContent = a.contact;

    $('iVerifyWrap').hidden = a.role !== 'reader';
    if (a.role === 'reader') {
        const v = a.verify || 'pending';
        setPill($('iVerify'), v, cap(v));
    }

    const sel = $('mRole');
    sel.innerHTML = a.locked
        ? '<option value="admin">Admin</option>'
        : '<option value="customer">Reader</option><option value="staff">Staff</option>';
    sel.value = a.role === 'reader' ? 'customer' : a.role;
    sel.disabled = a.locked;
    $('mSave').hidden = a.locked;
    fillRoleInfo(a.role);

    $('mActions').hidden = a.locked;
    $('mLocked').hidden = !a.locked;

    const suspended = a.status === 'suspended';
    $('mSuspend').textContent = suspended ? 'Restore access' : 'Suspend access';
    $('mSuspend').value = suspended ? 'restore' : 'suspend';
    $('mSuspend').className = suspended ? 'btn btn-primary' : 'btn ua-danger';
    $('mSuspendNote').textContent = suspended
        ? 'This account cannot sign in right now.'
        : 'Suspending blocks sign-in without deleting records.';

    document.querySelectorAll('.ua-table tr.selected').forEach(r => r.classList.remove('selected'));
    const row = document.querySelector('[data-row="' + id + '"]');
    if (row) row.classList.add('selected');
}

function openModal(id, picker) {
    $('mPickerWrap').hidden = !picker;
    if (picker) $('mPicker').value = id;
    render(id);
    modal.classList.add('open');
    modal.setAttribute('aria-hidden', 'false');
}
function closeModal() {
    modal.classList.remove('open');
    modal.setAttribute('aria-hidden', 'true');
}

document.querySelectorAll('.ua-manage').forEach(b =>
    b.addEventListener('click', () => openModal(b.dataset.id, false)));

$('openPicker').addEventListener('click', () => {
    const first = $('mPicker').options[0];
    if (first) openModal(first.value, true);
});
$('mPicker').addEventListener('change', e => render(e.target.value));
modal.querySelectorAll('[data-close]').forEach(b => b.addEventListener('click', closeModal));
modal.addEventListener('click', e => { if (e.target === modal) closeModal(); });
document.addEventListener('keydown', e => { if (e.key === 'Escape') closeModal(); });

// preview ng description habang nagpapalit ng role
$('mRole').addEventListener('change', e =>
    fillRoleInfo(e.target.value === 'customer' ? 'reader' : e.target.value));

// ---------- Search at filters ----------
const fq = $('search'), fr = $('fRole'), fs = $('fStatus');
function applyFilters() {
    const q = fq.value.trim().toLowerCase();
    document.querySelectorAll('.ua-card').forEach(card => {
        card.hidden = fr.value && card.dataset.role !== fr.value;
        card.querySelectorAll('tbody tr[data-row]').forEach(tr => {
            const textOk = !q || tr.textContent.toLowerCase().includes(q);
            const statusOk = !fs.value || tr.dataset.status === fs.value;
            tr.hidden = !(textOk && statusOk);
        });
    });
}
[fq, fr, fs].forEach(el => el.addEventListener('input', applyFilters));

// buksan ulit ang pop-up pagkatapos ng action
<?php if ($openId && isset($accounts[$openId])) : ?>
openModal(<?= $openId ?>, false);
<?php endif; ?>
</script>

<?php include '../includes/footer.php'; ?>