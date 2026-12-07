<?php
// index.php - HeronGate Campus Vehicle Access Portal
require_once 'config.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>HeronGate | University of Makati Vehicle Access Portal</title>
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
      --indigo-card: #131230;
      --indigo-card-hover: #1c1a44;
      --accent-gold: #e5a93c;
      --accent-gold-hover: #cf932c;
      --card-radius: 20px;
    }

    * {
      box-sizing: border-box;
    }

    html, body {
      background-color: var(--bg-cream) !important;
      background-image: 
        linear-gradient(rgba(249, 249, 246, 0.55), rgba(249, 249, 246, 0.62)),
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
    }

    .navbar-custom {
      background-color: var(--indigo-dark) !important;
      border-bottom: 2px solid var(--accent-gold) !important;
      box-shadow: 0 4px 18px rgba(10, 9, 30, 0.25);
    }

    .brand-title {
      font-family: 'Outfit', sans-serif;
      font-weight: 700;
      letter-spacing: 1.5px;
      color: #ffffff !important;
    }

    .hero-title {
      font-family: 'Outfit', sans-serif;
      font-size: 2.95rem;
      font-weight: 800;
      color: var(--indigo-dark) !important;
      letter-spacing: -1px;
      line-height: 1.15;
      text-shadow: 0 2px 14px rgba(255, 255, 255, 0.9);
    }

    .hero-accent {
      color: #b8811e;
    }

    .hero-subtitle {
      background: rgba(249, 249, 246, 0.88);
      backdrop-filter: blur(6px);
      -webkit-backdrop-filter: blur(6px);
      border: 1px solid rgba(10, 9, 30, 0.16);
      box-shadow: 0 6px 20px rgba(10, 9, 30, 0.1);
      border-radius: 16px;
      padding: 14px 26px;
      color: #1e1b4b !important;
      font-size: 1.05rem;
      max-width: 680px;
      margin: 0 auto;
      line-height: 1.6;
      font-weight: 500;
    }

    .pill-tag {
      background: rgba(249, 249, 246, 0.9);
      backdrop-filter: blur(6px);
      -webkit-backdrop-filter: blur(6px);
      border: 1px solid rgba(10, 9, 30, 0.2);
      box-shadow: 0 4px 14px rgba(10, 9, 30, 0.08);
      color: var(--indigo-dark);
      font-size: 0.78rem;
      letter-spacing: 1px;
      font-weight: 700;
      text-transform: uppercase;
      padding: 6px 16px;
      border-radius: 50px;
      display: inline-block;
    }

    .indigo-action-card {
      background-color: var(--indigo-card) !important;
      border-radius: var(--card-radius);
      padding: 40px 32px;
      border: 2px solid rgba(229, 169, 60, 0.22);
      box-shadow: 0 16px 36px rgba(10, 9, 30, 0.32);
      color: #ffffff;
      text-align: center;
      transition: all 0.25s ease-in-out;
      cursor: pointer;
      display: flex;
      flex-direction: column;
      height: 100%;
    }

    .indigo-action-card:hover {
      background-color: var(--indigo-card-hover) !important;
      transform: translateY(-4px);
      box-shadow: 0 20px 44px rgba(10, 9, 30, 0.4);
    }

    .card-border-gold:hover {
      border-color: var(--accent-gold) !important;
    }

    .card-border-indigo:hover {
      border-color: #5d59a6 !important;
    }

    .circle-icon {
      width: 62px;
      height: 62px;
      border-radius: 16px;
      margin: 0 auto 22px auto;
      display: flex;
      align-items: center;
      justify-content: center;
      box-shadow: 0 6px 18px rgba(0, 0, 0, 0.3);
    }

    .bg-circle-gold {
      background: rgba(229, 169, 60, 0.15);
      border: 1px solid rgba(229, 169, 60, 0.4);
      color: var(--accent-gold);
    }

    .bg-circle-indigo {
      background: rgba(61, 57, 122, 0.35);
      border: 1px solid rgba(245, 176, 65, 0.35);
      color: #f5b041;
    }

    .indigo-card-title {
      font-family: 'Outfit', sans-serif;
      font-size: 1.55rem;
      font-weight: 700;
      color: #ffffff;
      margin-bottom: 8px;
    }

    .indigo-card-sub {
      color: #a4a5b5;
      font-size: 0.92rem;
      margin-bottom: 24px;
    }

    .feature-list {
      list-style: none;
      padding: 0;
      margin: 0 0 28px 0;
      text-align: left;
      display: inline-block;
    }

    .feature-list li {
      color: #e2e4ed;
      font-size: 0.88rem;
      margin-bottom: 10px;
      display: flex;
      align-items: center;
      gap: 10px;
    }

    .checkmark-gold {
      color: var(--accent-gold);
      font-weight: bold;
      font-size: 0.95rem;
    }

    .btn-gold {
      background-color: var(--accent-gold) !important;
      color: #0a091e !important;
      font-weight: 700;
      border: none;
      border-radius: 8px;
      transition: all 0.2s ease;
    }

    .btn-gold:hover {
      background-color: var(--accent-gold-hover) !important;
      transform: translateY(-1px);
    }

    .btn-outline-gold {
      border: 1px solid var(--accent-gold) !important;
      color: var(--accent-gold) !important;
      background: transparent !important;
      font-weight: 700;
      border-radius: 8px;
      transition: all 0.2s ease;
    }

    .btn-outline-gold:hover {
      background-color: var(--accent-gold) !important;
      color: #0a091e !important;
      transform: translateY(-1px);
    }

    .modal-content.indigo-modal {
      background-color: var(--indigo-dark) !important;
      border: 1px solid rgba(255, 255, 255, 0.1);
      border-top: 4px solid var(--accent-gold);
      border-radius: 18px;
      color: #ffffff;
    }

    .role-select-box {
      background: rgba(255, 255, 255, 0.04);
      border: 1px solid rgba(255, 255, 255, 0.1);
      border-radius: 12px;
      padding: 18px;
      text-decoration: none;
      color: #fff;
      transition: all 0.2s ease;
      display: flex;
      align-items: center;
      justify-content: space-between;
    }

    .role-select-box:hover {
      background: rgba(229, 169, 60, 0.1);
      border-color: var(--accent-gold);
      transform: translateX(4px);
      color: #fff;
    }

    footer {
      background-color: var(--indigo-dark) !important;
      border-top: 2px solid var(--accent-gold);
      color: #94a3b8;
      margin-top: auto;
    }
  </style>
</head>
<body>

  <!-- Top Dark Indigo Navbar -->
  <nav class="navbar navbar-expand-lg navbar-custom px-4 py-3 sticky-top">
    <div class="container-fluid max-w-6xl mx-auto px-lg-4 d-flex justify-content-between align-items-center">
      <a class="navbar-brand d-flex align-items-center gap-2 m-0" href="index.php">
        <img src="/heronGate/static/img/herongate-logo.png?v=4" alt="HeronGate Logo" style="width: 38px; height: 38px; border-radius: 50%; object-fit: cover;">
        <span class="brand-title fs-5">HERONGATE</span>
      </a>
      <span class="badge bg-dark border border-secondary text-light px-3 py-2 small fw-normal d-none d-sm-inline-block">
        University of Makati Campus
      </span>
    </div>
  </nav>

  <!-- Hero Section -->
  <div class="container py-5 text-center mt-2">
    <div class="row justify-content-center">
      <div class="col-lg-9">
        <div class="pill-tag mb-4">University of Makati | Campus Vehicle Access System</div>
        <h1 class="hero-title mb-4">
          Digital Vehicle Gate Pass &amp; <span class="hero-accent">Parking Management</span>
        </h1>
        <p class="hero-subtitle mb-3">
          Register your vehicle credentials, settle perimeter pass fees online, and use your verified QR pass for automated gate entry across UMak parking zones.
        </p>
      </div>
    </div>
  </div>

  <!-- Gateway Action Cards Section -->
  <div class="container pb-5" id="portalSection">
    <div class="row justify-content-center g-4">
      
      <!-- Card 1: Existing User -->
      <div class="col-md-5">
        <div class="indigo-action-card card-border-gold" onclick="openRoleModal('login')">
          <div class="circle-icon bg-circle-gold">
            <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
              <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
            </svg>
          </div>
          <h3 class="indigo-card-title">Existing Motorist</h3>
          <p class="indigo-card-sub">Sign in to view your QR gate pass and parking status</p>
          
          <div class="flex-grow-1">
            <ul class="feature-list">
              <li><span class="checkmark-gold">&#10003;</span> Live Student &amp; Faculty bay availability</li>
              <li><span class="checkmark-gold">&#10003;</span> Digital QR pass &amp; fee payment status</li>
              <li><span class="checkmark-gold">&#10003;</span> Vehicle entry and exit scan history</li>
            </ul>
          </div>

          <button class="btn btn-gold btn-lg w-100 py-2 mt-2">
            Sign In
          </button>
        </div>
      </div>

      <!-- Card 2: New User -->
      <div class="col-md-5">
        <div class="indigo-action-card card-border-indigo" onclick="openRoleModal('signup')">
          <div class="circle-icon bg-circle-indigo">
            <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path>
              <circle cx="9" cy="7" r="4"></circle>
              <line x1="19" y1="8" x2="19" y2="14"></line>
              <line x1="22" y1="11" x2="16" y2="11"></line>
            </svg>
          </div>
          <h3 class="indigo-card-title">New Applicant</h3>
          <p class="indigo-card-sub">Apply for a campus vehicle entry pass</p>
          
          <div class="flex-grow-1">
            <ul class="feature-list">
              <li><span class="checkmark-gold">&#10003;</span> Submit School ID, COR, and OR/CR documents</li>
              <li><span class="checkmark-gold">&#10003;</span> Settle Student (PHP 100) or Faculty (PHP 150) fee</li>
              <li><span class="checkmark-gold">&#10003;</span> Receive a scannable QR gate pass upon approval</li>
            </ul>
          </div>

          <button class="btn btn-outline-gold btn-lg w-100 py-2 mt-2">
            Register Vehicle
          </button>
        </div>
      </div>

    </div>
  </div>

  <!-- Dark Indigo Footer -->
  <footer class="text-center py-4">
    <div class="container">
      <p class="small mb-1 text-white-50">University of Makati | College of Computing and Information Sciences</p>
      <p class="small mb-0 text-white-50">&copy; <?= date('Y'); ?> HeronGate Vehicle Access System. All rights reserved.</p>
    </div>
  </footer>

  <!-- Role Selection Modal -->
  <div class="modal fade" id="roleModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content indigo-modal p-4">
        <div class="modal-header border-0 pb-0">
          <h5 class="modal-title fw-bold text-white" id="modalTitle" style="font-family: 'Outfit', sans-serif;">Select Classification</h5>
          <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <div class="modal-body py-4">
          <p class="text-white-50 small mb-4" id="modalSubtitle">Choose your campus classification to continue:</p>
          <div class="d-grid gap-3">
            <a href="#" id="studentOption" class="role-select-box">
              <div>
                <div class="fw-bold text-warning mb-1">Student Motorist</div>
                <div class="text-white-50 small">Student Parking Bay | Gate Fee: PHP 100.00</div>
              </div>
              <span class="font-monospace small text-warning">SELECT</span>
            </a>
            <a href="#" id="employeeOption" class="role-select-box">
              <div>
                <div class="fw-bold text-success mb-1">Employee / Faculty</div>
                <div class="text-white-50 small">Faculty Parking Bay | Gate Fee: PHP 150.00</div>
              </div>
              <span class="font-monospace small text-success">SELECT</span>
            </a>
          </div>
        </div>
      </div>
    </div>
  </div>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
  <script>
    const roleModal = new bootstrap.Modal(document.getElementById('roleModal'));
    const modalTitle = document.getElementById('modalTitle');
    const modalSubtitle = document.getElementById('modalSubtitle');
    const studentOption = document.getElementById('studentOption');
    const employeeOption = document.getElementById('employeeOption');

    function openRoleModal(mode) {
      if (mode === 'login') {
        modalTitle.textContent = 'Sign In to HeronGate';
        modalSubtitle.textContent = 'Select your account classification:';
      } else {
        modalTitle.textContent = 'Register Vehicle Pass';
        modalSubtitle.textContent = 'Select your campus classification to register:';
      }
      studentOption.href = `authentication.php?mode=${mode}&role=Student`;
      employeeOption.href = `authentication.php?mode=${mode}&role=Employee`;
      roleModal.show();
    }
  </script>
</body>
</html>