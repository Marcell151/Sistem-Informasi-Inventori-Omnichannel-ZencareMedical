<?php
// File: laporan/nilai_persediaan.php – Redirected to ketersediaan_stok.php
header('Location: ketersediaan_stok.php' . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : ''));
exit;
