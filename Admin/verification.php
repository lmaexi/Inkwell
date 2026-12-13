<?php
session_start();
require '../database/connection.php';

// ---------- Admin only ----------
$me = $_SESSION['user'] ?? null;
$db = null;
if ($me) {
    $s = $pdo->prepare("SELECT role, status, session_version FROM users WHERE user_id = ?");
    $s->execute([$me['id']]);
    $db = $s->fetch();
}
if (!$me || !$db || $db['role'] !== 'admin' || $db['status'] !== 'active'
    || (isset($me['version']) && (int)$me['version'] !== (int)$db['session_version'])) {
    header('Location: ../pages/login.php');
    exit;
}

$meId = (int)$me['id'];
$_SESSION['csrf'] ??= bin2hex(random_bytes(16));
$csrf  = $_SESSION['csrf'];
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

function e($v) { return htmlspecialchars((string)$v, ENT_QUOTES); }
function fullName($r) { return trim(preg_replace('/\s+/', ' ', $r['first_name'] . ' ' . $r['middle_name'] . ' ' . $r['last_name'])); }
function initials($r) { return strtoupper(substr($r['first_name'], 0, 1) . substr($r['last_name'], 0, 1)); }
function reqId($r) { return 'VR-' . str_pad($r['id'], 3, '0', STR_PAD_LEFT); }
function when($t, $long = false) {
    $ts = strtotime($t);
    if ($long) return date('d M Y, g:i A', $ts);
    return (date('Y-m-d', $ts) === date('Y-m-d') ? 'Today' : date('d M', $ts)) . ', ' . date('g:i A', $ts);
}

$labels = [
    'pending'           => ['Pending',           'pending'],
    'changes_requested' => ['Changes requested', 'changes'],
    'approved'          => ['Approved',          'approved'],
    'rejected'          => ['Rejected',          'rejected'],
];

// ---------- Decision (approve / request changes / reject) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        http_response_code(403);
        exit('Invalid request.');
    }

    $vid    = (int)($_POST['id'] ?? 0);
    $action = $_POST['action'] ?? '';
    $note   = trim($_POST['note'] ?? '');
    $ticks  = count($_POST['confirm'] ?? []);
    $map    = ['approve' => 'approved', 'changes' => 'pending', 'reject' => 'rejected'];

    $s = $pdo->prepare(
        "SELECT cv.*, cv.verification_id AS id, u.user_id, u.first_name, u.middle_name, u.last_name
         FROM customer_verifications cv
         JOIN users u ON u.user_id = cv.customer_id
         WHERE cv.verification_id = ?"
    );
    $s->execute([$vid]);
    $c = $s->fetch();

    if (!$c || !isset($map[$action])) {
        $_SESSION['flash'] = ['error', 'That request could not be found.'];
    } elseif ($action === 'approve' && $ticks < 3) {
        $_SESSION['flash'] = ['error', 'Tick all three checks before approving.'];
    } elseif ($action !== 'approve' && $note === '') {
        $_SESSION['flash'] = ['error', 'Add a note so the reader knows what to fix or why it was rejected.'];
    } elseif (mb_strlen($note) > 500) {
        $_SESSION['flash'] = ['error', 'The note is too long (500 characters max).'];
    } else {
        $new = $map[$action];
        $pdo->prepare(
            "UPDATE customer_verifications
             SET status = ?, review_note = ?, reviewed_by = ?, reviewed_at = NOW()
             WHERE verification_id = ?"
        )->execute([$new, $note !== '' ? $note : null, $meId, $vid]);
        $pdo->prepare("INSERT INTO activity_log (user_id, action, target_type, target_id, details) VALUES (?, ?, 'user', ?, ?)")
            ->execute([
                $meId,
                $action === 'changes' ? 'verification_changes_requested' : 'verification_' . $new,
                $c['user_id'],
                reqId($c) . ' ' . fullName($c),
            ]);
        $decisionLabel = $action === 'changes' ? $labels['changes_requested'][0] : $labels[$new][0];
        $_SESSION['flash'] = ['success', fullName($c) . ': ' . $decisionLabel . '.'];
    }
    header('Location: verification.php?id=' . $vid . '&f=' . urlencode($_POST['f'] ?? 'all'));
    exit;
}

// ---------- Numbers ----------
$n = $pdo->query(
    "SELECT COUNT(*) total,
            SUM(cv.status = 'pending' AND cv.reviewed_at IS NULL) pending,
            SUM(cv.status = 'pending' AND cv.reviewed_at IS NOT NULL AND cv.review_note IS NOT NULL) changes,
            SUM(cv.status = 'approved' AND DATE(cv.reviewed_at) = CURDATE()) approved,
            SUM(cv.status = 'rejected' AND DATE(cv.reviewed_at) = CURDATE()) rejected
     FROM customer_verifications cv
     JOIN users u ON u.user_id = cv.customer_id
     WHERE u.role = 'customer'"
)->fetch();
$n = array_map('intval', $n);
$reviewed = $n['total'] - $n['pending'];

// ---------- List ----------
$f = $_GET['f'] ?? 'all';
$q = trim($_GET['q'] ?? '');
$where  = ["u.role = 'customer'"];
$params = [];
if ($f === 'pending')  $where[] = "cv.status = 'pending' AND cv.reviewed_at IS NULL";
if ($f === 'reviewed') $where[] = "(cv.status <> 'pending' OR cv.reviewed_at IS NOT NULL)";
if ($q !== '') {
    $where[] = "(CONCAT(u.first_name,' ',u.last_name) LIKE :a OR u.username LIKE :b OR LPAD(cv.verification_id,3,'0') LIKE :c)";
    $params[':a'] = $params[':b'] = $params[':c'] = "%$q%";
}
$stmt = $pdo->prepare(
    "SELECT cv.verification_id AS id, cv.customer_id, cv.id_type, cv.id_file,
            CASE
                WHEN cv.status = 'pending' AND cv.reviewed_at IS NOT NULL AND cv.review_note IS NOT NULL
                    THEN 'changes_requested'
                ELSE cv.status
            END AS verification,
            cv.review_note, cv.submitted_at, cv.reviewed_at, u.user_id, u.address,
            u.username, u.first_name, u.middle_name, u.last_name, u.phone
     FROM customer_verifications cv
     JOIN users u ON u.user_id = cv.customer_id
     WHERE " . implode(' AND ', $where) . " ORDER BY cv.submitted_at DESC, cv.verification_id DESC"
);
$stmt->execute($params);
$list = $stmt->fetchAll();

$selId = (int)($_GET['id'] ?? 0);
$sel = null;
foreach ($list as $r) { if ((int)$r['id'] === $selId) { $sel = $r; break; } }
$sel = $sel ?? ($list[0] ?? null);

function href($extra = []) {
    $qs = array_filter(array_merge($_GET, $extra), fn($v) => $v !== '' && $v !== null);
    return 'verification.php' . ($qs ? '?' . http_build_query($qs) : '');
}

// attachment info for the selected request
$file = $ext = $size = null; $isImage = false;
if ($sel && $sel['id_file']) {
    $file = basename($sel['id_file']);
    $ext  = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $path = __DIR__ . '/../uploads/ids/' . $file;
    $size = is_file($path) ? round(filesize($path) / 1024) . ' KB' : null;
    $isImage = in_array($ext, ['jpg', 'jpeg', 'png'], true);
}

$isAdmin     = true;
$currentPage = 'verification';
$pageTitle   = 'Verification';
$extraCss    = '../Styles/Admin/verification.css';
include '../includes/header.php';
?>

<div class="layout">
    <?php include '../includes/sidebar.php'; ?>

    <div class="main">
        <?php include '../includes/topbar.php'; ?>

        <main class="content vf">
            <div class="card-head">
                <div>
                    <h1>Verification</h1>
                    <p class="sub">Review reader identities and help the next chapter begin safely.</p>
                </div>
            </div>

            <?php if ($flash) : ?>
                <p class="vf-alert <?= e($flash[0]) ?>"><?= e($flash[1]) ?></p>
            <?php endif; ?>

            <!-- Numbers -->
            <div class="vf-stats">
                <div class="panel"><span>Pending review</span><i class="bx bx-id-card"></i><strong><?= $n['pending'] ?></strong><small>ready to review</small></div>
                <div class="panel"><span>Changes requested</span><i class="bx bx-message-square-detail"></i><strong><?= $n['changes'] ?></strong><small>awaiting reader</small></div>
                <div class="panel"><span>Approved today</span><i class="bx bx-check-circle"></i><strong><?= $n['approved'] ?></strong><small>rental-ready</small></div>
                <div class="panel"><span>Rejected today</span><i class="bx bx-x-circle"></i><strong><?= $n['rejected'] ?></strong><small>review complete</small></div>
            </div>

            <div class="vf-grid">
                <!-- Submissions -->
                <section class="panel vf-list">
                    <div class="vf-list-head">
                        <h2 class="panel-title">Reader submissions</h2>
                        <p class="panel-sub"><?= $n['total'] ?> request<?= $n['total'] === 1 ? '' : 's' ?> · Most recent first</p>

                        <form method="get" action="verification.php" class="vf-search">
                            <input type="hidden" name="f" value="<?= e($f) ?>">
                            <i class="bx bx-search"></i>
                            <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search reader or request ID">
                        </form>

                        <div class="vf-tabs">
                            <a class="<?= $f === 'all' ? 'on' : '' ?>" href="<?= e(href(['f' => 'all'])) ?>">All <?= $n['total'] ?></a>
                            <a class="<?= $f === 'pending' ? 'on' : '' ?>" href="<?= e(href(['f' => 'pending'])) ?>">Pending <?= $n['pending'] ?></a>
                            <a class="<?= $f === 'reviewed' ? 'on' : '' ?>" href="<?= e(href(['f' => 'reviewed'])) ?>">Reviewed <?= $reviewed ?></a>
                        </div>
                    </div>

                    <div class="vf-rows">
                        <?php if (!$list) : ?>
                            <p class="vf-empty">No submissions match.</p>
                        <?php endif; ?>
                        <?php foreach ($list as $r) : [$lab, $cls] = $labels[$r['verification']]; ?>
                            <a class="vf-row<?= $sel && $sel['id'] == $r['id'] ? ' on' : '' ?>" href="<?= e(href(['id' => $r['id']])) ?>">
                                <div>
                                    <strong><?= e(fullName($r)) ?></strong>
                                    <small><?= reqId($r) ?> · <?= e(when($r['submitted_at'])) ?></small>
                                </div>
                                <span class="vf-pill <?= $cls ?>"><?= $lab ?></span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                    <p class="vf-foot">Showing <?= count($list) ?> of <?= $n['total'] ?> requests</p>
                </section>

                <!-- Review -->
                <section class="panel pad vf-review">
                <?php if (!$sel) : ?>
                    <p class="vf-empty">Select a submission to review it.</p>
                <?php else : [$lab, $cls] = $labels[$sel['verification']]; ?>
                    <div class="vf-top">
                        <div>
                            <h2 class="panel-title">Review request</h2>
                            <p class="panel-sub"><?= reqId($sel) ?> · Submitted <?= e(when($sel['submitted_at'], true)) ?></p>
                        </div>
                        <span class="vf-pill <?= $cls ?>"><?= $lab ?></span>
                    </div>

                    <div class="vf-person">
                        <span class="vf-avatar"><?= e(initials($sel)) ?></span>
                        <div>
                            <strong><?= e(fullName($sel)) ?></strong>
                            <small>@<?= e($sel['username']) ?> · Reader account</small>
                        </div>
                    </div>

                    <dl class="vf-facts">
                        <div><dt>Mobile number</dt><dd><?= e($sel['phone'] ?: '—') ?></dd></div>
                        <div><dt>Document type</dt><dd><?= e($sel['id_type'] ?: '—') ?></dd></div>
                        <div class="wide"><dt>Address</dt><dd><?= e($sel['address'] ?: '—') ?></dd></div>
                    </dl>

                    <h3 class="vf-h">Identity documents <span><?= $file ? '1 attachment' : 'No attachments' ?></span></h3>
                    <?php if ($file) : $url = 'view_id.php?id=' . (int)$sel['id']; ?>
                        <div class="vf-doc">
                            <div class="vf-doc-view">
                                <?php if ($isImage) : ?>
                                    <img src="<?= e($url) ?>" alt="Submitted ID of <?= e(fullName($sel)) ?>">
                                <?php else : ?>
                                    <i class="bx bx-file"></i>
                                <?php endif; ?>
                                <span><i class="bx bx-lock-alt"></i> Protected document</span>
                            </div>
                            <div class="vf-doc-foot">
                                <div>
                                    <strong>Valid ID</strong>
                                    <small><?= strtoupper(e($ext)) ?><?= $size ? ' · ' . e($size) : '' ?> · Uploaded <?= e(when($sel['submitted_at'])) ?></small>
                                </div>
                                <a href="<?= e($url) ?>" target="_blank" rel="noopener">Open <i class="bx bx-link-external"></i></a>
                            </div>
                        </div>
                    <?php else : ?>
                        <p class="vf-empty vf-box">This reader has not uploaded an ID yet.</p>
                    <?php endif; ?>

                    <form method="post" action="verification.php" id="vfForm">
                        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                        <input type="hidden" name="id" value="<?= (int)$sel['id'] ?>">
                        <input type="hidden" name="f" value="<?= e($f) ?>">

                        <fieldset class="vf-checks">
                            <legend>Confirm before approving</legend>
                            <label><input type="checkbox" name="confirm[]" value="1"> Name and details match the submitted ID</label>
                            <label><input type="checkbox" name="confirm[]" value="2"> ID is readable, valid and not expired</label>
                            <label><input type="checkbox" name="confirm[]" value="3"> Photo on the ID looks genuine</label>
                        </fieldset>

                        <label class="vf-note" for="note">Review note</label>
                        <textarea id="note" name="note" rows="3" maxlength="500"
                                  placeholder="Add a reason for changes or rejection. This will be shared with the reader."><?= e($sel['review_note']) ?></textarea>

                        <div class="vf-actions">
                            <button type="submit" name="action" value="approve" class="vf-btn main" id="btnApprove" disabled><i class="bx bx-check"></i> Approve reader</button>
                            <button type="submit" name="action" value="changes" class="vf-btn" data-needs-note>Request changes</button>
                            <button type="submit" name="action" value="reject" class="vf-btn danger" data-needs-note>Reject</button>
                        </div>
                    </form>

                    <p class="vf-hint"><i class="bx bx-shield-quarter"></i> Approval enables rental access. Every decision is recorded in the activity log.</p>
                <?php endif; ?>
                </section>
            </div>

            <p class="note">Identity documents are visible only to the admin.</p>
        </main>
    </div>
</div>

<script>
const form = document.getElementById('vfForm');
if (form) {
    const boxes = form.querySelectorAll('input[name="confirm[]"]');
    const approve = document.getElementById('btnApprove');
    const note = document.getElementById('note');

    const sync = () => approve.disabled = ![...boxes].every(b => b.checked);
    boxes.forEach(b => b.addEventListener('change', sync));

    form.querySelectorAll('[data-needs-note]').forEach(btn => btn.addEventListener('click', e => {
        if (!note.value.trim()) {
            e.preventDefault();
            note.classList.add('bad');
            note.focus();
        }
    }));
    note.addEventListener('input', () => note.classList.remove('bad'));
}
</script>

<?php include '../includes/footer.php'; ?>