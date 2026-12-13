</main> <!-- Penutup konten utama -->

<!-- ================= FOOTER PELANGGAN ================= -->
<footer class="w-full py-8 mt-auto flex justify-center items-center">
    <p class="text-[12px] md:text-xs text-gray-400 font-light tracking-wide">
        © <?= date('Y') ?> Singhasari Computer
    </p>
</footer>

<!-- Script Khusus Pelanggan (Untuk Pop-up Modal) -->
<script
    src="<?= $base ?>assets/js/pelanggan.js?v=dual-lock-v3"
    data-lacak-ip-lock="<?= (int) ($sisa_detik_ip ?? 0) ?>">
</script>

</body>

</html>