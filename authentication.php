<?php
// authentication.php - HeronGate Motorist Authentication & Permit Enrollment
require_once 'config.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/PHPMailer/Exception.php';
require_once __DIR__ . '/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/PHPMailer/SMTP.php';

$mode = isset($_GET['mode']) ? $_GET['mode'] : 'login';
$selectedRole = isset($_GET['role']) ? $_GET['role'] : 'Student';
$incomingToken = isset($_GET['token']) ? trim($_GET['token']) : '';
if (!empty($incomingToken)) {
    $mode = 'forgot';
}

$pdo = getDB();

// 1. Role Guard
if ($selectedRole === 'Admin') {
    header("Location: admin_login.php");
    exit;
}

// 2. Google OAuth 2.0 Handler
if (isset($_GET['code'])) {
    $code = $_GET['code'];
    $roleFromState = isset($_GET['state']) ? $_GET['state'] : 'Student';

    $tokenUrl = 'https://oauth2.googleapis.com/token';
    $postData = [
        'code'          => $code,
        'client_id'     => GOOGLE_CLIENT_ID,
        'client_secret' => GOOGLE_CLIENT_SECRET,
        'redirect_uri'  => GOOGLE_REDIRECT_URI,
        'grant_type'    => 'authorization_code'
    ];

    $ch = curl_init($tokenUrl);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postData));
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    $tokenResponse = curl_exec($ch);
    curl_close($ch);

    $tokenData = json_decode($tokenResponse, true);

    if (isset($tokenData['access_token'])) {
        $userInfoUrl = 'https://www.googleapis.com/oauth2/v3/userinfo?access_token=' . urlencode($tokenData['access_token']);
        $ch = curl_init($userInfoUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        $userResponse = curl_exec($ch);
        curl_close($ch);

        $googleProfile = json_decode($userResponse, true);
        $googleEmail = isset($googleProfile['email']) ? strtolower(trim($googleProfile['email'])) : '';
        $googleName  = isset($googleProfile['name']) ? $googleProfile['name'] : 'UMak Motorist';

        if (!str_ends_with($googleEmail, '@umak.edu.ph')) {
            die("<div style='background:#0a091e;color:#ff5555;padding:50px;font-family:sans-serif;text-align:center;'>
                    <h2>Access Denied: Institutional Domain Required</h2>
                    <p style='color:#cbd5e1;'>You signed in as <strong>" . htmlspecialchars($googleEmail) . "</strong>.</p>
                    <p style='color:#f5b041;'>Only official <strong>@umak.edu.ph</strong> accounts are permitted to access HeronGate.</p>
                    <br><a href='logout.php' style='color:#0a091e;background:#e5a93c;font-weight:bold;padding:10px 20px;text-decoration:none;border-radius:8px;'>Try Again</a>
                 </div>");
        }

        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
        $stmt->execute([$googleEmail]);
        $user = $stmt->fetch();

        if (!$user) {
            $defaultPlate = ($roleFromState === 'Employee') ? 'EMP-PENDING' : 'STU-PENDING';
            $stmt = $pdo->prepare("
                INSERT INTO users (full_name, email, plate_number, role, permit_status, password_hash, failed_attempts, is_locked) 
                VALUES (?, ?, ?, ?, 'Pending', 'GOOGLE_SSO_VERIFIED', 0, 0)
            ");
            $stmt->execute([$googleName, $googleEmail, $defaultPlate, $roleFromState]);

            $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
            $stmt->execute([$googleEmail]);
            $user = $stmt->fetch();
        }

        if (!empty($user['is_locked'])) {
            die("<div style='background:#0a091e;color:#ff5555;padding:50px;font-family:sans-serif;text-align:center;'>
                    <h2>Account Locked</h2>
                    <p style='color:#cbd5e1;'>Your account has been locked due to security policy holds. Contact the Campus Security Office.</p>
                    <br><a href='logout.php' style='color:#0a091e;background:#e5a93c;font-weight:bold;padding:10px 20px;text-decoration:none;border-radius:8px;'>Return</a>
                 </div>");
        }

        $pdo->prepare("UPDATE users SET failed_attempts = 0 WHERE id = ?")->execute([$user['id']]);

        $_SESSION['user'] = [
            'id'    => $user['id'],
            'name'  => $user['full_name'],
            'email' => $user['email'],
            'role'  => $user['role'],
            'plate' => $user['plate_number']
        ];

        $targetDashboard = ($user['role'] === 'Employee') ? 'employee_dashboard.php' : 'student_dashboard.php';
        header("Location: " . $targetDashboard);
        exit;
    } else {
        die("<div style='background:#0a091e;color:#ff5555;padding:50px;font-family:sans-serif;text-align:center;'>
                <h2>Google Authentication Failed</h2>
                <p style='color:#cbd5e1;'>Unable to complete sign-in with Google servers. Check your OAuth configuration and internet connection.</p>
                <br><a href='logout.php' style='color:#0a091e;background:#e5a93c;font-weight:bold;padding:10px 20px;text-decoration:none;border-radius:8px;'>Return to Sign In</a>
             </div>");
    }
}

$googleAuthUrl = "https://accounts.google.com/o/oauth2/v2/auth?" . http_build_query([
    'client_id'     => GOOGLE_CLIENT_ID,
    'redirect_uri'  => GOOGLE_REDIRECT_URI,
    'response_type' => 'code',
    'scope'         => 'openid email profile',
    'state'         => $selectedRole,
    'prompt'        => 'select_account'
]);

// 3. Handle Multipart Form Submissions (Personal Details + Documents)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'signup_multipart') {
    header('Content-Type: application/json');

    $fullName   = trim($_POST['full_name'] ?? '');
    $email      = trim($_POST['email'] ?? '');
    $schoolId   = trim($_POST['school_id'] ?? '');
    $role       = $_POST['role'] ?? 'Student';
    $plate      = strtoupper(trim($_POST['plate_number'] ?? ''));
    $license    = $_POST['license_type'] ?? 'Non-Professional';
    $ownership  = $_POST['vehicle_ownership'] ?? 'Registered Owner';
    $password   = $_POST['password'] ?? '';

    if (empty($_SESSION['verified_registration_email']) || $_SESSION['verified_registration_email'] !== $email) {
        echo json_encode(["success" => false, "message" => "Please complete the 6-digit email verification first."]);
        exit;
    }

    if (empty($fullName) || empty($email) || empty($schoolId) || empty($plate) || empty($password) || empty($license) || empty($ownership)) {
        echo json_encode(["success" => false, "message" => "All fields marked with an asterisk (*) are required."]);
        exit;
    }

    if (strlen($password) < 8 ||
        !preg_match('/[A-Z]/', $password) ||
        !preg_match('/[a-z]/', $password) ||
        !preg_match('/[0-9]/', $password) ||
        !preg_match('/[\W_]/', $password)) {
        echo json_encode(["success" => false, "message" => "Password must meet all 5 security requirements."]);
        exit;
    }

    $uploadDir = __DIR__ . '/uploads/permits/';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
    }

    $saveFile = function($fileKey) use ($uploadDir) {
        if (!isset($_FILES[$fileKey]) || $_FILES[$fileKey]['error'] !== UPLOAD_ERR_OK) {
            return null;
        }
        $allowed = ['pdf', 'jpg', 'jpeg', 'png'];
        $ext = strtolower(pathinfo($_FILES[$fileKey]['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, $allowed)) {
            return false;
        }
        $filename = uniqid($fileKey . '_', true) . '.' . $ext;
        $target = $uploadDir . $filename;
        return move_uploaded_file($_FILES[$fileKey]['tmp_name'], $target) ? $filename : false;
    };

    if (empty($_FILES['file_school_id']['name']) || empty($_FILES['file_cor']['name']) || empty($_FILES['file_orcr']['name'])) {
        echo json_encode(["success" => false, "message" => "School ID, COR, and OR/CR document uploads are required."]);
        exit;
    }

    if ($ownership === 'Authorized User / Borrowed' && empty($_FILES['file_auth_letter']['name'])) {
        echo json_encode(["success" => false, "message" => "An Owner's Authorization Letter is required for borrowed vehicles."]);
        exit;
    }

    $schoolIdFile = $saveFile('file_school_id');
    $corFile      = $saveFile('file_cor');
    $orcrFile     = $saveFile('file_orcr');
    $authFile     = ($ownership === 'Authorized User / Borrowed') ? $saveFile('file_auth_letter') : null;

    if ($schoolIdFile === false || $corFile === false || $orcrFile === false || ($ownership === 'Authorized User / Borrowed' && $authFile === false)) {
        echo json_encode(["success" => false, "message" => "Invalid document format. Allowed file types: PDF, JPG, PNG."]);
        exit;
    }

    try {
        $hash = password_hash($password, PASSWORD_BCRYPT);
        $stmt = $pdo->prepare("
            INSERT INTO users (
                full_name, email, school_id, role, plate_number, 
                license_type, vehicle_ownership, password_hash,
                id_file_path, cor_file_path, orcr_file_path, auth_letter_path,
                permit_status, failed_attempts, is_locked
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending', 0, 0)
        ");
        $stmt->execute([
            $fullName, $email, $schoolId, $role, $plate,
            $license, $ownership, $hash,
            $schoolIdFile, $corFile, $orcrFile, $authFile
        ]);

        $newUserId = $pdo->lastInsertId();

        $_SESSION['user'] = [
            'id'    => $newUserId,
            'name'  => $fullName,
            'email' => $email,
            'role'  => $role,
            'plate' => $plate
        ];

        unset($_SESSION['verified_registration_email']);

        $targetDashboard = ($role === 'Employee') ? 'employee_dashboard.php' : 'student_dashboard.php';

        echo json_encode([
            "success"  => true,
            "redirect" => $targetDashboard,
            "message"  => "Vehicle permit application and documents submitted."
        ]);
    } catch (PDOException $e) {
        echo json_encode(["success" => false, "message" => "This email or School ID is already registered."]);
    }
    exit;
}

// 4. Handle JSON Direct Credentials, MFA & Registration Verification API
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) $input = [];
    $action = $input['action'] ?? '';

    if ($action === 'send_registration_otp') {
        $email = strtolower(trim($input['email'] ?? ''));

        if (empty($email) || !str_ends_with($email, '@umak.edu.ph')) {
            echo json_encode(["success" => false, "message" => "A valid @umak.edu.ph institutional email is required."]);
            exit;
        }

        $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ?");
        $stmt->execute([$email]);
        if ($stmt->fetch()) {
            echo json_encode(["success" => false, "message" => "This UMak email is already registered. Please sign in or reset your password."]);
            exit;
        }

        $regOtp = str_pad(strval(random_int(100000, 999999)), 6, '0', STR_PAD_LEFT);
        $_SESSION['reg_verification'] = [
            'email'  => $email,
            'code'   => $regOtp,
            'expiry' => time() + 300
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

            $mail->setFrom(SMTP_USER, SMTP_FROM_NAME);
            $mail->addAddress($email);
            $mail->isHTML(true);
            $mail->Subject = 'HeronGate Enrollment: Verify Your Email Address';
            $mail->Body    = "
                <div style='font-family: Arial, sans-serif; background-color: #0a091e; color: #ffffff; padding: 30px; border-radius: 12px; border: 2px solid #e5a93c; max-width: 500px;'>
                    <h2 style='color: #e5a93c; margin-top: 0;'>HeronGate Registration Verification</h2>
                    <p>Hello,</p>
                    <p>To continue with your campus vehicle permit registration, enter the 6-digit verification code below:</p>
                    <div style='background-color: #131230; border: 2px dashed #e5a93c; border-radius: 8px; padding: 18px; text-align: center; margin: 25px 0;'>
                        <span style='font-size: 32px; font-weight: bold; letter-spacing: 8px; color: #e5a93c; font-family: monospace;'>{$regOtp}</span>
                    </div>
                    <p style='color: #94a3b8; font-size: 13px;'>This code is valid for <strong>5 minutes</strong>. If you did not request this, please disregard this message.</p>
                </div>
            ";
            $mail->send();

            echo json_encode(["success" => true, "message" => "Verification code sent to " . htmlspecialchars($email)]);
            exit;
        } catch (Exception $e) {
            echo json_encode(["success" => false, "message" => "SMTP Error: Unable to send verification code."]);
            exit;
        }
    }

    if ($action === 'verify_registration_otp') {
        $code = trim($input['code'] ?? '');
        $cached = $_SESSION['reg_verification'] ?? null;

        if (!$cached || time() > $cached['expiry']) {
            echo json_encode(["success" => false, "message" => "Verification code expired. Please request a new code."]);
            exit;
        }

        if ($cached['code'] !== $code) {
            echo json_encode(["success" => false, "message" => "Invalid verification code. Please check your inbox and try again."]);
            exit;
        }

        $_SESSION['verified_registration_email'] = $cached['email'];
        unset($_SESSION['reg_verification']);

        echo json_encode([
            "success" => true, 
            "email"   => $_SESSION['verified_registration_email'],
            "message" => "Institutional email verified. Complete your vehicle details and document uploads below."
        ]);
        exit;
    }

    if ($action === 'login') {
        $email = trim($input['email'] ?? '');
        $password = $input['password'] ?? '';

        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user) {
            echo json_encode(["success" => false, "message" => "Invalid email or password."]);
            exit;
        }

        if (!empty($user['is_locked'])) {
            echo json_encode([
                "success" => false, 
                "message" => "Account locked after 3 failed login attempts. Use 'Forgot Password?' to reset your password and unlock."
            ]);
            exit;
        }

        if (password_verify($password, $user['password_hash'])) {
            $otp = str_pad(strval(random_int(100000, 999999)), 6, '0', STR_PAD_LEFT);
            $expiry = date('Y-m-d H:i:s', strtotime('+5 minutes'));

            $pdo->prepare("UPDATE users SET otp_code = ?, otp_expiry = ? WHERE id = ?")
                ->execute([$otp, $expiry, $user['id']]);

            $_SESSION['mfa_user_id'] = $user['id'];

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

                $mail->setFrom(SMTP_USER, SMTP_FROM_NAME);
                $mail->addAddress($user['email'], $user['full_name']);

                $mail->isHTML(true);
                $mail->Subject = 'HeronGate: Two-Factor Authentication Code';
                $mail->Body    = "
                    <div style='font-family: Arial, sans-serif; background-color: #0a091e; color: #ffffff; padding: 30px; border-radius: 12px; border: 2px solid #e5a93c; max-width: 500px;'>
                        <h2 style='color: #e5a93c; margin-top: 0;'>HeronGate Sign-In Verification</h2>
                        <p>Hello <strong>" . htmlspecialchars($user['full_name']) . "</strong>,</p>
                        <p>A sign-in attempt was initiated for your HeronGate account. Enter the 6-digit code below to continue:</p>
                        <div style='background-color: #131230; border: 2px dashed #e5a93c; border-radius: 8px; padding: 18px; text-align: center; margin: 25px 0;'>
                            <span style='font-size: 32px; font-weight: bold; letter-spacing: 8px; color: #e5a93c; font-family: monospace;'>{$otp}</span>
                        </div>
                        <p style='color: #94a3b8; font-size: 13px;'>This code is valid for <strong>5 minutes</strong>. Do not share this code with anyone.</p>
                        <hr style='border: 0; border-top: 1px solid rgba(229,169,60,0.2); margin: 25px 0;'>
                        <p style='font-size: 12px; color: #64748b;'>If you did not attempt to sign in, please reset your password immediately.</p>
                    </div>
                ";

                $mail->send();

                echo json_encode([
                    "success"     => true,
                    "require_mfa" => true,
                    "email"       => $user['email'],
                    "message"     => "Verification code sent to " . htmlspecialchars($user['email'])
                ]);
                exit;
            } catch (Exception $e) {
                echo json_encode([
                    "success" => false, 
                    "message" => "SMTP Error: Unable to send verification code."
                ]);
                exit;
            }
        } else {
            $attempts = intval($user['failed_attempts']) + 1;
            $locked = ($attempts >= 3) ? 1 : 0;
            $pdo->prepare("UPDATE users SET failed_attempts = ?, is_locked = ? WHERE id = ?")->execute([$attempts, $locked, $user['id']]);

            if ($locked) {
                echo json_encode([
                    "success" => false, 
                    "message" => "Account locked after 3 failed login attempts. Use 'Forgot Password?' or contact the Campus Security Office."
                ]);
            } else {
                echo json_encode([
                    "success" => false, 
                    "message" => "Incorrect password. Attempt " . $attempts . " of 3."
                ]);
            }
            exit;
        }
    }

    if ($action === 'verify_mfa') {
        $otpInput = trim($input['otp'] ?? '');
        $userId = $_SESSION['mfa_user_id'] ?? 0;

        if (empty($userId)) {
            echo json_encode(["success" => false, "message" => "Session expired. Please sign in again."]);
            exit;
        }

        $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $user = $stmt->fetch();

        if (!$user) {
            echo json_encode(["success" => false, "message" => "User record not found."]);
            exit;
        }

        if (empty($user['otp_code']) || $user['otp_code'] !== $otpInput) {
            echo json_encode(["success" => false, "message" => "Invalid 6-digit verification code."]);
            exit;
        }

        if (strtotime($user['otp_expiry']) < time()) {
            echo json_encode(["success" => false, "message" => "Verification code has expired. Please sign in again."]);
            exit;
        }

        $pdo->prepare("UPDATE users SET otp_code = NULL, otp_expiry = NULL, failed_attempts = 0 WHERE id = ?")->execute([$user['id']]);
        unset($_SESSION['mfa_user_id']);

        $_SESSION['user'] = [
            'id'    => $user['id'],
            'name'  => $user['full_name'],
            'email' => $user['email'],
            'role'  => $user['role'],
            'plate' => $user['plate_number']
        ];

        $targetDashboard = ($user['role'] === 'Employee') ? 'employee_dashboard.php' : 'student_dashboard.php';
        echo json_encode(["success" => true, "redirect" => $targetDashboard]);
        exit;
    }

    if ($action === 'forgot_password') {
        $email = trim($input['email'] ?? '');
        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user) {
            echo json_encode(["success" => false, "message" => "Institutional email address not found."]);
            exit;
        }

        $token = encryptToken($email . '|' . time());
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $basePath = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
        $resetUrl = "{$scheme}://{$host}{$basePath}/authentication.php?mode=forgot&token=" . urlencode($token);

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

            $mail->setFrom(SMTP_USER, SMTP_FROM_NAME);
            $mail->addAddress($email, $user['full_name']);

            $mail->isHTML(true);
            $mail->Subject = 'HeronGate: Password Reset Request';
            $mail->Body    = "
                <div style='font-family: Arial, sans-serif; background-color: #0a091e; color: #ffffff; padding: 30px; border-radius: 12px; border: 2px solid #e5a93c;'>
                    <h2 style='color: #e5a93c; margin-top: 0;'>HeronGate Password Reset</h2>
                    <p>Hello <strong>" . htmlspecialchars($user['full_name']) . "</strong>,</p>
                    <p>A request was received to reset the password for your HeronGate vehicle portal account.</p>
                    <p>Click the button below to set a new password and restore account access (valid for <strong>15 minutes</strong>):</p>
                    <div style='margin: 25px 0;'>
                        <a href='{$resetUrl}' style='background-color: #e5a93c; color: #0a091e; padding: 14px 26px; font-weight: bold; text-decoration: none; border-radius: 8px; display: inline-block;'>Reset Password &amp; Unlock Account</a>
                    </div>
                    <p style='color: #94a3b8; font-size: 13px;'>If the button does not work, copy and paste this link into your browser:</p>
                    <p style='color: #94a3b8; font-size: 12px; word-break: break-all;'><a href='{$resetUrl}' style='color: #e5a93c;'>{$resetUrl}</a></p>
                    <hr style='border: 0; border-top: 1px solid rgba(229,169,60,0.2); margin: 25px 0;'>
                    <p style='font-size: 12px; color: #64748b;'>If you did not request this reset, please contact the Campus Security Office.</p>
                </div>
            ";

            $mail->send();
            echo json_encode([
                "success" => true, 
                "message" => "Password reset link sent to your UMak email."
            ]);
            exit;
        } catch (Exception $e) {
            echo json_encode([
                "success" => false, 
                "message" => "SMTP Mailer Error: " . $mail->ErrorInfo
            ]);
            exit;
        }
    }

    if ($action === 'unlock_account') {
        $token = $input['recovery_token'] ?? '';
        $newPass = $input['new_password'] ?? '';

        if (strlen($newPass) < 8 ||
            !preg_match('/[A-Z]/', $newPass) ||
            !preg_match('/[a-z]/', $newPass) ||
            !preg_match('/[0-9]/', $newPass) ||
            !preg_match('/[\W_]/', $newPass)) {
            echo json_encode(["success" => false, "message" => "Password must meet all 5 security requirements below."]);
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
        $stmt = $pdo->prepare("UPDATE users SET password_hash = ?, failed_attempts = 0, is_locked = 0 WHERE email = ?");
        $stmt->execute([$newHash, $email]);

        echo json_encode(["success" => true, "message" => "Password updated and account unlocked. You can now sign in."]);
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>HeronGate | <?= htmlspecialchars($selectedRole); ?> Authentication</title>
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <link rel="icon" type="image/png" href="/heronGate/static/img/herongate-logo.png?v=4">
  <link rel="shortcut icon" type="image/png" href="/heronGate/static/img/herongate-logo.png?v=4">
  
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@500;700&family=Outfit:wght@600;700;800&display=swap" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">

  <style>
    :root {
      --bg-cream: #f9f9f6;
      --indigo-dark: #0a091e;
      --indigo-card: rgba(19, 18, 48, 0.94);
      --accent-gold: #e5a93c;
      --accent-gold-hover: #cf932c;
    }

    * { box-sizing: border-box; }

    html, body {
      background-color: var(--bg-cream) !important;
      background-image: 
        linear-gradient(rgba(249, 249, 246, 0.56), rgba(249, 249, 246, 0.66)),
        url('/heronGate/static/img/umak-background.png') !important;
      background-size: cover !important;
      background-position: center center !important;
      background-repeat: no-repeat !important;
      background-attachment: fixed !important;
      color: #1e1b4b !important;
      font-family: 'Inter', sans-serif !important;
      margin: 0;
      padding: 0;
      min-height: 100vh;
      display: flex;
      flex-direction: column;
      justify-content: center;
      align-items: center;
    }

    .auth-container {
      width: 100%;
      max-width: 760px;
      padding: 30px 20px;
    }

    .auth-card {
      background-color: var(--indigo-card) !important;
      backdrop-filter: blur(12px);
      -webkit-backdrop-filter: blur(12px);
      border: 2px solid rgba(229, 169, 60, 0.32);
      border-top: 6px solid var(--accent-gold);
      border-radius: 26px;
      padding: 48px 44px;
      box-shadow: 0 24px 54px rgba(10, 9, 30, 0.38);
      color: #ffffff;
    }

    .portal-heading {
      font-family: 'Outfit', sans-serif;
      font-size: 2.3rem;
      font-weight: 800;
      color: var(--accent-gold);
      letter-spacing: -0.5px;
      margin-bottom: 6px;
    }

    .form-label-custom {
      color: #f1f5f9 !important;
      font-size: 0.95rem;
      font-weight: 600;
      margin-bottom: 6px;
      display: inline-block;
    }

    .password-wrapper {
      position: relative;
      display: flex;
      align-items: center;
    }

    .form-control-custom, .form-select-custom {
      background-color: #1e1c45 !important;
      border: 2px solid #3d3975 !important;
      color: #ffffff !important;
      font-size: 1.05rem !important;
      padding: 13px 18px !important;
      min-height: 52px !important;
      border-radius: 12px !important;
      transition: all 0.2s ease;
      width: 100%;
    }

    .password-wrapper .form-control-custom {
      padding-right: 48px !important;
    }

    .form-control-custom::placeholder {
      color: #94a3b8 !important;
      font-size: 0.98rem;
    }

    .form-control-custom:focus, .form-select-custom:focus {
      background-color: #242252 !important;
      border-color: var(--accent-gold) !important;
      color: #ffffff !important;
      box-shadow: 0 0 0 4px rgba(229, 169, 60, 0.25) !important;
      outline: none;
    }

    .hg-pass-toggle {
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

    .hg-pass-toggle:hover {
      color: var(--accent-gold);
    }

    .policy-checklist {
      background: rgba(30, 28, 69, 0.65);
      border: 1px solid #3d3975;
      border-radius: 12px;
      padding: 11px 14px;
      margin-top: 10px;
      display: flex;
      flex-direction: column;
      gap: 6px;
    }

    .policy-item {
      font-family: 'Inter', sans-serif;
      font-size: 0.8rem;
      color: #94a3b8;
      display: flex;
      align-items: center;
      gap: 8px;
      transition: color 0.2s ease;
    }

    .policy-item .rule-icon {
      font-family: 'JetBrains Mono', monospace;
      font-size: 0.82rem;
      width: 15px;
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

    .otp-input-box {
      font-family: 'JetBrains Mono', monospace !important;
      font-size: 2.2rem !important;
      letter-spacing: 12px !important;
      text-align: center !important;
      font-weight: 700 !important;
      color: var(--accent-gold) !important;
      background-color: #1e1c45 !important;
      border: 2px solid var(--accent-gold) !important;
    }

    input[type="file"].form-control-custom {
      padding: 10px 14px !important;
      font-size: 0.9rem !important;
    }

    .form-section-title {
      font-family: 'Outfit', sans-serif;
      font-size: 1.15rem;
      font-weight: 700;
      color: var(--accent-gold);
      border-bottom: 1px solid rgba(229, 169, 60, 0.2);
      padding-bottom: 6px;
      margin: 22px 0 16px 0;
    }

    .ownership-toggle-box {
      background: rgba(255, 255, 255, 0.04);
      border: 1.5px solid #3d3975;
      border-radius: 12px;
      padding: 16px 20px;
    }

    .btn-gold {
      background-color: var(--accent-gold) !important;
      color: #0a091e !important;
      font-weight: 700;
      font-size: 1.1rem !important;
      border: none;
      border-radius: 12px;
      padding: 15px 24px;
      min-height: 54px;
      transition: all 0.2s ease;
    }

    .btn-gold:hover {
      background-color: var(--accent-gold-hover) !important;
      color: #000 !important;
      transform: translateY(-2px);
      box-shadow: 0 6px 18px rgba(229, 169, 60, 0.35);
    }

    .btn-umak-sso {
      background-color: #ffffff !important;
      color: #202124 !important;
      font-family: 'Inter', sans-serif;
      font-weight: 600;
      font-size: 1.1rem;
      border: 1.5px solid #dadce0;
      border-radius: 12px;
      padding: 15px 24px;
      min-height: 56px;
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 14px;
      width: 100%;
      text-decoration: none;
      transition: all 0.2s ease-in-out;
    }

    .btn-umak-sso:hover {
      background-color: #f8f9fa !important;
      color: #000000 !important;
      transform: translateY(-2px);
    }

    .divider-box {
      display: flex;
      align-items: center;
      text-align: center;
      margin: 26px 0;
      color: #94a3b8;
      font-size: 0.85rem;
      font-weight: 600;
    }

    .divider-box::before, .divider-box::after {
      content: '';
      flex: 1;
      border-bottom: 1px solid #2f2b60;
    }

    .divider-box:not(:empty)::before { margin-right: 1em; }
    .divider-box:not(:empty)::after { margin-left: 1em; }

    .auth-link-gold {
      color: var(--accent-gold);
      text-decoration: none;
      font-weight: 600;
      font-size: 0.95rem;
    }

    .auth-link-gold:hover { color: #fff; }

    .return-link {
      color: #a4a5b5;
      text-decoration: none;
      font-size: 0.92rem;
    }

    .return-link:hover { color: var(--accent-gold); }

    .badge-role {
      font-size: 0.88rem;
      font-weight: 700;
      padding: 6px 16px;
      border-radius: 50px;
    }

    .email-sent-notice {
      background: rgba(229, 169, 60, 0.08);
      border: 1.5px solid var(--accent-gold);
      border-radius: 16px;
      padding: 24px 20px;
      text-align: center;
    }

    .success-completion-box {
      background: rgba(16, 185, 129, 0.08);
      border: 2px solid #10b981;
      border-radius: 20px;
      padding: 32px 24px;
      text-align: center;
    }
  </style>
</head>
<body>

  <div class="auth-container">
    <div class="auth-card">
      
      <div class="text-center mb-4">
        <img src="/heronGate/static/img/herongate-logo.png?v=4" alt="HeronGate Logo" class="mb-2" style="width: 68px; height: 68px; border-radius: 50%; object-fit: cover; box-shadow: 0 6px 18px rgba(0, 0, 0, 0.35);">
        <h2 class="portal-heading">HeronGate Portal</h2>
        <span class="badge badge-role <?= $selectedRole === 'Employee' ? 'bg-success text-white' : 'bg-info text-dark'; ?>">
          <?= htmlspecialchars($selectedRole); ?> Parking Access
        </span>
      </div>

      <div id="alertBox" class="alert d-none py-3 px-4 small mb-4" role="alert"></div>

      <!-- 1. Sign In Section -->
      <div id="loginSection" class="<?= $mode === 'login' ? '' : 'd-none'; ?>">
        <div class="mb-2">
          <div class="text-white fw-semibold mb-2">Log in using your institutional account:</div>
          <a href="<?= htmlspecialchars($googleAuthUrl); ?>" class="btn-umak-sso">
            <svg width="24" height="24" viewBox="0 0 24 24">
              <path fill="#4285F4" d="M23.745 12.27c0-.7-.06-1.4-.19-2.07H12v4.51h6.6c-.29 1.52-1.14 2.82-2.4 3.68v3.05h3.88c2.27-2.09 3.665-5.17 3.665-9.17z"/>
              <path fill="#34A853" d="M12 24c3.24 0 5.95-1.08 7.93-2.91l-3.88-3.05c-1.08.72-2.45 1.16-4.05 1.16-3.12 0-5.77-2.1-6.72-4.93H1.25v3.15C3.26 21.36 7.33 24 12 24z"/>
              <path fill="#FBBC05" d="M5.28 14.27c-.25-.72-.38-1.49-.38-2.27s.13-1.55.38-2.27V6.58H1.25C.45 8.18 0 10.03 0 12s.45 3.82 1.25 5.42l4.03-3.15z"/>
              <path fill="#EA4335" d="M12 4.75c1.77 0 3.35.61 4.6 1.8l3.42-3.42C17.95 1.19 15.24 0 12 0 7.33 0 3.26 2.64 1.25 6.58l4.03 3.15c.95-2.83 3.6-4.98 6.72-4.98z"/>
            </svg>
            <span>University of Makati</span>
          </a>
        </div>

        <div class="divider-box">OR SIGN IN WITH EMAIL</div>

        <form id="loginForm">
          <div class="mb-3 text-start">
            <label class="form-label form-label-custom">Registered UMak Email</label>
            <input type="email" id="loginEmail" class="form-control form-control-custom" required placeholder="username@umak.edu.ph">
          </div>
          <div class="mb-4 text-start">
            <label class="form-label form-label-custom">Password</label>
            <div class="password-wrapper">
              <input type="password" id="loginPassword" class="form-control form-control-custom" required placeholder="Enter your password">
              <button type="button" class="hg-pass-toggle" data-target="loginPassword" aria-label="Toggle password visibility">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                  <circle cx="12" cy="12" r="3"></circle>
                </svg>
              </button>
            </div>
          </div>
          <button type="submit" id="loginSubmitBtn" class="btn btn-gold w-100 mt-2">Sign In as <?= htmlspecialchars($selectedRole); ?></button>
        </form>

        <div class="d-flex justify-content-between align-items-center mt-4 pt-2 gap-3">
          <a href="#" id="toggleForgot" class="auth-link-gold">Forgot Password?</a>
          <a href="#" id="toggleSignup" class="auth-link-gold">New Vehicle Registration</a>
        </div>
      </div>

      <!-- 1B. Two-Factor Authentication (MFA) Section -->
      <div id="mfaSection" class="d-none">
        <div class="text-center mb-3">
          <div class="form-section-title text-center mt-2 mb-1">Two-Factor Authentication</div>
          <p class="text-white-50 small mb-3">A 6-digit verification code was sent to <strong class="text-white" id="mfaTargetEmail">your email</strong>.</p>
        </div>

        <form id="mfaForm">
          <div class="mb-4 text-center">
            <label class="form-label form-label-custom mb-2">Enter 6-Digit Verification Code</label>
            <input type="text" id="mfaOtpInput" class="form-control form-control-custom otp-input-box" maxlength="6" pattern="\d{6}" placeholder="000000" required autofocus>
            <div class="text-white-50 small mt-2">Code expires in 5 minutes.</div>
          </div>
          <button type="submit" id="mfaSubmitBtn" class="btn btn-gold w-100 mb-3">Verify &amp; Complete Sign In</button>
        </form>

        <div class="text-center mt-3">
          <a href="#" id="cancelMfaBtn" class="auth-link-gold">Back to Sign In</a>
        </div>
      </div>

      <!-- 2. REGISTRATION SECTION -->
      <div id="signupSection" class="<?= $mode === 'signup' ? '' : 'd-none'; ?>">
        
        <!-- STEP 1: Email Pre-Verification Box -->
        <div id="regEmailPreVerifyStep">
          <div class="form-section-title text-center mb-2">Step 1: Institutional Email Verification</div>
          <p class="text-white-50 small text-center mb-4">Verify your University of Makati email address before submitting your vehicle credentials.</p>

          <div id="regEmailInputBlock">
            <div class="mb-4 text-start">
              <label class="form-label form-label-custom">UMak Email Address <span class="text-danger fw-bold">*</span></label>
              <input type="email" id="regPreVerifyEmail" class="form-control form-control-custom" placeholder="name@umak.edu.ph" required>
            </div>
            <button type="button" id="sendRegCodeBtn" class="btn btn-gold w-100 mb-3">Send Verification Code</button>
          </div>

          <div id="regOtpInputBlock" class="d-none">
            <div class="mb-4 text-center">
              <label class="form-label form-label-custom mb-2">Enter 6-Digit Verification Code</label>
              <input type="text" id="regVerifyOtp" class="form-control form-control-custom otp-input-box" maxlength="6" pattern="\d{6}" placeholder="000000">
              <div class="text-white-50 small mt-2">Code valid for 5 minutes.</div>
            </div>
            <button type="button" id="verifyRegCodeBtn" class="btn btn-gold w-100 mb-3">Verify Email &amp; Continue</button>
            <button type="button" id="changeRegEmailBtn" class="btn btn-sm btn-outline-secondary w-100 text-white font-monospace">Change Email Address</button>
          </div>
        </div>

        <!-- STEP 2: Unified Motorist Information & Document Upload Form -->
        <div id="regFullFormStep" class="d-none">
          <div class="text-start mb-3">
            <span class="text-danger fw-bold">*</span> <small class="text-white-50">Indicates required fields.</small>
          </div>

          <form id="detailedSignupForm" enctype="multipart/form-data">
            <input type="hidden" name="action" value="signup_multipart">
            <input type="hidden" name="role" value="<?= htmlspecialchars($selectedRole); ?>">

            <div class="form-section-title">1. Driver Identity &amp; Classification</div>
            <div class="row g-3">
              <div class="col-md-6 text-start">
                <label class="form-label form-label-custom">Full Legal Name <span class="text-danger fw-bold">*</span></label>
                <input type="text" name="full_name" class="form-control form-control-custom" required placeholder="e.g., Juan Dela Cruz">
              </div>
              <div class="col-md-6 text-start">
                <label class="form-label form-label-custom">Institutional UMak Email <span class="text-success fw-bold">(Verified)</span></label>
                <input type="email" name="email" id="lockedRegEmail" class="form-control form-control-custom" readonly style="opacity: 0.8; border-color: #10b981;">
              </div>
              <div class="col-md-6 text-start">
                <label class="form-label form-label-custom">UMak Student / Employee ID <span class="text-danger fw-bold">*</span></label>
                <input type="text" name="school_id" class="form-control form-control-custom font-monospace" required placeholder="e.g., K12151261">
              </div>
              <div class="col-md-6 text-start">
                <label class="form-label form-label-custom">Driver's License Classification <span class="text-danger fw-bold">*</span></label>
                <select name="license_type" class="form-select form-select-custom" required>
                  <option value="Non-Professional">Non-Professional Driver's License</option>
                  <option value="Professional">Professional Driver's License</option>
                </select>
              </div>
            </div>

            <div class="form-section-title">2. Vehicle Information &amp; Ownership</div>
            <div class="row g-3">
              <div class="col-md-6 text-start">
                <label class="form-label form-label-custom">Plate Number / MV File No. <span class="text-danger fw-bold">*</span></label>
                <input type="text" name="plate_number" class="form-control form-control-custom font-monospace" required placeholder="e.g., ABC-1234">
              </div>
              
              <div class="col-md-6 text-start">
                <label class="form-label form-label-custom">Portal Access Password <span class="text-danger fw-bold">*</span></label>
                <div class="input-group">
                  <input type="password" name="password" id="regPassword" class="form-control form-control-custom" required placeholder="Create password" style="border-top-right-radius: 0 !important; border-bottom-right-radius: 0 !important;">
                  <button class="btn" type="button" id="togglePasswordVisibility" style="border: 2px solid #3d3975; border-left: none; background: #1e1c45; color: #94a3b8; border-top-right-radius: 12px; border-bottom-right-radius: 12px;">
                    <svg id="eyeIcon" xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                    </svg>
                  </button>
                </div>
              </div>

              <div class="col-12 text-start">
                <div class="policy-checklist" data-checklist-for="regPassword">
                  <div class="policy-item" data-rule="length"><span class="rule-icon">&#9675;</span> At least 8 characters</div>
                  <div class="policy-item" data-rule="upper"><span class="rule-icon">&#9675;</span> At least 1 uppercase letter (A-Z)</div>
                  <div class="policy-item" data-rule="lower"><span class="rule-icon">&#9675;</span> At least 1 lowercase letter (a-z)</div>
                  <div class="policy-item" data-rule="number"><span class="rule-icon">&#9675;</span> At least 1 number (0-9)</div>
                  <div class="policy-item" data-rule="special"><span class="rule-icon">&#9675;</span> At least 1 special character (!@#$%^&amp;*_)</div>
                </div>
              </div>
            </div>

            <div class="ownership-toggle-box text-start mt-3">
              <label class="form-label form-label-custom text-warning mb-2">Vehicle Ownership Status <span class="text-danger fw-bold">*</span></label>
              <div class="d-flex flex-wrap gap-4">
                <div class="form-check">
                  <input class="form-check-input" type="radio" name="vehicle_ownership" id="ownerRegistered" value="Registered Owner" checked required>
                  <label class="form-check-label text-light small" for="ownerRegistered">
                    <strong>Registered Owner</strong> (Vehicle registered under my name)
                  </label>
                </div>
                <div class="form-check">
                  <input class="form-check-input" type="radio" name="vehicle_ownership" id="ownerBorrowed" value="Authorized User / Borrowed" required>
                  <label class="form-check-label text-light small" for="ownerBorrowed">
                    <strong>Authorized User / Borrowed</strong> (Belongs to parent/guardian/relative)
                  </label>
                </div>
              </div>
            </div>

            <div class="form-section-title">3. Required Verification Documents (PDF/JPG/PNG)</div>
            <div class="row g-3 text-start">
              <div class="col-md-6">
                <label class="form-label form-label-custom">School ID Card <span class="text-danger fw-bold">*</span></label>
                <input type="file" name="file_school_id" class="form-control form-control-custom" accept=".pdf,.jpg,.jpeg,.png" required>
              </div>
              <div class="col-md-6">
                <label class="form-label form-label-custom">Certificate of Registration (COR) <span class="text-danger fw-bold">*</span></label>
                <input type="file" name="file_cor" class="form-control form-control-custom" accept=".pdf,.jpg,.jpeg,.png" required>
              </div>
              <div class="col-md-6">
                <label class="form-label form-label-custom">Vehicle Official Receipt &amp; CR (OR/CR) <span class="text-danger fw-bold">*</span></label>
                <input type="file" name="file_orcr" class="form-control form-control-custom" accept=".pdf,.jpg,.jpeg,.png" required>
              </div>

              <div class="col-md-6 d-none" id="authLetterField">
                <label class="form-label form-label-custom text-warning">
                  Owner's Authorization Letter &amp; Valid ID <span class="text-danger fw-bold">*</span>
                </label>
                <input type="file" name="file_auth_letter" id="authFileInput" class="form-control form-control-custom" accept=".pdf,.jpg,.jpeg,.png">
                <span class="text-white-50" style="font-size: 0.8rem;">Required when the vehicle is registered under another owner's name.</span>
              </div>
            </div>

            <button type="submit" id="submitRegBtn" class="btn btn-gold w-100 mt-4">
              Submit Permit Application &amp; Documents
            </button>
          </form>
        </div>

        <!-- STEP 3: Completion Notice with Direct Redirection -->
        <div id="regSuccessStep" class="success-completion-box d-none">
          <div class="d-inline-flex align-items-center justify-content-center rounded-circle mb-3" style="width: 56px; height: 56px; background: rgba(16, 185, 129, 0.16); color: #10b981;">
            <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
              <polyline points="20 6 9 17 4 12"></polyline>
            </svg>
          </div>
          <h4 class="fw-bold text-white mb-2" style="font-family: 'Outfit', sans-serif;">Registration &amp; Documents Submitted</h4>
          <p class="text-white-50 small mb-4">Proceed to your dashboard to settle the gate pass fee and complete Treasury verification to activate your QR pass.</p>
          <a href="#" id="proceedToDocumentsBtn" class="btn btn-gold px-4 py-3 w-100" style="font-size: 1.05rem;">
            Proceed to Dashboard
          </a>
        </div>

        <div class="text-center mt-4">
          <a href="#" id="backToLoginFromSignup" class="auth-link-gold">Back to Sign In</a>
        </div>
      </div>

      <!-- 3. Account Recovery / Reset Password Section -->
      <div id="forgotSection" class="<?= $mode === 'forgot' ? '' : 'd-none'; ?>">
        <div class="form-section-title mb-3">Forgot Password &amp; Account Recovery</div>

        <?php if (empty($incomingToken)): ?>
          <div id="requestEmailStep">
            <p class="text-white-50 small mb-3">Enter your registered UMak email address to receive a password reset link.</p>
            <div class="mb-4 text-start">
              <label class="form-label form-label-custom">Registered UMak Email <span class="text-danger fw-bold">*</span></label>
              <input type="email" id="recoveryEmail" class="form-control form-control-custom" placeholder="account@umak.edu.ph" required>
            </div>
            <button type="button" id="sendRecoveryBtn" class="btn btn-gold w-100 mb-4">Send Password Reset Link</button>
          </div>

          <div id="emailSentStep" class="email-sent-notice d-none mb-4">
            <h5 class="fw-bold mb-2" style="color: var(--accent-gold);">Check Your Inbox</h5>
            <p class="text-white fw-semibold mb-1">Password reset link sent to your UMak email.</p>
            <p class="text-white-50 small mb-0">Open the email and click the reset button to set a new password.</p>
          </div>
        <?php else: ?>
          <div id="tokenSection">
            <p class="text-white-50 small mb-3">Enter your new password below to restore account access.</p>
            <input type="hidden" id="recoveryToken" value="<?= htmlspecialchars($incomingToken); ?>">
            <div class="mb-4 text-start">
              <label class="form-label form-label-custom">Enter New Password <span class="text-danger fw-bold">*</span></label>
              <div class="password-wrapper">
                <input type="password" id="newPassword" class="form-control form-control-custom" placeholder="Enter new password" required>
                <button type="button" class="hg-pass-toggle" data-target="newPassword" aria-label="Toggle password visibility">
                  <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                    <circle cx="12" cy="12" r="3"></circle>
                  </svg>
                </button>
              </div>
              <div class="policy-checklist" data-checklist-for="newPassword">
                <div class="policy-item" data-rule="length"><span class="rule-icon">&#9675;</span> At least 8 characters</div>
                <div class="policy-item" data-rule="upper"><span class="rule-icon">&#9675;</span> At least 1 uppercase letter (A-Z)</div>
                <div class="policy-item" data-rule="lower"><span class="rule-icon">&#9675;</span> At least 1 lowercase letter (a-z)</div>
                <div class="policy-item" data-rule="number"><span class="rule-icon">&#9675;</span> At least 1 number (0-9)</div>
                <div class="policy-item" data-rule="special"><span class="rule-icon">&#9675;</span> At least 1 special character (!@#$%^&amp;*_)</div>
              </div>
            </div>
            <button type="button" id="unlockBtn" class="btn btn-gold w-100">Set New Password &amp; Unlock Account</button>
          </div>
        <?php endif; ?>

        <div class="text-center mt-4 pt-2">
          <a href="#" id="backToLoginFromForgot" class="auth-link-gold">Back to Sign In</a>
        </div>
      </div>

      <div class="text-center mt-4 pt-3" style="border-top: 1px solid rgba(255, 255, 255, 0.1);">
        <a href="index.php" class="return-link">Return to Main Homepage</a>
      </div>

    </div>
  </div>

  <script src="static/js/authentication.js?v=<?= time(); ?>"></script>
  <script>
    document.addEventListener("DOMContentLoaded", () => {
      const eyeOpenSvg = `<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>`;
      const eyeClosedSvg = `<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>`;

      document.querySelectorAll(".hg-pass-toggle").forEach((btn) => {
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

      document.querySelectorAll(".policy-checklist").forEach((list) => {
        const targetId = list.getAttribute("data-checklist-for");
        const input = document.getElementById(targetId);
        if (!input) return;

        input.addEventListener("input", () => {
          const val = input.value;
          const checks = {
            length: val.length >= 8,
            upper: /[A-Z]/.test(val),
            lower: /[a-z]/.test(val),
            number: /[0-9]/.test(val),
            special: /[\W_]/.test(val)
          };

          Object.entries(checks).forEach(([rule, passed]) => {
            const item = list.querySelector(`[data-rule="${rule}"]`);
            if (!item) return;
            item.classList.toggle("met", passed);
            item.querySelector(".rule-icon").innerHTML = passed ? "&#10003;" : "&#9675;";
          });
        });
      });
    });
  </script>
</body>
</html>