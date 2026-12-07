<?php
// admin_dashboard.php - HeronGate Admin Controller & Verification Desk
require_once 'config.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/PHPMailer/Exception.php';
require_once __DIR__ . '/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/PHPMailer/SMTP.php';

// 1. Hardened HTTP Response Headers
header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");
header("Referrer-Policy: strict-origin-when-cross-origin");

// 2. Strict Session Cookie Parameters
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

// 3. Strict Role & Authorization Guard
$admin = null;
if (isset($_SESSION['admin']) && $_SESSION['admin']['role'] === 'Admin') {
    $admin = $_SESSION['admin'];
} elseif (isset($_SESSION['user']) && $_SESSION['user']['role'] === 'Admin') {
    $admin = $_SESSION['user'];
} else {
    header("Location: admin_login.php?error=unauthorized");
    exit;
}

// 4. Inactivity Auto-Timeout (15 Minutes)
if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity'] > 900)) {
    session_unset();
    session_destroy();
    header("Location: admin_login.php?error=session_timeout");
    exit;
}
$_SESSION['last_activity'] = time();

// 5. Anti-Hijacking User-Agent Fingerprint Check
$currentFingerprint = md5($_SERVER['HTTP_USER_AGENT'] ?? 'terminal');
if (isset($_SESSION['admin_fingerprint']) && $_SESSION['admin_fingerprint'] !== $currentFingerprint) {
    session_unset();
    session_destroy();
    header("Location: admin_login.php?error=fingerprint_mismatch");
    exit;
}

// 6. CSRF Token Initialization
if (empty($_SESSION['admin_csrf_token'])) {
    $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
}

$pdo = getDB();

// 7. Audit Logging Function
function logAdminAction($pdo, $admin, $actionType, $targetUserId = null, $targetPlate = null, $details = null) {
    try {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $ua = substr($_SERVER['HTTP_USER_AGENT'] ?? 'Unknown Agent', 0, 255);
        $stmt = $pdo->prepare("
            INSERT INTO admin_audit_logs (admin_id, admin_email, action_type, target_user_id, target_plate, details, ip_address, user_agent)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $admin['id'] ?? 0,
            $admin['email'] ?? 'unknown',
            $actionType,
            $targetUserId,
            $targetPlate,
            $details,
            $ip,
            $ua
        ]);
    } catch (PDOException $e) {
        // Fallback silently if table not yet migrated
    }
}

// 8. Automated Email Notification for Permit Decisions
function sendPermitDecisionEmail($recipientEmail, $recipientName, $plateNumber, $status) {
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

        $mail->setFrom(SMTP_USER, 'HeronGate Campus Access & Treasury');
        $mail->addAddress($recipientEmail, $recipientName);

        $mail->isHTML(true);

        if ($status === 'Approved') {
            $mail->Subject = 'HeronGate: Campus Vehicle Permit Application APPROVED';
            $mail->Body    = "
                <div style='font-family: Arial, sans-serif; background-color: #070614; color: #ffffff; padding: 32px; border-radius: 12px; border: 2px solid #10b981; max-width: 540px;'>
                    <div style='color: #10b981; font-weight: bold; font-size: 18px; margin-bottom: 8px;'>PERMIT APPROVED</div>
                    <p>Dear <strong>" . htmlspecialchars($recipientName) . "</strong>,</p>
                    <p>Your vehicle access permit and fee payment for plate number <strong style='color: #e5a93c; font-family: monospace; font-size: 16px;'>" . htmlspecialchars($plateNumber) . "</strong> have been verified and <strong>APPROVED</strong> by the University of Makati Campus Security &amp; Treasury Office.</p>
                    <div style='background-color: #131230; border: 1.5px solid #10b981; border-radius: 8px; padding: 18px; margin: 20px 0;'>
                        <p style='margin: 0 0 8px 0; font-size: 14px;'><strong>Next Steps:</strong></p>
                        <ul style='margin: 0; padding-left: 20px; font-size: 13px; color: #94a3b8;'>
                            <li>Sign in to your HeronGate Dashboard to view your active pass.</li>
                            <li>Your digital QR pass is now active for campus gate scanners.</li>
                            <li>Observe campus traffic rules and designated parking zones at all times.</li>
                        </ul>
                    </div>
                    <p style='color: #64748b; font-size: 12px;'>University of Makati | Campus Security Office</p>
                </div>
            ";
        } elseif ($status === 'Rejected') {
            $mail->Subject = 'HeronGate: Campus Vehicle Permit Application DECLINED';
            $mail->Body    = "
                <div style='font-family: Arial, sans-serif; background-color: #070614; color: #ffffff; padding: 32px; border-radius: 12px; border: 2px solid #ef4444; max-width: 540px;'>
                    <div style='color: #ef4444; font-weight: bold; font-size: 18px; margin-bottom: 8px;'>APPLICATION DECLINED</div>
                    <p>Dear <strong>" . htmlspecialchars($recipientName) . "</strong>,</p>
                    <p>Your campus vehicle permit application for plate number <strong style='color: #e5a93c; font-family: monospace; font-size: 16px;'>" . htmlspecialchars($plateNumber) . "</strong> was <strong>DECLINED</strong> during verification.</p>
                    <div style='background-color: #131230; border: 1.5px solid #ef4444; border-radius: 8px; padding: 18px; margin: 20px 0;'>
                        <p style='margin: 0 0 8px 0; font-size: 14px; color: #fecaca;'><strong>Common Reasons for Rejection:</strong></p>
                        <ul style='margin: 0; padding-left: 20px; font-size: 13px; color: #94a3b8;'>
                            <li>Unreadable, blurry, or expired OR/CR documents.</li>
                            <li>Missing Certificate of Registration (COR) or School ID.</li>
                            <li>Missing authorization letter if vehicle is not under the applicant's name.</li>
                        </ul>
                    </div>
                    <p style='font-size: 13px; color: #cbd5e1;'>Please visit the Campus Security Office or update your submitted files to reapply.</p>
                    <p style='color: #64748b; font-size: 12px;'>University of Makati | Campus Security Office</p>
                </div>
            ";
        } else {
            return true;
        }

        return $mail->send();
    } catch (Exception $e) {
        error_log("Permit Decision Email Dispatch Error: " . $mail->ErrorInfo);
        return false;
    }
}

// 9. Handle Admin AJAX Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = [];
    }

    $csrf = $input['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['admin_csrf_token'], $csrf)) {
        echo json_encode(["success" => false, "message" => "Invalid CSRF token."]);
        exit;
    }

    $action = isset($input['action']) ? $input['action'] : '';

    if ($action === 'request_stepup_otp') {
        $otp = str_pad(strval(random_int(100000, 999999)), 6, '0', STR_PAD_LEFT);
        $directiveName = trim($input['directive'] ?? 'Administrative Action');

        $_SESSION['stepup_mfa'] = [
            'code'   => $otp,
            'expiry' => time() + 180
        ];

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

            $mail->setFrom(SMTP_USER, 'HeronGate Admin Verification');
            $mail->addAddress($admin['email'], $admin['name'] ?? 'System Administrator');

            $mail->isHTML(true);
            $mail->Subject = 'HeronGate Admin: Step-Up Verification Code';
            $mail->Body    = "
                <div style='font-family: Arial, sans-serif; background-color: #070614; color: #ffffff; padding: 30px; border-radius: 12px; border: 2px solid #e5a93c; max-width: 520px;'>
                    <div style='color: #e5a93c; font-weight: bold; font-size: 16px; margin-bottom: 8px;'>ADMIN VERIFICATION</div>
                    <p>An administrative action was requested from your account:</p>
                    <p style='color: #f5b041; font-weight: bold; font-size: 14px;'>Action: " . htmlspecialchars($directiveName) . "</p>
                    <p>Enter the 6-digit verification code below to confirm:</p>
                    <div style='background-color: #131230; border: 2px dashed #e5a93c; border-radius: 8px; padding: 16px; text-align: center; margin: 20px 0;'>
                        <span style='font-size: 32px; font-weight: bold; letter-spacing: 8px; color: #e5a93c; font-family: monospace;'>{$otp}</span>
                    </div>
                    <p style='color: #94a3b8; font-size: 12px;'>This code is valid for <strong>3 minutes</strong>.</p>
                </div>
            ";
            $mail->send();

            echo json_encode(["success" => true, "message" => "Verification code sent to " . htmlspecialchars($admin['email'])]);
            exit;
        } catch (Exception $e) {
            echo json_encode(["success" => false, "message" => "SMTP Error: Unable to send verification code."]);
            exit;
        }
    }

    $verifyStepUp = function() use ($input) {
        $code = trim($input['stepup_otp'] ?? '');
        $cached = $_SESSION['stepup_mfa'] ?? null;

        if (!$cached || time() > $cached['expiry']) {
            return "Verification code expired. Please request a new passcode.";
        }
        if ($cached['code'] !== $code) {
            return "Invalid 6-digit verification code.";
        }
        unset($_SESSION['stepup_mfa']);
        return true;
    };

    if ($action === 'admin_unlock_user') {
        $check = $verifyStepUp();
        if ($check !== true) {
            echo json_encode(["success" => false, "message" => $check]);
            exit;
        }

        $userId = isset($input['user_id']) ? intval($input['user_id']) : 0;
        
        $uStmt = $pdo->prepare("SELECT plate_number, full_name FROM users WHERE id = ?");
        $uStmt->execute([$userId]);
        $targetUser = $uStmt->fetch();

        $stmt = $pdo->prepare("UPDATE users SET is_locked = 0, failed_attempts = 0 WHERE id = ?");
        $stmt->execute([$userId]);

        logAdminAction(
            $pdo, 
            $admin, 
            'UNLOCK_ACCOUNT', 
            $userId, 
            $targetUser['plate_number'] ?? 'UNKNOWN', 
            "Cleared 3-strike account lockout for driver: " . ($targetUser['full_name'] ?? 'N/A')
        );

        echo json_encode(["success" => true, "message" => "Account lockout cleared."]);
        exit;
    }

    if ($action === 'update_permit_status') {
        $userId = isset($input['user_id']) ? intval($input['user_id']) : 0;
        $reqStatus = isset($input['status']) ? $input['status'] : 'Pending';
        $status = in_array($reqStatus, ['Approved', 'Rejected', 'Pending']) ? $reqStatus : 'Pending';

        $uStmt = $pdo->prepare("SELECT email, full_name, plate_number FROM users WHERE id = ?");
        $uStmt->execute([$userId]);
        $targetUser = $uStmt->fetch();

        if (!$targetUser) {
            echo json_encode(["success" => false, "message" => "Applicant record not found."]);
            exit;
        }

        $stmt = $pdo->prepare("UPDATE users SET permit_status = ? WHERE id = ?");
        $stmt->execute([$status, $userId]);

        $mailSent = false;
        if (in_array($status, ['Approved', 'Rejected'])) {
            $mailSent = sendPermitDecisionEmail(
                $targetUser['email'],
                $targetUser['full_name'],
                $targetUser['plate_number'] ?? 'N/A',
                $status
            );
        }

        $emailStatusNote = $mailSent ? "Email notification sent." : "Email notification skipped.";

        logAdminAction(
            $pdo, 
            $admin, 
            'PERMIT_' . strtoupper($status), 
            $userId, 
            $targetUser['plate_number'] ?? 'UNKNOWN', 
            "Permit status updated to {$status} for driver: " . ($targetUser['full_name'] ?? 'N/A') . ". " . $emailStatusNote
        );

        echo json_encode([
            "success" => true, 
            "message" => "Permit application marked as {$status}. " . ($mailSent ? "Applicant notified via email." : "")
        ]);
        exit;
    }

    if ($action === 'check_out_vehicle') {
        $userId = isset($input['user_id']) ? intval($input['user_id']) : 0;

        $uStmt = $pdo->prepare("SELECT plate_number, full_name, campus_zone FROM users WHERE id = ?");
        $uStmt->execute([$userId]);
        $targetUser = $uStmt->fetch();

        $stmt = $pdo->prepare("UPDATE users SET is_on_campus = 0, campus_zone = NULL WHERE id = ?");
        $stmt->execute([$userId]);

        logAdminAction(
            $pdo, 
            $admin, 
            'MANUAL_CHECKOUT', 
            $userId, 
            $targetUser['plate_number'] ?? 'UNKNOWN', 
            "Manual exit check-out executed. Released zone: " . ($targetUser['campus_zone'] ?? 'General')
        );

        echo json_encode(["success" => true, "message" => "Vehicle checked out from campus premises."]);
        exit;
    }

    if ($action === 'delete_application') {
        $check = $verifyStepUp();
        if ($check !== true) {
            echo json_encode(["success" => false, "message" => $check]);
            exit;
        }

        $userId = isset($input['user_id']) ? intval($input['user_id']) : 0;
        
        $stmt = $pdo->prepare("SELECT plate_number, full_name, id_file_path, cor_file_path, orcr_file_path, auth_letter_path FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $userFiles = $stmt->fetch();

        if ($userFiles) {
            $uploadDir = realpath(__DIR__ . '/uploads/permits/');
            $fileKeys = ['id_file_path', 'cor_file_path', 'orcr_file_path', 'auth_letter_path'];

            foreach ($fileKeys as $k) {
                $rawName = $userFiles[$k] ?? '';
                if (!empty($rawName)) {
                    $cleanName = basename($rawName);
                    $fullPath = $uploadDir . DIRECTORY_SEPARATOR . $cleanName;
                    if (str_starts_with(realpath($fullPath) ?: '', $uploadDir) && file_exists($fullPath)) {
                        @unlink($fullPath);
                    }
                }
            }

            $delStmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
            $delStmt->execute([$userId]);

            logAdminAction(
                $pdo, 
                $admin, 
                'DELETE_APPLICATION', 
                $userId, 
                $userFiles['plate_number'] ?? 'UNKNOWN', 
                "Deleted rejected application and uploaded documents for motorist: " . ($userFiles['full_name'] ?? 'N/A')
            );

            echo json_encode(["success" => true, "message" => "Application record and files permanently deleted."]);
        } else {
            echo json_encode(["success" => false, "message" => "Application record not found."]);
        }
        exit;
    }

    if ($action === 'verify_payment') {
        $paymentId = isset($input['payment_id']) ? intval($input['payment_id']) : 0;
        $decision = ($input['decision'] ?? '') === 'Paid' ? 'Paid' : 'Rejected';

        $pStmt = $pdo->prepare("
            SELECT p.*, u.email, u.full_name, u.plate_number 
            FROM payments p 
            JOIN users u ON p.user_id = u.id 
            WHERE p.id = ? LIMIT 1
        ");
        $pStmt->execute([$paymentId]);
        $payment = $pStmt->fetch();

        if (!$payment) {
            echo json_encode(["success" => false, "message" => "Payment record not found."]);
            exit;
        }

        $updPay = $pdo->prepare("UPDATE payments SET status = ? WHERE id = ?");
        $updPay->execute([$decision, $paymentId]);

        $mailSent = false;
        if ($decision === 'Paid') {
            $updUser = $pdo->prepare("UPDATE users SET permit_status = 'Approved' WHERE id = ?");
            $updUser->execute([$payment['user_id']]);

            $mailSent = sendPermitDecisionEmail(
                $payment['email'],
                $payment['full_name'],
                $payment['plate_number'] ?? 'N/A',
                'Approved'
            );

            logAdminAction(
                $pdo,
                $admin,
                'PAYMENT_VERIFIED',
                $payment['user_id'],
                $payment['plate_number'] ?? 'UNKNOWN',
                "Verified {$payment['payment_method']} payment (Ref: {$payment['reference_number']}, PHP {$payment['amount']}) and activated QR pass."
            );
        } else {
            logAdminAction(
                $pdo,
                $admin,
                'PAYMENT_REJECTED',
                $payment['user_id'],
                $payment['plate_number'] ?? 'UNKNOWN',
                "Rejected {$payment['payment_method']} receipt (Ref: {$payment['reference_number']}) for invalid proof of payment."
            );
        }

        echo json_encode([
            "success" => true,
            "message" => $decision === 'Paid'
                ? "Payment verified and QR pass activated." . ($mailSent ? " Motorist notified via email." : "")
                : "Payment receipt marked as Rejected."
        ]);
        exit;
    }
}

// Queries
$usersQuery = $pdo->query("SELECT * FROM users WHERE role != 'Admin' ORDER BY id DESC");
$allUsers = $usersQuery ? $usersQuery->fetchAll() : [];

$traversalLogs = [];
try {
    $logsQuery = $pdo->query("SELECT * FROM access_logs WHERE role IN ('Student', 'Employee') ORDER BY id DESC LIMIT 20");
    if ($logsQuery) {
        $traversalLogs = $logsQuery->fetchAll();
    }
} catch (PDOException $e) {
    $traversalLogs = [];
}

$auditLogs = [];
try {
    $auditQuery = $pdo->query("SELECT * FROM admin_audit_logs ORDER BY id DESC LIMIT 15");
    if ($auditQuery) {
        $auditLogs = $auditQuery->fetchAll();
    }
} catch (PDOException $e) {
    $auditLogs = [];
}

$paymentRecords = [];
$pendingPaymentsCount = 0;
try {
    $payQuery = $pdo->query("
        SELECT p.*, u.full_name, u.email, u.plate_number, u.role 
        FROM payments p 
        JOIN users u ON p.user_id = u.id 
        ORDER BY FIELD(p.status, 'Pending', 'Paid', 'Rejected'), p.id DESC
    ");
    if ($payQuery) {
        $paymentRecords = $payQuery->fetchAll();
        foreach ($paymentRecords as $pr) {
            if (($pr['status'] ?? '') === 'Pending') {
                $pendingPaymentsCount++;
            }
        }
    }
} catch (PDOException $e) {
    $paymentRecords = [];
}

$totalRegistered   = count($allUsers);
$lockoutCount      = 0;
$pendingAppsCount  = 0;
$onCampusCount     = 0;

$applications = [];
$onCampusUsers = [];
$registeredRoster = [];

foreach ($allUsers as $u) {
    if (!empty($u['is_locked'])) {
        $lockoutCount++;
    }
    
    $status = isset($u['permit_status']) ? $u['permit_status'] : 'Pending';
    if (in_array($status, ['Pending', 'Rejected'])) {
        $applications[] = $u;
        if ($status === 'Pending') {
            $pendingAppsCount++;
        }
    } else {
        $registeredRoster[] = $u;
    }

    if (!empty($u['is_on_campus'])) {
        $onCampusCount++;
        $onCampusUsers[] = $u;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>HeronGate Admin | Campus Access &amp; Treasury Console</title>
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <link rel="icon" type="image/png" href="/heronGate/static/img/herongate-logo.png?v=4">
  <link rel="shortcut icon" type="image/png" href="/heronGate/static/img/herongate-logo.png?v=4">
  
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;700&family=Outfit:wght@700;800&display=swap" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">

  <style>
    :root {
      --bg-cream: #f9f9f6;
      --indigo-dark: #0a091e;
      --indigo-card: #131230;
      --indigo-input: #1e1c45;
      --border-indigo: #3d3975;
      --accent-gold: #e5a93c;
      --accent-gold-hover: #cf932c;
      --text-muted: #94a3b8;
    }

    * { box-sizing: border-box; }

    body {
      background-color: var(--bg-cream);
      font-family: 'Inter', sans-serif;
      color: #1e1b4b;
      min-height: 100vh;
      margin: 0;
      padding: 0;
    }

    .admin-header {
      background-color: var(--indigo-dark);
      border-bottom: 3px solid var(--accent-gold);
      padding: 16px 32px;
    }

    .brand-title {
      font-family: 'Outfit', sans-serif;
      font-weight: 800;
      font-size: 1.45rem;
      letter-spacing: -0.5px;
      color: var(--accent-gold);
    }

    .soc-panel {
      background-color: var(--indigo-card);
      border: 1.5px solid var(--border-indigo);
      border-radius: 16px;
      padding: 24px;
      margin-bottom: 24px;
      box-shadow: 0 10px 30px rgba(10, 9, 30, 0.15);
      color: #ffffff;
    }

    .soc-panel .text-muted {
      color: #94a3b8 !important;
    }

    .panel-header-title {
      font-family: 'Outfit', sans-serif;
      font-size: 1.25rem;
      font-weight: 700;
      color: var(--accent-gold);
      display: flex;
      align-items: center;
      gap: 10px;
      margin-bottom: 4px;
    }

    .metric-card {
      background: var(--indigo-card);
      border: 1.5px solid var(--border-indigo);
      border-left: 5px solid var(--accent-gold);
      border-radius: 12px;
      padding: 20px 22px;
      height: 100%;
      color: #ffffff;
      box-shadow: 0 6px 18px rgba(10, 9, 30, 0.15);
    }

    .metric-label {
      font-size: 0.8rem;
      font-weight: 600;
      letter-spacing: 0.5px;
      color: var(--text-muted);
      text-transform: uppercase;
    }

    .metric-number {
      font-family: 'Outfit', sans-serif;
      font-size: 2.3rem;
      font-weight: 800;
      color: #ffffff;
      margin: 4px 0;
    }

    .metric-detail {
      font-size: 0.82rem;
      color: var(--text-muted);
    }

    .view-selector-btn {
      background: var(--indigo-card);
      border: 2px solid var(--border-indigo);
      color: #ffffff;
      padding: 20px 20px;
      border-radius: 16px;
      text-align: left;
      transition: all 0.2s ease;
      cursor: pointer;
      display: flex;
      justify-content: space-between;
      align-items: center;
      width: 100%;
      box-shadow: 0 6px 18px rgba(10, 9, 30, 0.25);
    }

    .view-selector-btn .nav-btn-title {
      font-family: 'Outfit', sans-serif;
      font-size: 1.15rem;
      font-weight: 700;
      margin-bottom: 4px;
      color: #ffffff;
      letter-spacing: -0.2px;
    }

    .view-selector-btn .nav-btn-sub {
      font-size: 0.84rem;
      color: #94a3b8;
      font-weight: 500;
    }

    .view-selector-btn .nav-badge {
      font-family: 'JetBrains Mono', monospace;
      font-size: 1.05rem;
      font-weight: 700;
      padding: 7px 14px;
      border-radius: 10px;
    }

    .view-selector-btn:hover {
      border-color: var(--accent-gold);
      transform: translateY(-2px);
      box-shadow: 0 8px 22px rgba(229, 169, 60, 0.2);
    }

    .view-selector-btn.active {
      background: rgba(229, 169, 60, 0.16);
      border-color: var(--accent-gold);
      box-shadow: 0 0 24px rgba(229, 169, 60, 0.25);
    }

    .view-selector-btn.active .nav-btn-title {
      color: var(--accent-gold);
    }

    .view-selector-btn.active .nav-btn-sub {
      color: #f1f5f9;
    }

    .table-soc {
      width: 100%;
      border-collapse: separate;
      border-spacing: 0;
      color: #f1f5f9;
      font-size: 0.88rem;
    }

    .table-soc th {
      background: #19173d;
      color: var(--text-muted);
      font-family: 'JetBrains Mono', monospace;
      font-size: 0.75rem;
      text-transform: uppercase;
      letter-spacing: 0.5px;
      padding: 12px 14px;
      border-bottom: 1px solid var(--border-indigo);
    }

    .table-soc td {
      padding: 14px;
      border-bottom: 1px solid rgba(255, 255, 255, 0.06);
      vertical-align: middle;
      background: transparent;
    }

    .table-soc tr:hover td {
      background-color: rgba(255, 255, 255, 0.02);
    }

    .doc-link {
      display: inline-flex;
      align-items: center;
      gap: 4px;
      background: rgba(229, 169, 60, 0.12);
      border: 1px solid var(--accent-gold);
      color: var(--accent-gold);
      padding: 4px 10px;
      border-radius: 6px;
      font-family: 'JetBrains Mono', monospace;
      font-size: 0.75rem;
      text-decoration: none;
      transition: all 0.2s ease;
    }

    .doc-link:hover {
      background: var(--accent-gold);
      color: var(--indigo-dark);
    }

    .doc-missing {
      color: var(--text-muted);
      font-family: 'JetBrains Mono', monospace;
      font-size: 0.75rem;
    }

    .btn-gold {
      background-color: var(--accent-gold) !important;
      color: var(--indigo-dark) !important;
      font-weight: 700;
      font-size: 0.85rem;
      border: none;
      border-radius: 8px;
      padding: 7px 16px;
      transition: all 0.2s ease;
    }

    .btn-gold:hover {
      background-color: var(--accent-gold-hover) !important;
      color: #000 !important;
    }

    .btn-outline-gold {
      border: 1.5px solid var(--accent-gold) !important;
      color: var(--accent-gold) !important;
      background: transparent !important;
      font-weight: 600;
      font-size: 0.82rem;
      border-radius: 8px;
      padding: 6px 12px;
      transition: all 0.2s ease;
    }

    .btn-outline-gold:hover {
      background-color: var(--accent-gold) !important;
      color: var(--indigo-dark) !important;
    }

    .btn-delete-record {
      background: #7f1d1d !important;
      color: #fecaca !important;
      border: 1px solid #b91c1c !important;
      font-family: 'JetBrains Mono', monospace;
      font-weight: 700;
      font-size: 0.75rem;
      border-radius: 8px;
      padding: 6px 12px;
      transition: all 0.2s ease;
    }

    .btn-delete-record:hover {
      background: #991b1b !important;
      color: #ffffff !important;
    }

    .search-input {
      background: var(--indigo-input);
      border: 1.5px solid var(--border-indigo);
      color: #fff;
      border-radius: 8px;
      padding: 8px 14px;
      font-size: 0.9rem;
      width: 280px;
    }

    .search-input:focus {
      outline: none;
      border-color: var(--accent-gold);
    }

    .otp-admin-input {
      background-color: #1e1c45 !important;
      border: 2px solid var(--accent-gold) !important;
      color: #ffffff !important;
      font-family: 'JetBrains Mono', monospace !important;
      font-size: 1.8rem !important;
      letter-spacing: 8px !important;
      text-align: center !important;
      font-weight: 700 !important;
      padding: 8px 14px !important;
      border-radius: 10px !important;
    }

    .hg-modal-backdrop {
      position: fixed;
      top: 0;
      left: 0;
      width: 100vw;
      height: 100vh;
      background: rgba(10, 9, 30, 0.8);
      backdrop-filter: blur(5px);
      z-index: 9999;
      display: flex;
      justify-content: center;
      align-items: center;
    }

    .hg-modal-box {
      background: var(--indigo-card);
      border: 2px solid var(--border-indigo);
      border-top: 5px solid var(--accent-gold);
      border-radius: 18px;
      padding: 28px 32px;
      max-width: 480px;
      width: 90%;
      color: #ffffff;
      box-shadow: 0 16px 40px rgba(0, 0, 0, 0.5);
    }
  </style>
</head>
<body>

  <input type="hidden" id="adminCsrfToken" value="<?= htmlspecialchars($_SESSION['admin_csrf_token']); ?>">

  <!-- Top Clean Header -->
  <header class="admin-header d-flex justify-content-between align-items-center">
    <div class="d-flex align-items-center gap-2">
      <img src="/heronGate/static/img/herongate-logo.png?v=4" alt="HeronGate Logo" style="width: 36px; height: 36px; border-radius: 50%; object-fit: cover;">
      <span class="brand-title">HeronGate Admin</span>
      <span class="text-white-50 small ms-2 d-none d-md-inline">| University of Makati Campus Access &amp; Treasury</span>
    </div>
    <div class="d-flex align-items-center gap-3">
      <span class="text-white-50 small font-monospace"><?= htmlspecialchars($admin['email']); ?></span>
      <a href="logout.php" class="btn btn-sm btn-outline-danger px-3">Sign Out</a>
    </div>
  </header>

  <main class="container-fluid px-4 py-4" style="max-width: 1440px;">

    <!-- Metrics Row -->
    <div class="row g-3 mb-4">
      <div class="col-xl-3 col-md-6">
        <div class="metric-card">
          <div class="metric-label">Approved Motorists</div>
          <div class="metric-number"><?= count($registeredRoster); ?></div>
          <div class="metric-detail">Active registered pass holders</div>
        </div>
      </div>

      <div class="col-xl-3 col-md-6">
        <div class="metric-card" style="border-left-color: #10b981;">
          <div class="metric-label">Currently Inside Campus</div>
          <div class="metric-number text-success"><?= $onCampusCount; ?></div>
          <div class="metric-detail font-monospace">Vehicles currently parked</div>
        </div>
      </div>

      <div class="col-xl-3 col-md-6">
        <div class="metric-card" style="border-left-color: #38bdf8;">
          <div class="metric-label">Pending Payments</div>
          <div class="metric-number text-info"><?= $pendingPaymentsCount; ?></div>
          <div class="metric-detail font-monospace">Receipts awaiting verification</div>
        </div>
      </div>

      <div class="col-xl-3 col-md-6">
        <div class="metric-card" style="border-left-color: #ef4444;">
          <div class="metric-label">Locked Accounts</div>
          <div class="metric-number text-danger"><?= $lockoutCount; ?></div>
          <div class="metric-detail text-danger">3-strike security policy holds</div>
        </div>
      </div>
    </div>

    <!-- Navigation View Filters (5 Tabs) -->
    <div class="row row-cols-1 row-cols-md-3 row-cols-xl-5 g-3 mb-4">
      <div class="col">
        <div class="view-selector-btn active" id="btnTabRoster" onclick="switchView('roster')">
          <div>
            <div class="nav-btn-title">1. Users</div>
            <div class="nav-btn-sub">Approved motorists</div>
          </div>
          <span class="nav-badge bg-secondary"><?= count($registeredRoster); ?></span>
        </div>
      </div>

      <div class="col">
        <div class="view-selector-btn" id="btnTabCampus" onclick="switchView('campus')">
          <div>
            <div class="nav-btn-title">2. Campus</div>
            <div class="nav-btn-sub">Checked-in vehicles</div>
          </div>
          <span class="nav-badge bg-success"><?= $onCampusCount; ?></span>
        </div>
      </div>

      <div class="col">
        <div class="view-selector-btn" id="btnTabApps" onclick="switchView('apps')">
          <div>
            <div class="nav-btn-title">3. Permits</div>
            <div class="nav-btn-sub">Document review</div>
          </div>
          <span class="nav-badge bg-warning text-dark"><?= count($applications); ?></span>
        </div>
      </div>

      <div class="col">
        <div class="view-selector-btn" id="btnTabPayments" onclick="switchView('payments')">
          <div>
            <div class="nav-btn-title">4. Payments</div>
            <div class="nav-btn-sub">Treasury verification</div>
          </div>
          <span class="nav-badge bg-primary"><?= $pendingPaymentsCount; ?></span>
        </div>
      </div>

      <div class="col">
        <div class="view-selector-btn" id="btnTabAudit" onclick="switchView('audit')">
          <div>
            <div class="nav-btn-title">5. Audit Logs</div>
            <div class="nav-btn-sub">Admin activity history</div>
          </div>
          <span class="nav-badge bg-info text-dark"><?= count($auditLogs); ?></span>
        </div>
      </div>
    </div>

    <!-- VIEW 1: REGISTERED USERS ROSTER -->
    <div id="viewRoster" class="soc-panel">
      <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <div>
          <div class="panel-header-title">Approved Motorist Roster</div>
          <p class="text-muted small mb-0">Authorized motorists with active campus passes</p>
        </div>
        <input type="text" class="search-input" id="searchRoster" placeholder="Search registered users..." onkeyup="filterTable('searchRoster', 'tableRoster')">
      </div>

      <div class="table-responsive">
        <table class="table-soc align-middle" id="tableRoster">
          <thead>
            <tr>
              <th>USER IDENTITY</th>
              <th>PLATE / ROLE</th>
              <th>OWNERSHIP</th>
              <th>CREDENTIALS</th>
              <th>SECURITY STATE</th>
              <th class="text-end">ACTIONS</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($registeredRoster)): ?>
            <tr>
              <td colspan="6" class="text-center py-4 text-muted font-monospace">No registered users currently approved in the system.</td>
            </tr>
            <?php else: ?>
              <?php foreach ($registeredRoster as $u): ?>
              <tr>
                <td>
                  <div class="fw-bold text-white"><?= htmlspecialchars($u['full_name']); ?></div>
                  <div class="text-muted small font-monospace"><?= htmlspecialchars($u['email']); ?></div>
                  <span class="badge bg-secondary font-monospace" style="font-size:0.7rem;">ID: <?= htmlspecialchars($u['school_id'] ? $u['school_id'] : 'N/A'); ?></span>
                </td>
                <td>
                  <span class="badge bg-dark border border-secondary text-warning font-monospace px-2 py-1 fs-6">
                    <?= htmlspecialchars($u['plate_number'] ? $u['plate_number'] : 'NO-PLATE'); ?>
                  </span>
                  <div class="mt-1">
                    <span class="badge <?= $u['role'] === 'Employee' ? 'bg-success' : 'bg-info text-dark'; ?>">
                      <?= htmlspecialchars($u['role']); ?>
                    </span>
                    <span class="text-muted small font-monospace ms-1"><?= htmlspecialchars($u['license_type'] ? $u['license_type'] : 'Non-Pro'); ?></span>
                  </div>
                </td>
                <td>
                  <span class="badge <?= (isset($u['vehicle_ownership']) && $u['vehicle_ownership'] === 'Authorized User / Borrowed') ? 'bg-warning text-dark' : 'bg-light text-dark'; ?> font-monospace">
                    <?= htmlspecialchars(isset($u['vehicle_ownership']) && $u['vehicle_ownership'] ? $u['vehicle_ownership'] : 'Registered Owner'); ?>
                  </span>
                </td>
                <td>
                  <div class="d-flex flex-wrap gap-1">
                    <?php if (!empty($u['id_file_path'])): ?>
                      <a href="uploads/permits/<?= urlencode($u['id_file_path']); ?>" target="_blank" class="doc-link">ID</a>
                    <?php endif; ?>
                    <?php if (!empty($u['cor_file_path'])): ?>
                      <a href="uploads/permits/<?= urlencode($u['cor_file_path']); ?>" target="_blank" class="doc-link">COR</a>
                    <?php endif; ?>
                    <?php if (!empty($u['orcr_file_path'])): ?>
                      <a href="uploads/permits/<?= urlencode($u['orcr_file_path']); ?>" target="_blank" class="doc-link">OR/CR</a>
                    <?php endif; ?>
                    <?php if (!empty($u['auth_letter_path'])): ?>
                      <a href="uploads/permits/<?= urlencode($u['auth_letter_path']); ?>" target="_blank" class="doc-link">AUTH</a>
                    <?php endif; ?>
                  </div>
                </td>
                <td>
                  <?php if (!empty($u['is_locked'])): ?>
                    <span class="badge bg-danger font-monospace">LOCKED (3 STRIKES)</span>
                  <?php else: ?>
                    <span class="badge bg-success bg-opacity-25 text-success border border-success font-monospace">AUTHORIZED</span>
                  <?php endif; ?>
                  <div class="text-muted small font-monospace mt-1">Strikes: <?= intval($u['failed_attempts']); ?>/3</div>
                </td>
                <td class="text-end">
                  <?php if (!empty($u['is_locked'])): ?>
                    <button class="btn btn-outline-gold btn-sm" onclick="promptStepUpMfa(<?= $u['id']; ?>, 'unlock', 'Clear 3-Strike Account Lockout')">Clear Lockout</button>
                  <?php endif; ?>
                  <button class="btn btn-sm btn-outline-danger ms-1 font-monospace" style="font-size:0.75rem;" onclick="setPermitStatus(<?= $u['id']; ?>, 'Pending')">Revoke</button>
                </td>
              </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <!-- VIEW 2: CURRENTLY ON CAMPUS RIGHT NOW -->
    <div id="viewCampus" class="soc-panel d-none">
      <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <div>
          <div class="panel-header-title text-success">Vehicles Currently On Campus</div>
          <p class="text-muted small mb-0">Vehicles currently checked in inside university parking bays</p>
        </div>
        <input type="text" class="search-input" id="searchCampus" placeholder="Search on-campus vehicles..." onkeyup="filterTable('searchCampus', 'tableCampus')">
      </div>

      <div class="table-responsive">
        <table class="table-soc align-middle" id="tableCampus">
          <thead>
            <tr>
              <th>PLATE NUMBER</th>
              <th>DRIVER NAME</th>
              <th>ROLE</th>
              <th>ZONE OCCUPIED</th>
              <th>ENTRY TIMESTAMP</th>
              <th class="text-end">ACTIONS</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($onCampusUsers)): ?>
            <tr>
              <td colspan="6" class="text-center py-4 text-muted font-monospace">No vehicles currently checked in inside campus bays.</td>
            </tr>
            <?php else: ?>
              <?php foreach ($onCampusUsers as $u): ?>
              <tr>
                <td>
                  <span class="badge bg-dark border border-warning text-warning font-monospace px-2 py-1 fs-6">
                    <?= htmlspecialchars($u['plate_number']); ?>
                  </span>
                </td>
                <td class="fw-bold text-white"><?= htmlspecialchars($u['full_name']); ?></td>
                <td>
                  <span class="badge <?= $u['role'] === 'Employee' ? 'bg-success' : 'bg-info text-dark'; ?>">
                    <?= htmlspecialchars($u['role']); ?>
                  </span>
                </td>
                <td class="font-monospace text-light"><?= htmlspecialchars(isset($u['campus_zone']) && $u['campus_zone'] ? $u['campus_zone'] : 'Outdoor Parking'); ?></td>
                <td class="font-monospace text-white-50 small"><?= htmlspecialchars(isset($u['last_entry_time']) && $u['last_entry_time'] ? $u['last_entry_time'] : date('Y-m-d H:i:s')); ?></td>
                <td class="text-end">
                  <button class="btn btn-sm btn-outline-warning font-monospace" style="font-size:0.75rem;" onclick="checkOutVehicle(<?= $u['id']; ?>)">
                    Manual Check-Out
                  </button>
                </td>
              </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <!-- VIEW 3: PERMIT APPLICATIONS & DOCUMENT VERIFICATION DESK -->
    <div id="viewApps" class="soc-panel d-none">
      <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <div>
          <div class="panel-header-title text-warning">Permit Applications &amp; Document Review</div>
          <p class="text-muted small mb-0">Inspect driver submissions, verify certificates, and authorize permits</p>
        </div>
        <input type="text" class="search-input" id="searchApps" placeholder="Search applications..." onkeyup="filterTable('searchApps', 'tableApps')">
      </div>

      <div class="table-responsive">
        <table class="table-soc align-middle" id="tableApps">
          <thead>
            <tr>
              <th>APPLICANT INFO</th>
              <th>REQUESTED PLATE</th>
              <th>OWNERSHIP STATUS</th>
              <th>UPLOADED CREDENTIALS</th>
              <th>CURRENT STATUS</th>
              <th class="text-end">VERIFICATION DECISION</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($applications)): ?>
            <tr>
              <td colspan="6" class="text-center py-4 text-muted font-monospace">No pending applications at this time.</td>
            </tr>
            <?php else: ?>
              <?php foreach ($applications as $u): ?>
              <tr>
                <td>
                  <div class="fw-bold text-white"><?= htmlspecialchars($u['full_name']); ?></div>
                  <div class="text-muted small font-monospace"><?= htmlspecialchars($u['email']); ?></div>
                  <span class="badge bg-secondary font-monospace" style="font-size:0.7rem;">ID: <?= htmlspecialchars($u['school_id'] ? $u['school_id'] : 'N/A'); ?></span>
                </td>
                <td>
                  <span class="badge bg-dark border border-secondary text-warning font-monospace px-2 py-1 fs-6">
                    <?= htmlspecialchars($u['plate_number'] ? $u['plate_number'] : 'N/A'); ?>
                  </span>
                  <div class="text-muted small font-monospace mt-1"><?= htmlspecialchars($u['license_type'] ? $u['license_type'] : 'Non-Pro'); ?></div>
                </td>
                <td>
                  <span class="badge <?= (isset($u['vehicle_ownership']) && $u['vehicle_ownership'] === 'Authorized User / Borrowed') ? 'bg-warning text-dark' : 'bg-light text-dark'; ?> font-monospace">
                    <?= htmlspecialchars(isset($u['vehicle_ownership']) && $u['vehicle_ownership'] ? $u['vehicle_ownership'] : 'Registered Owner'); ?>
                  </span>
                </td>
                <td>
                  <div class="d-flex flex-column gap-1">
                    <div>
                      <?php if (!empty($u['id_file_path'])): ?>
                        <a href="uploads/permits/<?= urlencode($u['id_file_path']); ?>" target="_blank" class="doc-link">View School ID</a>
                      <?php else: ?>
                        <span class="doc-missing">Missing ID</span>
                      <?php endif; ?>

                      <?php if (!empty($u['cor_file_path'])): ?>
                        <a href="uploads/permits/<?= urlencode($u['cor_file_path']); ?>" target="_blank" class="doc-link ms-1">View COR</a>
                      <?php else: ?>
                        <span class="doc-missing ms-1">Missing COR</span>
                      <?php endif; ?>
                    </div>

                    <div>
                      <?php if (!empty($u['orcr_file_path'])): ?>
                        <a href="uploads/permits/<?= urlencode($u['orcr_file_path']); ?>" target="_blank" class="doc-link">View OR/CR</a>
                      <?php else: ?>
                        <span class="doc-missing">Missing OR/CR</span>
                      <?php endif; ?>

                      <?php if (!empty($u['auth_letter_path'])): ?>
                        <a href="uploads/permits/<?= urlencode($u['auth_letter_path']); ?>" target="_blank" class="doc-link ms-1">Auth Letter</a>
                      <?php endif; ?>
                    </div>
                  </div>
                </td>
                <td>
                  <?php if (isset($u['permit_status']) && $u['permit_status'] === 'Rejected'): ?>
                    <span class="badge bg-danger font-monospace">REJECTED</span>
                  <?php else: ?>
                    <span class="badge bg-warning text-dark font-monospace">PENDING REVIEW</span>
                  <?php endif; ?>
                </td>
                <td class="text-end">
                  <div class="d-flex justify-content-end gap-1">
                    <button class="btn btn-sm btn-gold" onclick="setPermitStatus(<?= $u['id']; ?>, 'Approved')">Approve &amp; Authorize</button>
                    <button class="btn btn-sm btn-outline-danger font-monospace" style="font-size:0.75rem;" onclick="setPermitStatus(<?= $u['id']; ?>, 'Rejected')">Reject</button>
                    <?php if (isset($u['permit_status']) && $u['permit_status'] === 'Rejected'): ?>
                      <button class="btn btn-sm btn-delete-record" onclick="promptStepUpMfa(<?= $u['id']; ?>, 'delete', 'Delete Rejected Application & Documents')">Delete</button>
                    <?php endif; ?>
                  </div>
                </td>
              </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <!-- VIEW 4: TREASURY PAYMENT VERIFICATION DESK -->
    <div id="viewPayments" class="soc-panel d-none">
      <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <div>
          <div class="panel-header-title text-info">Campus Treasury &amp; Payment Verification</div>
          <p class="text-muted small mb-0">Verify GCash, Maya, and QR Ph payment references to unlock motorist QR passes</p>
        </div>
        <input type="text" class="search-input" id="searchPayments" placeholder="Search reference or plate..." onkeyup="filterTable('searchPayments', 'tablePayments')">
      </div>

      <div class="table-responsive">
        <table class="table-soc align-middle" id="tablePayments">
          <thead>
            <tr>
              <th>MOTORIST / PLATE</th>
              <th>CHANNEL</th>
              <th>SENDER ACCOUNT</th>
              <th>REFERENCE NO.</th>
              <th>AMOUNT</th>
              <th>STATUS</th>
              <th class="text-end">TREASURY ACTION</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($paymentRecords)): ?>
            <tr>
              <td colspan="7" class="text-center py-4 text-muted font-monospace">No payment receipts submitted yet.</td>
            </tr>
            <?php else: ?>
              <?php foreach ($paymentRecords as $p): ?>
              <tr>
                <td>
                  <div class="fw-bold text-white"><?= htmlspecialchars($p['full_name']); ?></div>
                  <div class="d-flex align-items-center gap-2 mt-1">
                    <span class="badge bg-dark border border-warning text-warning font-monospace"><?= htmlspecialchars($p['plate_number']); ?></span>
                    <span class="badge <?= $p['role'] === 'Employee' ? 'bg-success' : 'bg-info text-dark'; ?>"><?= htmlspecialchars($p['role']); ?></span>
                  </div>
                </td>
                <td>
                  <span class="badge bg-primary font-monospace"><?= strtoupper(htmlspecialchars($p['payment_method'])); ?></span>
                  <div class="text-muted small font-monospace mt-1"><?= htmlspecialchars($p['created_at']); ?></div>
                </td>
                <td class="font-monospace text-light"><?= htmlspecialchars($p['sender_account']); ?></td>
                <td>
                  <span class="font-monospace fw-bold text-warning"><?= htmlspecialchars($p['reference_number']); ?></span>
                </td>
                <td class="font-monospace fw-bold text-white">PHP <?= number_format((float)$p['amount'], 2); ?></td>
                <td>
                  <?php if ($p['status'] === 'Paid'): ?>
                    <span class="badge bg-success font-monospace">VERIFIED - PAID</span>
                  <?php elseif ($p['status'] === 'Rejected'): ?>
                    <span class="badge bg-danger font-monospace">REJECTED</span>
                  <?php else: ?>
                    <span class="badge bg-warning text-dark font-monospace">PENDING REVIEW</span>
                  <?php endif; ?>
                </td>
                <td class="text-end">
                  <?php if ($p['status'] === 'Pending'): ?>
                    <div class="d-flex justify-content-end gap-1">
                      <button class="btn btn-sm btn-gold" onclick="verifyPayment(<?= $p['id']; ?>, 'Paid', '<?= htmlspecialchars($p['reference_number'], ENT_QUOTES); ?>')">
                        Verify &amp; Unlock QR
                      </button>
                      <button class="btn btn-sm btn-outline-danger font-monospace" style="font-size:0.75rem;" onclick="verifyPayment(<?= $p['id']; ?>, 'Rejected', '<?= htmlspecialchars($p['reference_number'], ENT_QUOTES); ?>')">
                        Reject
                      </button>
                    </div>
                  <?php else: ?>
                    <span class="text-muted small font-monospace">Processed</span>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <!-- VIEW 5: ADMIN AUDIT LOGS -->
    <div id="viewAudit" class="soc-panel d-none">
      <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
          <div class="panel-header-title text-info">Administrator Activity Log</div>
          <p class="text-muted small mb-0">Audit log tracking administrative approvals, overrides, and payment verifications</p>
        </div>
        <span class="badge bg-secondary font-monospace">AUDIT TRAIL</span>
      </div>

      <div class="table-responsive">
        <table class="table-soc align-middle">
          <thead>
            <tr>
              <th>TIMESTAMP</th>
              <th>OPERATOR</th>
              <th>ACTION</th>
              <th>TARGET PLATE</th>
              <th>DETAILS</th>
              <th>IP ADDRESS</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($auditLogs)): ?>
            <tr>
              <td colspan="6" class="text-center py-4 text-muted font-monospace">No administrative audit records logged yet.</td>
            </tr>
            <?php else: ?>
              <?php foreach ($auditLogs as $a): ?>
              <tr>
                <td class="font-monospace text-white-50 small"><?= htmlspecialchars($a['created_at']); ?></td>
                <td class="fw-bold text-white small"><?= htmlspecialchars($a['admin_email']); ?></td>
                <td>
                  <span class="badge bg-dark border border-info text-info font-monospace" style="font-size: 0.72rem;">
                    <?= htmlspecialchars($a['action_type']); ?>
                  </span>
                </td>
                <td>
                  <span class="badge bg-dark border border-warning text-warning font-monospace">
                    <?= htmlspecialchars($a['target_plate'] ?: 'N/A'); ?>
                  </span>
                </td>
                <td class="small text-light"><?= htmlspecialchars($a['details'] ?: 'No details provided.'); ?></td>
                <td class="font-monospace text-white-50 small"><?= htmlspecialchars($a['ip_address']); ?></td>
              </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Recent Gate Access Logs -->
    <div class="soc-panel">
      <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
          <div class="panel-header-title">Recent Gate Entry &amp; Exit Logs</div>
          <p class="text-muted small mb-0">Live barrier scan logs recorded at university gates</p>
        </div>
        <span class="badge bg-secondary font-monospace">GATE LOGS</span>
      </div>

      <div class="table-responsive">
        <table class="table-soc align-middle">
          <thead>
            <tr>
              <th>TIMESTAMP</th>
              <th>PLATE NUMBER</th>
              <th>ROLE</th>
              <th>GATE ZONE</th>
              <th>STATUS</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($traversalLogs)): ?>
            <tr>
              <td colspan="5" class="text-center py-4 text-muted font-monospace">No gate scan events logged yet.</td>
            </tr>
            <?php else: ?>
              <?php foreach ($traversalLogs as $l): ?>
              <tr>
                <td class="font-monospace text-white-50 small"><?= htmlspecialchars($l['timestamp']); ?></td>
                <td><span class="font-monospace fw-bold text-warning"><?= htmlspecialchars($l['plate_number']); ?></span></td>
                <td><span class="badge bg-secondary"><?= htmlspecialchars($l['role']); ?></span></td>
                <td class="font-monospace text-light"><?= htmlspecialchars($l['zone']); ?></td>
                <td>
                  <?php if (strpos($l['status'], 'DENIED') !== false || strpos($l['status'], 'LOCKDOWN') !== false): ?>
                    <span class="badge bg-danger font-monospace"><?= htmlspecialchars($l['status']); ?></span>
                  <?php else: ?>
                    <span class="badge bg-success font-monospace"><?= htmlspecialchars($l['status']); ?></span>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

  </main>

  <!-- Step-Up MFA Challenge Modal -->
  <div id="hgStepUpModal" class="hg-modal-backdrop d-none">
    <div class="hg-modal-box">
      <div class="d-flex align-items-center gap-2 mb-2">
        <span class="badge bg-danger font-monospace">ADMIN VERIFICATION</span>
        <h5 class="mb-0 fw-bold" style="font-family: 'Outfit', sans-serif; color: var(--accent-gold);">Confirm Action</h5>
      </div>
      <p class="small text-white-50 mt-1 mb-3" id="stepUpDirectiveDesc">Enter your 6-digit verification code to confirm this action.</p>

      <div id="stepUpAlert" class="alert alert-danger py-2 px-3 small d-none mb-3"></div>

      <div id="stepUpDispatchBox" class="text-center mb-3">
        <p class="small text-white mb-3">Send a 6-digit verification code to <strong class="text-warning"><?= htmlspecialchars($admin['email']); ?></strong> to proceed.</p>
        <button class="btn btn-gold w-100" id="btnSendStepUpCode">Send Verification Code</button>
      </div>

      <div id="stepUpInputBox" class="d-none">
        <div class="mb-3 text-center">
          <label class="small text-white-50 mb-2">Enter 6-Digit Verification Code</label>
          <input type="text" id="stepUpCodeInput" class="form-control otp-admin-input mx-auto" maxlength="6" pattern="\d{6}" placeholder="000000">
        </div>
        <button class="btn btn-danger w-100 mb-2" id="btnConfirmStepUpDirective">Verify &amp; Proceed</button>
      </div>

      <div class="text-center mt-3">
        <button class="btn btn-sm btn-outline-secondary text-white-50 font-monospace px-3" id="btnCancelStepUp">Cancel</button>
      </div>
    </div>
  </div>

  <!-- Standard Confirmation Dialog Modal -->
  <div id="hgConfirmModal" class="hg-modal-backdrop d-none">
    <div class="hg-modal-box">
      <div class="d-flex align-items-center gap-2 mb-2">
        <span class="badge bg-warning text-dark font-monospace">CONFIRMATION</span>
        <h5 class="mb-0 fw-bold" style="font-family: 'Outfit', sans-serif; color: var(--accent-gold);" id="hgModalTitle">Confirm Action</h5>
      </div>
      <p class="small text-white-50 mt-2 mb-4" id="hgModalMessage">Are you sure you want to perform this operation?</p>
      <div class="d-flex justify-content-end gap-2">
        <button class="btn btn-sm btn-outline-secondary text-white font-monospace px-3" id="hgModalCancel">Cancel</button>
        <button class="btn btn-sm btn-gold font-monospace px-3" id="hgModalConfirm">Proceed</button>
      </div>
    </div>
  </div>

  <script>
    const csrfToken = document.getElementById('adminCsrfToken').value;

    function showHeronGateConfirm(title, message, isDestructive = false) {
      return new Promise((resolve) => {
        const modal = document.getElementById('hgConfirmModal');
        const titleEl = document.getElementById('hgModalTitle');
        const msgEl = document.getElementById('hgModalMessage');
        const confirmBtn = document.getElementById('hgModalConfirm');
        const cancelBtn = document.getElementById('hgModalCancel');

        titleEl.textContent = title;
        msgEl.textContent = message;

        if (isDestructive) {
          confirmBtn.className = 'btn btn-sm btn-danger font-monospace px-3';
          confirmBtn.textContent = 'Confirm Reject';
        } else {
          confirmBtn.className = 'btn btn-sm btn-gold font-monospace px-3';
          confirmBtn.textContent = 'Proceed';
        }

        modal.classList.remove('d-none');

        const cleanup = (result) => {
          modal.classList.add('d-none');
          confirmBtn.onclick = null;
          cancelBtn.onclick = null;
          resolve(result);
        };

        confirmBtn.onclick = () => cleanup(true);
        cancelBtn.onclick = () => cleanup(false);
      });
    }

    let pendingStepUpContext = null;

    function promptStepUpMfa(userId, directiveType, directiveName) {
      pendingStepUpContext = { userId, directiveType, directiveName };

      const modal = document.getElementById('hgStepUpModal');
      const desc = document.getElementById('stepUpDirectiveDesc');
      const dispatchBox = document.getElementById('stepUpDispatchBox');
      const inputBox = document.getElementById('stepUpInputBox');
      const alertBox = document.getElementById('stepUpAlert');
      const codeInput = document.getElementById('stepUpCodeInput');

      desc.textContent = `Action: ${directiveName}`;
      alertBox.classList.add('d-none');
      dispatchBox.classList.remove('d-none');
      inputBox.classList.add('d-none');
      codeInput.value = '';

      modal.classList.remove('d-none');
    }

    document.getElementById('btnCancelStepUp').onclick = () => {
      document.getElementById('hgStepUpModal').classList.add('d-none');
      pendingStepUpContext = null;
    };

    document.getElementById('btnSendStepUpCode').onclick = async () => {
      const btn = document.getElementById('btnSendStepUpCode');
      const alertBox = document.getElementById('stepUpAlert');
      btn.disabled = true;
      btn.textContent = 'Sending Verification Code...';

      try {
        const res = await fetch('admin_dashboard.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            action: 'request_stepup_otp',
            directive: pendingStepUpContext.directiveName,
            csrf_token: csrfToken
          })
        });
        const data = await res.json();

        if (data.success) {
          document.getElementById('stepUpDispatchBox').classList.add('d-none');
          document.getElementById('stepUpInputBox').classList.remove('d-none');
          document.getElementById('stepUpCodeInput').focus();
        } else {
          alertBox.textContent = data.message;
          alertBox.classList.remove('d-none');
        }
      } catch (err) {
        alertBox.textContent = 'Email dispatch failed. Check network connection.';
        alertBox.classList.remove('d-none');
      } finally {
        btn.disabled = false;
        btn.textContent = 'Send Verification Code';
      }
    };

    document.getElementById('btnConfirmStepUpDirective').onclick = async () => {
      const btn = document.getElementById('btnConfirmStepUpDirective');
      const alertBox = document.getElementById('stepUpAlert');
      const code = document.getElementById('stepUpCodeInput').value.trim();

      if (code.length !== 6) {
        alertBox.textContent = 'Please enter a valid 6-digit code.';
        alertBox.classList.remove('d-none');
        return;
      }

      btn.disabled = true;
      btn.textContent = 'Verifying...';

      let actionName = '';
      if (pendingStepUpContext.directiveType === 'delete') {
        actionName = 'delete_application';
      } else if (pendingStepUpContext.directiveType === 'unlock') {
        actionName = 'admin_unlock_user';
      }

      try {
        const res = await fetch('admin_dashboard.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            action: actionName,
            user_id: pendingStepUpContext.userId,
            stepup_otp: code,
            csrf_token: csrfToken
          })
        });
        const data = await res.json();

        if (data.success) {
          window.location.reload();
        } else {
          alertBox.textContent = data.message;
          alertBox.classList.remove('d-none');
        }
      } catch (err) {
        alertBox.textContent = 'Operation failed. Please retry.';
        alertBox.classList.remove('d-none');
      } finally {
        btn.disabled = false;
        btn.textContent = 'Verify & Proceed';
      }
    };

    function switchView(viewName) {
      ['viewRoster', 'viewCampus', 'viewApps', 'viewPayments', 'viewAudit'].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.classList.add('d-none');
      });

      ['btnTabRoster', 'btnTabCampus', 'btnTabApps', 'btnTabPayments', 'btnTabAudit'].forEach(id => {
        const btn = document.getElementById(id);
        if (btn) btn.classList.remove('active');
      });

      const map = {
        roster:   ['viewRoster', 'btnTabRoster'],
        campus:   ['viewCampus', 'btnTabCampus'],
        apps:     ['viewApps', 'btnTabApps'],
        payments: ['viewPayments', 'btnTabPayments'],
        audit:    ['viewAudit', 'btnTabAudit']
      };

      if (map[viewName]) {
        document.getElementById(map[viewName][0]).classList.remove('d-none');
        document.getElementById(map[viewName][1]).classList.add('active');
      }
    }

    function filterTable(inputId, tableId) {
      const filter = document.getElementById(inputId).value.toLowerCase();
      const rows = document.getElementById(tableId).querySelectorAll('tbody tr');
      rows.forEach(function(row) {
        row.style.display = row.innerText.toLowerCase().indexOf(filter) > -1 ? '' : 'none';
      });
    }

    async function setPermitStatus(userId, status) {
      const ok = await showHeronGateConfirm(
        'Update Permit Status',
        `Are you sure you want to mark this permit application as ${status}? An automated email will notify the applicant.`
      );
      if (!ok) return;

      const res = await fetch('admin_dashboard.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'update_permit_status', user_id: userId, status: status, csrf_token: csrfToken })
      });
      const data = await res.json();
      if (data.success) {
        window.location.reload();
      } else {
        alert(data.message || 'Operation failed.');
      }
    }

    async function verifyPayment(paymentId, decision, refNumber) {
      const isReject = decision === 'Rejected';
      const ok = await showHeronGateConfirm(
        isReject ? 'Reject Payment Receipt' : 'Verify Payment Receipt',
        isReject
          ? `Reject reference ${refNumber}? The motorist will need to submit a valid payment receipt.`
          : `Confirm receipt of payment for reference ${refNumber}? This will immediately activate the motorist's campus QR pass.`,
        isReject
      );
      if (!ok) return;

      const res = await fetch('admin_dashboard.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'verify_payment', payment_id: paymentId, decision: decision, csrf_token: csrfToken })
      });
      const data = await res.json();
      if (data.success) {
        window.location.reload();
      } else {
        alert(data.message || 'Verification failed.');
      }
    }

    async function checkOutVehicle(userId) {
      const ok = await showHeronGateConfirm(
        'Manual Vehicle Check-Out',
        'Confirm vehicle exit and check-out from campus parking grounds?'
      );
      if (!ok) return;

      const res = await fetch('admin_dashboard.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'check_out_vehicle', user_id: userId, csrf_token: csrfToken })
      });
      const data = await res.json();
      if (data.success) {
        window.location.reload();
      }
    }
  </script>
</body>
</html>