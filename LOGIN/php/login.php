<?php
require_once __DIR__ . '/../../config/auth_middleware.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/audit_log.php';
require_once __DIR__ . '/includes/login_attempt_helpers.php';

auth_start_session();
auth_apply_no_cache_headers();

$config = Config::getInstance();
$max_attempts = (int)$config->get('LOGIN_MAX_ATTEMPTS', 5);
// Maximum failed attempts allowed from one IP address
$max_ip_attempts = 15;
$lockout_minutes = (int)$config->get('LOGIN_LOCKOUT_MINUTES', 15);
$lockout_time = $lockout_minutes * 60;
$lockout_message = 'Too many failed login attempts. Please try again later.';
$ip_address = $_SERVER['REMOTE_ADDR'] ?? '';
$ip_only_attempt_key = '__ip_only__';

function login_debug_log(string $event, array $context = []): void
{
    $logDir = __DIR__ . '/../../storage/logs';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0775, true);
    }

    $safeContext = array_merge([
        'event' => $event,
        'time' => date('Y-m-d H:i:s'),
        'method' => $_SERVER['REQUEST_METHOD'] ?? '',
        'uri' => $_SERVER['REQUEST_URI'] ?? '',
        'session' => substr(session_id(), 0, 10),
        'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
        'user_agent' => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 180),
    ], $context);

    @file_put_contents(
        $logDir . '/login_debug.log',
        json_encode($safeContext, JSON_UNESCAPED_SLASHES) . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}

function login_engineer_inspection_return_path(?string $role): ?string
{
    $returnTo = (string)($_POST['return_to'] ?? $_GET['return_to'] ?? '');
    $requestedInspectionId = $_POST['inspection_id'] ?? $_GET['inspection_id'] ?? null;
    if ($role !== 'engineer' || $returnTo !== 'engineer_inspection') {
        return null;
    }

    $inspectionId = filter_var($requestedInspectionId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($inspectionId === false) {
        return null;
    }

    return '/codesamplecaps/ENGINEER/dashboards/site_inspections.php?inspection_id=' . (int)$inspectionId;
}

function login_redirect_if_authenticated(mysqli $conn): void
{
    $allowedRoles = ['super_admin', 'admin', 'inventory_clerk', 'engineer', 'foreman', 'client'];
    $hasSessionData = isset($_SESSION['user_id'])
        || isset($_SESSION['role'])
        || isset($_SESSION['auth_user_agent']);

    if (!auth_session_is_valid_for_roles($allowedRoles)) {
        if ($hasSessionData) {
            auth_destroy_session();
        }
        return;
    }

    auth_enforce_activity_timeout();

    if (!auth_session_account_is_valid($conn)) {
        auth_invalidate_account_session();
        return;
    }

    $sessionRole = (string)$_SESSION['role'];

    $returnPath = login_engineer_inspection_return_path($sessionRole);
    if ($returnPath !== null) {
        header('Location: ' . $returnPath);
        exit();
    }

    auth_redirect_authenticated_user();
}

login_redirect_if_authenticated($conn);

$error = '';
$failed_attempts_display = '';
$attempts_left = null;
$attempts = 0;
$error_class = '';
$lock_type = '';
$login_flash = login_consume_flash();

/*
|--------------------------------------------------------------------------
| Restore remaining lockout seconds from flash session
|--------------------------------------------------------------------------
| After redirecting back to the login page, recover the remaining
| lockout time so JavaScript can continue the countdown.
|--------------------------------------------------------------------------
*/
$remaining_seconds = $login_flash['remaining_seconds'] ?? 0;
$flash_email = filter_var((string)($login_flash['email'] ?? ''), FILTER_VALIDATE_EMAIL)
    ? (string)$login_flash['email']
    : '';
$rendering_inactive_warning = $_SERVER['REQUEST_METHOD'] !== 'POST'
    && auth_login_flash_is_inactive($login_flash);

if ($rendering_inactive_warning) {
    $error = $login_flash['error'];
    $failed_attempts_display = '';
    $attempts_left = null;
    $error_class = $login_flash['class'];
    $lock_type = '';
    unset($_SESSION['login_flash']);
    auth_consume_session_end_reason('inactive');
} elseif (isset($_GET['timeout'])) {
    $error = 'Your session expired after 15 minutes of inactivity. Please log in again.';
} elseif (isset($_GET['logout'])) {
    $error = 'Logged out successfully.';
    login_debug_log('logout_page_rendered');
} else {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $login_flash['error'] !== '') {
        $error = $login_flash['error'];
        $failed_attempts_display = $login_flash['attempts_display'];
        $attempts_left = $login_flash['attempts_left'];
        $error_class = $login_flash['class'];
        $lock_type = $login_flash['lock_type'];

        // Kapag lock message ito, database time ang kunin para hindi bumalik sa 15:00 sa refresh.
        if ($error_class === 'error-locked' && $lock_type === 'ip') {
            $error = $lockout_message;
            $ip_attempt_summary = login_get_ip_attempt_summary($conn, $ip_address);
            $remaining_seconds = login_remaining_seconds($ip_attempt_summary['last_attempt'] ?? null, $lockout_time);

            if ($remaining_seconds <= 0) {
                login_clear_ip_attempts($conn, $ip_address);
                unset($_SESSION['login_flash']);
                $error = '';
                $error_class = '';
                $lock_type = '';
            }
        } elseif ($error_class === 'error-locked' && $lock_type === 'email') {
            $error = $lockout_message;
            $lockedEmail = strtolower(trim((string)($login_flash['email'] ?? '')));
            $attempt = filter_var($lockedEmail, FILTER_VALIDATE_EMAIL)
                ? login_get_attempt($conn, $lockedEmail, $ip_address)
                : null;
            $remaining_seconds = $attempt
                ? login_remaining_seconds($attempt['last_attempt'] ?? null, $lockout_time)
                : 0;

            if ($remaining_seconds <= 0) {
                if ($attempt) {
                    login_clear_attempts($conn, $lockedEmail, $ip_address);
                }
                unset($_SESSION['login_flash']);
                $error = '';
                $error_class = '';
                $lock_type = '';
            }
        }

        // Non-lock errors should show once only. Fresh open/new tab stays blank.
        if ($error_class !== 'error-locked') {
            unset($_SESSION['login_flash']);
        }
    }
}

// Kahit refresh/hard refresh/new tab, database time ang susundin para tuloy-tuloy ang countdown.
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && !$rendering_inactive_warning) {
    $ip_attempt_summary = login_get_ip_attempt_summary($conn, $ip_address);

    if ((int)$ip_attempt_summary['attempts'] >= $max_ip_attempts) {
        $remaining_seconds = login_remaining_seconds($ip_attempt_summary['last_attempt'] ?? null, $lockout_time);

        if ($remaining_seconds > 0) {
            $error = $lockout_message;
            $failed_attempts_display = '';
            $error_class = 'error-locked';
            $lock_type = 'ip';
        } else {
            login_clear_ip_attempts($conn, $ip_address);
            $remaining_seconds = 0;
        }
    }
}

function login_set_flash(
    string $error,
    string $attemptsDisplay = '',
    string $class = '',
    int $remainingSeconds = 0,
    string $lockType = '',
    ?int $attemptsLeft = null,
    string $email = ''
): void
{
   $_SESSION['login_flash'] = [
    'error' => $error,
    'attempts_display' => $attemptsDisplay,
    'class' => $class,
    'remaining_seconds' => $remainingSeconds,
    'lock_type' => $lockType,
    'attempts_left' => $attemptsLeft,
    'email' => $email,
];
}

function login_consume_flash(): array
{
    $flash = $_SESSION['login_flash'] ?? [
        'error' => '',
        'attempts_display' => '',
        'class' => '',
        'remaining_seconds' => 0,
        'lock_type' => '',
        'attempts_left' => null,
        'email' => '',
    ];

    return [
        'error' => (string)($flash['error'] ?? ''),
        'attempts_display' => (string)($flash['attempts_display'] ?? ''),
        'class' => (string)($flash['class'] ?? ''),
        'remaining_seconds' => (int)($flash['remaining_seconds'] ?? 0),
        'lock_type' => (string)($flash['lock_type'] ?? ''),
        'attempts_left' => isset($flash['attempts_left']) ? (int)$flash['attempts_left'] : null,
        'email' => (string)($flash['email'] ?? ''),
    ];
}

function login_remember_email(string $email): void
{
    if ($email === '') {
        return;
    }

    setcookie('edge_last_login_email', $email, [
        'expires' => time() + (30 * 24 * 60 * 60),
        'path' => '/codesamplecaps',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function login_get_remembered_email(): string
{
    $email = strtolower(trim((string)($_COOKIE['edge_last_login_email'] ?? '')));
    return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
}

function login_clear_remembered_email(): void
{
    setcookie('edge_last_login_email', '', [
        'expires' => time() - 3600,
        'path' => '/codesamplecaps',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Huwag hayaang lumang email lock flash ang mag-control sa bagong email submit.
    $error = '';
    $failed_attempts_display = '';
    $attempts_left = null;
    $error_class = '';
    $lock_type = '';
    $remaining_seconds = 0;

    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $password = (string)($_POST['password'] ?? '');
    $_SESSION['last_login_email'] = $email;
    login_debug_log('post_received', [
        'email_hash' => $email !== '' ? hash('sha256', $email) : '',
    ]);

    login_clear_expired_ip_attempts($conn, $ip_address, $lockout_time);

    if ($email === '' || $password === '') {
        $error = 'Please fill in all fields.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } else {
        // Kapag sobra na ang failed login sa same device, i-lock din ito.
        $ip_attempt_summary = login_get_ip_attempt_summary($conn, $ip_address);
        $ip_attempts = (int)$ip_attempt_summary['attempts'];

        if ($ip_attempts >= $max_ip_attempts) {
            $remaining_seconds = login_remaining_seconds($ip_attempt_summary['last_attempt'] ?? null, $lockout_time);

            if ($remaining_seconds > 0) {
                $error = $lockout_message;
                $failed_attempts_display = '';
                $error_class = 'error-locked';
                $lock_type = 'ip';
            } else {
                login_clear_ip_attempts($conn, $ip_address);
            }
        }

        if ($error_class !== 'error-locked') {
            $stmt = $conn->prepare(
                "SELECT id, full_name, email, password, role, status
                 FROM users
                 WHERE LOWER(email) = ?
                 LIMIT 1"
            );
            $stmt->bind_param('s', $email);
            $stmt->execute();
            $user = $stmt->get_result()->fetch_assoc();

            if (!$user) {
                login_save_ip_only_attempt($conn, $ip_address, $ip_only_attempt_key);

                $ip_attempt_summary = login_get_ip_attempt_summary($conn, $ip_address);
                if ((int)$ip_attempt_summary['attempts'] >= $max_ip_attempts) {
                    $remaining_seconds = login_remaining_seconds($ip_attempt_summary['last_attempt'] ?? null, $lockout_time);

                    if ($remaining_seconds > 0) {
                        $error = $lockout_message;
                        $failed_attempts_display = '';
                        $error_class = 'error-locked';
                        $lock_type = 'ip';
                    }
                }

                if ($error_class !== 'error-locked') {
                    $error = 'Invalid email or password.';
                    $failed_attempts_display = '';
                    $error_class = 'error-danger';
                }
            } else {
                $attempt = login_get_attempt($conn, $email, $ip_address);
                $attempts = (int)($attempt['attempts'] ?? 0);
                $last_attempt = $attempt['last_attempt'] ?? null;

                if ($attempts >= $max_attempts) {
                    $remaining_seconds = login_remaining_seconds($last_attempt, $lockout_time);

                    if ($remaining_seconds > 0) {
                        $error = $lockout_message;
                        $failed_attempts_display = '';
                        $error_class = 'error-locked';
                        $lock_type = 'email';
                    } else {
                        login_clear_attempts($conn, $email, $ip_address);
                        $attempts = 0;
                    }
                }

                if ($error_class !== 'error-locked') {
                    $passwordMatches = false;

                    $storedPassword = (string)$user['password'];
                    $passwordMatches = password_verify($password, $storedPassword);

                    $passwordInfo = password_get_info($storedPassword);

                    if (!$passwordMatches && empty($passwordInfo['algo'])) {
                        $passwordMatches = hash_equals($storedPassword, $password);

                        if ($passwordMatches) {
                            $newHash = password_hash($password, PASSWORD_DEFAULT);
                            $updatePassword = $conn->prepare('UPDATE users SET password = ? WHERE id = ?');
                            $updatePassword->bind_param('si', $newHash, $user['id']);
                            $updatePassword->execute();
                        }
                    }

                    if ($passwordMatches) {
                        if (($user['status'] ?? '') !== 'active') {
                            $error = 'Your account is inactive. Please contact the administrator.';
                            $error_class = 'error-warning error-account-inactive';
                        } else {
                            login_clear_attempts($conn, $email, $ip_address);
                            login_clear_ip_attempts($conn, $ip_address);
                            unset($_SESSION['login_flash'], $_SESSION['last_login_email']);
                            login_clear_remembered_email();

                            $dashboardPath = login_engineer_inspection_return_path((string)($user['role'] ?? ''))
                                ?? auth_dashboard_path_for_role($user['role'] ?? null);
                            if ($dashboardPath === null) {
                                $error = 'Your account role is not allowed to access this system.';
                            } else {
                                auth_login_user($user);
                                audit_log_event(
                                    $conn,
                                    (int)$user['id'],
                                    'login',
                                    'user',
                                    (int)$user['id'],
                                    null,
                                    ['role' => (string)($user['role'] ?? '')]
                                );
                                login_debug_log('login_success_redirect', [
                                    'user_id' => (int)($user['id'] ?? 0),
                                    'role' => (string)($user['role'] ?? ''),
                                    'dashboard' => $dashboardPath,
                                    'email_hash' => hash('sha256', $email),
                                ]);
                                header('Location: ' . $dashboardPath);
                                exit();
                            }
                        }
                    } else {
                        $attempts++;
                        login_save_attempt($conn, $email, $ip_address, $attempts);

                        $ip_attempt_summary = login_get_ip_attempt_summary($conn, $ip_address);
                        if ((int)$ip_attempt_summary['attempts'] >= $max_ip_attempts) {
                            $remaining_seconds = login_remaining_seconds($ip_attempt_summary['last_attempt'] ?? null, $lockout_time);

                            if ($remaining_seconds > 0) {
                                $error = $lockout_message;
                                $failed_attempts_display = '';
                                $error_class = 'error-locked';
                                $lock_type = 'ip';
                            }
                        }

                        if ($error_class === 'error-locked' && $lock_type === 'ip') {
                            // Device lock has priority.
                        } elseif ($attempts >= $max_attempts) {
                            $remaining_seconds = $lockout_time;
                            $error = $lockout_message;
                            $failed_attempts_display = '';
                            $error_class = 'error-locked';
                            $lock_type = 'email';
                        } else {
                            $error = 'Invalid email or password.';
                            $failed_attempts_display = '';
                            $attempts_left = null;
                            $error_class = 'error-danger';
                        }
                    }
                }
            }
        }
    }

    if ($error !== '') {
        login_debug_log('login_error_redirect', [
            'email_hash' => $email !== '' ? hash('sha256', $email) : '',
            'error_class' => $error_class,
            'lock_type' => $lock_type,
        ]);
        login_set_flash(
            $error,
            $failed_attempts_display,
            $error_class,
            $remaining_seconds ?? 0,
            $lock_type,
            $attempts_left,
            $email
        );

        header('Location: /codesamplecaps/LOGIN/php/login.php');
        exit();
    }
}

$is_device_locked = $error_class === 'error-locked' && $lock_type === 'ip';
$is_email_locked = $error_class === 'error-locked' && $lock_type === 'email';
$is_inactive_account_notice = strpos($error_class, 'error-account-inactive') !== false;
// Iwan ang valid email kapag mali ang password. Password lang ang hindi ibabalik.
$email_input_value = !$is_device_locked && $flash_email !== ''
    ? $flash_email
    : '';

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edge Automation Portal</title>
    <link rel="icon" type="image/png" href="/codesamplecaps/IMAGES/edge-favicon.png?v=1">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/animate.css/4.1.1/animate.min.css"/>
    <link rel="stylesheet" href="../css/auth-shared.css">
    <link rel="stylesheet" href="../css/login.css?v=<?php echo (int)filemtime(__DIR__ . '/../css/login.css'); ?>">
    <link rel="stylesheet" href="../css/public-confirmation.css">
    <link rel="stylesheet" href="/codesamplecaps/SHARED/toast/css/toast.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;600;700&display=swap" rel="stylesheet">
</head>
<body>
    <?php if ((isset($_GET['logout']) || isset($_GET['timeout'])) && $error !== ''): ?>
        <div class="shared-toast shared-toast--<?php echo isset($_GET['timeout']) ? 'warning' : 'success'; ?>" data-shared-toast role="status" aria-live="polite">
            <span><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></span>
            <button type="button" class="shared-toast__close" data-shared-toast-close aria-label="Close notification">&times;</button>
            <span class="shared-toast__progress" aria-hidden="true"></span>
        </div>
    <?php endif; ?>

    <a href="../php/index.php" class="back-home animate__animated animate__fadeInDown">
        &larr; Back to Home
    </a>

    <canvas id="particles"></canvas>

    <div class="container">
        <div class="left-panel">
            <div class="logo" id="logo3d">
                <img src="../../IMAGES/edge.jpg" alt="Edge Logo">
            </div>
            <h1 class="company-name">
                EDGE AUTOMATION TECHNOLOGY SERVICES, CO.
            </h1>
        </div>

        <div class="right-panel">
            <div class="form active" id="loginForm">
                <form
                    method="POST"
                    autocomplete="on"
                    data-login-email="<?php echo htmlspecialchars($email_input_value, ENT_QUOTES, 'UTF-8'); ?>"
                >
                    <?php if ((string)($_GET['return_to'] ?? '') === 'engineer_inspection' && filter_var($_GET['inspection_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false): ?>
                        <input type="hidden" name="return_to" value="engineer_inspection">
                        <input type="hidden" name="inspection_id" value="<?php echo (int)$_GET['inspection_id']; ?>">
                    <?php endif; ?>
                    <div class="mobile-login-brand">
                        <img src="../../IMAGES/edge.jpg" alt="Edge Automation logo">
                        <strong>EDGE Automation</strong>
                        <span>Secure Portal</span>
                    </div>
                    <h2>Login</h2>

                    <?php if ($error && !isset($_GET['logout']) && !isset($_GET['timeout'])): ?>
                        <div class="error-box <?php echo htmlspecialchars($error_class, ENT_QUOTES, 'UTF-8'); ?>">
                            <?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?>
                           <?php if ($error_class === 'error-locked'): ?>

    <div id="lockoutCountdown" class="lockout-countdown">
        <?php echo sprintf('%02d:%02d', intdiv((int)$remaining_seconds, 60), ((int)$remaining_seconds % 60)); ?>
    </div>

<?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <div id="emailLockStatus" class="client-lock-status is-hidden" aria-live="polite"></div>

                    <label class="floating-field login-floating-field">
                        <input
                            type="email"
                            name="email"
                            placeholder=" "
                            value="<?php echo htmlspecialchars($email_input_value, ENT_QUOTES, 'UTF-8'); ?>"
                            autocomplete="username"
                            required
                            <?= $is_device_locked ? 'disabled' : ''; ?>
                        >
                        <span>Email</span>
                    </label>
                    <label class="password-wrapper floating-field login-floating-field">
                      <input
    id="password"
    type="password"
    name="password"
    placeholder=" "
    autocomplete="current-password"
    required
    <?= ($is_device_locked || $is_email_locked) ? 'disabled' : ''; ?>
>
<span>Password</span>
                       <button
    type="button"
    class="togglePassword"
    data-target="password"
    <?= ($is_device_locked || $is_email_locked) ? 'disabled' : ''; ?>
>
    Show
</button>
                    </label>

                   <button
    type="submit"
    name="login"
    data-loading-text="Logging in..."
    <?= ($is_device_locked || $is_email_locked) ? 'disabled' : ''; ?>
>
    Login
</button>

                    <div class="links">
                        <a href="/codesamplecaps/LOGIN/php/forgot.php">Forgot Password?</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
<script>
window.lockoutConfig = {
    seconds: <?php echo (int)$remaining_seconds; ?>,
    unlockAt: <?php echo (int)(time() + (int)$remaining_seconds); ?>,
    lockType: <?php echo json_encode($lock_type); ?>,
    statusUrl: '/codesamplecaps/LOGIN/php/login_lock_status.php',
    isLogoutPage: <?php echo isset($_GET['logout']) && !$is_inactive_account_notice ? 'true' : 'false'; ?>,
    isTimeoutPage: <?php echo isset($_GET['timeout']) && !$is_inactive_account_notice ? 'true' : 'false'; ?>,
    sessionEndReason: <?php echo $is_inactive_account_notice ? "'inactive'" : 'null'; ?>
};
</script>
    <script src="../js/public-confirmation.js"></script>
    <script src="/codesamplecaps/SHARED/toast/js/toast.js"></script>
    <script src="../js/login.js?v=<?php echo (int)filemtime(__DIR__ . '/../js/login.js'); ?>"></script>
    <script src="../common/js/particles.js"></script>
</body>
</html>
