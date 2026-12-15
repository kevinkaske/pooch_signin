<?php
declare(strict_types=1);

namespace PoochSignin;

use mysqli_sql_exception;

/**
 * The core's pages, for controllers/signin_controller.php (setup/ has one):
 *
 *   GET  /signin                the sign-in page: every enabled method (views/signin/index.php)
 *   POST /signin/logout         sign out
 *   GET  /signin/add?method=..  add a method to the signed-in account (StartLinks::add())
 *   GET  /signin/connect        a new sign-in matches an account's verified email (views/signin/connect.php)
 *   GET  /signin/confirm?...    sign in the way you did before, to connect the new sign-in (StartLinks::confirm())
 *   POST /signin/separate       make a separate account instead, when allowed
 *   POST /signin/remove         remove one of the account's sign-ins (identity=ID), never the last
 *   GET/POST /signin/dev        development only: sign in as a test user (dev_login)
 *
 * Pooch routes the trait's public methods like any action; its helpers are private or protected.
 */
trait SigninActions
{
	use SignsIn;

	/** GET /signin[?return=/path]: the sign-in page */
	public function index()
	{
		$settings = $this->signinSettings();
		if (isset($_GET['return'])) {
			ReturnPath::remember((string) $_GET['return']);
		}
		if ($this->signinUserId() !== null) {
			$this->redirect(ReturnPath::take($settings['after_sign_in']));
		}
		// Starting over: a half-finished add or confirm no longer applies
		Intent::clear();
		$methods = [];
		foreach (Methods::enabled($settings) as $method) {
			$methods[] = ['name' => $method->name, 'label' => $method->label, 'url' => basePath().$method->startPath, 'partial' => $method->partial];
		}
		$this->values = array_merge((array) $this->values, ['methods' => $methods]);
	}

	/** POST /signin/logout */
	public function logout()
	{
		$settings = $this->signinSettings();
		$this->signinRequirePost();
		$_SESSION = [];
		$this->signinNewSessionId();
		$this->redirect($settings['after_sign_out']);
	}

	/** GET /signin/add?method=...&token=... (StartLinks::add()), or a POST form with the CSRF token */
	public function add()
	{
		$settings = $this->signinSettings();
		$userId = $this->requireSignIn($settings['account_path']);
		$this->signinRequireStartRequest($settings['account_path']);
		$method = Methods::enabledMethod($settings, $this->signinRequestedMethod());
		if ($method === null) {
			$this->redirect($settings['account_path']);
		}
		Intent::begin('link', $method->name, $userId);
		$this->redirect($method->startPath);
	}

	/**
	 * GET /signin/connect: renders views/signin/connect.php with $view_data['email'], ['method']
	 * (the new sign-in's label), ['methods'] (the existing account's methods, each with a link
	 * that confirms with it) and ['allow_separate'].
	 */
	public function connect()
	{
		$settings = $this->signinSettings();
		$offer = $this->signinOffer();
		$this->values = array_merge((array) $this->values, [
			'email' => (string) Identities::email($offer['profile']),
			'method' => $this->signinLabel($offer['method']),
			'methods' => array_map(fn (Method $m): array => ['name' => $m->name, 'label' => $m->label, 'url' => StartLinks::confirm($m->name)],
				$this->signinOfferMethods($settings, $offer)),
			'allow_separate' => $offer['separate'],
		]);
	}

	/** GET /signin/confirm?method=...&token=... (StartLinks::confirm()), or a POST form */
	public function confirm()
	{
		$settings = $this->signinSettings();
		$offer = $this->signinOffer();
		$this->signinRequireStartRequest($settings['connect_path']);
		$wanted = $this->signinRequestedMethod();
		foreach ($this->signinOfferMethods($settings, $offer) as $method) {
			if ($method->name === $wanted) {
				Intent::begin('confirm', $method->name, null);
				$this->redirect($method->startPath);
			}
		}
		$this->redirect($settings['connect_path']);
	}

	/** POST /signin/separate: decline the offer and make a separate account for the new sign-in */
	public function separate()
	{
		$settings = $this->signinSettings();
		$this->signinRequirePost();
		$offer = $this->signinOffer();
		if (!$offer['separate']) {
			flash('error', 'An account with this email already exists. Sign in the way you did before to connect to it.');
			$this->redirect($settings['connect_path']);
		}
		$identities = Identities::fromSettings($this->db, $settings);
		try {
			$userId = $identities->signIn($offer['method'], $offer['subject'], $offer['profile'], fn (array $p): int => $this->signinNewUser($p, $offer['method']));
		} catch (mysqli_sql_exception $e) {
			// 1062, a duplicate key: most likely a unique index on the app's email column. Anything else is a real error.
			if ($e->getCode() !== 1062) {
				throw $e;
			}
			error_log('pooch_signin: could not make a separate account: '.$e->getMessage().'. If users.email has a unique index, set one_account_per_email (see the README).');
			flash('error', 'A separate account couldn\'t be made with this email. Sign in the way you did before to connect to your account.');
			$this->redirect($settings['connect_path']);
		}
		$this->signinStart($userId, $offer['method'], $offer['profile']);
	}

	/** POST /signin/remove (identity=ID): remove one of the signed-in user's sign-ins */
	public function remove()
	{
		$settings = $this->signinSettings();
		$userId = $this->requireSignIn($settings['account_path']);
		$this->signinRequirePost();
		$id = $_POST['identity'] ?? '';
		if (!is_string($id) || !ctype_digit($id)) {
			$this->redirect($settings['account_path']);
		}
		try {
			if (Identities::fromSettings($this->db, $settings)->remove($userId, (int) $id)) {
				flash('notice', 'Sign-in removed.');
			}
		} catch (LastSignIn $e) {
			flash('error', $e->getMessage());
		}
		$this->redirect($settings['account_path']);
	}

	/**
	 * GET /signin/dev: a form to sign in as a test user (views/signin/dev.php). POST (name=...):
	 * sign in as that user. 404 unless dev_login is on in development.
	 */
	public function dev()
	{
		$settings = $this->signinSettings();
		if (!$settings['dev_login']) {
			$this->notFound();
		}
		if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
			return;
		}
		$this->signinRequirePost();
		$name = substr((string) preg_replace('/[^A-Za-z0-9._@+-]/', '', (string) ($_POST['name'] ?? '')), 0, 100);
		if ($name === '') {
			$this->signinFailed('dev', 'Type a name to sign in as.');
		}
		$email = str_contains($name, '@') ? $name : null;
		$this->signinComplete('dev', $name, ['email' => $email, 'email_verified' => $email !== null, 'name' => $name, 'fresh' => true]);
	}

	/** The pending offer, or back to sign-in when there is none */
	private function signinOffer(): array
	{
		// With accounts_by_email there are no offers: this drops one made before it was turned on
		if ($this->signinSettings()['accounts_by_email']) {
			Offer::clear();
		}
		$offer = Offer::current();
		if ($offer === null) {
			flash('error', 'That sign-in expired. Please sign in again.');
			$this->redirect($this->signinSettings()['login_path']);
		}
		return $offer;
	}

	/** @return list<Method> the enabled methods the offer's accounts can sign in with */
	private function signinOfferMethods(array $settings, array $offer): array
	{
		$identities = Identities::fromSettings($this->db, $settings);
		$names = [];
		foreach ($offer['users'] as $userId) {
			$names = array_merge($names, $identities->methodsFor((int) $userId));
		}
		return array_values(array_filter(Methods::enabled($settings), fn (Method $m): bool => in_array($m->name, $names, true)));
	}

	/** add and confirm: a POST with the CSRF token, or a GET with a StartLinks token */
	private function signinRequireStartRequest(string $failurePath): void
	{
		if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
			$this->signinRequirePost();
			return;
		}
		if (!StartLinks::isValid($_GET['token'] ?? null)) {
			flash('error', 'That link has expired. Please try again.');
			$this->redirect($failurePath);
		}
	}

	private function signinRequestedMethod(): string
	{
		$post = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
		$method = $post ? ($_POST['method'] ?? '') : ($_GET['method'] ?? '');
		return is_string($method) ? $method : '';
	}

	/** POST with a valid CSRF token, or back to sign-in with a message */
	private function signinRequirePost(): void
	{
		if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
			header('Allow: POST');
			$this->halt(405, 'Method not allowed');
		}
		if (!csrfTokenIsValid()) {
			flash('error', 'Your session expired. Please try again.');
			$this->redirect($this->signinSettings()['login_path']);
		}
	}
}
