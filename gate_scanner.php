<?php
// gate_scanner.php - HeronGate Optical Gate Scanner & Barrier Controller
ob_start();
require_once 'config.php';

$pdo = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    while (ob_get_level()) {
        ob_end_clean();
    }
    header('Content-Type: application/json; charset=utf-8');

    try {
        $rawInput = file_get_contents('php://input');
        $input = json_decode($rawInput, true);
        if (!is_array($input)) {
            $input = [];
        }

        $token = trim($input['qr_data'] ?? '');
        $gateName = trim($input['gate_name'] ?? 'Main Gate 01');
        $now = date('Y-m-d H:i:s');

        if ($token === '') {
            echo json_encode(["success" => false, "message" => "No QR pass data or plate credential entered."]);
            exit;
        }

        // Helper to record gate logs with explicit timestamp
        $recordAccessLog = function($plate, $role, $zone, $status) use ($pdo, $now) {
            try {
                $pdo->prepare("INSERT INTO access_logs (plate_number, role, zone, status, timestamp) VALUES (?, ?, ?, ?, ?)")
                    ->execute([$plate, $role, $zone, $status, $now]);
            } catch (Throwable $e) {
                try {
                    $pdo->prepare("INSERT INTO access_logs (plate_number, role, zone, status) VALUES (?, ?, ?, ?)")
                        ->execute([$plate, $role, $zone, $status]);
                } catch (Throwable $inner) {}
            }
        };

        // Parse standard "PLATE|SCHOOL_ID" payload or single plate/ID string
        $parts = explode('|', $token);
        $rawPlate = trim($parts[0] ?? '');
        $rawSchoolId = trim($parts[1] ?? '');

        $normalizedPlate = strtoupper(str_replace(['-', ' '], '', $rawPlate));
        $normalizedToken = strtoupper(str_replace(['-', ' ', '|'], '', $token));

        $user = null;

        if ($normalizedPlate !== '' && $rawSchoolId !== '') {
            $stmt = $pdo->prepare("
                SELECT * FROM users 
                WHERE role IN ('Student', 'Employee')
                  AND REPLACE(REPLACE(UPPER(plate_number), '-', ''), ' ', '') = ?
                  AND LOWER(TRIM(school_id)) = LOWER(?)
                LIMIT 1
            ");
            $stmt->execute([$normalizedPlate, $rawSchoolId]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
        }

        if (!$user && $normalizedToken !== '') {
            $stmt = $pdo->prepare("
                SELECT * FROM users 
                WHERE role IN ('Student', 'Employee')
                  AND (
                      REPLACE(REPLACE(UPPER(plate_number), '-', ''), ' ', '') = ?
                      OR LOWER(TRIM(school_id)) = LOWER(?)
                  )
                LIMIT 1
            ");
            $stmt->execute([$normalizedPlate ?: $normalizedToken, $rawSchoolId ?: $token]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
        }

        if (!$user) {
            echo json_encode([
                "success"     => false,
                "status_code" => "UNREGISTERED",
                "timestamp"   => $now,
                "message"     => "No matching motorist record found for credential (" . htmlspecialchars($token) . ")."
            ]);
            exit;
        }

        if (!empty($user['is_locked'])) {
            $recordAccessLog($user['plate_number'], $user['role'], $gateName, 'DENIED - LOCKED');

            echo json_encode([
                "success"     => false,
                "status_code" => "SECURITY HOLD",
                "driver"      => $user['full_name'],
                "plate"       => $user['plate_number'],
                "role"        => $user['role'],
                "timestamp"   => $now,
                "message"     => "Account locked under security policy hold. Refer motorist to Campus Security."
            ]);
            exit;
        }

        if (($user['permit_status'] ?? '') !== 'Approved') {
            $statusLabel = strtoupper($user['permit_status'] ?? 'UNPAID');
            $recordAccessLog($user['plate_number'], $user['role'], $gateName, 'DENIED - ' . $statusLabel);

            echo json_encode([
                "success"     => false,
                "status_code" => "PERMIT " . $statusLabel,
                "driver"      => $user['full_name'],
                "plate"       => $user['plate_number'],
                "role"        => $user['role'],
                "timestamp"   => $now,
                "message"     => "Permit status is {$statusLabel}. Fee settlement and Treasury verification required."
            ]);
            exit;
        }

        $isEntering = empty($user['is_on_campus']);
        $newState = $isEntering ? 1 : 0;
        $assignedBay = (strcasecmp($user['role'], 'Employee') === 0) ? 'Faculty Bay' : 'Student Bay';

        try {
            if ($isEntering) {
                $pdo->prepare("UPDATE users SET is_on_campus = 1, campus_zone = ?, last_entry_time = ? WHERE id = ?")
                    ->execute([$assignedBay, $now, $user['id']]);
            } else {
                $pdo->prepare("UPDATE users SET is_on_campus = 0, campus_zone = NULL WHERE id = ?")
                    ->execute([$user['id']]);
            }
        } catch (Throwable $e) {
            $pdo->prepare("UPDATE users SET is_on_campus = ? WHERE id = ?")
                ->execute([$newState, $user['id']]);
        }

        $logAction = $isEntering ? 'ENTRY AUTHORIZED' : 'EXIT AUTHORIZED';
        $recordAccessLog($user['plate_number'], $user['role'], $gateName, $logAction);

        try {
            if ($isEntering) {
                $pdo->prepare("INSERT INTO parking_logs (user_id, role, gate_name, entry_time) VALUES (?, ?, ?, ?)")
                    ->execute([$user['id'], $user['role'], $gateName, $now]);
            } else {
                $pdo->prepare("UPDATE parking_logs SET exit_time = ? WHERE user_id = ? AND exit_time IS NULL ORDER BY id DESC LIMIT 1")
                    ->execute([$now, $user['id']]);
            }
        } catch (Throwable $e) {}

        $occCount = 0;
        try {
            $cStmt = $pdo->query("SELECT COUNT(*) FROM users WHERE is_on_campus = 1 AND role IN ('Student', 'Employee')");
            $occCount = $cStmt ? (int)$cStmt->fetchColumn() : 0;
        } catch (Throwable $e) {}

        if ($isEntering) {
            echo json_encode([
                "success"      => true,
                "action"       => "ENTRY_GRANTED",
                "driver"       => $user['full_name'],
                "plate"        => $user['plate_number'],
                "role"         => $user['role'],
                "zone"         => $assignedBay,
                "timestamp"    => $now,
                "on_campus"    => $occCount,
                "message"      => "Entry cleared. Direct vehicle to {$assignedBay}."
            ]);
            exit;
        } else {
            echo json_encode([
                "success"      => true,
                "action"       => "EXIT_GRANTED",
                "driver"       => $user['full_name'],
                "plate"        => $user['plate_number'],
                "role"         => $user['role'],
                "zone"         => "Main Exit",
                "timestamp"    => $now,
                "on_campus"    => $occCount,
                "message"      => "Exit cleared. Parking slot released."
            ]);
            exit;
        }

    } catch (Throwable $e) {
        echo json_encode([
            "success"     => false,
            "status_code" => "SYSTEM_ERROR",
            "message"     => "Terminal error: " . $e->getMessage()
        ]);
        exit;
    }
}

$onCampusCount = 0;
if (isset($pdo) && $pdo instanceof PDO) {
    try {
        $cStmt = $pdo->query("SELECT COUNT(*) FROM users WHERE is_on_campus = 1 AND role IN ('Student', 'Employee')");
        $onCampusCount = $cStmt ? (int)$cStmt->fetchColumn() : 0;
    } catch (Throwable $e) {
        $onCampusCount = 0;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>HeronGate | Main Gate 01 Terminal</title>
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <link rel="icon" type="image/png" href="/heronGate/static/img/herongate-logo.png?v=4">
  <link rel="shortcut icon" type="image/png" href="/heronGate/static/img/herongate-logo.png?v=4">
  
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@500;700&family=Outfit:wght@600;700;800&display=swap" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">

  <script src="https://unpkg.com/html5-qrcode" type="text/javascript"></script>

  <style>
    :root {
      --bg-terminal: #060512;
      --indigo-dark: #0a091e;
      --card-terminal: rgba(16, 15, 40, 0.92);
      --border-terminal: #2a2756;
      --accent-gold: #e5a93c;
      --accent-gold-hover: #cf932c;
      --state-green: #10b981;
      --state-red: #ef4444;
      --state-cyan: #06b6d4;
    }

    * { box-sizing: border-box; }

    body {
      background-color: var(--bg-terminal);
      background-image:
        linear-gradient(rgba(6, 5, 18, 0.86), rgba(10, 9, 30, 0.92)),
        url('/heronGate/static/img/umak-background.png');
      background-size: cover;
      background-position: center center;
      background-repeat: no-repeat;
      background-attachment: fixed;
      font-family: 'Inter', sans-serif;
      color: #ffffff;
      min-height: 100vh;
      margin: 0;
      padding: 0;
    }

    .terminal-navbar {
      background-color: var(--indigo-dark);
      border-bottom: 2px solid rgba(229, 169, 60, 0.35);
      padding: 14px 28px;
    }

    .terminal-brand-title {
      font-family: 'Outfit', sans-serif;
      font-weight: 800;
      font-size: 1.45rem;
      color: var(--accent-gold);
      letter-spacing: -0.4px;
      line-height: 1.1;
    }

    .kiosk-card {
      background: var(--card-terminal);
      backdrop-filter: blur(12px);
      -webkit-backdrop-filter: blur(12px);
      border: 1.5px solid var(--border-terminal);
      border-radius: 20px;
      padding: 28px;
      box-shadow: 0 20px 50px rgba(0, 0, 0, 0.55);
      height: 100%;
    }

    .section-heading {
      font-family: 'Outfit', sans-serif;
      font-size: 1.25rem;
      font-weight: 700;
      color: var(--accent-gold);
      margin-bottom: 4px;
    }

    .camera-frame {
      border-radius: 14px;
      overflow: hidden;
      border: 1.5px solid #353168;
      background: #080717;
      min-height: 265px;
      display: flex;
      align-items: center;
      justify-content: center;
      position: relative;
    }

    .camera-placeholder {
      text-align: center;
      padding: 32px 20px;
      color: #94a3b8;
    }

    .barrier-display {
      border: 1.5px solid #2e2b5e;
      border-top: 4px solid #475569;
      border-radius: 16px;
      background: #080717;
      padding: 22px 24px;
      transition: all 0.25s ease;
    }

    .barrier-idle {
      border-color: #2e2b5e;
      border-top-color: #475569;
    }

    .barrier-entry {
      border-color: rgba(16, 185, 129, 0.55) !important;
      border-top-color: var(--state-green) !important;
      box-shadow: 0 0 28px rgba(16, 185, 129, 0.16);
    }

    .barrier-exit {
      border-color: rgba(6, 182, 212, 0.55) !important;
      border-top-color: var(--state-cyan) !important;
      box-shadow: 0 0 28px rgba(6, 182, 212, 0.16);
    }

    .barrier-denied {
      border-color: rgba(239, 68, 68, 0.6) !important;
      border-top-color: var(--state-red) !important;
      box-shadow: 0 0 28px rgba(239, 68, 68, 0.2);
    }

    /* Architectural Boom Barrier Stage */
    .barrier-stage {
      position: relative;
      height: 118px;
      border-radius: 12px;
      background:
        linear-gradient(to right, rgba(255, 255, 255, 0.025) 1px, transparent 1px),
        linear-gradient(to bottom, rgba(255, 255, 255, 0.025) 1px, transparent 1px),
        radial-gradient(circle at 18% 85%, rgba(229, 169, 60, 0.08), transparent 60%),
        #05040f;
      background-size: 20px 20px, 20px 20px, 100% 100%, 100% 100%;
      border: 1px solid rgba(255, 255, 255, 0.08);
      margin: 12px 0 14px 0;
      overflow: hidden;
    }

    .lane-roadbed {
      position: absolute;
      bottom: 0;
      left: 0;
      right: 0;
      height: 14px;
      background: linear-gradient(180deg, #13112b 0%, #090818 100%);
      border-top: 1px solid rgba(229, 169, 60, 0.25);
      display: flex;
      align-items: center;
      justify-content: center;
    }

    .lane-roadbed span {
      font-family: 'JetBrains Mono', monospace;
      font-size: 0.58rem;
      letter-spacing: 2.5px;
      color: #64748b;
    }

    /* Left Gate Housing Cabinet */
    .gate-cabinet {
      position: absolute;
      bottom: 14px;
      left: 24px;
      width: 34px;
      height: 66px;
      background: linear-gradient(180deg, #25224d 0%, #141230 100%);
      border: 1.5px solid #433e80;
      border-bottom: none;
      border-radius: 6px 6px 0 0;
      z-index: 3;
      box-shadow: 0 4px 14px rgba(0, 0, 0, 0.6);
    }

    .gate-beacon {
      width: 18px;
      height: 5px;
      border-radius: 3px;
      margin: 5px auto 0 auto;
      background: var(--accent-gold);
      box-shadow: 0 0 8px rgba(229, 169, 60, 0.65);
      transition: all 0.25s ease;
    }

    .barrier-entry .gate-beacon {
      background: var(--state-green);
      box-shadow: 0 0 12px var(--state-green);
    }

    .barrier-exit .gate-beacon {
      background: var(--state-cyan);
      box-shadow: 0 0 12px var(--state-cyan);
    }

    .barrier-denied .gate-beacon {
      background: var(--state-red);
      box-shadow: 0 0 12px var(--state-red);
    }

    .gate-vents {
      margin: 26px auto 0 auto;
      width: 18px;
      display: flex;
      flex-direction: column;
      gap: 3px;
    }

    .gate-vents span {
      height: 2px;
      background: rgba(255, 255, 255, 0.14);
      border-radius: 1px;
    }

    /* Boom Arm & Pivot Hub */
    .boom-arm {
      position: absolute;
      bottom: 58px;
      left: 33px;
      width: calc(100% - 76px);
      height: 11px;
      border-radius: 6px 3px 3px 6px;
      background: repeating-linear-gradient(
        -55deg,
        #f8fafc 0px,
        #f8fafc 12px,
        #dc2626 12px,
        #dc2626 24px
      );
      border: 1px solid rgba(255, 255, 255, 0.28);
      box-shadow: 0 4px 10px rgba(0, 0, 0, 0.55);
      transform-origin: 8px 50%;
      transform: rotate(0deg);
      transition: transform 0.65s cubic-bezier(0.22, 1, 0.36, 1);
      z-index: 4;
    }

    .boom-arm::after {
      content: '';
      position: absolute;
      left: 16px;
      right: 4px;
      bottom: -3px;
      height: 2px;
      border-radius: 2px;
      background: rgba(239, 68, 68, 0.7);
      box-shadow: 0 0 6px rgba(239, 68, 68, 0.6);
      transition: all 0.25s ease;
    }

    .barrier-entry .boom-arm::after {
      background: var(--state-green);
      box-shadow: 0 0 8px var(--state-green);
    }

    .barrier-exit .boom-arm::after {
      background: var(--state-cyan);
      box-shadow: 0 0 8px var(--state-cyan);
    }

    .boom-pivot-hub {
      position: absolute;
      left: 1px;
      top: 50%;
      transform: translateY(-50%);
      width: 14px;
      height: 14px;
      border-radius: 50%;
      background: #0f0d24;
      border: 2.5px solid var(--accent-gold);
      box-shadow: 0 0 0 2px #1e1b4b;
    }

    .boom-arm.arm-open {
      transform: rotate(-68deg);
    }

    @keyframes barrierDenyShake {
      0%, 100% { transform: rotate(0deg); }
      20% { transform: rotate(-2.5deg); }
      40% { transform: rotate(1.5deg); }
      60% { transform: rotate(-1.5deg); }
      80% { transform: rotate(1deg); }
    }

    .boom-arm.arm-denied {
      animation: barrierDenyShake 0.42s ease;
    }

    /* Right Sensor Catch Post */
    .catch-post {
      position: absolute;
      bottom: 14px;
      right: 26px;
      width: 12px;
      height: 46px;
      background: #19173b;
      border: 1px solid #353168;
      border-bottom: none;
      border-radius: 3px 3px 0 0;
      z-index: 2;
      display: flex;
      justify-content: center;
      padding-top: 5px;
    }

    .sensor-eye {
      width: 5px;
      height: 5px;
      border-radius: 50%;
      background: #ef4444;
      box-shadow: 0 0 6px #ef4444;
      transition: all 0.25s ease;
    }

    .barrier-entry .sensor-eye,
    .barrier-exit .sensor-eye {
      background: #10b981;
      box-shadow: 0 0 8px #10b981;
    }

    .plate-readout {
      font-family: 'JetBrains Mono', monospace;
      font-size: 1.75rem;
      font-weight: 700;
      color: var(--accent-gold);
      letter-spacing: 3px;
      background: #0f0d26;
      border: 1.5px solid rgba(229, 169, 60, 0.35);
      border-radius: 10px;
      padding: 8px 18px;
      text-align: center;
      margin-bottom: 12px;
    }

    .telemetry-row {
      display: flex;
      justify-content: space-between;
      align-items: center;
      padding: 8px 0;
      border-bottom: 1px solid rgba(255, 255, 255, 0.06);
      font-size: 0.88rem;
    }

    .telemetry-row:last-child {
      border-bottom: none;
    }

    .telemetry-label {
      color: #94a3b8;
    }

    .telemetry-val {
      font-weight: 600;
      color: #f8fafc;
      text-align: right;
    }

    .form-control-terminal {
      background-color: #080717 !important;
      border: 1.5px solid #353168 !important;
      color: #ffffff !important;
      font-family: 'JetBrains Mono', monospace;
      font-size: 0.9rem;
      padding: 10px 14px;
    }

    .form-control-terminal::placeholder {
      color: #64748b !important;
    }

    .form-control-terminal:focus {
      border-color: var(--accent-gold) !important;
      box-shadow: 0 0 0 3px rgba(229, 169, 60, 0.2) !important;
      outline: none;
    }

    .btn-gold {
      background-color: var(--accent-gold);
      color: #070614;
      font-weight: 700;
      border: none;
      transition: background 0.15s ease;
    }

    .btn-gold:hover {
      background-color: var(--accent-gold-hover);
      color: #070614;
    }

    .log-feed {
      background: #080717;
      border: 1px solid #252249;
      border-radius: 12px;
      padding: 10px 14px;
      max-height: 135px;
      overflow-y: auto;
    }
  </style>
</head>
<body>

  <!-- Top Checkpoint Bar -->
  <nav class="terminal-navbar d-flex justify-content-between align-items-center flex-wrap gap-3">
    <div class="d-flex align-items-center gap-3">
      <img src="/heronGate/static/img/herongate-logo.png?v=4" alt="HeronGate Logo" style="width: 40px; height: 40px; border-radius: 50%; object-fit: cover;">
      <div>
        <div class="terminal-brand-title">HeronGate Gate Terminal</div>
        <div class="text-white-50 small font-monospace">University of Makati | Main Gate 01 Checkpoint</div>
      </div>
    </div>

    <div class="d-flex gap-2 align-items-center flex-wrap">
      <span class="badge bg-dark border border-secondary text-white-50 px-3 py-2 font-monospace" id="terminalClock">
        --:--:--
      </span>
      <span class="badge bg-success bg-opacity-25 text-success border border-success px-3 py-2 font-monospace" id="liveOccupancyBadge">
        ON CAMPUS: <?= $onCampusCount; ?> VEHICLES
      </span>
      <a href="admin_dashboard.php" class="btn btn-sm btn-outline-warning font-monospace px-3">Admin Console</a>
    </div>
  </nav>

  <main class="container-fluid py-4 px-4" style="max-width: 1280px;">
    <div class="row g-4">
      
      <!-- Left Column: Optical Reader & Manual Credential Entry -->
      <div class="col-lg-6">
        <div class="kiosk-card d-flex flex-column">
          <div class="section-heading">Optical QR Pass Reader</div>
          <p class="text-white-50 small mb-3">Position the motorist's digital campus pass within the camera frame or enter the credential manually.</p>

          <div id="reader" class="camera-frame mb-3">
            <div class="camera-placeholder" id="cameraPlaceholder">
              <svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="#e5a93c" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" class="mb-2">
                <path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"></path>
                <circle cx="12" cy="13" r="4"></circle>
              </svg>
              <div class="fw-semibold text-white small">Camera Feed Inactive</div>
              <div class="font-monospace mt-1" style="font-size: 0.76rem;">Click Start Camera to activate optical QR scanning</div>
            </div>
          </div>

          <div class="d-flex gap-2 mb-4">
            <button class="btn btn-gold btn-sm w-50 font-monospace py-2" id="btnStartCam" onclick="startScanner()">
              Start Camera
            </button>
            <button class="btn btn-outline-danger btn-sm w-50 font-monospace py-2" id="btnStopCam" onclick="stopScanner()" disabled>
              Stop Camera
            </button>
          </div>

          <div class="border-top border-secondary border-opacity-25 pt-3 mt-auto">
            <label for="simPayload" class="form-label text-white-50 small font-monospace mb-2">Manual Credential Lookup</label>
            <div class="input-group">
              <input type="text" id="simPayload" class="form-control form-control-terminal"
                     placeholder="Plate No. or QR Payload (e.g. PPI-2628|k12151261)"
                     onkeydown="if(event.key === 'Enter'){ event.preventDefault(); sendScan(this.value.trim()); }">
              <button class="btn btn-gold px-4 font-monospace" type="button" onclick="sendScan(document.getElementById('simPayload').value.trim())">
                Verify Pass
              </button>
            </div>
            <div class="text-white-50 font-monospace mt-2" style="font-size: 0.74rem;">
              Accepts plate number, school/employee ID, or <code>PLATE|ID</code> pass string.
            </div>
          </div>
        </div>
      </div>

      <!-- Right Column: Checkpoint Barrier Telemetry & Log -->
      <div class="col-lg-6">
        <div class="kiosk-card d-flex flex-column">
          <div class="section-heading">Checkpoint Barrier Telemetry</div>
          <p class="text-white-50 small mb-3">Real-time credential verification and gate barrier state.</p>

          <div id="barrierDisplay" class="barrier-display barrier-idle mb-3">
            <div class="d-flex justify-content-between align-items-center">
              <span class="text-white-50 font-monospace small">BARRIER STATE</span>
              <span id="respStatus" class="badge bg-secondary font-monospace px-3 py-2" style="font-size: 0.8rem;">
                CLOSED — STANDBY
              </span>
            </div>

            <!-- Interactive Boom Barrier Schematic -->
            <div class="barrier-stage">
              <div class="gate-cabinet">
                <div class="gate-beacon"></div>
                <div class="gate-vents">
                  <span></span>
                  <span></span>
                  <span></span>
                </div>
              </div>

              <div id="barrierArm" class="boom-arm">
                <div class="boom-pivot-hub"></div>
              </div>

              <div class="catch-post">
                <div class="sensor-eye"></div>
              </div>

              <div class="lane-roadbed">
                <span>MAIN GATE 01 • OPTICAL BARRIER LANE</span>
              </div>
            </div>

            <div id="respPlate" class="plate-readout">--- ----</div>

            <div class="telemetry-row">
              <span class="telemetry-label">Registered Motorist</span>
              <span id="respDriver" class="telemetry-val">Awaiting scan</span>
            </div>
            <div class="telemetry-row">
              <span class="telemetry-label">Classification &amp; Bay</span>
              <span id="respRoleBay" class="telemetry-val font-monospace">—</span>
            </div>
            <div class="telemetry-row">
              <span class="telemetry-label">Scan Timestamp</span>
              <span id="respTimestamp" class="telemetry-val font-monospace text-white-50">—</span>
            </div>
            <div class="pt-2 mt-2 border-top border-secondary border-opacity-25">
              <div id="respDetail" class="text-white-50 small font-monospace">
                Present digital campus entry pass to the optical reader.
              </div>
            </div>
          </div>

          <div class="mt-auto">
            <div class="d-flex justify-content-between align-items-center mb-2">
              <span class="text-white-50 small font-monospace">Checkpoint Activity Log</span>
              <span class="text-white-50 font-monospace" style="font-size: 0.72rem;">MAIN GATE 01</span>
            </div>
            <div class="log-feed">
              <ul id="scanAuditList" class="list-group list-group-flush small font-monospace mb-0">
                <li class="list-group-item bg-transparent text-white-50 border-0 px-0 py-1">
                  [SYSTEM] Checkpoint terminal online and ready.
                </li>
              </ul>
            </div>
          </div>
        </div>
      </div>

    </div>
  </main>

  <script>
    let html5QrCode = null;
    let isScanningActive = true;

    function updateTerminalClock() {
      const clockEl = document.getElementById('terminalClock');
      if (clockEl) {
        clockEl.textContent = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
      }
    }
    updateTerminalClock();
    setInterval(updateTerminalClock, 1000);

    function resetTelemetryDisplay() {
      const display = document.getElementById('barrierDisplay');
      const arm = document.getElementById('barrierArm');
      const statusEl = document.getElementById('respStatus');
      const plateEl = document.getElementById('respPlate');
      const driverEl = document.getElementById('respDriver');
      const roleBayEl = document.getElementById('respRoleBay');
      const timeEl = document.getElementById('respTimestamp');
      const detailEl = document.getElementById('respDetail');

      arm.classList.remove('arm-open', 'arm-denied');
      display.className = 'barrier-display barrier-idle mb-3';
      statusEl.className = 'badge bg-secondary font-monospace px-3 py-2';
      statusEl.textContent = 'CLOSED — STANDBY';
      plateEl.textContent = '--- ----';
      driverEl.textContent = 'Awaiting scan';
      roleBayEl.textContent = '—';
      timeEl.textContent = '—';
      detailEl.textContent = 'Present digital campus entry pass to the optical reader.';
    }

    async function sendScan(qrText) {
      if (!qrText || !isScanningActive) return;
      isScanningActive = false;

      const display = document.getElementById('barrierDisplay');
      const arm = document.getElementById('barrierArm');
      const plateEl = document.getElementById('respPlate');
      const driverEl = document.getElementById('respDriver');
      const roleBayEl = document.getElementById('respRoleBay');
      const timeEl = document.getElementById('respTimestamp');
      const statusEl = document.getElementById('respStatus');
      const detailEl = document.getElementById('respDetail');
      const auditList = document.getElementById('scanAuditList');
      const occBadge = document.getElementById('liveOccupancyBadge');

      arm.classList.remove('arm-denied');
      statusEl.className = 'badge bg-warning text-dark font-monospace px-3 py-2';
      statusEl.textContent = 'VERIFYING CREDENTIAL...';

      try {
        const res = await fetch('gate_scanner.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ qr_data: qrText, gate_name: 'Main Gate 01' })
        });
        
        const rawText = await res.text();
        let data;
        try {
          data = JSON.parse(rawText);
        } catch (parseErr) {
          throw new Error("Invalid server response: " + rawText.substring(0, 80));
        }

        const time = new Date().toLocaleTimeString();

        if (data.success) {
          plateEl.textContent = data.plate;
          driverEl.textContent = data.driver;
          roleBayEl.textContent = `${data.role} — ${data.zone}`;
          timeEl.textContent = data.timestamp || time;

          if (typeof data.on_campus !== 'undefined') {
            occBadge.textContent = `ON CAMPUS: ${data.on_campus} VEHICLES`;
          }
          
          if (data.action === 'ENTRY_GRANTED') {
            display.className = 'barrier-display barrier-entry mb-3';
            statusEl.className = 'badge bg-success font-monospace px-3 py-2';
            statusEl.textContent = 'OPEN — ENTRY AUTHORIZED';
          } else {
            display.className = 'barrier-display barrier-exit mb-3';
            statusEl.className = 'badge bg-info text-dark font-monospace px-3 py-2';
            statusEl.textContent = 'OPEN — EXIT AUTHORIZED';
          }

          arm.classList.add('arm-open');
          detailEl.textContent = data.message;

          const li = document.createElement('li');
          li.className = 'list-group-item bg-transparent text-success border-secondary border-opacity-25 px-0 py-1';
          li.textContent = `[${time}] ${data.action === 'ENTRY_GRANTED' ? 'ENTRY' : 'EXIT'}: ${data.plate} (${data.driver})`;
          auditList.prepend(li);

          setTimeout(() => {
            resetTelemetryDisplay();
            isScanningActive = true;
          }, 4000);

        } else {
          display.className = 'barrier-display barrier-denied mb-3';
          arm.classList.remove('arm-open');
          void arm.offsetWidth;
          arm.classList.add('arm-denied');

          plateEl.textContent = data.plate || 'UNREGISTERED';
          driverEl.textContent = data.driver || 'Unverified Credential';
          roleBayEl.textContent = data.role || '—';
          timeEl.textContent = data.timestamp || time;

          statusEl.className = 'badge bg-danger font-monospace px-3 py-2';
          statusEl.textContent = `DENIED — ${data.status_code || 'REJECTED'}`;
          detailEl.textContent = data.message;

          const li = document.createElement('li');
          li.className = 'list-group-item bg-transparent text-danger border-secondary border-opacity-25 px-0 py-1';
          li.textContent = `[${time}] DENIED (${data.plate || 'UNKNOWN'}): ${data.message}`;
          auditList.prepend(li);

          setTimeout(() => {
            resetTelemetryDisplay();
            isScanningActive = true;
          }, 3500);
        }

      } catch (err) {
        display.className = 'barrier-display barrier-denied mb-3';
        arm.classList.remove('arm-open');
        statusEl.className = 'badge bg-danger font-monospace px-3 py-2';
        statusEl.textContent = 'TERMINAL OFFLINE';
        detailEl.textContent = err.message;
        setTimeout(() => {
          resetTelemetryDisplay();
          isScanningActive = true;
        }, 3000);
      }
    }

    function startScanner() {
      const placeholder = document.getElementById('cameraPlaceholder');
      if (placeholder) placeholder.style.display = 'none';

      html5QrCode = new Html5Qrcode("reader");
      html5QrCode.start(
        { facingMode: "environment" },
        { fps: 10, qrbox: { width: 220, height: 220 } },
        (decodedText) => {
          sendScan(decodedText);
        },
        (errorMessage) => {}
      ).then(() => {
        document.getElementById('btnStartCam').disabled = true;
        document.getElementById('btnStopCam').disabled = false;
      }).catch(err => {
        if (placeholder) placeholder.style.display = 'block';
        alert("Camera permission error: " + err);
      });
    }

    function stopScanner() {
      if (html5QrCode) {
        html5QrCode.stop().then(() => {
          html5QrCode.clear();
          document.getElementById('reader').innerHTML = `
            <div class="camera-placeholder" id="cameraPlaceholder">
              <svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="#e5a93c" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" class="mb-2">
                <path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"></path>
                <circle cx="12" cy="13" r="4"></circle>
              </svg>
              <div class="fw-semibold text-white small">Camera Feed Inactive</div>
              <div class="font-monospace mt-1" style="font-size: 0.76rem;">Click Start Camera to activate optical QR scanning</div>
            </div>
          `;
          document.getElementById('btnStartCam').disabled = false;
          document.getElementById('btnStopCam').disabled = true;
        });
      }
    }
  </script>
</body>
</html>