(() => {
  "use strict";

  const script = document.currentScript;
  const token = script?.dataset.token;
  const remaining = Number(script?.dataset.remaining);

  if (!token || !Number.isFinite(remaining)) return;

  const INTERVAL = 180000,
    WARNING = 300000;

  let deadline = Date.now() + Math.max(0, remaining) * 1000;
  let lastTouch = Date.now(),
    lastAttempt = 0,
    pending = false;
  let busy = false,
    expired = false,
    checkedWarning = false,
    failed = false;
  let retryAfter = 0;

  const modal = document.createElement("dialog");

  modal.id = "sipasti-session-warning";
  modal.setAttribute("aria-labelledby", "sipasti-session-title");

  modal.style.cssText =
    "position:fixed;inset:0;margin:auto;width:calc(100% - 2rem);max-width:420px;padding:0;border:0;border-radius:24px;color:inherit;box-shadow:0 18px 60px #0004;";

  const style = document.createElement("style");

  style.textContent =
    "#sipasti-session-warning::backdrop{background:rgba(0,0,0,.45);backdrop-filter:blur(3px)}";

  document.head.append(style);

  modal.innerHTML = `
    <div class="bg-white-light rounded-3xl p-6 text-center">
      <h2 id="sipasti-session-title"
          class="text-xl font-bold text-blue-darker mb-3">
        Sesi Akan Berakhir
      </h2>

      <p id="sipasti-session-message"
         class="text-sm text-white-darker mb-4">
        Anda sudah lama tidak beraktivitas. Sesi akan segera berakhir.
      </p>

      <p id="sipasti-session-clock"
         class="text-3xl font-bold text-orange mb-4"
         style="font-variant-numeric:tabular-nums"
         role="timer">
        05:00
      </p>

      <p id="sipasti-session-hint"
         class="text-xs text-white-darker mb-5"
         aria-live="polite">
        Klik Lanjutkan Sesi agar pekerjaan tidak hilang.
      </p>

      <div class="flex flex-wrap justify-center gap-3">

        <form method="post" action="/logout" style="margin:0">
          <button id="sipasti-session-logout"
                  type="submit"
                  class="px-5 py-2.5 rounded-full border border-gray-300 text-blue-darker font-medium cursor-pointer">
            Keluar
          </button>
        </form>

        <button id="sipasti-session-continue"
                type="button"
                class="px-5 py-2.5 rounded-full bg-tosca-dark text-white-light font-medium cursor-pointer">
          Lanjutkan Sesi
        </button>

      </div>
    </div>`;

  document.body.append(modal);

  const title = modal.querySelector("h2");
  const message = modal.querySelector("#sipasti-session-message");
  const clock = modal.querySelector("#sipasti-session-clock");
  const hint = modal.querySelector("#sipasti-session-hint");
  const button = modal.querySelector("#sipasti-session-continue");
  const logout = modal.querySelector("#sipasti-session-logout");

  modal.addEventListener("cancel", (e) => e.preventDefault());

  function open() {
    if (!modal.open) modal.showModal();
  }

  function showExpired(text) {
    expired = true;
    pending = false;

    title.textContent = "Sesi Telah Berakhir";

    message.textContent = text || "Silakan masuk kembali untuk melanjutkan.";

    clock.textContent = "00:00";

    hint.textContent =
      "Data formulir belum tentu tersimpan. Halaman ini tidak langsung dialihkan.";

    button.textContent = "Masuk Kembali";
    logout.hidden = true;

    open();
  }

  async function request(action) {
    if (busy || expired) return;

    busy = true;
    button.disabled = true;

    const sent = Date.now();

    if (action === "touch") {
      lastAttempt = sent;
      pending = false;
    }

    const controller = new AbortController();

    const timer = setTimeout(() => controller.abort(), 12000);

    try {
      const res = await fetch("/session-ping", {
        method: "POST",
        credentials: "same-origin",
        cache: "no-store",
        redirect: "error",

        headers: {
          "Content-Type": "application/x-www-form-urlencoded;charset=UTF-8",
          Accept: "application/json",
        },

        body: new URLSearchParams({
          action,
          token,
        }),

        signal: controller.signal,
      });

      if (res.status === 401 || res.status === 403) {
        const data = await res.json().catch(() => ({}));

        showExpired(data.message);
        return;
      }

      if (!res.ok) {
        throw Error("Session unavailable");
      }

      const data = await res.json();

      if (
        data.ok !== true ||
        !Number.isFinite(data.remaining) ||
        data.remaining <= 0
      ) {
        throw Error("Invalid session response");
      }

      // Gunakan waktu sisa dari server dan hitung
      // konservatif sejak request dikirim.
      deadline = sent + data.remaining * 1000;

      failed = false;

      retryAfter = deadline <= Date.now() ? Date.now() + 15000 : 0;

      if (action === "touch") {
        lastTouch = sent;
      }

      if (deadline - Date.now() > WARNING) {
        checkedWarning = false;

        if (modal.open) {
          modal.close();
        }
      } else {
        checkedWarning = true;
      }
    } catch (_) {
      failed = true;
      retryAfter = Date.now() + 15000;

      if (action === "touch") {
        pending = true;
      }

      // Gangguan jaringan bukan bukti logout.
      // Jangan hapus form atau alihkan halaman.
    } finally {
      clearTimeout(timer);

      busy = false;
      button.disabled = false;

      tick();
    }
  }

  function tick() {
    if (expired) return;

    const now = Date.now();
    const left = deadline - now;

    if (
      pending &&
      !modal.open &&
      !document.hidden &&
      !busy &&
      now >= retryAfter &&
      now - Math.max(lastTouch, lastAttempt) >= (failed ? 15000 : INTERVAL) &&
      left > 0
    ) {
      void request("touch");
      return;
    }

    if (left > WARNING) return;

    const secs = Math.max(0, Math.ceil(left / 1000));

    clock.textContent = `${String(Math.floor(secs / 60)).padStart(2, "0")}:${String(secs % 60).padStart(2, "0")}`;

    // Periksa sesi server sebelum menyatakan habis.
    // Tab lain mungkin sudah memperpanjang sesi.

    if (!busy && now >= retryAfter && (!checkedWarning || left <= 0)) {
      checkedWarning = true;
      retryAfter = now + 15000;

      void request("status");

      if (left > 0 && !failed && !modal.open) {
        return;
      }
    }

    if (left <= 0 || failed) {
      title.textContent = "Periksa Sesi Login";

      message.textContent =
        "Sesi mungkin telah berakhir atau koneksi sedang terganggu.";

      hint.textContent =
        "Coba Lanjutkan Sesi untuk memeriksa koneksi. Formulir tetap ditampilkan.";
    } else {
      title.textContent = "Sesi Akan Berakhir";

      message.textContent =
        "Anda sudah lama tidak beraktivitas. Sesi akan segera berakhir.";

      hint.textContent = "Klik Lanjutkan Sesi agar pekerjaan tidak hilang.";
    }

    open();
  }

  function activity(e) {
    if (!e.isTrusted || expired || modal.open || document.hidden) {
      return;
    }

    pending = true;
  }

  // Deteksi aktivitas pengguna yang sebenarnya.

  for (const name of [
    "pointerdown",
    "pointermove",
    "keydown",
    "input",
    "change",
    "wheel",
    "touchstart",
  ]) {
    document.addEventListener(name, activity, {
      passive: true,
      capture: true,
    });
  }

  // Tombol Lanjutkan Sesi atau Masuk Kembali.

  button.addEventListener("click", () => {
    if (expired) {
      window.location.assign("/login");
      return;
    }

    void request("touch");
  });

  document.addEventListener("visibilitychange", () => {
    if (!document.hidden) {
      tick();
    }
  });

  window.addEventListener("pageshow", tick);

  setInterval(tick, 1000);

  tick();
})();
