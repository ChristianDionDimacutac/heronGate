<?php
// admin_login.php - HeronGate Admin Console Authentication
require_once 'config.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/PHPMailer/Exception.php';
require_once __DIR__ . '/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/PHPMailer/SMTP.php';

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => false,
        'httponly' => true,
        'samesite' => 'Strict'
    ]);
    session_start();
}

$pdo = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $rawInput = file_get_contents('php://input');
    $input = json_decode($rawInput, true);
    if (!is_array($input)) {
        $input = [];
    }
    $action = isset($input['action']) ? $input['action'] : '';

    // STEP 1: Verify Admin Credentials & Send 2FA Code
    if ($action === 'admin_auth_step1') {
        $email = isset($input['email']) ? strtolower(trim($input['email'])) : '';
        $password = isset($input['password']) ? $input['password'] : '';

        if (empty($email) || empty($password)) {
            echo json_encode(["success" => false, "message" => "Please enter both your administrator email and password."]);
            exit;
        }

        $stmt = $pdo->prepare("SELECT * FROM users WHERE LOWER(email) = ? AND role = 'Admin' LIMIT 1");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user) {
            echo json_encode([
                "success" => false,
                "message" => "Invalid administrator email or password."
            ]);
            exit;
        }

        if (!empty($user['is_locked'])) {
            echo json_encode([
                "success" => false,
                "message" => "Administrator account is locked. Use 'Forgot Password?' to reset access."
            ]);
            exit;
        }

        if (!password_verify($password, $user['password_hash'])) {
            $attempts = intval($user['failed_attempts']) + 1;
            $locked = ($attempts >= 3) ? 1 : 0;
            $pdo->prepare("UPDATE users SET failed_attempts = ?, is_locked = ? WHERE id = ?")
                ->execute([$attempts, $locked, $user['id']]);

            echo json_encode([
                "success" => false,
                "message" => $locked
                    ? "Account locked after 3 failed sign-in attempts."
                    : "Invalid administrator email or password. Attempt {$attempts} of 3."
            ]);
            exit;
        }

        $admin = $user;
        $adminOtp = str_pad(strval(random_int(100000, 999999)), 6, '0', STR_PAD_LEFT);
        $expiry = date('Y-m-d H:i:s', strtotime('+5 minutes'));

        $pdo->prepare("UPDATE users SET otp_code = ?, otp_expiry = ? WHERE id = ?")
            ->execute([$adminOtp, $expiry, $admin['id']]);

        $_SESSION['admin_mfa_id'] = $admin['id'];

        $mail = new PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host       = SMTP_HOST;
            $mail->SMTPAuth   = true;
            $mail->Username   = SMTP_USER;
            $mail->Password   = SMTP_PASS;
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port       = SMTP_PORT;

            $mail->SMTPOptions = [
                'ssl' => [
                    'verify_peer'       => false,
                    'verify_peer_name'  => false,
                    'allow_self_signed' => true
                ]
            ];

            $mail->setFrom(SMTP_USER, 'HeronGate Admin Access');
            $mail->addAddress($admin['email'], $admin['full_name']);

            $mail->isHTML(true);
            $mail->Subject = 'HeronGate Admin: Two-Factor Verification Code';
            $mail->Body    = "
                <div style='font-family: Arial, sans-serif; background-color: #070614; color: #ffffff; padding: 30px; border-radius: 12px; border: 2px solid #e5a93c; max-width: 520px;'>
                    <div style='color: #e5a93c; font-weight: bold; font-size: 18px; margin-bottom: 8px;'>ADMINISTRATOR VERIFICATION</div>
                    <p>Sign-in verification requested for administrator: <strong>" . htmlspecialchars($admin['full_name']) . "</strong></p>
                    <p>Enter the 6-digit verification code below to access the Admin Console:</p>
                    <div style='background-color: #131230; border: 2px dashed #e5a93c; border-radius: 8px; padding: 18px; text-align: center; margin: 25px 0;'>
                        <span style='font-size: 34px; font-weight: bold; letter-spacing: 9px; color: #e5a93c; font-family: monospace;'>{$adminOtp}</span>
                    </div>
                    <p style='color: #94a3b8; font-size: 13px;'>This code expires in <strong>5 minutes</strong>.</p>
                </div>
            ";

            $mail->send();

            echo json_encode([
                "success"     => true,
                "require_2fa" => true,
                "email"       => $admin['email'],
                "message"     => "Verification code sent to " . htmlspecialchars($admin['email'])
            ]);
            exit;
        } catch (Exception $e) {
            echo json_encode(["success" => false, "message" => "SMTP Error: Unable to send verification code."]);
            exit;
        }
    }

    // STEP 2: Verify 2FA Code & Establish Admin Session
    if ($action === 'admin_auth_step2') {
        $otp = isset($input['otp']) ? trim($input['otp']) : '';
        $adminId = isset($_SESSION['admin_mfa_id']) ? $_SESSION['admin_mfa_id'] : 0;

        if (empty($adminId)) {
            echo json_encode(["success" => false, "message" => "Session expired. Please sign in again."]);
            exit;
        }

        $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ? AND role = 'Admin'");
        $stmt->execute([$adminId]);
        $admin = $stmt->fetch();

        if (!$admin || $admin['otp_code'] !== $otp) {
            echo json_encode(["success" => false, "message" => "Invalid 6-digit verification code."]);
            exit;
        }

        if (strtotime($admin['otp_expiry']) < time()) {
            echo json_encode(["success" => false, "message" => "Verification code has expired. Please sign in again."]);
            exit;
        }

        $pdo->prepare("UPDATE users SET otp_code = NULL, otp_expiry = NULL, failed_attempts = 0 WHERE id = ?")
            ->execute([$admin['id']]);
        
        session_regenerate_id(true);
        unset($_SESSION['admin_mfa_id']);

        $_SESSION['admin'] = [
            'id'    => $admin['id'],
            'name'  => $admin['full_name'],
            'email' => $admin['email'],
            'role'  => 'Admin'
        ];
        $_SESSION['user'] = $_SESSION['admin'];
        $_SESSION['admin_fingerprint'] = md5($_SERVER['HTTP_USER_AGENT'] ?? 'terminal');
        $_SESSION['last_activity'] = time();

        echo json_encode(["success" => true, "redirect" => "admin_dashboard.php"]);
        exit;
    }

    // STEP 3: Admin Forgot Password
    if ($action === 'admin_forgot_password') {
        $email = isset($input['email']) ? strtolower(trim($input['email'])) : '';

        $stmt = $pdo->prepare("SELECT * FROM users WHERE LOWER(email) = ? AND role = 'Admin'");
        $stmt->execute([$email]);
        $admin = $stmt->fetch();

        if (!$admin) {
            echo json_encode(["success" => false, "message" => "No administrator account found with that email address."]);
            exit;
        }

        $token = encryptToken($email . '|' . time());
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $basePath = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
        $resetUrl = "{$scheme}://{$host}{$basePath}/admin_login.php?token=" . urlencode($token);

        $mail = new PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host       = SMTP_HOST;
            $mail->SMTPAuth   = true;
            $mail->Username   = SMTP_USER;
            $mail->Password   = SMTP_PASS;
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port       = SMTP_PORT;

            $mail->SMTPOptions = [
                'ssl' => [
                    'verify_peer'       => false,
                    'verify_peer_name'  => false,
                    'allow_self_signed' => true
                ]
            ];

            $mail->setFrom(SMTP_USER, 'HeronGate Admin Access');
            $mail->addAddress($email, $admin['full_name']);

            $mail->isHTML(true);
            $mail->Subject = 'HeronGate Admin: Password Reset Link';
            $mail->Body    = "
                <div style='font-family: Arial, sans-serif; background-color: #070614; color: #ffffff; padding: 30px; border-radius: 12px; border: 2px solid #e5a93c;'>
                    <h3 style='color: #e5a93c; margin-top: 0;'>Administrator Password Reset</h3>
                    <p>A password reset was requested for administrator: <strong>" . htmlspecialchars($admin['full_name']) . "</strong></p>
                    <p>Click the link below to set a new administrator password (valid for <strong>15 minutes</strong>):</p>
                    <div style='margin: 25px 0;'>
                        <a href='{$resetUrl}' style='background-color: #e5a93c; color: #070614; padding: 14px 24px; font-weight: bold; text-decoration: none; border-radius: 8px; display: inline-block;'>Reset Admin Password</a>
                    </div>
                </div>
            ";
            $mail->send();

            echo json_encode(["success" => true, "message" => "Password reset link sent to " . htmlspecialchars($email)]);
            exit;
        } catch (Exception $e) {
            echo json_encode(["success" => false, "message" => "SMTP Error: " . $mail->ErrorInfo]);
            exit;
        }
    }

    // STEP 4: Save New Password via Reset Token
    if ($action === 'admin_reset_password_confirm') {
        $token = isset($input['token']) ? $input['token'] : '';
        $newPass = isset($input['new_password']) ? $input['new_password'] : '';

        if (strlen($newPass) < 8 ||
            !preg_match('/[A-Z]/', $newPass) ||
            !preg_match('/[a-z]/', $newPass) ||
            !preg_match('/[0-9]/', $newPass) ||
            !preg_match('/[\W_]/', $newPass)) {
            echo json_encode([
                "success" => false,
                "message" => "Password must meet all 5 security requirements below."
            ]);
            exit;
        }

        $decrypted = decryptToken($token);
        if (!$decrypted) {
            echo json_encode(["success" => false, "message" => "Invalid or expired reset link."]);
            exit;
        }

        list($email, $time) = explode('|', $decrypted);
        if (time() - intval($time) > 900) {
            echo json_encode(["success" => false, "message" => "Reset link has expired (15-minute limit). Request a new one."]);
            exit;
        }

        $newHash = password_hash($newPass, PASSWORD_BCRYPT);
        $pdo->prepare("UPDATE users SET password_hash = ?, failed_attempts = 0, is_locked = 0 WHERE LOWER(email) = ? AND role = 'Admin'")
            ->execute([$newHash, strtolower($email)]);

        echo json_encode(["success" => true, "message" => "Administrator password updated. You can now sign in."]);
        exit;
    }
}

$incomingToken = isset($_GET['token']) ? trim($_GET['token']) : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>HeronGate | Administrator Sign In</title>
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <link rel="icon" type="image/png" href="/heronGate/static/img/herongate-logo.png?v=4">
  <link rel="shortcut icon" type="image/png" href="/heronGate/static/img/herongate-logo.png?v=4">
  
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@500;700&family=Outfit:wght@600;700;800&display=swap" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">

  <style>
    :root {
      --bg-core: #050410;
      --card-core: rgba(14, 13, 36, 0.92);
      --border-core: #2b2857;
      --accent-gold: #f5b041;
      --accent-gold-hover: #df9e35;
    }

    * { box-sizing: border-box; }

    body {
      background-color: var(--bg-core);
      background-image: 
        linear-gradient(rgba(5, 4, 16, 0.84), rgba(10, 9, 30, 0.90)),
        url('/heronGate/static/img/umak-background.png');
      background-size: cover;
      background-position: center center;
      background-repeat: no-repeat;
      background-attachment: fixed;
      font-family: 'Inter', sans-serif;
      min-height: 100vh;
      display: flex;
      align-items: center;
      justify-content: center;
      margin: 0;
      padding: 20px;
    }

    .admin-card {
      background: var(--card-core);
      backdrop-filter: blur(12px);
      -webkit-backdrop-filter: blur(12px);
      border: 1.5px solid var(--border-core);
      border-top: 5px solid var(--accent-gold);
      border-radius: 24px;
      padding: 40px 38px;
      width: 100%;
      max-width: 480px;
      box-shadow: 0 25px 60px rgba(0, 0, 0, 0.75);
      color: #ffffff;
    }

    .brand-header {
      text-align: center;
      margin-bottom: 28px;
    }

    .brand-logo-wrap {
      width: 64px;
      height: 64px;
      margin: 0 auto 14px auto;
      border-radius: 50%;
      padding: 3px;
      background: linear-gradient(135deg, var(--accent-gold), rgba(245, 176, 65, 0.2));
      box-shadow: 0 8px 24px rgba(245, 176, 65, 0.22);
    }

    .brand-logo-wrap img {
      width: 100%;
      height: 100%;
      border-radius: 50%;
      object-fit: cover;
      display: block;
    }

    .core-title {
      font-family: 'Outfit', sans-serif;
      font-size: 2rem;
      font-weight: 800;
      color: var(--accent-gold);
      letter-spacing: -0.5px;
      line-height: 1.15;
    }

    .badge-sysadmin {
      display: inline-block;
      margin-top: 8px;
      background: rgba(245, 176, 65, 0.12);
      border: 1px solid rgba(245, 176, 65, 0.45);
      color: var(--accent-gold);
      font-family: 'JetBrains Mono', monospace;
      font-size: 0.72rem;
      font-weight: 700;
      padding: 3px 12px;
      border-radius: 999px;
      letter-spacing: 1.2px;
    }

    .form-label-core {
      font-size: 0.8rem;
      font-weight: 700;
      letter-spacing: 1px;
      color: #94a3b8;
      text-transform: uppercase;
      margin-bottom: 8px;
      display: block;
    }

    .password-wrapper {
      position: relative;
      display: flex;
      align-items: center;
    }

    .form-control-core {
      background-color: #17153a !important;
      border: 1.5px solid #302c63 !important;
      color: #ffffff !important;
      font-family: 'JetBrains Mono', monospace;
      padding: 14px 16px;
      border-radius: 12px;
      width: 100%;
    }

    .form-control-core::placeholder {
      color: #64748b !important;
      opacity: 1;
    }

    .password-wrapper .form-control-core {
      padding-right: 48px;
    }

    .form-control-core:focus {
      border-color: var(--accent-gold) !important;
      box-shadow: 0 0 0 3px rgba(245, 176, 65, 0.25) !important;
      outline: none;
    }

    .toggle-pass-btn {
      position: absolute;
      right: 14px;
      background: transparent;
      border: none;
      color: #94a3b8;
      padding: 4px;
      cursor: pointer;
      display: flex;
      align-items: center;
      justify-content: center;
      transition: color 0.2s ease;
    }

    .toggle-pass-btn:hover {
      color: var(--accent-gold);
    }

    .policy-checklist {
      background: rgba(23, 21, 58, 0.6);
      border: 1px solid #2b2857;
      border-radius: 12px;
      padding: 12px 16px;
      margin-top: 12px;
      display: flex;
      flex-direction: column;
      gap: 7px;
    }

    .policy-item {
      font-family: 'Inter', sans-serif;
      font-size: 0.82rem;
      color: #94a3b8;
      display: flex;
      align-items: center;
      gap: 9px;
      transition: color 0.2s ease;
    }

    .policy-item .rule-icon {
      font-family: 'JetBrains Mono', monospace;
      font-size: 0.85rem;
      width: 16px;
      text-align: center;
      color: #64748b;
      transition: color 0.2s ease;
    }

    .policy-item.met {
      color: #34d399;
      font-weight: 500;
    }

    .policy-item.met .rule-icon {
      color: #34d399;
    }

    .btn-core {
      background-color: var(--accent-gold);
      color: #070614;
      font-weight: 700;
      font-size: 1.05rem;
      border: none;
      border-radius: 12px;
      padding: 15px;
      width: 100%;
      transition: all 0.2s ease;
    }

    .btn-core:hover {
      background-color: var(--accent-gold-hover);
      color: #000;
      transform: translateY(-2px);
    }

    .otp-admin-box {
      font-size: 2.2rem !important;
      letter-spacing: 12px !important;
      text-align: center !important;
      font-weight: 700 !important;
      color: var(--accent-gold) !important;
      border: 2px solid var(--accent-gold) !important;
    }

    .footer-note {
      font-size: 0.76rem;
      color: #64748b;
      letter-spacing: 0.8px;
    }
  </style>
</head>
<body>

  <div class="admin-card">
    <div class="brand-header">
      <div class="brand-logo-wrap">
        <img src="/heronGate/static/img/herongate-logo.png?v=4" alt="HeronGate Logo">
      </div>
      <div class="core-title">HeronGate Admin</div>
      <p class="text-white-50 font-monospace small mb-1 mt-1">UMak Campus Access &amp; Treasury Console</p>
      <span class="badge-sysadmin">RESTRICTED ADMIN CONSOLE</span>
    </div>

    <div id="alertBox" class="alert d-none py-2 px-3 small mb-4" role="alert"></div>

    <?php if (empty($incomingToken)): ?>
      <!-- STAGE 1: Admin Credentials Form -->
      <form id="adminStage1Form">
        <div class="mb-3 text-start">
          <label class="form-label-core">Administrator Email</label>
          <input type="email" id="adminEmail" class="form-control form-control-core" required placeholder="admin@umak.edu.ph" autocomplete="username">
        </div>
        <div class="mb-4 text-start">
          <label class="form-label-core">Password</label>
          <div class="password-wrapper">
            <input type="password" id="adminPassword" class="form-control form-control-core" required placeholder="Enter password" autocomplete="current-password">
            <button type="button" class="toggle-pass-btn" data-target="adminPassword" aria-label="Toggle password visibility">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                <circle cx="12" cy="12" r="3"></circle>
              </svg>
            </button>
          </div>
        </div>
        <button type="submit" id="stage1Btn" class="btn-core mb-3">Continue to Verification</button>
        <div class="text-center">
          <a href="#" id="openForgotBtn" class="text-white-50 text-decoration-none small">Forgot Password?</a>
        </div>
      </form>

      <!-- STAGE 1B: Admin Forgot Password Form -->
      <form id="adminForgotForm" class="d-none">
        <div class="text-center mb-3">
          <div class="fw-bold mt-2">Reset Administrator Password</div>
          <p class="text-white-50 small">Enter your administrator email address to receive a password reset link.</p>
        </div>
        <div class="mb-4 text-start">
          <label class="form-label-core">Administrator Email</label>
          <input type="email" id="forgotEmail" class="form-control form-control-core" required placeholder="admin@umak.edu.ph">
        </div>
        <button type="submit" id="forgotBtn" class="btn-core mb-3">Send Reset Link</button>
        <div class="text-center">
          <a href="#" id="backToLoginFromForgot" class="text-white-50 text-decoration-none small">Back to Sign In</a>
        </div>
      </form>

      <!-- STAGE 2: 2FA Verification -->
      <form id="adminStage2Form" class="d-none">
        <div class="text-center mb-3">
          <div class="fw-bold mt-2">Two-Factor Verification</div>
          <div class="text-white-50 small mt-1">Verification code sent to <strong class="text-white" id="targetAdminEmail"></strong></div>
        </div>
        <div class="mb-4">
          <label class="form-label-core text-center">6-Digit Verification Code</label>
          <input type="text" id="adminOtp" class="form-control form-control-core otp-admin-box" maxlength="6" pattern="\d{6}" placeholder="000000" required autofocus>
        </div>
        <button type="submit" id="stage2Btn" class="btn-core mb-3">Verify &amp; Open Console</button>
        <div class="text-center">
          <a href="#" id="cancelChallengeBtn" class="text-white-50 text-decoration-none small">Cancel</a>
        </div>
      </form>
    <?php else: ?>
      <!-- Token Reset Form -->
      <form id="adminResetForm">
        <input type="hidden" id="resetToken" value="<?= htmlspecialchars($incomingToken); ?>">
        <div class="text-center mb-3">
          <div class="fw-bold fs-5 text-warning">Set New Administrator Password</div>
          <p class="text-white-50 small">Create a strong password to unlock your console.</p>
        </div>
        <div class="mb-4 text-start">
          <label class="form-label-core">New Password</label>
          <div class="password-wrapper">
            <input type="password" id="resetPasswordInput" class="form-control form-control-core" required placeholder="Enter new password" autocomplete="new-password">
            <button type="button" class="toggle-pass-btn" data-target="resetPasswordInput" aria-label="Toggle password visibility">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                <circle cx="12" cy="12" r="3"></circle>
              </svg>
            </button>
          </div>
          <div class="policy-checklist">
            <div class="policy-item" id="ruleLength"><span class="rule-icon">&#9675;</span> At least 8 characters</div>
            <div class="policy-item" id="ruleUpper"><span class="rule-icon">&#9675;</span> At least 1 uppercase letter (A-Z)</div>
            <div class="policy-item" id="ruleLower"><span class="rule-icon">&#9675;</span> At least 1 lowercase letter (a-z)</div>
            <div class="policy-item" id="ruleNumber"><span class="rule-icon">&#9675;</span> At least 1 number (0-9)</div>
            <div class="policy-item" id="ruleSpecial"><span class="rule-icon">&#9675;</span> At least 1 special character (!@#$%^&amp;*_)</div>
          </div>
        </div>
        <button type="submit" id="resetConfirmBtn" class="btn-core mb-3">Save Password &amp; Unlock</button>
      </form>
    <?php endif; ?>

    <div class="text-center border-top border-secondary pt-3 mt-4">
      <div class="footer-note">UMAK CAMPUS SECURITY &amp; TREASURY</div>
      <a href="index.php" class="text-white-50 small text-decoration-none mt-2 d-inline-block">Return to Main Homepage</a>
    </div>
  </div>

  <script>
    document.addEventListener("DOMContentLoaded", () => {
      const alertBox = document.getElementById("alertBox");

      const eyeOpenSvg = `<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>`;
      const eyeClosedSvg = `<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>`;

      document.querySelectorAll(".toggle-pass-btn").forEach((btn) => {
        btn.addEventListener("click", () => {
          const input = document.getElementById(btn.getAttribute("data-target"));
          if (!input) return;
          if (input.type === "password") {
            input.type = "text";
            btn.innerHTML = eyeClosedSvg;
          } else {
            input.type = "password";
            btn.innerHTML = eyeOpenSvg;
          }
        });
      });

      function showAlert(msg, isSuccess = false) {
        alertBox.textContent = msg;
        alertBox.className = `alert ${isSuccess ? "alert-success" : "alert-danger"} py-2 px-3 small mb-4`;
        alertBox.classList.remove("d-none");
      }

      const stage1Form = document.getElementById("adminStage1Form");
      if (stage1Form) {
        stage1Form.addEventListener("submit", async (e) => {
          e.preventDefault();
          const email = document.getElementById("adminEmail").value.trim();
          const password = document.getElementById("adminPassword").value;
          const stage1Btn = document.getElementById("stage1Btn");

          stage1Btn.disabled = true;
          stage1Btn.textContent = "Verifying Credentials...";

          try {
            const res = await fetch("admin_login.php", {
              method: "POST",
              headers: { "Content-Type": "application/json" },
              body: JSON.stringify({ action: "admin_auth_step1", email, password })
            });
            const data = await res.json();

            if (data.success && data.require_2fa) {
              stage1Form.classList.add("d-none");
              document.getElementById("adminStage2Form").classList.remove("d-none");
              document.getElementById("targetAdminEmail").textContent = data.email;
              document.getElementById("adminOtp").value = "";
              document.getElementById("adminOtp").focus();
              showAlert(data.message, true);
            } else {
              showAlert(data.message, false);
            }
          } catch (err) {
            showAlert("Unable to connect to server.", false);
          } finally {
            stage1Btn.disabled = false;
            stage1Btn.textContent = "Continue to Verification";
          }
        });
      }

      const stage2Form = document.getElementById("adminStage2Form");
      if (stage2Form) {
        stage2Form.addEventListener("submit", async (e) => {
          e.preventDefault();
          const otp = document.getElementById("adminOtp").value.trim();
          const stage2Btn = document.getElementById("stage2Btn");

          if (otp.length !== 6) {
            showAlert("Please enter a valid 6-digit verification code.", false);
            return;
          }

          stage2Btn.disabled = true;
          stage2Btn.textContent = "Verifying...";

          try {
            const res = await fetch("admin_login.php", {
              method: "POST",
              headers: { "Content-Type": "application/json" },
              body: JSON.stringify({ action: "admin_auth_step2", otp })
            });
            const data = await res.json();

            if (data.success) {
              showAlert("Verified. Redirecting to Admin Console...", true);
              window.location.href = data.redirect;
            } else {
              showAlert(data.message, false);
            }
          } catch (err) {
            showAlert("Verification pipeline failure.", false);
          } finally {
            stage2Btn.disabled = false;
            stage2Btn.textContent = "Verify & Open Console";
          }
        });

        document.getElementById("cancelChallengeBtn").addEventListener("click", (e) => {
          e.preventDefault();
          stage2Form.classList.add("d-none");
          stage1Form.classList.remove("d-none");
          alertBox.classList.add("d-none");
        });
      }

      const openForgotBtn = document.getElementById("openForgotBtn");
      const adminForgotForm = document.getElementById("adminForgotForm");
      const backToLoginFromForgot = document.getElementById("backToLoginFromForgot");

      if (openForgotBtn) {
        openForgotBtn.addEventListener("click", (e) => {
          e.preventDefault();
          stage1Form.classList.add("d-none");
          adminForgotForm.classList.remove("d-none");
          alertBox.classList.add("d-none");
        });

        backToLoginFromForgot.addEventListener("click", (e) => {
          e.preventDefault();
          adminForgotForm.classList.add("d-none");
          stage1Form.classList.remove("d-none");
          alertBox.classList.add("d-none");
        });

        adminForgotForm.addEventListener("submit", async (e) => {
          e.preventDefault();
          const email = document.getElementById("forgotEmail").value.trim();
          const btn = document.getElementById("forgotBtn");
          btn.disabled = true;
          btn.textContent = "Sending Reset Link...";

          try {
            const res = await fetch("admin_login.php", {
              method: "POST",
              headers: { "Content-Type": "application/json" },
              body: JSON.stringify({ action: "admin_forgot_password", email })
            });
            const data = await res.json();
            showAlert(data.message, data.success);
          } catch (err) {
            showAlert("Unable to send reset email.", false);
          } finally {
            btn.disabled = false;
            btn.textContent = "Send Reset Link";
          }
        });
      }

      const resetForm = document.getElementById("adminResetForm");
      const resetInput = document.getElementById("resetPasswordInput");
      if (resetInput) {
        const updateRule = (id, passed) => {
          const el = document.getElementById(id);
          if (!el) return;
          el.classList.toggle("met", passed);
          el.querySelector(".rule-icon").innerHTML = passed ? "&#10003;" : "&#9675;";
        };

        resetInput.addEventListener("input", () => {
          const val = resetInput.value;
          updateRule("ruleLength", val.length >= 8);
          updateRule("ruleUpper", /[A-Z]/.test(val));
          updateRule("ruleLower", /[a-z]/.test(val));
          updateRule("ruleNumber", /[0-9]/.test(val));
          updateRule("ruleSpecial", /[\W_]/.test(val));
        });
      }

      if (resetForm) {
        resetForm.addEventListener("submit", async (e) => {
          e.preventDefault();
          const token = document.getElementById("resetToken").value;
          const newPass = resetInput.value;
          const btn = document.getElementById("resetConfirmBtn");

          btn.disabled = true;
          btn.textContent = "Saving Password...";

          try {
            const res = await fetch("admin_login.php", {
              method: "POST",
              headers: { "Content-Type": "application/json" },
              body: JSON.stringify({ action: "admin_reset_password_confirm", token, new_password: newPass })
            });
            const data = await res.json();
            showAlert(data.message, data.success);
            if (data.success) {
              setTimeout(() => { window.location.href = "admin_login.php"; }, 2000);
            }
          } catch (err) {
            showAlert("Failed to update password.", false);
          } finally {
            btn.disabled = false;
            btn.textContent = "Save Password & Unlock";
          }
        });
      }
    });
  </script>
</body>
</html>