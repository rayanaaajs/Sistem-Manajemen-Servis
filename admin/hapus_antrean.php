<?php
// Penghapusan permanen nota servis sudah ditiadakan.
http_response_code(410);
header('Content-Type: text/plain; charset=UTF-8');
header('Cache-Control: no-store');
exit('Penghapusan nota servis dinonaktifkan. Gunakan pembatalan servis.');
