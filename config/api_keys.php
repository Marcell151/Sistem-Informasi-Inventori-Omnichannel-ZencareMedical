<?php
// File: config/api_keys.php
// Biarkan kosong jika ingin mengisi kredensial melalui file .env di root project,
// atau isi langsung melalui menu SuperAdmin > Pengaturan API System.
return array (
  'midtrans' => 
  array (
    'is_active' => true,
    'is_production' => false,
    'server_key' => '',
    'client_key' => '',
  ),
  'rajaongkir' => 
  array (
    'is_active' => true,
    'api_key' => '',
    'account_type' => 'starter',
  ),
);
