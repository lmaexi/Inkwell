<?php
// Use on any page:  require_once '../includes/settings.php';
//                   $fee = setting($pdo, 'late_fee', '5.00');
function setting(PDO $pdo, string $key, $default = null) {
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        try {
            foreach ($pdo->query("SELECT setting_key, setting_value FROM settings") as $r) {
                $cache[$r['setting_key']] = $r['setting_value'];
            }
        } catch (PDOException $e) { /* table not created yet: use defaults */ }
    }
    return $cache[$key] ?? $default;
}