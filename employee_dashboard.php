<?php
// employee_dashboard.php - HeronGate Faculty & Employee Motorist Portal
require_once 'config.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user']) || $_SESSION['user']['role'] !== 'Employee') {
    header("Location: authentication.php?mode=login&role=Employee");
    exit;
}

$pdo = getDB();
$userId = $_SESSION['user']['id'];

$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$userId]);
$user = $stmt->fetch();

if (!$user) {
    session_destroy();
    header("Location: authentication.php?mode=login&role=Employee");
    exit;
}

$_SESSION['user'] = $user;

$occupiedSlots = 0;
$totalEmployeeSlots = 60;
try {
    $capacityStmt = $pdo->query("SELECT COUNT(*) AS occupied FROM users WHERE is_on_campus = 1 AND role = 'Employee'");
    if ($capacityStmt) {
        $occupiedSlots = (int)$capacityStmt->fetch()['occupied'];
    }
} catch (PDOException $e) {
    $occupiedSlots = 0;
}
$availableSlots = max(0, $totalEmployeeSlots - $occupiedSlots);

$traversals = [];
if ($user['permit_status'] === 'Approved') {
    try {
        $logStmt = $pdo->prepare("SELECT * FROM access_logs WHERE plate_number = ? ORDER BY timestamp DESC LIMIT 5");
        $logStmt->execute([$user['plate_number']]);
        $traversals = $logStmt->fetchAll();
    } catch (PDOException $e) {
        $traversals = [];
    }
}

$latestPayment = null;
$pendingPayment = null;
try {
    $payStmt = $pdo->prepare("SELECT * FROM payments WHERE user_id = ? AND status = 'Paid' ORDER BY id DESC LIMIT 1");
    $payStmt->execute([$userId]);
    $latestPayment = $payStmt->fetch();

    $pendStmt = $pdo->prepare("SELECT * FROM payments WHERE user_id = ? AND status = 'Pending' ORDER BY id DESC LIMIT 1");
    $pendStmt->execute([$userId]);
    $pendingPayment = $pendStmt->fetch();
} catch (PDOException $e) {
    $latestPayment = null;
    $pendingPayment = null;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>HeronGate | Employee Motorist Access Portal</title>
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <link rel="icon" type="image/png" href="/heronGate/static/img/herongate-logo.png?v=4">
  <link rel="shortcut icon" type="image/png" href="/heronGate/static/img/herongate-logo.png?v=4">
  
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@500;700&family=Outfit:wght@600;700;800&display=swap" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">

  <style>
    :root {
      --bg-canvas: #070614;
      --indigo-dark: #0a091e;
      --indigo-card: #131230;
      --indigo-border: rgba(16, 185, 129, 0.25);
      --accent-gold: #e5a93c;
      --accent-emerald: #10b981;
    }

    * { box-sizing: border-box; }

    body {
      background-color: var(--bg-canvas) !important;
      color: #ffffff !important;
      font-family: 'Inter', sans-serif !important;
      margin: 0;
      padding: 0;
      min-height: 100vh;
    }

    .navbar-heron {
      background-color: var(--indigo-dark);
      border-bottom: 2px solid var(--indigo-border);
      padding: 16px 28px;
    }

    .portal-logo-title {
      font-family: 'Outfit', sans-serif;
      font-weight: 800;
      font-size: 1.55rem;
      color: var(--accent-gold);
      letter-spacing: -0.5px;
    }

    .btn-signout {
      border: 1px solid rgba(239, 68, 68, 0.5);
      color: #ef4444;
      background: transparent;
      padding: 6px 18px;
      border-radius: 8px;
      font-size: 0.88rem;
      font-weight: 600;
      text-decoration: none;
      transition: all 0.2s ease;
    }

    .btn-signout:hover {
      background: #ef4444;
      color: #fff;
    }

    .dashboard-container {
      max-width: 1400px;
      margin: 0 auto;
      padding: 30px 24px 60px 24px;
    }

    .metric-card {
      background: var(--indigo-card);
      border: 1px solid var(--indigo-border);
      border-radius: 18px;
      padding: 22px 24px;
      height: 100%;
    }

    .metric-header {
      font-size: 0.78rem;
      font-weight: 700;
      letter-spacing: 1px;
      color: #94a3b8;
      text-transform: uppercase;
      margin-bottom: 6px;
    }

    .metric-value-gold {
      font-family: 'Outfit', sans-serif;
      font-size: 2.1rem;
      font-weight: 800;
      color: var(--accent-gold);
    }

    .metric-value-emerald {
      font-family: 'Outfit', sans-serif;
      font-size: 2.1rem;
      font-weight: 800;
      color: var(--accent-emerald);
    }

    .dashboard-card {
      background: var(--indigo-card);
      border: 1px solid var(--indigo-border);
      border-radius: 20px;
      padding: 30px 28px;
      height: 100%;
    }

    .card-title-emerald {
      font-family: 'Outfit', sans-serif;
      font-size: 1.25rem;
      font-weight: 700;
      color: var(--accent-emerald);
      margin-bottom: 4px;
    }

    .detail-row {
      display: flex;
      justify-content: space-between;
      align-items: center;
      padding: 12px 0;
      border-bottom: 1px solid rgba(255, 255, 255, 0.06);
      font-size: 0.95rem;
    }

    .detail-row:last-child {
      border-bottom: none;
    }

    .detail-label {
      color: #94a3b8;
    }

    .detail-val {
      font-weight: 600;
      color: #f8fafc;
    }

    .plate-badge-prominent {
      background: #09081a;
      border: 2px solid var(--accent-emerald);
      color: var(--accent-emerald);
      font-family: 'JetBrains Mono', monospace;
      font-size: 1.35rem;
      font-weight: 700;
      letter-spacing: 2px;
      padding: 6px 20px;
      border-radius: 10px;
      box-shadow: 0 4px 12px rgba(16, 185, 129, 0.15);
    }

    .plate-badge {
      background: rgba(16, 185, 129, 0.15);
      border: 1px solid var(--accent-emerald);
      color: var(--accent-emerald);
      font-family: 'JetBrains Mono', monospace;
      font-weight: 700;
      padding: 4px 12px;
      border-radius: 6px;
    }

    .btn-pay-gate {
      background: var(--accent-emerald);
      color: #070614;
      font-weight: 700;
      border: none;
      border-radius: 8px;
      padding: 11px 20px;
      font-size: 0.92rem;
      text-decoration: none;
      display: block;
      text-align: center;
      transition: background 0.15s ease;
    }

    .btn-pay-gate:hover {
      background: #34d399;
      color: #070614;
    }

    .table-custom {
      width: 100%;
      border-collapse: separate;
      border-spacing: 0;
      color: #f8fafc;
      font-size: 0.9rem;
    }

    .table-custom th {
      color: #94a3b8;
      font-weight: 600;
      text-transform: uppercase;
      font-size: 0.78rem;
      padding: 12px 14px;
      background: rgba(255, 255, 255, 0.03);
      border-bottom: 1px solid rgba(255, 255, 255, 0.08);
    }

    .table-custom td {
      padding: 14px;
      border-bottom: 1px solid rgba(255, 255, 255, 0.04);
    }
  </style>
</head>
<body>

  <!-- Top Institutional Bar -->
  <nav class="navbar-heron d-flex justify-content-between align-items-center">
    <div class="d-flex align-items-center gap-2">
      <img src="/heronGate/static/img/herongate-logo.png?v=4" alt="HeronGate Logo" style="width: 36px; height: 36px; border-radius: 50%; object-fit: cover;">
      <div class="portal-logo-title">HeronGate</div>
      <span class="text-white-50 small d-none d-md-inline ms-1">| Employee Motorist Portal</span>
    </div>
    <div class="d-flex align-items-center gap-3">
      <span class="text-white-50 font-monospace small d-none d-sm-inline"><?= htmlspecialchars($user['email']); ?></span>
      <a href="logout.php" class="btn-signout">Sign Out</a>
    </div>
  </nav>

  <div class="dashboard-container">

    <?php if (isset($_GET['payment']) && $_GET['payment'] === 'submitted'): ?>
      <div class="alert alert-info font-monospace small mb-4">
        Payment receipt submitted (Ref: <?= htmlspecialchars($_GET['ref'] ?? 'SUBMITTED'); ?>). Waiting for Campus Treasury verification to activate your QR pass.
      </div>
    <?php endif; ?>

    <!-- Top Metric Widgets -->
    <div class="row g-4 mb-4">
      <div class="col-md-4">
        <div class="metric-card">
          <div class="metric-header">Faculty Permit Status</div>
          <div class="metric-value-gold">
            <?php
              if ($user['permit_status'] === 'Approved') {
                  echo 'Approved';
              } elseif ($user['permit_status'] === 'Rejected') {
                  echo 'Declined';
              } elseif ($pendingPayment) {
                  echo 'Verifying';
              } else {
                  echo 'Unpaid';
              }
            ?>
          </div>
          <div class="text-white-50 small mt-1">Academic Year <?= date('Y'); ?></div>
        </div>
      </div>

      <div class="col-md-4">
        <div class="metric-card">
          <div class="metric-header">Faculty Parking Availability</div>
          <div class="metric-value-emerald"><?= $availableSlots; ?> / <?= $totalEmployeeSlots; ?></div>
          <div class="text-white-50 small mt-1">Open faculty bay slots</div>
        </div>
      </div>

      <div class="col-md-4">
        <div class="metric-card">
          <div class="metric-header">Campus Parking State</div>
          <div class="metric-value-emerald"><?= !empty($user['is_on_campus']) ? 'On-Campus' : 'Off-Campus'; ?></div>
          <div class="text-white-50 small mt-1">
            <?= !empty($user['is_on_campus']) ? 'Active zone: Faculty Bay' : 'No active gate session'; ?>
          </div>
        </div>
      </div>
    </div>

    <!-- Main Operational Panels -->
    <div class="row g-4 mb-4">
      
      <!-- Panel 1: Faculty Digital Parking Pass -->
      <div class="col-lg-5">
        <div class="dashboard-card text-center d-flex flex-column justify-content-center">
          <div class="card-title-emerald text-start">Faculty Digital Parking Pass</div>
          <p class="text-white-50 small text-start mb-4">Present this QR pass at the university gate scanner upon entry and exit.</p>

          <?php if ($user['permit_status'] === 'Approved'): ?>
            <div class="p-4 my-2 d-flex flex-column align-items-center justify-content-center text-center" style="border: 1px solid rgba(16, 185, 129, 0.35); border-radius: 16px; background: #09081a;">
              <div class="mb-3">
                <div class="bg-white p-2 rounded-3 shadow-sm d-inline-block">
                  <img src="https://api.qrserver.com/v1/create-qr-code/?size=180x180&data=<?= urlencode($user['plate_number'] . '|' . $user['school_id']); ?>" 
                       alt="Faculty QR Pass" 
                       style="width: 180px; height: 180px; display: block;">
                </div>
              </div>

              <div class="mb-3">
                <div class="plate-badge-prominent d-inline-block">
                  <?= htmlspecialchars($user['plate_number']); ?>
                </div>
              </div>

              <div class="text-white fw-bold fs-5 mb-1"><?= htmlspecialchars($user['full_name']); ?></div>
              <div class="text-white-50 small font-monospace mb-3">Employee ID: <?= htmlspecialchars($user['school_id'] ?? 'EMP'); ?> (Faculty Bay)</div>

              <div>
                <span class="badge bg-success text-white px-3 py-2 fw-bold font-monospace" style="letter-spacing: 0.5px;">
                  AUTHORIZED FOR PARKING
                </span>
              </div>

              <?php if ($latestPayment): ?>
                <div class="text-white-50 small font-monospace mt-3 pt-2 border-top border-secondary border-opacity-25 w-100">
                  PHP <?= number_format((float)$latestPayment['amount'], 2); ?> | <?= htmlspecialchars($latestPayment['payment_method']); ?> | <?= htmlspecialchars($latestPayment['reference_number']); ?>
                </div>
              <?php endif; ?>
            </div>

          <?php elseif ($user['permit_status'] === 'Rejected'): ?>
            <div class="p-4 my-2 text-start rounded-4" style="background: #09081a; border: 1px solid rgba(239, 68, 68, 0.35);">
              <div class="fw-bold text-danger mb-1">Parking Authorization Denied</div>
              <p class="text-white-50 small mb-3">Your permit application or payment receipt was declined during review.</p>
              <span class="badge bg-danger text-white px-3 py-2 fw-bold font-monospace">APPLICATION REJECTED</span>
            </div>

          <?php elseif ($pendingPayment): ?>
            <div class="p-4 my-2 text-start rounded-4" style="background: #09081a; border: 1px solid rgba(16, 185, 129, 0.35);">
              <div class="d-flex align-items-center gap-3 pb-3 mb-3 border-bottom border-secondary border-opacity-25">
                <div class="d-flex align-items-center justify-content-center rounded-3" style="width: 42px; height: 42px; background: rgba(16, 185, 129, 0.12); border: 1px solid rgba(16, 185, 129, 0.3); color: var(--accent-emerald); flex-shrink: 0;">
                  <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="10"></circle>
                    <polyline points="12 6 12 12 16 14"></polyline>
                  </svg>
                </div>
                <div>
                  <div class="fw-bold text-white" style="font-size: 1rem;">Waiting for Payment Verification</div>
                  <div class="font-monospace" style="font-size: 0.78rem; color: var(--accent-emerald);">Pending Treasury Review</div>
                </div>
              </div>

              <div class="detail-row py-2">
                <span class="detail-label small">Payment Channel</span>
                <span class="detail-val small"><?= htmlspecialchars($pendingPayment['payment_method']); ?></span>
              </div>
              <div class="detail-row py-2">
                <span class="detail-label small">Reference Number</span>
                <span class="detail-val font-monospace small" style="color: var(--accent-emerald);"><?= htmlspecialchars($pendingPayment['reference_number']); ?></span>
              </div>
              <div class="detail-row py-2 mb-3">
                <span class="detail-label small">Amount Submitted</span>
                <span class="detail-val font-monospace fw-bold text-white">PHP <?= number_format((float)$pendingPayment['amount'], 2); ?></span>
              </div>

              <button type="button" onclick="location.reload()" class="btn btn-outline-success btn-sm w-100 font-monospace py-2">
                Refresh Verification Status
              </button>
            </div>

          <?php else: ?>
            <div class="p-4 my-2 text-start rounded-4" style="background: #09081a; border: 1px solid rgba(16, 185, 129, 0.28);">
              <div class="d-flex align-items-center gap-3 pb-3 mb-3 border-bottom border-secondary border-opacity-25">
                <div class="d-flex align-items-center justify-content-center rounded-3" style="width: 42px; height: 42px; background: rgba(16, 185, 129, 0.12); border: 1px solid rgba(16, 185, 129, 0.3); color: var(--accent-emerald); flex-shrink: 0;">
                  <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                    <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                  </svg>
                </div>
                <div>
                  <div class="fw-bold text-white" style="font-size: 1rem;">Credential Pending Payment</div>
                  <div class="text-white-50 font-monospace" style="font-size: 0.78rem;">Unpaid - QR Suspended</div>
                </div>
              </div>

              <div class="detail-row py-2">
                <span class="detail-label small">Assessment Category</span>
                <span class="detail-val small">Faculty &amp; Staff Pass</span>
              </div>
              <div class="detail-row py-2">
                <span class="detail-label small">Assigned Plate</span>
                <span class="detail-val font-monospace small" style="color: var(--accent-emerald);"><?= htmlspecialchars($user['plate_number']); ?></span>
              </div>
              <div class="detail-row py-2 mb-3">
                <span class="detail-label small">Amount Due</span>
                <span class="detail-val font-monospace fw-bold text-white">PHP 150.00</span>
              </div>

              <a href="checkout_gateway.php" class="btn-pay-gate">
                Proceed to Payment (PHP 150.00)
              </a>
            </div>
          <?php endif; ?>

        </div>
      </div>

      <!-- Panel 2: Motorist Profile & Verification Ledger -->
      <div class="col-lg-7">
        <div class="dashboard-card">
          <div class="card-title-emerald">Faculty Permit Details</div>
          <p class="text-white-50 small mb-3">Vehicle credentials registered with the University Security Office.</p>

          <div class="detail-row">
            <span class="detail-label">Employee Driver</span>
            <span class="detail-val"><?= htmlspecialchars($user['full_name']); ?></span>
          </div>
          <div class="detail-row">
            <span class="detail-label">Institutional Email</span>
            <span class="detail-val font-monospace"><?= htmlspecialchars($user['email']); ?></span>
          </div>
          <div class="detail-row">
            <span class="detail-label">Employee ID Number</span>
            <span class="detail-val font-monospace text-warning"><?= htmlspecialchars($user['school_id'] ?? 'N/A'); ?></span>
          </div>
          <div class="detail-row">
            <span class="detail-label">Driver Classification</span>
            <span class="detail-val"><?= htmlspecialchars($user['license_type'] ?? 'Non-Professional'); ?></span>
          </div>
          <div class="detail-row">
            <span class="detail-label">Registered Vehicle Plate</span>
            <span class="plate-badge"><?= htmlspecialchars($user['plate_number']); ?></span>
          </div>
          <div class="detail-row">
            <span class="detail-label">Ownership Status</span>
            <span class="badge bg-secondary"><?= htmlspecialchars($user['vehicle_ownership'] ?? 'Registered Owner'); ?></span>
          </div>
          <div class="detail-row">
            <span class="detail-label">Account Security Status</span>
            <span class="badge <?= empty($user['is_locked']) ? 'bg-success text-white' : 'bg-danger text-white'; ?>">
              <?= empty($user['is_locked']) ? 'ACTIVE STANDING' : 'LOCKED - SECURITY HOLD'; ?>
            </span>
          </div>
        </div>
      </div>

    </div>

    <!-- Panel 3: Recent Gate Traversal Activity Log -->
    <div class="dashboard-card">
      <div class="card-title-emerald">Recent Gate Activity</div>
      <p class="text-white-50 small mb-3">Recent entry and exit scans recorded for this vehicle.</p>

      <div class="table-responsive">
        <table class="table-custom">
          <thead>
            <tr>
              <th>Timestamp</th>
              <th>Gate Zone</th>
              <th>Barrier Action</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!empty($traversals)): ?>
              <?php foreach ($traversals as $t): ?>
                <tr>
                  <td class="font-monospace text-white-50"><?= htmlspecialchars($t['timestamp'] ?? date('Y-m-d H:i:s')); ?></td>
                  <td class="fw-semibold" style="color: var(--accent-emerald);"><?= htmlspecialchars($t['zone'] ?? 'Faculty Gate'); ?></td>
                  <td><span class="badge bg-success text-white"><?= htmlspecialchars($t['status'] ?? 'Parking Authorized'); ?></span></td>
                </tr>
              <?php endforeach; ?>
            <?php else: ?>
              <tr>
                <td colspan="3" class="text-center text-white-50 py-4">No recent gate activity found for this vehicle.</td>
              </tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

  </div>

</body>
</html>