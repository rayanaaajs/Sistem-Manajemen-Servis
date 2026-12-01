document.addEventListener("DOMContentLoaded", () => {
  const btnLacak = document.getElementById("btn-lacak");
  const modalPopUp = document.getElementById("modal-verifikasi-hp");
  const btnTutupModal = document.getElementById("btn-tutup-modal");

  const formLacak = document.getElementById("form-lacak");
  const pinInputs = document.querySelectorAll(".pin-input");
  const btnSubmitPin = document.getElementById("btn-submit-pin");

  const infoPercobaan = document.getElementById("info-percobaan");
  const teksPercobaan = document.getElementById("teks-percobaan");
  const infoCountdown = document.getElementById("info-countdown");
  const countdown = document.getElementById("countdown-lacak");
  const sisaPin = document.getElementById("sisa-percobaan-pin");

  const sisaDetikServer = Number(infoPercobaan?.dataset.sisaDetik ?? 0);
  const maksPercobaan = Number(infoPercobaan?.dataset.maksPercobaan ?? 5);

  const deadline = Date.now() + sisaDetikServer * 1000;
  let terkunci = sisaDetikServer > 0;

  // ========================================
  // COUNTDOWN BATAS PERCOBAAN
  // ========================================

  if (terkunci && infoPercobaan && countdown) {
    let interval;

    const updateCountdown = () => {
      const sisa = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));

      const menit = String(Math.floor(sisa / 60)).padStart(2, "0");
      const detik = String(sisa % 60).padStart(2, "0");

      countdown.textContent = `${menit}:${detik}`;

      if (sisa > 0) return;

      terkunci = false;

      clearInterval(interval);
      document.removeEventListener("visibilitychange", updateCountdown);

      btnLacak.disabled = false;
      infoCountdown.classList.add("hidden");

      teksPercobaan.textContent = `Waktu tunggu selesai. Sisa percobaan: ${maksPercobaan} dari ${maksPercobaan}.`;

      infoPercobaan.classList.remove("text-danger-dark");
      infoPercobaan.classList.add("text-tosca-dark");

      if (sisaPin) {
        sisaPin.textContent = `Sisa percobaan: ${maksPercobaan} dari ${maksPercobaan}.`;

        sisaPin.classList.remove("text-danger-dark");
        sisaPin.classList.add("text-gray-400");
      }

      checkPinComplete();
    };

    interval = setInterval(updateCountdown, 250);

    updateCountdown();

    document.addEventListener("visibilitychange", updateCountdown);
  }

  // ========================================
  // BUKA MODAL VERIFIKASI PIN
  // ========================================

  if (btnLacak && modalPopUp) {
    btnLacak.addEventListener("click", (e) => {
      e.preventDefault();

      if (terkunci) return;

      if (formLacak && !formLacak.reportValidity()) return;

      modalPopUp.classList.remove("hidden");

      if (pinInputs.length > 0) {
        pinInputs[0].focus();
      }
    });
  }

  // ========================================
  // TUTUP MODAL
  // ========================================

  if (btnTutupModal && modalPopUp) {
    btnTutupModal.addEventListener("click", () => {
      modalPopUp.classList.add("hidden");
    });
  }

  // ========================================
  // INPUT PIN EMPAT DIGIT
  // ========================================

  pinInputs.forEach((input, index) => {
    input.addEventListener("input", function () {
      this.value = this.value.replace(/[^0-9]/g, "").slice(0, 1);

      if (this.value !== "" && index < pinInputs.length - 1) {
        pinInputs[index + 1].focus();
      }

      checkPinComplete();
    });

    input.addEventListener("keydown", function (e) {
      if (e.key === "Backspace" && this.value === "" && index > 0) {
        pinInputs[index - 1].focus();
      }
    });
  });

  // ========================================
  // VALIDASI KELENGKAPAN PIN
  // ========================================

  function checkPinComplete() {
    const isComplete =
      pinInputs.length === 4 &&
      [...pinInputs].every((input) => input.value !== "");

    if (!btnSubmitPin) return;

    btnSubmitPin.disabled = !isComplete || terkunci;

    if (isComplete && !terkunci) {
      btnSubmitPin.classList.remove(
        "bg-[#E8E4D9]",
        "text-[#938F85]",
        "pointer-events-none",
      );

      btnSubmitPin.classList.add(
        "bg-tosca",
        "text-white",
        "hover:bg-tosca-hover",
        "cursor-pointer",
      );
    } else {
      btnSubmitPin.classList.add(
        "bg-[#E8E4D9]",
        "text-[#938F85]",
        "pointer-events-none",
      );

      btnSubmitPin.classList.remove(
        "bg-tosca",
        "text-white",
        "hover:bg-tosca-hover",
        "cursor-pointer",
      );
    }
  }

  checkPinComplete();

  // ========================================
  // VALIDASI SUBMIT FORM
  // ========================================

  formLacak?.addEventListener("submit", (e) => {
    if (terkunci) {
      e.preventDefault();
      return;
    }

    const pin =
      formLacak.querySelector('input[name="pin_verifikasi"]')?.value ?? "";

    if (!/^\d{4}$/.test(pin)) {
      e.preventDefault();
      btnLacak?.click();
    }
  });

  // ========================================
  // KIRIM PIN KE BACKEND
  // ========================================

  if (btnSubmitPin && formLacak) {
    btnSubmitPin.addEventListener("click", (e) => {
      e.preventDefault();

      const pin = [...pinInputs].map((input) => input.value).join("");

      if (terkunci || pin.length !== 4) return;

      if (!formLacak.reportValidity()) return;

      let hiddenPin = formLacak.querySelector('input[name="pin_verifikasi"]');

      if (!hiddenPin) {
        hiddenPin = document.createElement("input");
        hiddenPin.type = "hidden";
        hiddenPin.name = "pin_verifikasi";

        formLacak.appendChild(hiddenPin);
      }

      hiddenPin.value = pin;

      // Mencegah pengiriman berulang.
      btnSubmitPin.disabled = true;
      btnSubmitPin.textContent = "Memverifikasi...";

      formLacak.method = "POST";
      formLacak.action = window.location.pathname;

      formLacak.requestSubmit();
    });
  }
});
