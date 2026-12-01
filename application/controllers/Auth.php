<?php if (!defined('BASEPATH')) exit('No direct script access allowed');

/**
 * @property load $load
 * @property access $access
 * @property form_validation $form_validation
 * @property session $session
 * @property cart $cart
 * @property input $input
 * @property output $output
 * @property router $router
 * @property db $db
 * @property User_model $User_model
 * @property Login_rate_limiter $login_rate_limiter
 */

class Auth extends CI_Controller
{
	function __construct()
	{
		parent::__construct();
		$this->load->model('User_model');
		$this->load->library('form_validation');
		$this->load->library('login_rate_limiter');
	}

	// HALAMAN FORM LOGIN
	public function index()
	{
		$this->load->helper('form');
		$data['title'] = 'Halaman Login';
		if (!$this->access->is_login()) {
			$this->load->view('auth/login', $data);
		} else {
			redirect('dashboard');
		}
	}

	// PROSES LOGIN
	function login()
	{
		if (strtoupper($this->input->method(TRUE)) !== 'POST') {
			$this->output->set_status_header(405);
			echo json_encode(array(
				'status' => 0,
				'error' => '<p>Metode request tidak diizinkan.</p>',
			));
			return;
		}

		$client_ip = $this->login_rate_limiter->get_client_ip();

		// 1. Cek rate limit per IP sebelum validasi/query database
		$ip_lock = $this->login_rate_limiter->check_login_ip($client_ip);
		if (!$ip_lock['allowed']) {
			$this->_send_rate_limit_response($ip_lock['retry_after'], 'login_ip', $client_ip);
			return;
		}

		$ip_burst = $this->login_rate_limiter->consume_login_ip_burst($client_ip);
		if (!$ip_burst['allowed']) {
			$this->_send_rate_limit_response($ip_burst['retry_after'], 'login_ip', $client_ip);
			return;
		}

		// 2. Validasi input server-side
		$this->form_validation->set_rules('username', 'Username', 'trim|required|max_length[100]|strip_tags');
		$this->form_validation->set_rules('password', 'Password', 'trim|required|max_length[255]');

		if ($this->form_validation->run() == FALSE) {
			echo json_encode(array(
				'status' => 0,
				'error' => validation_errors(),
			));
			return;
		}

		$username = (string) $this->input->post('username', TRUE);
		$password = (string) $this->input->post('password', TRUE);

		// 3. Cek rate limit per username/email sebelum query database
		$id_check = $this->login_rate_limiter->check_login_identifier($username);
		if (!$id_check['allowed']) {
			$this->_send_rate_limit_response($id_check['retry_after'], 'login_identifier', $client_ip, $username);
			return;
		}

		// 4. Proses autentikasi eksisting
		$login = $this->access->login($username, $password);
		if ($login == 1) {
			$this->login_rate_limiter->clear_login_identifier($username);
			$user_email = (string) $this->session->userdata('email');
			if ($user_email !== '') {
				$this->login_rate_limiter->clear_login_identifier($user_email);
			}

			$this->session->sess_regenerate(FALSE);
			echo json_encode(array('status' => 1));
			return;
		}

		// 5. Catat kegagalan dan terapkan lockout proporsional jika batas tercapai
		$fail_state = $this->login_rate_limiter->record_login_failure($client_ip, $username);
		if (!empty($fail_state['ip_locked']) || !empty($fail_state['identifier_locked'])) {
			$context = !empty($fail_state['ip_locked']) ? 'login_ip' : 'login_identifier';
			$this->_send_rate_limit_response((int) $fail_state['retry_after'], $context, $client_ip, $username);
			return;
		}

		// Pesan seragam untuk mencegah username enumeration
		echo json_encode(array(
			'status' => 0,
			'error' => '<p>Username atau password yang dimasukkan salah.</p>',
		));
	}

	/**
	 * Kirim respons rate limit (default HTTP 200 agar tidak ditimpa F5 WAF, atau 429 sesuai konfigurasi) dan catat log keamanan.
	 *
	 * @param int $retry_after
	 * @param string $context
	 * @param string $client_ip
	 * @param string $identifier
	 * @return void
	 */
	private function _send_rate_limit_response($retry_after, $context, $client_ip, $identifier = '')
	{
		$retry_seconds = max(1, (int) $retry_after);
		$masked_id = $identifier !== '' ? substr($this->login_rate_limiter->normalize_identifier($identifier), 0, 32) : '-';
		log_message('error', '[AUTH_RATE_LIMIT] context=' . $context . ' ip=' . $client_ip . ' id=' . $masked_id . ' retry_after=' . $retry_seconds);

		$status_code = $this->login_rate_limiter->get_http_status_code();
		if ($status_code !== 200) {
			$this->output->set_status_header($status_code);
		}
		if ($status_code === 429) {
			$this->output->set_header('Retry-After: ' . $retry_seconds);
		}

		echo json_encode(array(
			'status' => 0,
			'rate_limited' => TRUE,
			'error' => '<p>' . $this->login_rate_limiter->format_retry_message($retry_seconds, $context) . '</p>',
			'retry_after' => $retry_seconds,
		));
	}

	// PROSES LOGOUT
	function logout()
	{
		$this->access->logout();
		$this->session->sess_destroy();
		$this->cart->destroy();
		redirect('auth');
	}

	function check_login()
	{
		if ($this->router->fetch_method() === 'check_login') {
			show_404();
			return;
		}

		$username = $this->input->post('username', TRUE);
		$password = $this->input->post('password', TRUE);

		$login = $this->access->login($username, $password);
		if ($login == 1) {
			return TRUE;
		}

		$this->form_validation->set_message('check_login', 'Username atau password yang dimasukkan salah.');
		return FALSE;
	}

	public function _rules()
	{
		$this->form_validation->set_rules('nama', 'Nama Lengkap', 'trim|required|strip_tags');
		$this->form_validation->set_rules('email', 'Email', 'trim|required|valid_email');
		$this->form_validation->set_rules('telp', 'Nomor Telepon', 'trim|required|is_numeric|strip_tags');
		$this->form_validation->set_rules('username', 'Username', 'trim|required|strip_tags');
		$this->form_validation->set_rules('password', 'Password', 'trim|required|strip_tags');

		$this->form_validation->set_error_delimiters('<span class="text-danger">', '</span>');
	}

	// HALAMAN FORM REGISTER
	public function register_pemohon()
	{
		if (!$this->access->is_login()) {
			$data = array(
				'button' 			=> 'Create',
				'username' 			=> set_value('username'),
				'nama' 				=> set_value('nama'),
				'telp' 				=> set_value('telp'),
				'email'				=> set_value('email'),
				'password' 			=> set_value('password')
			);
			$this->load->view('auth/register', $data);
		} else {
			redirect('dashboard');
		}
	}

	// PROSES REGISTER
	public function register_action()
	{
		date_default_timezone_set('Asia/Bangkok');

		$this->_rules();

		if ($this->form_validation->run() == FALSE) {
			$this->register_pemohon();
		} else {
			$data = array(
				'username' 			=> $this->input->post('username', TRUE),
				'nama' 				=> $this->input->post('nama', TRUE),
				'telp' 				=> $this->input->post('telp', TRUE),
				'email'				=> $this->input->post('email', TRUE),
				'password' 			=> sha1($this->input->post('password', TRUE)),
				'level' 			=> 'pemohon'
			);
			$this->db->set('id', 'UUID()', FALSE);
			$this->User_model->insert($data);

			$this->session->set_flashdata('message', 'Registrasi Berhasil, Silahkan login!!');
			redirect(site_url('login'));
		}
	}
}

/* End of file auth.php */
/* Location: ./application/controllers/auth.php */