
document.addEventListener('DOMContentLoaded', () => {
  const btnLacak = document.getElementById('btn-lacak');
  const modal = document.getElementById('modal-verifikasi-hp');
  const btnTutup = document.getElementById('btn-tutup-modal');
  const form = document.getElementById('form-lacak');
  const inputNota = document.getElementById('input-nota');
  const hiddenPin = document.getElementById('hidden-pin');
  const pinInputs = [...document.querySelectorAll('.pin-input')];
  const btnSubmit = document.getElementById('btn-submit-pin');
  const info = document.getElementById('info-percobaan');
  const teks = document.getElementById('teks-percobaan');
  const infoCountdown = document.getElementById('info-countdown');
  const countdown = document.getElementById('countdown-lacak');
  const sisaPin = document.getElementById('sisa-percobaan-pin');

  if (
    !form || !inputNota || !btnLacak || !modal ||
    !btnSubmit || !hiddenPin || !info || !teks ||
    !infoCountdown || !countdown || !sisaPin
  ) return;

  const maks = Number(info.dataset.maksPercobaan || 5);
  const nota = () => inputNota.value.trim().toUpperCase();

  let notaStatus = nota();
  let sisaPercobaan = Number(info.dataset.sisaPercobaan ?? maks);

  let deadline = Date.now() +
    Number(info.dataset.sisaDetik || 0) * 1000;

  let ipDeadline = Date.now() +
    Number(
      document.querySelector('script[data-lacak-ip-lock]')
        ?.dataset.lacakIpLock || 0
    ) * 1000;

  let terkunci = Number(info.dataset.sisaDetik || 0) > 0;

  let checking = false,
      submitting = false,
      verifiedNota = '',
      generation = 0;

  function checkPinComplete() {
    const lengkap = pinInputs.length === 4 &&
      pinInputs.every(el => /^[0-9]$/.test(el.value));

    const aktif = lengkap &&
      !terkunci &&
      !checking &&
      !submitting &&
      verifiedNota === nota();

    btnSubmit.disabled = !aktif;

    for (const cls of [
      'bg-[#E8E4D9]',
      'text-[#938F85]',
      'pointer-events-none'
    ]) {
      btnSubmit.classList.toggle(cls, !aktif);
    }

    for (const cls of [
      'bg-tosca',
      'text-white',
      'hover:bg-tosca-hover',
      'cursor-pointer'
    ]) {
      btnSubmit.classList.toggle(cls, aktif);
    }
  }

  function resetPin() {
    pinInputs.forEach(el => {
      el.value = '';
    });

    hiddenPin.value = '';

    checkPinComplete();
  }

  function renderStatus(message = '') {
    const left = Math.max(
      0,
      Math.ceil(
        (
          Math.max(
            ipDeadline,
            notaStatus === nota() ? deadline : 0
          ) - Date.now()
        ) / 1000
      )
    );

    terkunci = left > 0;

    btnLacak.disabled =
      checking || submitting || terkunci;

    infoCountdown.classList.toggle(
      'hidden',
      !terkunci
    );

    info.classList.toggle(
      'hidden',
      !message && !terkunci && sisaPercobaan === maks
    );

    info.classList.add('text-danger-dark');
    info.classList.remove('text-tosca-dark');

    teks.textContent = message || (
      terkunci
        ? 'Terlalu banyak percobaan. Sisa percobaan: 0.'
        : `Sisa percobaan: ${sisaPercobaan} dari ${maks}.`
    );

    countdown.textContent =
      `${String(Math.floor(left / 60)).padStart(2, '0')}:${String(left % 60).padStart(2, '0')}`;

    sisaPin.textContent =
      `Sisa percobaan: ${sisaPercobaan} dari ${maks}.`;

    sisaPin.classList.toggle(
      'text-danger-dark',
      sisaPercobaan < maks
    );

    sisaPin.classList.toggle(
      'text-gray-400',
      sisaPercobaan === maks
    );

    checkPinComplete();
  }

  function tick() {
    if (!terkunci) return;

    if (Date.now() >= Math.max(deadline, ipDeadline)) {
      sisaPercobaan = maks;
      verifiedNota = '';

      renderStatus(
        'Waktu tunggu selesai. Silakan coba kembali.'
      );
    } else {
      renderStatus();
    }
  }

  setInterval(tick, 250);

  document.addEventListener(
    'visibilitychange',
    tick
  );

  window.addEventListener('pageshow', tick);

  renderStatus();

  // Ganti nota: status lama tidak berlaku.
  // Setiap klik Lacak akan membaca database lagi.

  inputNota.addEventListener('input', () => {
    if (nota() === notaStatus) return;

    generation++;
    checking = false;
    verifiedNota = '';
    notaStatus = nota();
    deadline = 0;

    sisaPercobaan =
      ipDeadline > Date.now() ? 0 : maks;

    modal.classList.add('hidden');

    resetPin();

    btnLacak.textContent = 'Lacak';

    renderStatus();
  });

  // Periksa penguncian IP dan nota sebelum membuka modal PIN.

  btnLacak.addEventListener('click', async e => {
    e.preventDefault();

    if (
      checking ||
      submitting ||
      terkunci ||
      !form.reportValidity()
    ) return;

    const currentNota = nota();

    if (!/^[A-Z0-9-]{1,10}$/.test(currentNota)) {
      renderStatus('Format nomor nota tidak valid.');
      return;
    }

    inputNota.value = currentNota;
    notaStatus = currentNota;

    const requestId = ++generation;

    checking = true;
    verifiedNota = '';

    resetPin();

    btnLacak.disabled = true;
    btnLacak.textContent = 'Memeriksa...';

    const controller = new AbortController();

    const timer = setTimeout(
      () => controller.abort(),
      12000
    );

    try {
      const res = await fetch('/lacak', {
        method: 'POST',
        credentials: 'same-origin',
        cache: 'no-store',

        headers: {
          'Accept': 'application/json',
          'Content-Type':
            'application/x-www-form-urlencoded;charset=UTF-8'
        },

        body: new URLSearchParams({
          aksi_lacak: 'status',
          nota: currentNota
        }),

        signal: controller.signal
      });

      if (
        !res.ok ||
        res.headers.get('X-SIPASTI-Lacak') !== 'dual-lock-v3'
      ) {
        throw Error('Status tidak tersedia');
      }

      const data = await res.json();

      if (
        requestId !== generation ||
        currentNota !== nota()
      ) return;

      if (
        data.ok !== true ||
        !Number.isInteger(data.sisa_detik) ||
        data.sisa_detik < 0 ||
        !Number.isInteger(data.sisa_percobaan) ||
        data.sisa_percobaan < 0 ||
        data.sisa_percobaan > maks
      ) {
        throw Error('Respons tidak valid');
      }

      if (
        !Number.isInteger(data.sisa_detik_ip) ||
        data.sisa_detik_ip < 0 ||
        data.sisa_detik_ip > data.sisa_detik
      ) {
        throw Error('Respons IP tidak valid');
      }

      ipDeadline = Date.now() +
        data.sisa_detik_ip * 1000;

      deadline = Date.now() +
        data.sisa_detik * 1000;

      sisaPercobaan = data.sisa_percobaan;

      checking = false;

      renderStatus();

      if (terkunci) return;

      verifiedNota = currentNota;

      modal.classList.remove('hidden');

      pinInputs[0]?.focus();

    } catch (_) {
      if (requestId !== generation) return;

      checking = false;
      verifiedNota = '';

      renderStatus(
        'Tidak dapat memeriksa batas percobaan. Silakan coba lagi.'
      );

    } finally {
      clearTimeout(timer);

      if (requestId === generation) {
        checking = false;

        btnLacak.disabled =
          submitting || terkunci;

        btnLacak.textContent = 'Lacak';

        checkPinComplete();
      }
    }
  });

  // Tutup modal verifikasi.

  btnTutup?.addEventListener('click', () => {
    modal.classList.add('hidden');

    verifiedNota = '';

    resetPin();
  });

  // Validasi input PIN dan perpindahan fokus otomatis.

  pinInputs.forEach((input, index) => {
    input.addEventListener('input', function () {
      this.value = this.value
        .replace(/[^0-9]/g, '')
        .slice(0, 1);

      if (
        this.value !== '' &&
        index < pinInputs.length - 1
      ) {
        pinInputs[index + 1].focus();
      }

      checkPinComplete();
    });

    input.addEventListener('keydown', function (e) {
      if (
        e.key === 'Backspace' &&
        this.value === '' &&
        index > 0
      ) {
        pinInputs[index - 1].focus();
      }
    });
  });

  // Cegah pengiriman form tanpa verifikasi yang sesuai.

  form.addEventListener('submit', e => {
    if (
      terkunci ||
      checking ||
      verifiedNota !== nota() ||
      !/^\d{4}$/.test(hiddenPin.value)
    ) {
      e.preventDefault();

      if (!terkunci && !checking && !submitting) {
        btnLacak.click();
      }
    }
  });

  // Kirim PIN ke backend.

  btnSubmit.addEventListener('click', e => {
    e.preventDefault();

    const pin = pinInputs
      .map(el => el.value)
      .join('');

    if (
      terkunci ||
      checking ||
      submitting ||
      verifiedNota !== nota() ||
      !/^\d{4}$/.test(pin) ||
      !form.reportValidity()
    ) return;

    hiddenPin.value = pin;

    submitting = true;

    btnSubmit.disabled = true;
    btnSubmit.textContent = 'Memverifikasi...';

    // Backend selalu memeriksa ulang kunci
    // di dalam transaksi.
    // Hasil status bukan izin akses.

    form.method = 'POST';
    form.action = '/lacak';

    form.requestSubmit();
  });
});
