// static/js/authentication.js
document.addEventListener("DOMContentLoaded", () => {
  const loginSection = document.getElementById("loginSection");
  const mfaSection = document.getElementById("mfaSection");
  const signupSection = document.getElementById("signupSection");
  const forgotSection = document.getElementById("forgotSection");
  const requestEmailStep = document.getElementById("requestEmailStep");
  const emailSentStep = document.getElementById("emailSentStep");
  const tokenSection = document.getElementById("tokenSection");
  const alertBox = document.getElementById("alertBox");

  const loginForm = document.getElementById("loginForm");
  const loginSubmitBtn = document.getElementById("loginSubmitBtn");
  const mfaForm = document.getElementById("mfaForm");
  const mfaSubmitBtn = document.getElementById("mfaSubmitBtn");
  const mfaOtpInput = document.getElementById("mfaOtpInput");
  const mfaTargetEmail = document.getElementById("mfaTargetEmail");
  const cancelMfaBtn = document.getElementById("cancelMfaBtn");

  // Registration Flow (Step 1 -> Step 2 Form -> Step 3 Completion)
  const regEmailPreVerifyStep = document.getElementById("regEmailPreVerifyStep");
  const regEmailInputBlock = document.getElementById("regEmailInputBlock");
  const regOtpInputBlock = document.getElementById("regOtpInputBlock");
  const regPreVerifyEmail = document.getElementById("regPreVerifyEmail");
  const regVerifyOtp = document.getElementById("regVerifyOtp");
  const sendRegCodeBtn = document.getElementById("sendRegCodeBtn");
  const verifyRegCodeBtn = document.getElementById("verifyRegCodeBtn");
  const changeRegEmailBtn = document.getElementById("changeRegEmailBtn");

  const regFullFormStep = document.getElementById("regFullFormStep");
  const detailedSignupForm = document.getElementById("detailedSignupForm");
  const lockedRegEmail = document.getElementById("lockedRegEmail");
  const submitRegBtn = document.getElementById("submitRegBtn");

  const regSuccessStep = document.getElementById("regSuccessStep");
  const proceedToDocumentsBtn = document.getElementById("proceedToDocumentsBtn");

  const toggleSignup = document.getElementById("toggleSignup");
  const toggleForgot = document.getElementById("toggleForgot");
  const backToLoginFromSignup = document.getElementById("backToLoginFromSignup");
  const backToLoginFromForgot = document.getElementById("backToLoginFromForgot");
  const sendRecoveryBtn = document.getElementById("sendRecoveryBtn");
  const unlockBtn = document.getElementById("unlockBtn");

  // Dynamic Ownership Radio Elements
  const ownerRegistered = document.getElementById("ownerRegistered");
  const ownerBorrowed = document.getElementById("ownerBorrowed");
  const authLetterField = document.getElementById("authLetterField");
  const authFileInput = document.getElementById("authFileInput");

  // Password Visibility Toggle
  const togglePassBtn = document.getElementById("togglePasswordVisibility");
  const regPasswordInput = document.getElementById("regPassword");
  const eyeIcon = document.getElementById("eyeIcon");

  function showAlert(message, isSuccess = false) {
    if (!alertBox) return;
    alertBox.textContent = message;
    alertBox.className = `alert ${isSuccess ? "alert-success" : "alert-danger"} py-3 px-4 small mb-4`;
    alertBox.classList.remove("d-none");
    window.scrollTo({ top: 0, behavior: "smooth" });
  }

  // Password Visibility Toggle Logic
  if (togglePassBtn && regPasswordInput && eyeIcon) {
    togglePassBtn.addEventListener("click", () => {
      const isPassword = regPasswordInput.type === "password";
      regPasswordInput.type = isPassword ? "text" : "password";

      if (isPassword) {
        eyeIcon.innerHTML = `
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l18 18" />
        `;
        togglePassBtn.style.color = "#e5a93c";
      } else {
        eyeIcon.innerHTML = `
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
        `;
        togglePassBtn.style.color = "#94a3b8";
      }
    });
  }

  // Dynamic Authorization Letter Upload Logic
  function handleOwnershipToggle() {
    if (ownerBorrowed && ownerBorrowed.checked) {
      if (authLetterField) authLetterField.classList.remove("d-none");
      if (authFileInput) authFileInput.required = true;
    } else {
      if (authLetterField) authLetterField.classList.add("d-none");
      if (authFileInput) {
        authFileInput.required = false;
        authFileInput.value = "";
      }
    }
  }

  if (ownerRegistered && ownerBorrowed) {
    ownerRegistered.addEventListener("change", handleOwnershipToggle);
    ownerBorrowed.addEventListener("change", handleOwnershipToggle);
  }

  // View Toggles
  if (toggleSignup) {
    toggleSignup.addEventListener("click", (e) => {
      e.preventDefault();
      loginSection.classList.add("d-none");
      if (mfaSection) mfaSection.classList.add("d-none");
      signupSection.classList.remove("d-none");
      alertBox.classList.add("d-none");

      // Reset Registration View to Step 1
      if (regEmailPreVerifyStep) regEmailPreVerifyStep.classList.remove("d-none");
      if (regEmailInputBlock) regEmailInputBlock.classList.remove("d-none");
      if (regOtpInputBlock) regOtpInputBlock.classList.add("d-none");
      if (regFullFormStep) regFullFormStep.classList.add("d-none");
      if (regSuccessStep) regSuccessStep.classList.add("d-none");
    });
  }

  if (backToLoginFromSignup) {
    backToLoginFromSignup.addEventListener("click", (e) => {
      e.preventDefault();
      signupSection.classList.add("d-none");
      if (mfaSection) mfaSection.classList.add("d-none");
      loginSection.classList.remove("d-none");
      alertBox.classList.add("d-none");
    });
  }

  if (toggleForgot) {
    toggleForgot.addEventListener("click", (e) => {
      e.preventDefault();
      loginSection.classList.add("d-none");
      if (mfaSection) mfaSection.classList.add("d-none");
      forgotSection.classList.remove("d-none");
      alertBox.classList.add("d-none");
      
      if (requestEmailStep) requestEmailStep.classList.remove("d-none");
      if (emailSentStep) emailSentStep.classList.add("d-none");
      if (tokenSection) tokenSection.classList.add("d-none");
    });
  }

  if (backToLoginFromForgot) {
    backToLoginFromForgot.addEventListener("click", (e) => {
      e.preventDefault();
      forgotSection.classList.add("d-none");
      if (mfaSection) mfaSection.classList.add("d-none");
      loginSection.classList.remove("d-none");
      alertBox.classList.add("d-none");
      if (window.location.search.includes("token")) {
        window.history.replaceState({}, document.title, window.location.pathname);
      }
    });
  }

  if (cancelMfaBtn) {
    cancelMfaBtn.addEventListener("click", (e) => {
      e.preventDefault();
      if (mfaSection) mfaSection.classList.add("d-none");
      if (loginSection) loginSection.classList.remove("d-none");
      alertBox.classList.add("d-none");
    });
  }

  // --- REGISTRATION STEP 1A: Dispatch Verification Code to Prospective Email ---
  if (sendRegCodeBtn) {
    sendRegCodeBtn.addEventListener("click", async (e) => {
      e.preventDefault();
      const email = regPreVerifyEmail ? regPreVerifyEmail.value.trim() : "";

      if (!email) {
        showAlert("Please enter your official UMak email address.", false);
        return;
      }

      sendRegCodeBtn.disabled = true;
      sendRegCodeBtn.textContent = "Dispatching Code via SMTP...";

      try {
        const res = await fetch("authentication.php", {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ action: "send_registration_otp", email: email })
        });
        const data = await res.json();

        if (data.success) {
          showAlert(data.message, true);
          regEmailInputBlock.classList.add("d-none");
          regOtpInputBlock.classList.remove("d-none");
          if (regVerifyOtp) {
            regVerifyOtp.value = "";
            regVerifyOtp.focus();
          }
        } else {
          showAlert(data.message, false);
        }
      } catch (err) {
        showAlert("Failed to contact verification server. Please check SMTP settings.", false);
      } finally {
        sendRegCodeBtn.disabled = false;
        sendRegCodeBtn.textContent = "Send Verification Code →";
      }
    });
  }

  // Change Email Button in Step 1
  if (changeRegEmailBtn) {
    changeRegEmailBtn.addEventListener("click", (e) => {
      e.preventDefault();
      regOtpInputBlock.classList.add("d-none");
      regEmailInputBlock.classList.remove("d-none");
      alertBox.classList.add("d-none");
    });
  }

  // --- REGISTRATION STEP 1B: Verify Registration Code & Unlock Form ---
  if (verifyRegCodeBtn) {
    verifyRegCodeBtn.addEventListener("click", async (e) => {
      e.preventDefault();
      const code = regVerifyOtp ? regVerifyOtp.value.trim() : "";

      if (code.length !== 6) {
        showAlert("Please enter a valid 6-digit verification code.", false);
        return;
      }

      verifyRegCodeBtn.disabled = true;
      verifyRegCodeBtn.textContent = "Verifying Code...";

      try {
        const res = await fetch("authentication.php", {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ action: "verify_registration_otp", code: code })
        });
        const data = await res.json();

        if (data.success) {
          showAlert(data.message, true);
          // Unlock the full form containing personal details AND document uploads
          regEmailPreVerifyStep.classList.add("d-none");
          regFullFormStep.classList.remove("d-none");
          if (lockedRegEmail) lockedRegEmail.value = data.email;
        } else {
          showAlert(data.message, false);
        }
      } catch (err) {
        showAlert("Verification request failed. Please try again.", false);
      } finally {
        verifyRegCodeBtn.disabled = false;
        verifyRegCodeBtn.textContent = "Verify Email & Unlock Form →";
      }
    });
  }

  // --- REGISTRATION STEP 2: Submit Details + Document Uploads ---
  if (detailedSignupForm) {
    detailedSignupForm.addEventListener("submit", async (e) => {
      e.preventDefault();
      if (submitRegBtn) {
        submitRegBtn.disabled = true;
        submitRegBtn.textContent = "Validating and Uploading Credentials...";
      }

      const formData = new FormData(detailedSignupForm);

      try {
        const res = await fetch("authentication.php", {
          method: "POST",
          body: formData
        });
        const data = await res.json();

        if (data.success) {
          showAlert(data.message, true);
          // Transition to Step 3: Completion card with direct button to dashboard
          regFullFormStep.classList.add("d-none");
          regSuccessStep.classList.remove("d-none");

          if (proceedToDocumentsBtn) {
            proceedToDocumentsBtn.onclick = (btnEvt) => {
              btnEvt.preventDefault();
              window.location.href = data.redirect;
            };
          }
        } else {
          showAlert(data.message, false);
        }
      } catch (err) {
        showAlert("Upload error: Please ensure file sizes are reasonable and try again.", false);
      } finally {
        if (submitRegBtn) {
          submitRegBtn.disabled = false;
          submitRegBtn.textContent = "Submit Permit Application & Documents →";
        }
      }
    });
  }

  // Form Direct Login -> Dispatches 6-Digit MFA Passcode
  if (loginForm) {
    loginForm.addEventListener("submit", async (e) => {
      e.preventDefault();
      const email = document.getElementById("loginEmail").value.trim();
      const password = document.getElementById("loginPassword").value;

      if (loginSubmitBtn) {
        loginSubmitBtn.disabled = true;
        loginSubmitBtn.textContent = "Verifying Credentials...";
      }

      try {
        const res = await fetch("authentication.php", {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ action: "login", email, password })
        });
        const data = await res.json();

        if (data.success && data.require_mfa) {
          loginSection.classList.add("d-none");
          mfaSection.classList.remove("d-none");
          if (mfaTargetEmail) mfaTargetEmail.textContent = data.email;
          if (mfaOtpInput) {
            mfaOtpInput.value = "";
            mfaOtpInput.focus();
          }
          showAlert("Authentication passcode dispatched to your email.", true);
        } else if (data.success && data.redirect) {
          window.location.href = data.redirect;
        } else {
          showAlert(data.message, false);
        }
      } catch (err) {
        showAlert("Server connection failed. Please check network connectivity.", false);
      } finally {
        if (loginSubmitBtn) {
          loginSubmitBtn.disabled = false;
          loginSubmitBtn.textContent = "Sign In as Student →";
        }
      }
    });
  }

  // Verify MFA Passcode
  if (mfaForm) {
    mfaForm.addEventListener("submit", async (e) => {
      e.preventDefault();
      const otp = mfaOtpInput.value.trim();

      if (otp.length !== 6) {
        showAlert("Please enter a valid 6-digit passcode.", false);
        return;
      }

      if (mfaSubmitBtn) {
        mfaSubmitBtn.disabled = true;
        mfaSubmitBtn.textContent = "Validating Code...";
      }

      try {
        const res = await fetch("authentication.php", {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ action: "verify_mfa", otp })
        });
        const data = await res.json();

        if (data.success) {
          showAlert("Two-factor authentication successful! Redirecting...", true);
          window.location.href = data.redirect;
        } else {
          showAlert(data.message, false);
        }
      } catch (err) {
        showAlert("Verification request failed. Please try again.", false);
      } finally {
        if (mfaSubmitBtn) {
          mfaSubmitBtn.disabled = false;
          mfaSubmitBtn.textContent = "Verify & Complete Sign In →";
        }
      }
    });
  }

  // Send Recovery Email via SMTP
  if (sendRecoveryBtn) {
    sendRecoveryBtn.addEventListener("click", async (e) => {
      e.preventDefault();
      const emailInput = document.getElementById("recoveryEmail");
      const email = emailInput ? emailInput.value.trim() : "";

      if (!email) {
        showAlert("Please provide your registered institutional email.", false);
        return;
      }

      sendRecoveryBtn.disabled = true;
      sendRecoveryBtn.textContent = "Dispatching Link via SMTP...";

      try {
        const res = await fetch("authentication.php", {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ action: "forgot_password", email: email })
        });
        
        const data = await res.json();

        if (data.success) {
          if (requestEmailStep) requestEmailStep.classList.add("d-none");
          if (emailSentStep) emailSentStep.classList.remove("d-none");
          if (tokenSection) tokenSection.classList.add("d-none");
          if (alertBox) alertBox.classList.add("d-none");
        } else {
          showAlert(data.message, false);
        }
      } catch (err) {
        showAlert("SMTP Dispatch error. Please verify mailer settings.", false);
      } finally {
        sendRecoveryBtn.disabled = false;
        sendRecoveryBtn.textContent = "Send Password Reset Link";
      }
    });
  }

  // Set New Password & Unlock Account
  if (unlockBtn) {
    unlockBtn.addEventListener("click", async (e) => {
      e.preventDefault();
      const tokenInput = document.getElementById("recoveryToken");
      const passInput = document.getElementById("newPassword");
      const recovery_token = tokenInput ? tokenInput.value.trim() : "";
      const new_password = passInput ? passInput.value : "";

      if (!new_password) {
        showAlert("Please enter a new password.", false);
        return;
      }

      if (!recovery_token) {
        showAlert("Missing or invalid reset token. Please request a new link.", false);
        return;
      }

      unlockBtn.disabled = true;
      unlockBtn.textContent = "Updating Password...";

      try {
        const res = await fetch("authentication.php", {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ action: "unlock_account", recovery_token, new_password })
        });
        const data = await res.json();

        if (data.success) {
          showAlert(data.message, true);
          setTimeout(() => {
            window.location.href = "authentication.php?mode=login";
          }, 1500);
        } else {
          showAlert(data.message, false);
        }
      } catch (err) {
        showAlert("Error updating credentials. Please try again.", false);
      } finally {
        unlockBtn.disabled = false;
        unlockBtn.textContent = "Set New Password & Unlock Account";
      }
    });
  }
});