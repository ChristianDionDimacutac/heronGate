<?php
// checkout_gateway.php - HeronGate Local E-Wallet & QR Ph Gateway
require_once 'config.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user']['id'])) {
    header("Location: authentication.php?mode=login&role=Student");
    exit;
}

$pdo = getDB();
$userId = (int)$_SESSION['user']['id'];

$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
$stmt->execute([$userId]);
$user = $stmt->fetch();

if (!$user) {
    session_destroy();
    header("Location: authentication.php?mode=login&role=Student");
    exit;
}

$userRole = trim($user['role'] ?? 'Student');
$isStudent = (strcasecmp($userRole, 'Student') === 0);
$feeAmount = $isStudent ? 100.00 : 150.00;
$formattedFee = number_format($feeAmount, 2);
$returnDashboard = (!$isStudent && file_exists('employee_dashboard.php')) ? 'employee_dashboard.php' : 'student_dashboard.php';

if (($user['permit_status'] ?? 'Pending') === 'Approved') {
    $_SESSION['user']['permit_status'] = 'Approved';
    header("Location: " . $returnDashboard);
    exit;
}

$pendingCheck = $pdo->prepare("SELECT id FROM payments WHERE user_id = ? AND status = 'Pending' LIMIT 1");
$pendingCheck->execute([$userId]);
if ($pendingCheck->fetch()) {
    header("Location: " . $returnDashboard);
    exit;
}

$errorMsg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $method = trim($_POST['payment_method'] ?? 'GCash');
    $userRefInput = strtoupper(trim($_POST['transaction_ref'] ?? ''));
    $senderAccount = trim($_POST['sender_account'] ?? '');

    if (strlen($userRefInput) < 8 || !preg_match('/^[A-Z0-9-]+$/', $userRefInput)) {
        $errorMsg = "Enter a valid e-wallet or InstaPay reference number (at least 8 characters).";
    } elseif (strlen($senderAccount) < 4) {
        $errorMsg = "Enter the sender mobile number or account name used for transfer.";
    } else {
        $dupCheck = $pdo->prepare("SELECT id FROM payments WHERE reference_number = ? LIMIT 1");
        $dupCheck->execute([$userRefInput]);

        if ($dupCheck->fetch()) {
            $errorMsg = "Reference number {$userRefInput} has already been submitted.";
        } else {
            $ins = $pdo->prepare("INSERT INTO payments (user_id, sender_account, reference_number, amount, payment_method, status) VALUES (?, ?, ?, ?, ?, 'Pending')");
            $ins->execute([$userId, $senderAccount, $userRefInput, $feeAmount, $method]);

            header("Location: " . $returnDashboard . "?payment=submitted&ref=" . urlencode($userRefInput));
            exit;
        }
    }
}

$initialQrData = urlencode("HERONGATE-PAY|{$user['plate_number']}|PHP{$formattedFee}|GCash");
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>HeronGate | Gate Pass Fee Checkout</title>
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <link rel="icon" type="image/png" href="/heronGate/static/img/herongate-logo.png?v=4">
  <link rel="shortcut icon" type="image/png" href="/heronGate/static/img/herongate-logo.png?v=4">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@500;700&family=Outfit:wght@600;700;800&display=swap" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
  <style>
    :root {
      --bg-canvas: #050410;
      --indigo-card: rgba(14, 13, 36, 0.92);
      --indigo-border: #2b2857;
      --accent-gold: #f5b041;
      --accent-gold-hover: #df9e35;
    }

    * { box-sizing: border-box; }

    body {
      background-color: var(--bg-canvas);
      background-image: 
        linear-gradient(rgba(5, 4, 16, 0.84), rgba(10, 9, 30, 0.90)),
        url('/heronGate/static/img/umak-background.png');
      background-size: cover;
      background-position: center center;
      background-repeat: no-repeat;
      background-attachment: fixed;
      color: #ffffff;
      font-family: 'Inter', sans-serif;
      min-height: 100vh;
      display: flex;
      align-items: center;
      justify-content: center;
      margin: 0;
      padding: 24px 16px;
    }

    .gateway-card {
      background: var(--indigo-card);
      backdrop-filter: blur(12px);
      -webkit-backdrop-filter: blur(12px);
      border: 1.5px solid var(--indigo-border);
      border-top: 5px solid var(--accent-gold);
      border-radius: 24px;
      max-width: 490px;
      width: 100%;
      padding: 36px 34px;
      box-shadow: 0 25px 60px rgba(0, 0, 0, 0.75);
    }

    .brand-header {
      text-align: center;
      margin-bottom: 24px;
      padding-bottom: 20px;
      border-bottom: 1px solid rgba(255, 255, 255, 0.08);
    }

    .brand-logo-wrap {
      width: 60px;
      height: 60px;
      margin: 0 auto 12px auto;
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
      font-size: 1.85rem;
      font-weight: 800;
      color: var(--accent-gold);
      letter-spacing: -0.5px;
      line-height: 1.15;
    }

    .badge-role-pill {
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

    .method-option {
      border: 1.5px solid #2b2857;
      border-radius: 12px;
      padding: 11px 14px;
      cursor: pointer;
      transition: all 0.15s ease;
      background: #09081a;
    }

    .method-option:hover, .method-option:has(input:checked) {
      border-color: var(--accent-gold);
      background: rgba(245, 176, 65, 0.08);
    }

    .form-control-dark {
      background-color: #17153a !important;
      border: 1.5px solid #302c63 !important;
      color: #ffffff !important;
      font-family: 'JetBrains Mono', monospace;
      font-size: 0.9rem;
      padding: 12px 14px;
      border-radius: 10px;
    }

    .form-control-dark::placeholder {
      color: #64748b !important;
      opacity: 1;
    }

    .form-control-dark:focus {
      background-color: #17153a !important;
      border-color: var(--accent-gold) !important;
      color: #ffffff !important;
      box-shadow: 0 0 0 3px rgba(245, 176, 65, 0.25) !important;
      outline: none;
    }

    .btn-pay-gate {
      background: var(--accent-gold);
      color: #070614;
      font-weight: 700;
      border: none;
      border-radius: 12px;
      padding: 14px;
      font-size: 0.98rem;
      transition: all 0.2s ease;
    }

    .btn-pay-gate:hover {
      background: var(--accent-gold-hover);
      color: #000000;
      transform: translateY(-1px);
    }
  </style>
</head>
<body>
  <div class="gateway-card">
    <div class="brand-header">
      <div class="brand-logo-wrap">
        <img src="/heronGate/static/img/herongate-logo.png?v=4" alt="HeronGate Logo">
      </div>
      <div class="core-title">HeronGate Treasury</div>
      <div class="text-white-50 small font-monospace mt-1">Gate Pass Fee Assessment</div>
      <span class="badge-role-pill"><?= strtoupper(htmlspecialchars($userRole)); ?> PERMIT</span>
    </div>

    <?php if ($errorMsg !== ''): ?>
      <div class="alert alert-danger py-2 px-3 small font-monospace mb-3">
        <?= htmlspecialchars($errorMsg); ?>
      </div>
    <?php endif; ?>

    <div class="p-3 rounded-3 mb-3" style="background: #09081a; border: 1px solid rgba(255, 255, 255, 0.08);">
      <div class="d-flex justify-content-between text-white-50 small mb-1">
        <span>Motorist</span>
        <span class="text-white fw-semibold"><?= htmlspecialchars($user['full_name']); ?></span>
      </div>
      <div class="d-flex justify-content-between text-white-50 small mb-2">
        <span>Registered Plate</span>
        <span class="text-warning font-monospace fw-bold"><?= htmlspecialchars($user['plate_number']); ?></span>
      </div>
      <div class="d-flex justify-content-between align-items-center pt-2 border-top border-secondary border-opacity-25">
        <span class="text-white-50 small">Total Amount Due</span>
        <span class="fs-5 fw-bold font-monospace" style="color: var(--accent-gold);">PHP <?= $formattedFee; ?></span>
      </div>
    </div>

    <div class="text-center p-3 rounded-3 mb-3" style="background: #09081a; border: 1px solid rgba(255, 255, 255, 0.08);">
      <div class="bg-white p-2 rounded-2 d-inline-block mb-2">
        <img id="paymentQrImg"
             src="https://api.qrserver.com/v1/create-qr-code/?size=135x135&data=<?= $initialQrData; ?>"
             alt="Payment QR Code"
             style="width: 135px; height: 135px; display: block;">
      </div>
      <div id="qrChannelLabel" class="text-warning small font-monospace fw-bold">Channel: GCash</div>
      <div class="text-white-50" style="font-size: 0.74rem;">Scan QR via app, then submit receipt details for Treasury verification</div>
    </div>

    <form method="POST">
      <label class="form-label text-white-50 small font-monospace mb-2">1. Select Payment Channel</label>
      <div class="d-flex flex-column gap-2 mb-3">
        <label class="method-option d-flex align-items-center justify-content-between">
          <div class="d-flex align-items-center gap-3">
            <input class="form-check-input mt-0" type="radio" name="payment_method" value="GCash" checked onchange="updatePaymentQr('GCash')">
            <div>
              <div class="fw-semibold small">GCash</div>
              <div class="text-white-50" style="font-size: 0.76rem;">E-wallet transfer</div>
            </div>
          </div>
          <span class="badge bg-primary font-monospace">GCASH</span>
        </label>

        <label class="method-option d-flex align-items-center justify-content-between">
          <div class="d-flex align-items-center gap-3">
            <input class="form-check-input mt-0" type="radio" name="payment_method" value="Maya" onchange="updatePaymentQr('Maya')">
            <div>
              <div class="fw-semibold small">Maya</div>
              <div class="text-white-50" style="font-size: 0.76rem;">E-wallet transfer</div>
            </div>
          </div>
          <span class="badge bg-success font-monospace">MAYA</span>
        </label>

        <label class="method-option d-flex align-items-center justify-content-between">
          <div class="d-flex align-items-center gap-3">
            <input class="form-check-input mt-0" type="radio" name="payment_method" value="QR Ph" onchange="updatePaymentQr('QR Ph')">
            <div>
              <div class="fw-semibold small">QR Ph</div>
              <div class="text-white-50" style="font-size: 0.76rem;">InstaPay / PESONet</div>
            </div>
          </div>
          <span class="badge bg-info text-dark font-monospace">QR PH</span>
        </label>
      </div>

      <label class="form-label text-white-50 small font-monospace mb-2">2. Proof of Transaction</label>
      <div class="mb-2">
        <input type="text" name="sender_account" class="form-control form-control-dark"
               placeholder="Sender Mobile / Account (e.g., 09171234567)"
               value="<?= htmlspecialchars($_POST['sender_account'] ?? ''); ?>" required>
      </div>
      <div class="mb-4">
        <input type="text" name="transaction_ref" class="form-control form-control-dark"
               placeholder="Reference No. (e.g., 1004829104921)"
               value="<?= htmlspecialchars($_POST['transaction_ref'] ?? ''); ?>" required>
      </div>

      <button type="submit" class="btn btn-pay-gate w-100 mb-2">
        Submit Payment for Verification (PHP <?= $formattedFee; ?>)
      </button>
      <a href="<?= htmlspecialchars($returnDashboard); ?>" class="btn btn-outline-secondary btn-sm w-100 font-monospace py-2">
        Cancel
      </a>
    </form>
  </div>

  <script>
    function updatePaymentQr(channel) {
      const plate = <?= json_encode($user['plate_number']); ?>;
      const fee = <?= json_encode($formattedFee); ?>;
      const payload = encodeURIComponent(`HERONGATE-PAY|${plate}|PHP${fee}|${channel}`);
      document.getElementById('paymentQrImg').src = `https://api.qrserver.com/v1/create-qr-code/?size=135x135&data=${payload}`;
      document.getElementById('qrChannelLabel').textContent = `Channel: ${channel}`;
    }
  </script>
</body>
</html>