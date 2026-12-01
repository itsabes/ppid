<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Login_rate_limiter
 *
 * Pembatas laju percobaan login dan lupa password berbasis file atomik (flock)
 * untuk CodeIgniter 3 / PHP 7.4+ tanpa memerlukan perubahan skema database.
 */
class Login_rate_limiter
{
	/**
	 * @var array
	 */
	protected $config = array();

	/**
	 * @var string|null
	 */
	protected $storage_dir = NULL;

	/**
	 * @var callable|null
	 */
	protected $time_callback = NULL;

	/**
	 * @param array $params Override konfigurasi (opsional, berguna untuk pengujian)
	 */
	public function __construct($params = array())
	{
		$defaults = $this->get_default_config();
		$file_config = array();

		if (function_exists('get_instance')) {
			$CI = &get_instance();
			if (is_object($CI) && isset($CI->config)) {
				$CI->config->load('rate_limit', FALSE, TRUE);
				$loaded = $CI->config->item('rate_limit');
				if (is_array($loaded)) {
					$file_config = $loaded;
				}
			}
		}

		$this->config = $this->merge_config($defaults, $file_config);
		if (is_array($params) && !empty($params)) {
			if (isset($params['time_callback']) && is_callable($params['time_callback'])) {
				$this->time_callback = $params['time_callback'];
				unset($params['time_callback']);
			}
			$this->config = $this->merge_config($this->config, $params);
		}

		$this->storage_dir = $this->resolve_storage_dir();
	}

	/**
	 * Mendapatkan IP client asli dengan validasi trusted proxy (anti XFF spoofing).
	 *
	 * @param array|null $server
	 * @return string
	 */
	public function get_client_ip($server = NULL)
	{
		$srv = is_array($server) ? $server : $_SERVER;

		$remote_addr = isset($srv['REMOTE_ADDR']) ? trim((string) $srv['REMOTE_ADDR']) : '';
		if (!$this->is_valid_ip($remote_addr)) {
			return '0.0.0.0';
		}

		$trust_proxy = !empty($this->config['trust_proxy']);
		$trusted_proxies = isset($this->config['trusted_proxies']) && is_array($this->config['trusted_proxies'])
			? $this->config['trusted_proxies']
			: array();

		if (!$trust_proxy || !$this->ip_in_list($remote_addr, $trusted_proxies)) {
			return $remote_addr;
		}

		$proxy_headers = isset($this->config['proxy_headers']) && is_array($this->config['proxy_headers'])
			? $this->config['proxy_headers']
			: array('HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP');

		foreach ($proxy_headers as $header) {
			if (!isset($srv[$header]) || trim((string) $srv[$header]) === '') {
				continue;
			}

			$raw = (string) $srv[$header];
			if ($header === 'HTTP_X_FORWARDED_FOR') {
				$resolved = $this->resolve_forwarded_for($raw, $trusted_proxies);
				if ($resolved !== NULL) {
					return $resolved;
				}
			} else {
				$candidate = trim($raw);
				if ($this->is_valid_ip($candidate)) {
					return $candidate;
				}
			}
		}

		return $remote_addr;
	}

	/**
	 * Cek apakah suatu IP cocok dengan salah satu IP atau CIDR dalam daftar.
	 *
	 * @param string $ip
	 * @param array $cidrs
	 * @return bool
	 */
	public function ip_in_list($ip, $cidrs)
	{
		if (!$this->is_valid_ip($ip) || !is_array($cidrs)) {
			return FALSE;
		}

		foreach ($cidrs as $cidr) {
			if ($this->ip_matches_cidr($ip, (string) $cidr)) {
				return TRUE;
			}
		}

		return FALSE;
	}

	/**
	 * Normalisasi username atau email agar tidak dapat di-bypass dengan spasi/kapitalisasi.
	 *
	 * @param string $identifier
	 * @return string
	 */
	public function normalize_identifier($identifier)
	{
		$clean = trim((string) $identifier);
		if ($clean === '') {
			return '';
		}

		if (strlen($clean) > 255) {
			$clean = substr($clean, 0, 255);
		}

		if (function_exists('mb_strtolower')) {
			return mb_strtolower($clean, 'UTF-8');
		}

		return strtolower($clean);
	}

	/**
	 * Cek apakah IP sedang berada dalam status lockout login.
	 *
	 * @param string $ip
	 * @return array
	 */
	public function check_login_ip($ip)
	{
		if (empty($this->config['enabled'])) {
			return array('allowed' => TRUE, 'retry_after' => 0, 'reason' => NULL);
		}

		$now = $this->current_time();
		return $this->check_lockout_bucket('login_ip_fail', (string) $ip, 'ip_lockout', $now);
	}

	/**
	 * Cek dan catat batas burst request login per IP (sliding window).
	 *
	 * @param string $ip
	 * @return array
	 */
	public function consume_login_ip_burst($ip)
	{
		if (empty($this->config['enabled'])) {
			return array('allowed' => TRUE, 'retry_after' => 0, 'reason' => NULL);
		}

		$cfg = $this->config['login'];
		$max = (int) $cfg['ip_burst_max'];
		$window = (int) $cfg['ip_burst_window'];
		$now = $this->current_time();

		$result = array('allowed' => TRUE, 'retry_after' => 0, 'reason' => NULL);

		$this->mutate_bucket('login_ip_burst', (string) $ip, function ($state) use ($max, $window, $now, &$result) {
			$attempts = $this->prune_attempts(isset($state['attempts']) ? $state['attempts'] : array(), $now, $window);

			if (count($attempts) >= $max) {
				$oldest = (int) $attempts[0];
				$retry_after = max(1, ($oldest + $window) - $now);
				$result = array(
					'allowed' => FALSE,
					'retry_after' => $retry_after,
					'reason' => 'ip_burst',
				);
				return array('state' => array('attempts' => $attempts), 'dirty' => FALSE);
			}

			$attempts[] = $now;
			return array('state' => array('attempts' => $attempts), 'dirty' => TRUE);
		});

		return $result;
	}

	/**
	 * Cek apakah username/email sedang berada dalam status lockout login.
	 *
	 * @param string $identifier
	 * @return array
	 */
	public function check_login_identifier($identifier)
	{
		if (empty($this->config['enabled'])) {
			return array('allowed' => TRUE, 'retry_after' => 0, 'reason' => NULL);
		}

		$normalized = $this->normalize_identifier($identifier);
		if ($normalized === '') {
			return array('allowed' => TRUE, 'retry_after' => 0, 'reason' => NULL);
		}

		$now = $this->current_time();
		return $this->check_lockout_bucket('login_id_fail', $normalized, 'identifier_lockout', $now);
	}

	/**
	 * Catat kegagalan login untuk IP dan username/email, serta picu lockout jika mencapai ambang batas.
	 *
	 * @param string $ip
	 * @param string $identifier
	 * @return array
	 */
	public function record_login_failure($ip, $identifier)
	{
		if (empty($this->config['enabled'])) {
			return array(
				'ip_locked' => FALSE,
				'ip_retry_after' => 0,
				'identifier_locked' => FALSE,
				'identifier_retry_after' => 0,
				'retry_after' => 0,
			);
		}

		$cfg = $this->config['login'];
		$now = $this->current_time();

		$ip_res = $this->record_failure_bucket(
			'login_ip_fail',
			(string) $ip,
			(int) $cfg['ip_fail_max'],
			(int) $cfg['ip_fail_window'],
			(int) $cfg['ip_lockout_seconds'],
			$now
		);

		$id_res = array('locked' => FALSE, 'retry_after' => 0);
		$normalized = $this->normalize_identifier($identifier);
		if ($normalized !== '') {
			$id_res = $this->record_failure_bucket(
				'login_id_fail',
				$normalized,
				(int) $cfg['identifier_fail_max'],
				(int) $cfg['identifier_fail_window'],
				(int) $cfg['identifier_lockout_seconds'],
				$now
			);
		}

		return array(
			'ip_locked' => $ip_res['locked'],
			'ip_retry_after' => $ip_res['retry_after'],
			'identifier_locked' => $id_res['locked'],
			'identifier_retry_after' => $id_res['retry_after'],
			'retry_after' => max($ip_res['retry_after'], $id_res['retry_after']),
		);
	}

	/**
	 * Hapus catatan kegagalan untuk username/email tertentu saat login berhasil.
	 * Counter gagal per IP sengaja dipertahankan.
	 *
	 * @param string $identifier
	 * @return void
	 */
	public function clear_login_identifier($identifier)
	{
		$normalized = $this->normalize_identifier($identifier);
		if ($normalized === '' || $this->storage_dir === NULL) {
			return;
		}

		$file = $this->get_bucket_filepath('login_id_fail', $normalized);
		if (is_file($file)) {
			@unlink($file);
		}
	}

	/**
	 * Cek dan catat rate limit permintaan Lupa Password (per IP terlebih dulu, lalu per email).
	 *
	 * @param string $ip
	 * @param string $email
	 * @return array
	 */
	public function consume_forgot_password($ip, $email)
	{
		if (empty($this->config['enabled'])) {
			return array('allowed' => TRUE, 'retry_after' => 0, 'reason' => NULL);
		}

		$cfg = $this->config['forgot_password'];
		$now = $this->current_time();

		$ip_check = $this->consume_quota_bucket(
			'forgot_ip',
			(string) $ip,
			(int) $cfg['ip_max'],
			(int) $cfg['ip_window'],
			(int) $cfg['ip_lockout_seconds'],
			'ip_lockout',
			$now
		);

		if (!$ip_check['allowed']) {
			return $ip_check;
		}

		$normalized_email = $this->normalize_identifier($email);
		if ($normalized_email !== '') {
			$email_check = $this->consume_quota_bucket(
				'forgot_email',
				$normalized_email,
				(int) $cfg['email_max'],
				(int) $cfg['email_window'],
				(int) $cfg['email_lockout_seconds'],
				'email_lockout',
				$now
			);

			if (!$email_check['allowed']) {
				return $email_check;
			}
		}

		return array('allowed' => TRUE, 'retry_after' => 0, 'reason' => NULL);
	}

	/**
	 * Format pesan tunggu rate limit dalam Bahasa Indonesia.
	 *
	 * @param int $seconds
	 * @param string $context
	 * @return string
	 */
	public function format_retry_message($seconds, $context = 'login')
	{
		$duration = $this->format_duration_id($seconds);

		if ($context === 'login_ip') {
			return 'Terlalu banyak percobaan login dari jaringan Anda. Silakan coba lagi dalam ' . $duration . '.';
		}

		if ($context === 'login_identifier') {
			return 'Terlalu banyak percobaan login gagal untuk akun ini. Silakan coba lagi dalam ' . $duration . '.';
		}

		if ($context === 'forgot_password') {
			return 'Terlalu banyak permintaan reset password. Silakan coba lagi dalam ' . $duration . '.';
		}

		return 'Terlalu banyak percobaan login. Silakan coba lagi dalam ' . $duration . '.';
	}

	/**
	 * Mendapatkan HTTP status code respons saat rate limit tercapai.
	 *
	 * @return int
	 */
	public function get_http_status_code()
	{
		$code = isset($this->config['http_status_code']) ? (int) $this->config['http_status_code'] : 200;
		return ($code >= 100 && $code <= 599) ? $code : 200;
	}

	/**
	 * Mendapatkan path direktori penyimpanan aktif (berguna untuk diagnostik/test).
	 *
	 * @return string|null
	 */
	public function get_storage_dir()
	{
		return $this->storage_dir;
	}

	/**
	 * Konfigurasi bawaan jika file config/rate_limit.php belum tersedia.
	 *
	 * @return array
	 */
	protected function get_default_config()
	{
		return array(
			'enabled' => TRUE,
			'http_status_code' => 200,
			'storage_path' => defined('APPPATH') ? APPPATH . 'cache' . DIRECTORY_SEPARATOR . 'rate_limit' : '',
			'fallback_storage_path' => rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'ppid_rate_limit',
			'gc_probability' => 1,
			'gc_max_lifetime' => 3600,
			'gc_max_delete' => 100,
			'trust_proxy' => TRUE,
			'trusted_proxies' => array(
				'127.0.0.1',
				'::1',
				'10.0.0.0/8',
				'172.16.0.0/12',
				'192.168.0.0/16',
			),
			'proxy_headers' => array(
				'HTTP_X_FORWARDED_FOR',
				'HTTP_X_REAL_IP',
			),
			'login' => array(
				'ip_burst_max' => 10,
				'ip_burst_window' => 60,
				'ip_fail_max' => 20,
				'ip_fail_window' => 900,
				'ip_lockout_seconds' => 900,
				'identifier_fail_max' => 5,
				'identifier_fail_window' => 900,
				'identifier_lockout_seconds' => 900,
			),
			'forgot_password' => array(
				'ip_max' => 5,
				'ip_window' => 900,
				'ip_lockout_seconds' => 900,
				'email_max' => 3,
				'email_window' => 900,
				'email_lockout_seconds' => 900,
			),
		);
	}

	/**
	 * Merge konfigurasi 2 level secara aman.
	 *
	 * @param array $base
	 * @param array $override
	 * @return array
	 */
	protected function merge_config($base, $override)
	{
		foreach ($override as $key => $value) {
			if (is_array($value) && isset($base[$key]) && is_array($base[$key]) && $key !== 'trusted_proxies' && $key !== 'proxy_headers') {
				$base[$key] = array_merge($base[$key], $value);
			} else {
				$base[$key] = $value;
			}
		}
		return $base;
	}

	/**
	 * Pastikan direktori penyimpanan ada dan writable, atau fallback ke temp dir.
	 *
	 * @return string|null
	 */
	protected function resolve_storage_dir()
	{
		$candidates = array();
		if (!empty($this->config['storage_path'])) {
			$candidates[] = (string) $this->config['storage_path'];
		}
		if (!empty($this->config['fallback_storage_path'])) {
			$candidates[] = (string) $this->config['fallback_storage_path'];
		}

		foreach ($candidates as $dir) {
			$dir = rtrim($dir, '/\\');
			if ($dir === '') {
				continue;
			}

			if (!is_dir($dir)) {
				@mkdir($dir, 0750, TRUE);
			}

			if (is_dir($dir) && $this->is_dir_writable($dir)) {
				return $dir;
			}
		}

		$this->log_error('Direktori storage rate_limit tidak writable. Rate limiter berjalan dalam mode fail-open.');
		return NULL;
	}

	/**
	 * Cek apakah direktori benar-benar dapat ditulisi (mengatasi bug is_writable() pada Windows).
	 *
	 * @param string $dir
	 * @return bool
	 */
	protected function is_dir_writable($dir)
	{
		if (function_exists('is_really_writable')) {
			return is_really_writable($dir);
		}

		if (DIRECTORY_SEPARATOR === '/') {
			return is_writable($dir);
		}

		$probe = $dir . DIRECTORY_SEPARATOR . '.probe_' . md5(uniqid((string) mt_rand(), TRUE));
		$fp = @fopen($probe, 'ab');
		if ($fp === FALSE) {
			return FALSE;
		}
		fclose($fp);
		@unlink($probe);
		return TRUE;
	}

	/**
	 * Ambil IP client dari X-Forwarded-For dengan iterasi kanan-ke-kiri melewati trusted proxies.
	 *
	 * @param string $header_value
	 * @param array $trusted_proxies
	 * @return string|null
	 */
	protected function resolve_forwarded_for($header_value, $trusted_proxies)
	{
		$parts = explode(',', $header_value);
		$valid_ips = array();

		foreach ($parts as $part) {
			$candidate = trim($part);
			if ($this->is_valid_ip($candidate)) {
				$valid_ips[] = $candidate;
			}
		}

		if (empty($valid_ips)) {
			return NULL;
		}

		for ($i = count($valid_ips) - 1; $i >= 0; $i--) {
			if (!$this->ip_in_list($valid_ips[$i], $trusted_proxies)) {
				return $valid_ips[$i];
			}
		}

		// Jika semua IP di rantai XFF termasuk trusted_proxies (mis. LAN internal), ambil yang paling kiri
		return $valid_ips[0];
	}

	/**
	 * Validasi string alamat IP (IPv4 maupun IPv6).
	 *
	 * @param string $ip
	 * @return bool
	 */
	protected function is_valid_ip($ip)
	{
		return is_string($ip) && $ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== FALSE;
	}

	/**
	 * Pencocokan IP terhadap IP tunggal atau CIDR (IPv4 & IPv6) menggunakan inet_pton.
	 *
	 * @param string $ip
	 * @param string $cidr
	 * @return bool
	 */
	protected function ip_matches_cidr($ip, $cidr)
	{
		$cidr = trim($cidr);
		if ($cidr === '') {
			return FALSE;
		}

		if (strpos($cidr, '/') === FALSE) {
			$ip_bin = @inet_pton($ip);
			$cidr_bin = @inet_pton($cidr);
			return ($ip_bin !== FALSE && $cidr_bin !== FALSE && $ip_bin === $cidr_bin);
		}

		$parts = explode('/', $cidr, 2);
		$subnet = trim($parts[0]);
		$prefix_raw = trim($parts[1]);

		if ($prefix_raw === '' || !ctype_digit($prefix_raw)) {
			return FALSE;
		}

		$ip_bin = @inet_pton($ip);
		$subnet_bin = @inet_pton($subnet);
		if ($ip_bin === FALSE || $subnet_bin === FALSE || strlen($ip_bin) !== strlen($subnet_bin)) {
			return FALSE;
		}

		$max_bits = strlen($ip_bin) * 8;
		$prefix = (int) $prefix_raw;
		if ($prefix < 0 || $prefix > $max_bits) {
			return FALSE;
		}

		$full_bytes = (int) floor($prefix / 8);
		$remainder_bits = $prefix % 8;

		if ($full_bytes > 0 && substr($ip_bin, 0, $full_bytes) !== substr($subnet_bin, 0, $full_bytes)) {
			return FALSE;
		}

		if ($remainder_bits > 0) {
			$mask = (0xFF << (8 - $remainder_bits)) & 0xFF;
			$ip_byte = ord($ip_bin[$full_bytes]);
			$subnet_byte = ord($subnet_bin[$full_bytes]);
			if (($ip_byte & $mask) !== ($subnet_byte & $mask)) {
				return FALSE;
			}
		}

		return TRUE;
	}

	/**
	 * Cek status lockout pada suatu bucket tanpa menambah counter.
	 *
	 * @param string $bucket
	 * @param string $key
	 * @param string $reason
	 * @param int $now
	 * @return array
	 */
	protected function check_lockout_bucket($bucket, $key, $reason, $now)
	{
		$result = array('allowed' => TRUE, 'retry_after' => 0, 'reason' => NULL);
		if ($this->storage_dir === NULL) {
			return $result;
		}

		$file = $this->get_bucket_filepath($bucket, $key);
		if (!is_file($file)) {
			return $result;
		}

		$state = $this->read_bucket_locked($file);
		if (!is_array($state)) {
			return $result;
		}

		$locked_until = isset($state['locked_until']) ? (int) $state['locked_until'] : 0;
		if ($locked_until > $now) {
			$result = array(
				'allowed' => FALSE,
				'retry_after' => $locked_until - $now,
				'reason' => $reason,
			);
		}

		return $result;
	}

	/**
	 * Catat kegagalan baru dan aktifkan lockout apabila jumlah kegagalan mencapai batas.
	 *
	 * @param string $bucket
	 * @param string $key
	 * @param int $max
	 * @param int $window
	 * @param int $lockout_seconds
	 * @param int $now
	 * @return array
	 */
	protected function record_failure_bucket($bucket, $key, $max, $window, $lockout_seconds, $now)
	{
		$result = array('locked' => FALSE, 'retry_after' => 0);

		$this->mutate_bucket($bucket, $key, function ($state) use ($max, $window, $lockout_seconds, $now, &$result) {
			$locked_until = isset($state['locked_until']) ? (int) $state['locked_until'] : 0;
			if ($locked_until > $now) {
				$result = array(
					'locked' => TRUE,
					'retry_after' => $locked_until - $now,
				);
				return array('state' => $state, 'dirty' => FALSE);
			}

			$attempts = $this->prune_attempts(isset($state['attempts']) ? $state['attempts'] : array(), $now, $window);
			$attempts[] = $now;

			if (count($attempts) >= $max) {
				$new_locked_until = $now + $lockout_seconds;
				$result = array(
					'locked' => TRUE,
					'retry_after' => $lockout_seconds,
				);
				return array(
					'state' => array(
						'attempts' => array(),
						'locked_until' => $new_locked_until,
					),
					'dirty' => TRUE,
				);
			}

			return array(
				'state' => array(
					'attempts' => $attempts,
					'locked_until' => 0,
				),
				'dirty' => TRUE,
			);
		});

		return $result;
	}

	/**
	 * Cek dan konsumsi kuota pre-action (meloloskan hingga $max permintaan, memblokir permintaan berikutnya).
	 *
	 * @param string $bucket
	 * @param string $key
	 * @param int $max
	 * @param int $window
	 * @param int $lockout_seconds
	 * @param string $reason
	 * @param int $now
	 * @return array
	 */
	protected function consume_quota_bucket($bucket, $key, $max, $window, $lockout_seconds, $reason, $now)
	{
		$result = array('allowed' => TRUE, 'retry_after' => 0, 'reason' => NULL);

		$this->mutate_bucket($bucket, $key, function ($state) use ($max, $window, $lockout_seconds, $reason, $now, &$result) {
			$locked_until = isset($state['locked_until']) ? (int) $state['locked_until'] : 0;
			if ($locked_until > $now) {
				$result = array(
					'allowed' => FALSE,
					'retry_after' => $locked_until - $now,
					'reason' => $reason,
				);
				return array('state' => $state, 'dirty' => FALSE);
			}

			$attempts = $this->prune_attempts(isset($state['attempts']) ? $state['attempts'] : array(), $now, $window);
			if (count($attempts) >= $max) {
				$new_locked_until = $now + $lockout_seconds;
				$result = array(
					'allowed' => FALSE,
					'retry_after' => $lockout_seconds,
					'reason' => $reason,
				);
				return array(
					'state' => array(
						'attempts' => array(),
						'locked_until' => $new_locked_until,
					),
					'dirty' => TRUE,
				);
			}

			$attempts[] = $now;
			return array(
				'state' => array(
					'attempts' => $attempts,
					'locked_until' => 0,
				),
				'dirty' => TRUE,
			);
		});

		return $result;
	}

	/**
	 * Filter timestamp percobaan yang masih berada di dalam jendela waktu aktif.
	 *
	 * @param mixed $attempts
	 * @param int $now
	 * @param int $window
	 * @return array
	 */
	protected function prune_attempts($attempts, $now, $window)
	{
		if (!is_array($attempts)) {
			return array();
		}

		$cutoff = $now - $window;
		$valid = array();

		foreach ($attempts as $ts) {
			$ts_int = (int) $ts;
			if ($ts_int > $cutoff && $ts_int <= $now + 60) {
				$valid[] = $ts_int;
			}
		}

		sort($valid, SORT_NUMERIC);
		return $valid;
	}

	/**
	 * Baca isi file bucket menggunakan shared lock (LOCK_SH).
	 *
	 * @param string $file
	 * @return array|null
	 */
	protected function read_bucket_locked($file)
	{
		$fp = @fopen($file, 'rb');
		if ($fp === FALSE) {
			return NULL;
		}

		$state = NULL;
		if (@flock($fp, LOCK_SH)) {
			$raw = stream_get_contents($fp);
			@flock($fp, LOCK_UN);
			if (is_string($raw) && $raw !== '') {
				$decoded = json_decode($raw, TRUE);
				if (is_array($decoded)) {
					$state = $decoded;
				}
			}
		}

		@fclose($fp);
		return $state;
	}

	/**
	 * Mutasi file state secara atomik menggunakan exclusive lock (LOCK_EX).
	 *
	 * @param string $bucket
	 * @param string $key
	 * @param callable $callback
	 * @return void
	 */
	protected function mutate_bucket($bucket, $key, $callback)
	{
		if ($this->storage_dir === NULL) {
			return;
		}

		$file = $this->get_bucket_filepath($bucket, $key);
		$fp = @fopen($file, 'c+');
		if ($fp === FALSE) {
			$this->log_error('Gagal membuka file rate_limit: ' . $file);
			return;
		}

		if (!@flock($fp, LOCK_EX)) {
			@fclose($fp);
			$this->log_error('Gagal mengunci file rate_limit: ' . $file);
			return;
		}

		$raw = stream_get_contents($fp);
		$state = array();
		if (is_string($raw) && $raw !== '') {
			$decoded = json_decode($raw, TRUE);
			if (is_array($decoded)) {
				$state = $decoded;
			}
		}

		$outcome = call_user_func($callback, $state);
		if (is_array($outcome) && !empty($outcome['dirty'])) {
			$new_state = isset($outcome['state']) && is_array($outcome['state']) ? $outcome['state'] : array();
			$encoded = json_encode($new_state);
			if ($encoded !== FALSE) {
				ftruncate($fp, 0);
				rewind($fp);
				fwrite($fp, $encoded);
				fflush($fp);
			}
		}

		@flock($fp, LOCK_UN);
		@fclose($fp);

		$this->maybe_gc();
	}

	/**
	 * Bangun nama file aman (tanpa karakter khusus/path traversal).
	 *
	 * @param string $bucket
	 * @param string $key
	 * @return string
	 */
	protected function get_bucket_filepath($bucket, $key)
	{
		$safe_bucket = preg_replace('/[^a-z0-9_]/', '', strtolower((string) $bucket));
		$hash = hash('sha256', $safe_bucket . '|' . (string) $key);
		return $this->storage_dir . DIRECTORY_SEPARATOR . 'rl_' . $safe_bucket . '_' . $hash . '.json';
	}

	/**
	 * Garbage collector probabilistik untuk membersihkan file state kedaluwarsa.
	 *
	 * @return void
	 */
	protected function maybe_gc()
	{
		if ($this->storage_dir === NULL) {
			return;
		}

		$prob = isset($this->config['gc_probability']) ? (int) $this->config['gc_probability'] : 1;
		if ($prob <= 0 || mt_rand(1, 100) > $prob) {
			return;
		}

		$max_lifetime = isset($this->config['gc_max_lifetime']) ? (int) $this->config['gc_max_lifetime'] : 3600;
		$max_delete = isset($this->config['gc_max_delete']) ? (int) $this->config['gc_max_delete'] : 100;
		$cutoff = $this->current_time() - $max_lifetime;

		$files = @glob($this->storage_dir . DIRECTORY_SEPARATOR . 'rl_*.json');
		if (!is_array($files)) {
			return;
		}

		$deleted = 0;
		foreach ($files as $file) {
			if ($deleted >= $max_delete) {
				break;
			}
			$mtime = @filemtime($file);
			if ($mtime !== FALSE && $mtime < $cutoff) {
				if (@unlink($file)) {
					$deleted++;
				}
			}
		}
	}

	/**
	 * Format durasi detik menjadi teks menit/detik Bahasa Indonesia.
	 *
	 * @param int $seconds
	 * @return string
	 */
	protected function format_duration_id($seconds)
	{
		$seconds = max(1, (int) $seconds);
		$minutes = (int) floor($seconds / 60);
		$rem_seconds = $seconds % 60;

		if ($minutes > 0 && $rem_seconds > 0) {
			return $minutes . ' menit ' . $rem_seconds . ' detik';
		}

		if ($minutes > 0) {
			return $minutes . ' menit';
		}

		return $rem_seconds . ' detik';
	}

	/**
	 * Waktu UNIX saat ini (mendukung injeksi callback untuk unit test).
	 *
	 * @return int
	 */
	protected function current_time()
	{
		if ($this->time_callback !== NULL) {
			return (int) call_user_func($this->time_callback);
		}
		return time();
	}

	/**
	 * Tulis pesan error internal menggunakan log_message CI jika tersedia.
	 *
	 * @param string $message
	 * @return void
	 */
	protected function log_error($message)
	{
		if (function_exists('log_message')) {
			@log_message('error', '[Login_rate_limiter] ' . $message);
		}
	}
}
