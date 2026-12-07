// static/js/dashboard.js
document.addEventListener("DOMContentLoaded", () => {
  // Live simulated capacity fluctuations
  function updateTelemetry() {
    const outdoorMax = 120;
    const indoorMax = 50;

    const currentOutdoor = Math.floor(Math.random() * (outdoorMax - 20)) + 15;
    const currentIndoor = Math.floor(Math.random() * (indoorMax - 10)) + 5;

    const outElem = document.getElementById("outdoorSlots");
    const inElem = document.getElementById("indoorSlots");

    if (outElem) outElem.textContent = `${currentOutdoor} / ${outdoorMax}`;
    if (inElem) inElem.textContent = `${currentIndoor} / ${indoorMax}`;
  }

  setInterval(updateTelemetry, 7000);

  // Admin one-click lockout release
  document.querySelectorAll(".unlock-btn").forEach((button) => {
    button.addEventListener("click", async (e) => {
      const userId = e.target.getAttribute("data-id");
      const res = await fetch("admin_dashboard.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ action: "admin_unlock_user", user_id: userId })
      });
      const data = await res.json();
      if (data.success) {
        alert(data.message);
        location.reload();
      } else {
        alert(data.message || "Failed to unlock driver.");
      }
    });
  });
});