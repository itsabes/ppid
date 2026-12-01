<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/*
|--------------------------------------------------------------------------
| Konfigurasi Rate Limit Login & Lupa Password
|--------------------------------------------------------------------------
|
| Menyimpan batas percobaan akses berbasis file atomik (flock) agar
| request brute force ditolak sebelum menyentuh database MySQL.
|
*/

$config['rate_limit'] = array(
	// Aktif/nonaktifkan seluruh mekanisme rate limit
	'enabled' => TRUE,

	// HTTP status code saat rate limit tercapai (200 agar tidak ditimpa jadi 403 oleh F5 BIG-IP WAF; ubah ke 429 jika WAF sudah mengizinkan 429)
	'http_status_code' => 200,

	// Direktori penyimpanan state rate limit (harus writable oleh web server)
	'storage_path' => APPPATH . 'cache' . DIRECTORY_SEPARATOR . 'rate_limit',

	// Direktori cadangan jika storage_path tidak writable (mis. read-only mount di Docker)
	'fallback_storage_path' => rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'ppid_rate_limit',

	// Garbage collection otomatis file kedaluwarsa (probabilitas dalam persen: 1 = 1%)
	'gc_probability' => 1,
	'gc_max_lifetime' => 3600,
	'gc_max_delete' => 100,

	// Percayai header proxy hanya jika REMOTE_ADDR berasal dari trusted proxy (Docker/WAF/LAN)
	'trust_proxy' => TRUE,

	// Daftar IP atau CIDR proxy tepercaya (tambahkan IP WAF Diskominfotik spesifik jika menggunakan IP publik)
	'trusted_proxies' => array(
		'127.0.0.1',
		'::1',
		'10.0.0.0/8',
		'172.16.0.0/12',
		'192.168.0.0/16',
	),

	// Header IP client yang diperiksa ketika request datang dari trusted proxy
	'proxy_headers' => array(
		'HTTP_X_FORWARDED_FOR',
		'HTTP_X_REAL_IP',
	),

	// Aturan Rate Limit untuk endpoint auth/login
	'login' => array(
		// Batas burst per IP: maksimal 10 percobaan dalam 60 detik
		'ip_burst_max' => 10,
		'ip_burst_window' => 60,

		// Batas gagal per IP: maksimal 20 kegagalan dalam 15 menit -> blokir 15 menit
		'ip_fail_max' => 20,
		'ip_fail_window' => 900,
		'ip_lockout_seconds' => 900,

		// Batas gagal per username/email: maksimal 5 kegagalan dalam 15 menit -> blokir 15 menit
		'identifier_fail_max' => 5,
		'identifier_fail_window' => 900,
		'identifier_lockout_seconds' => 900,
	),

	// Aturan Rate Limit untuk endpoint Lupa Password (POST)
	'forgot_password' => array(
		// Batas per IP: maksimal 5 permintaan dalam 15 menit -> blokir 15 menit
		'ip_max' => 5,
		'ip_window' => 900,
		'ip_lockout_seconds' => 900,

		// Batas per email: maksimal 3 permintaan dalam 15 menit -> blokir 15 menit
		'email_max' => 3,
		'email_window' => 900,
		'email_lockout_seconds' => 900,
	),
);
