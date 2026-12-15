<?php
declare(strict_types=1);

namespace PoochSignin\Tests;

use MysqliDb;
use PHPUnit\Framework\TestCase;
use PoochSignin\Identities;
use PoochSignin\Intent;
use PoochSignin\Method;
use PoochSignin\Methods;
use PoochSignin\Offer;
use PoochSignin\StartLinks;
use RuntimeException;

/** The core's sign-in flows, against MySQL (skipped without a server) */
final class FlowTest extends TestCase
{
	private MysqliDb $db;
	private Identities $identities;

	protected function setUp(): void
	{
		$this->db = TestDatabase::connect($this);
		$this->identities = new Identities($this->db, 'members_identities', 'member_id');
		$_SESSION = ['pooch_csrf_token' => 'csrf-test-token'];
		$_GET = [];
		$_POST = [];
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI'] = '/';
		Methods::forgetAll();
		Methods::register(new Method('google', 'Google', '/google/start'));
		Methods::register(new Method('passwordless', 'Email link', '/passwordless/start', 'passwordless/_form'));
		Methods::register(new Method('facebook', 'Facebook', '/facebook/start'));
	}

	private function controller(array $signin = [], string $env = 'prod'): FakeController
	{
		$signin += ['identities_table' => 'members_identities', 'user_column' => 'member_id', 'session_key' => 'member_id'];
		return new FakeController($this->db, ['env' => $env, 'address' => 'https://app.example', 'signin' => $signin]);
	}

	/** Runs $step, which must end the request, and returns how */
	private function stops(callable $step): Stopped
	{
		try {
			$step();
		} catch (Stopped $stopped) {
			return $stopped;
		}
		self::fail('expected the request to end');
	}

	private function complete(FakeController $c, string $method, string $subject, array $profile = []): Stopped
	{
		return $this->stops(fn () => $c->signinComplete($method, $subject, $profile));
	}

	private function errors(): array
	{
		return getFlashMessages('error');
	}

	private function post(array $fields = []): void
	{
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = $fields + ['csrf_token' => 'csrf-test-token'];
	}

	public function testAFirstSignInMakesAUserAndSignsThemIn(): void
	{
		$c = $this->controller();
		$_SESSION['signin_return_to'] = '/notes/5';
		$stop = $this->complete($c, 'google', 'g-1', ['name' => 'Ana']);

		self::assertSame('/notes/5', $stop->to);
		$ana = $c->userId();
		self::assertNotNull($ana);
		self::assertSame('google:Ana', $this->db->where('id', $ana)->getValue('members', 'name'));
		self::assertSame(1, $c->newSessionIds, 'a new session id on sign-in');
		self::assertSame([[$ana, 'google']], $c->signedInHooks);

		$_SESSION = ['pooch_csrf_token' => 'x'];
		self::assertSame('/', $this->complete($c, 'google', 'g-1')->to, 'no return path: after_sign_in');
		self::assertSame($ana, $c->userId(), 'the same user the second time');
	}

	public function testOnlyEnabledMethodsCanSignIn(): void
	{
		$this->expectException(RuntimeException::class);
		$this->complete($this->controller(['methods' => ['google']]), 'facebook', 'f-1');
	}

	public function testAppsMustSayHowToCreateUsers(): void
	{
		$c = new class ($this->db, ['signin' => ['identities_table' => 'members_identities', 'user_column' => 'member_id']]) {
			use \PoochSignin\SignedIn;
			use \PoochSignin\SignsIn { signinComplete as public; }
			public function __construct(public MysqliDb $db, public array $config) {}
			public function redirect($url): void { throw new Stopped('redirect', (string) $url); }
		};
		$this->expectExceptionMessage('signinCreateUser');
		$c->signinComplete('google', 'g-1', []);
	}

	public function testAMatchingVerifiedEmailOffersToConnectInsteadOfMakingASecondAccount(): void
	{
		$c = $this->controller();
		$this->complete($c, 'google', 'g-ana', ['email' => 'ana@example.com', 'email_verified' => true]);
		$ana = $c->userId();
		$_SESSION = ['pooch_csrf_token' => 'csrf-test-token'];

		$stop = $this->complete($c, 'facebook', 'f-ana', ['email' => 'ana@example.com', 'email_verified' => true]);
		self::assertSame('/signin/connect', $stop->to);
		self::assertNull($c->userId(), 'not signed in yet');
		self::assertNull($this->identities->userFor('facebook', 'f-ana'), 'nothing linked yet');

		$c->connect();
		self::assertSame('ana@example.com', $c->values['email']);
		self::assertSame('Facebook', $c->values['method']);
		self::assertSame(['google'], array_column($c->values['methods'], 'name'));
		self::assertTrue($c->values['allow_separate']);

		// Confirm by signing in to Google again, fresh
		$_GET = ['method' => 'google', 'token' => StartLinks::tokenFor('csrf-test-token')];
		self::assertSame('/google/start', $this->stops(fn () => $c->confirm())->to);
		self::assertTrue($c->signinNeedsFreshSignIn('google'));
		self::assertFalse($c->signinNeedsFreshSignIn('facebook'));
		$this->complete($c, 'google', 'g-ana', ['fresh' => true]);

		self::assertSame($ana, $c->userId());
		self::assertSame($ana, $this->identities->userFor('facebook', 'f-ana'), 'Facebook now belongs to Ana');
		self::assertNull(Offer::current());
		self::assertSame(1, (int) $this->db->getValue('members', 'COUNT(*)'));
	}

	public function testConfirmingNeedsAFreshSignInToOneOfTheSuggestedAccounts(): void
	{
		$c = $this->controller();
		$this->complete($c, 'google', 'g-ana', ['email' => 'ana@example.com', 'email_verified' => true]);
		$this->complete($c, 'google', 'g-ben', ['email' => 'ben@example.com', 'email_verified' => true]);
		$_SESSION = ['pooch_csrf_token' => 'csrf-test-token'];
		$this->complete($c, 'facebook', 'f-x', ['email' => 'ana@example.com', 'email_verified' => true]);

		// A remembered (not fresh) Google session isn't proof
		Intent::begin('confirm', 'google', null);
		self::assertSame('/signin/connect', $this->complete($c, 'google', 'g-ana', ['fresh' => false])->to);
		// Ben's account wasn't suggested
		Intent::begin('confirm', 'google', null);
		self::assertSame('/signin/connect', $this->complete($c, 'google', 'g-ben', ['fresh' => true])->to);

		self::assertNull($c->userId());
		self::assertNull($this->identities->userFor('facebook', 'f-x'));
		self::assertNotNull(Offer::current(), 'still waiting to be confirmed');
	}

	public function testConfirmLinksNeedThisSessionsToken(): void
	{
		$c = $this->controller();
		$this->complete($c, 'google', 'g-ana', ['email' => 'ana@example.com', 'email_verified' => true]);
		$_SESSION = ['pooch_csrf_token' => 'csrf-test-token'];
		$this->complete($c, 'facebook', 'f-ana', ['email' => 'ana@example.com', 'email_verified' => true]);

		$_GET = ['method' => 'google', 'token' => StartLinks::tokenFor('another-session')];
		self::assertSame('/signin/connect', $this->stops(fn () => $c->confirm())->to);
		self::assertNull(Intent::for('google'));
		$_GET = ['method' => 'facebook', 'token' => StartLinks::tokenFor('csrf-test-token')];
		self::assertSame('/signin/connect', $this->stops(fn () => $c->confirm())->to, 'not a method of the existing account');
		self::assertNull(Intent::for('facebook'));
	}

	public function testSeparateAccountsAreAllowedUnlessOneAccountPerEmail(): void
	{
		$c = $this->controller();
		$this->complete($c, 'google', 'g-ana', ['email' => 'ana@example.com', 'email_verified' => true]);
		$ana = $c->userId();
		$_SESSION = ['pooch_csrf_token' => 'csrf-test-token'];
		$this->complete($c, 'facebook', 'f-ana', ['email' => 'ana@example.com', 'email_verified' => true]);
		$this->post();
		self::assertSame('/', $this->stops(fn () => $c->separate())->to);
		self::assertNotSame($ana, $c->userId());
		self::assertSame($c->userId(), $this->identities->userFor('facebook', 'f-ana'));

		$strict = $this->controller(['one_account_per_email' => true]);
		$_SESSION = ['pooch_csrf_token' => 'csrf-test-token'];
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->complete($strict, 'passwordless', 'ana@example.com', ['email' => 'ana@example.com', 'email_verified' => true]);
		$this->post();
		self::assertSame('/signin/connect', $this->stops(fn () => $strict->separate())->to);
		self::assertNull($this->identities->userFor('passwordless', 'ana@example.com'));
	}

	public function testASeparateAccountTheAppsUniqueEmailIndexRefusesGoesBackToTheOffer(): void
	{
		$this->db->rawQuery('ALTER TABLE members ADD email VARCHAR(190) NULL UNIQUE');
		$c = $this->controller();
		$c->createUser = fn (array $p): int => (int) $this->db->insert('members', ['email' => $p['email']]);
		$this->complete($c, 'google', 'g-ana', ['email' => 'ana@example.com', 'email_verified' => true]);
		$ana = $c->userId();
		$_SESSION = ['pooch_csrf_token' => 'csrf-test-token'];
		$this->complete($c, 'facebook', 'f-ana', ['email' => 'ana@example.com', 'email_verified' => true]);

		$this->post();
		$log = ini_set('error_log', '/dev/null');
		try {
			$stop = $this->stops(fn () => $c->separate());
		} finally {
			ini_set('error_log', (string) $log);
		}
		self::assertSame('/signin/connect', $stop->to);
		self::assertStringContainsString('couldn\'t be made', implode(' ', $this->errors()));
		self::assertNull($c->userId());
		self::assertNull($this->identities->userFor('facebook', 'f-ana'));
		self::assertSame(1, (int) $this->db->getValue('members', 'COUNT(*)'));

		// The offer still stands, so they can connect instead
		Intent::begin('confirm', 'google', null);
		$this->complete($c, 'google', 'g-ana', ['fresh' => true]);
		self::assertSame($ana, $c->userId());
		self::assertSame($ana, $this->identities->userFor('facebook', 'f-ana'));
	}

	public function testOtherErrorsMakingASeparateAccountArentHidden(): void
	{
		$c = $this->controller();
		$this->complete($c, 'google', 'g-ana', ['email' => 'ana@example.com', 'email_verified' => true]);
		$_SESSION = ['pooch_csrf_token' => 'csrf-test-token'];
		$this->complete($c, 'facebook', 'f-ana', ['email' => 'ana@example.com', 'email_verified' => true]);
		$c->createUser = fn (array $p): int => (int) $this->db->insert('members', ['no_such_column' => 1]);
		$this->post();
		$this->expectException(\mysqli_sql_exception::class);
		$c->separate();
	}

	public function testUnverifiedEmailsNeverSuggestAnAccount(): void
	{
		$c = $this->controller();
		$this->complete($c, 'google', 'g-ana', ['email' => 'ana@example.com', 'email_verified' => true]);
		$ana = $c->userId();
		$_SESSION = ['pooch_csrf_token' => 'x'];
		self::assertSame('/', $this->complete($c, 'facebook', 'f-mallory', ['email' => 'ana@example.com', 'email_verified' => false])->to);
		self::assertNotSame($ana, $c->userId(), 'a new account, never Ana\'s');

		$strict = $this->controller(['one_account_per_email' => true]);
		$_SESSION = ['pooch_csrf_token' => 'x'];
		self::assertSame('/login', $this->complete($strict, 'facebook', 'f-other', ['email' => 'new@example.com', 'email_verified' => false])->to);
		self::assertNull($strict->userId(), 'strict: an unverified email can\'t open an account');
	}

	public function testAddingAMethodToTheAccount(): void
	{
		$c = $this->controller();
		$this->complete($c, 'google', 'g-ana', []);
		$ana = $c->userId();

		$_GET = ['method' => 'passwordless', 'token' => StartLinks::tokenFor('csrf-test-token')];
		self::assertSame('/passwordless/start', $this->stops(fn () => $c->add())->to);
		self::assertSame('/account', $this->complete($c, 'passwordless', 'ana@example.com', ['fresh' => true])->to);
		self::assertSame($ana, $this->identities->userFor('passwordless', 'ana@example.com'));
		self::assertSame(['Email link sign-in added.'], getFlashMessages('notice'));

		$account = $c->account($ana);
		self::assertSame(['Google', 'Email link'], array_column($account['sign_ins'], 'label'));
		self::assertTrue($account['can_remove']);
		self::assertSame(['google', 'passwordless', 'facebook'], array_column($account['can_add'], 'name'));
	}

	public function testAddingNeedsAFreshSignInTheSameUserAndAnUnusedSignIn(): void
	{
		$c = $this->controller();
		$this->complete($c, 'google', 'g-ben', []);
		$this->complete($c, 'google', 'g-ana', []);
		$ana = $c->userId();

		Intent::begin('link', 'facebook', $ana);
		self::assertSame('/account', $this->complete($c, 'facebook', 'f-1', ['fresh' => false])->to);
		self::assertNull($this->identities->userFor('facebook', 'f-1'), 'not fresh: not added');

		Intent::begin('link', 'google', $ana);
		$this->complete($c, 'google', 'g-ben', ['fresh' => true]);
		self::assertNotSame($ana, $this->identities->userFor('google', 'g-ben'), 'Ben\'s sign-in stays Ben\'s');
		self::assertStringContainsString('different account', implode(' ', $this->errors()));

		Intent::begin('link', 'facebook', 999);
		self::assertSame('/login', $this->complete($c, 'facebook', 'f-2', ['fresh' => true])->to, 'an intent for another user');
		self::assertNull($this->identities->userFor('facebook', 'f-2'));
	}

	public function testAddLinksNeedThisSessionsTokenAndAnEnabledMethod(): void
	{
		$c = $this->controller(['methods' => ['google', 'passwordless']]);
		$this->complete($c, 'google', 'g-ana', []);

		$_GET = ['method' => 'passwordless', 'token' => 'forged'];
		self::assertSame('/account', $this->stops(fn () => $c->add())->to);
		self::assertNull(Intent::for('passwordless'));
		$_GET = ['method' => 'facebook', 'token' => StartLinks::tokenFor('csrf-test-token')];
		self::assertSame('/account', $this->stops(fn () => $c->add())->to);
		self::assertNull(Intent::for('facebook'));

		$signedOut = $this->controller();
		$_SESSION = ['pooch_csrf_token' => 'csrf-test-token'];
		$_GET = ['method' => 'passwordless', 'token' => StartLinks::tokenFor('csrf-test-token')];
		self::assertSame('/login', $this->stops(fn () => $signedOut->add())->to);
	}

	public function testAnIntentOnlyAppliesToItsMethodAndOnlyOnce(): void
	{
		$c = $this->controller();
		$this->complete($c, 'google', 'g-ana', []);
		$ana = $c->userId();
		Intent::begin('link', 'facebook', $ana);
		// Signing in with another method is a plain sign-in, and clears the half-finished add
		$this->complete($c, 'passwordless', 'p-1', ['fresh' => true]);
		self::assertNotSame($ana, $this->identities->userFor('passwordless', 'p-1'));
		self::assertNull(Intent::for('facebook'));

		$_SESSION[Intent::SESSION_KEY] = ['mode' => 'link', 'method' => 'facebook', 'user_id' => $ana, 'expires' => time() - 1];
		self::assertNull(Intent::for('facebook'), 'expired');
		$_SESSION[Intent::SESSION_KEY] = ['mode' => 'merge', 'method' => 'facebook', 'user_id' => $ana, 'expires' => time() + 60];
		self::assertNull(Intent::for('facebook'), 'unknown mode');
	}

	public function testFailuresGoBackWhereThePersonStarted(): void
	{
		$c = $this->controller();
		self::assertSame('/login', $this->stops(fn () => $c->signinFailed('google', 'Canceled.'))->to);
		Intent::begin('link', 'google', 1);
		self::assertSame('/account', $this->stops(fn () => $c->signinFailed('google', 'Canceled.'))->to);
		self::assertNull(Intent::for('google'));
		Intent::begin('confirm', 'google', null);
		self::assertSame('/signin/connect', $this->stops(fn () => $c->signinFailed('google', 'Canceled.'))->to);
		self::assertSame(['Canceled.'], array_values(array_unique($this->errors())));
	}

	public function testRemovingASignIn(): void
	{
		$c = $this->controller();
		$this->complete($c, 'google', 'g-ana', []);
		$ana = $c->userId();
		$this->identities->link($ana, 'passwordless', 'ana@example.com', []);
		[$google, $link] = $this->identities->forUser($ana);

		$this->post(['identity' => (string) $google['id']]);
		self::assertSame('/account', $this->stops(fn () => $c->remove())->to);
		self::assertSame(['passwordless'], $this->identities->methodsFor($ana));

		$this->post(['identity' => (string) $link['id']]);
		$this->stops(fn () => $c->remove());
		self::assertSame(['passwordless'], $this->identities->methodsFor($ana), 'never the last one');
		self::assertFalse($c->account($ana)['can_remove']);

		$this->post(['identity' => '1 OR 1=1']);
		$this->stops(fn () => $c->remove());
		$this->post(['identity' => (string) $link['id'], 'csrf_token' => 'wrong']);
		$this->stops(fn () => $c->remove());
		self::assertSame(['passwordless'], $this->identities->methodsFor($ana));

		$_SERVER['REQUEST_METHOD'] = 'GET';
		self::assertSame(405, $this->stops(fn () => $c->remove())->status);
	}

	public function testTheSignInPageListsEnabledMethodsAndClearsHalfFinishedOnes(): void
	{
		$c = $this->controller(['methods' => ['passwordless', 'google']]);
		Intent::begin('link', 'google', 5);
		$_GET = ['return' => '/notes/7'];
		$c->index();
		self::assertSame(['passwordless', 'google'], array_column($c->values['methods'], 'name'));
		self::assertSame(['passwordless/_form', null], array_column($c->values['methods'], 'partial'));
		self::assertSame('/google/start', $c->values['methods'][1]['url']);
		self::assertNull(Intent::for('google'));
		self::assertSame('/notes/7', $_SESSION['signin_return_to']);

		$this->complete($c, 'google', 'g-ana', []);
		$_GET = ['return' => '//evil.example'];
		self::assertSame('/', $this->stops(fn () => $c->index())->to, 'signed in: on to after_sign_in, never off-site');
	}

	public function testSigningOutEndsTheSession(): void
	{
		$c = $this->controller();
		$this->complete($c, 'google', 'g-ana', []);
		$this->post();
		self::assertSame('/', $this->stops(fn () => $c->logout())->to);
		self::assertNull($c->userId());
		self::assertSame(2, $c->newSessionIds);
	}

	public function testDevSignInOnlyInDevelopment(): void
	{
		$this->post(['name' => 'ana@example.test']);
		self::assertSame(404, $this->stops(fn () => $this->controller(['dev_login' => true], 'prod')->dev())->status);

		$c = $this->controller(['dev_login' => true], 'dev');
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$c->dev(); // the form
		self::assertNull($c->userId());
		$this->post(['name' => 'ana@example.test<script>']);
		$this->stops(fn () => $c->dev());
		self::assertSame($c->userId(), $this->identities->userFor('dev', 'ana@example.testscript'));
	}

	private function byEmail(): FakeController
	{
		return $this->controller(['accounts_by_email' => true]);
	}

	private function signedOut(): void
	{
		$_SESSION = ['pooch_csrf_token' => 'csrf-test-token'];
	}

	private static function verified(string $email): array
	{
		return ['email' => $email, 'email_verified' => true];
	}

	private function members(): int
	{
		return (int) $this->db->getValue('members', 'COUNT(*)');
	}

	public function testByEmailAVerifiedAddressReachesTheSameAccountWithEveryMethod(): void
	{
		$c = $this->byEmail();
		$this->complete($c, 'google', 'g-ana', self::verified('Ana@Example.com'));
		$ana = $c->userId();

		$this->signedOut();
		$stop = $this->complete($c, 'passwordless', 'ana@example.com', self::verified(' ana@example.com '));
		self::assertSame('/', $stop->to, 'straight in: no offer');
		self::assertSame($ana, $c->userId());
		self::assertNull(Offer::current());
		self::assertSame(['google', 'passwordless'], $this->identities->methodsFor($ana));

		$this->signedOut();
		$this->complete($c, 'passwordless', 'ana@example.com', self::verified('ana@example.com'));
		self::assertSame($ana, $c->userId(), 'and again');
		self::assertSame(1, $this->members());
	}

	public function testByEmailLookalikeAddressesAreDifferentAccounts(): void
	{
		$c = $this->byEmail();
		$this->complete($c, 'google', 'g-kim', self::verified('kim@example.com'));
		$kim = $c->userId();
		// The database's collation, or Unicode lowercasing (the Kelvin sign), would call these the same
		foreach (['kím@example.com', "\u{212A}im@example.com"] as $i => $other) {
			$this->signedOut();
			$this->complete($c, 'facebook', 'f-'.$i, self::verified($other));
			self::assertNotNull($c->userId());
			self::assertNotSame($kim, $c->userId(), $other);
		}
		self::assertSame(['google'], $this->identities->methodsFor($kim));
	}

	public function testByEmailAnUnverifiedAddressNeverMatchesOrOpensAnAccount(): void
	{
		$c = $this->byEmail();
		$this->complete($c, 'google', 'g-ana', self::verified('ana@example.com'));
		getFlashMessages('error');
		$messages = [];
		foreach (['ana@example.com', 'nobody@example.com'] as $email) {
			foreach ([false, 'true', null] as $i => $claim) {
				$this->signedOut();
				$stop = $this->complete($c, 'facebook', "f-{$i}-{$email}", ['email' => $email, 'email_verified' => $claim]);
				self::assertSame('/login', $stop->to);
				self::assertNull($c->userId());
				self::assertNull($this->identities->userFor('facebook', "f-{$i}-{$email}"));
				$messages = array_merge($messages, $this->errors());
			}
		}
		self::assertCount(1, array_unique($messages), 'the message doesn\'t tell whether the address has an account');
		self::assertStringContainsString('verify your email', $messages[0]);
		self::assertSame(1, $this->members());

		$this->signedOut();
		self::assertSame('/', $this->complete($c, 'facebook', 'f-none', [])->to, 'no email at all: a new account');
		self::assertSame(2, $this->members());
	}

	public function testByEmailAnUnverifiedSignInCantPreHijackAnAccount(): void
	{
		// Before the setting, an attacker opened an account with the victim's address, unverified
		$this->complete($this->controller(), 'facebook', 'f-mallory', ['email' => 'victim@example.com', 'email_verified' => false]);
		$mallory = $this->identities->userFor('facebook', 'f-mallory');

		$c = $this->byEmail();
		$this->signedOut();
		$this->complete($c, 'google', 'g-victim', self::verified('victim@example.com'));
		$victim = $c->userId();
		self::assertNotNull($victim);
		self::assertNotSame($mallory, $victim, 'the victim doesn\'t land in the attacker\'s account');
		self::assertSame(['facebook'], $this->identities->methodsFor($mallory));

		// The attacker still only reaches their own account, even if the address later shows as verified
		foreach ([false, true] as $claim) {
			$this->signedOut();
			$this->complete($c, 'facebook', 'f-mallory', ['email' => 'victim@example.com', 'email_verified' => $claim]);
			self::assertSame($mallory, $c->userId());
			self::assertSame([$victim], $this->identities->usersOwningEmail('victim@example.com'));
		}
		$this->signedOut();
		$this->complete($c, 'passwordless', 'victim@example.com', self::verified('victim@example.com'));
		self::assertSame($victim, $c->userId());
	}

	public function testByEmailTwoAccountsWithTheAddressAreRefusedNotPicked(): void
	{
		$first = $this->identities->signIn('google', 'g-1', self::verified('ana@example.com'), fn (): int => (int) $this->db->insert('members', ['name' => 'one']));
		$second = $this->identities->signIn('facebook', 'f-1', self::verified('ana@example.com'), fn (): int => (int) $this->db->insert('members', ['name' => 'two']));
		$c = $this->byEmail();

		// Signing in the old way still works, and doesn't settle who has the address
		foreach ([['google', 'g-1', $first], ['facebook', 'f-1', $second]] as [$method, $subject, $user]) {
			$this->signedOut();
			$this->complete($c, $method, $subject, self::verified('ana@example.com'));
			self::assertSame($user, $c->userId());
		}
		self::assertSame([$first, $second], $this->identities->usersOwningEmail('ana@example.com'));

		$this->signedOut();
		getFlashMessages('error');
		$file = (string) tempnam(sys_get_temp_dir(), 'signin');
		$log = ini_set('error_log', $file);
		try {
			$stop = $this->complete($c, 'passwordless', 'ana@example.com', self::verified('ana@example.com'));
		} finally {
			ini_set('error_log', (string) $log);
			$logged = (string) file_get_contents($file);
			unlink($file);
		}
		self::assertSame('/login', $stop->to);
		self::assertNull($c->userId());
		self::assertNull($this->identities->userFor('passwordless', 'ana@example.com'));
		self::assertStringContainsString('More than one account', implode(' ', $this->errors()));
		self::assertStringContainsString("users {$first}, {$second} share", $logged);
		self::assertStringNotContainsString('ana@example.com', $logged);
		self::assertSame(2, $this->members());
	}

	public function testByEmailASignInIsNeverMovedToAnotherAccount(): void
	{
		$c = $this->byEmail();
		$this->complete($c, 'google', 'g-ana', self::verified('ana@example.com'));
		$ana = $c->userId();
		$this->signedOut();
		$this->complete($c, 'google', 'g-ben', self::verified('ben@example.com'));
		$ben = $c->userId();

		// Ben's Google address changes to Ana's: still Ben, and the address still leads to Ana
		$this->signedOut();
		$this->complete($c, 'google', 'g-ben', self::verified('ana@example.com'));
		self::assertSame($ben, $c->userId());
		self::assertSame([$ana], $this->identities->usersOwningEmail('ana@example.com'));

		// Nor can Ben add a sign-in with Ana's address
		Intent::begin('link', 'facebook', $ben);
		self::assertSame('/account', $this->complete($c, 'facebook', 'f-ana', ['fresh' => true] + self::verified('ana@example.com'))->to);
		self::assertNull($this->identities->userFor('facebook', 'f-ana'));
	}

	public function testByEmailTheOfferPagesAreUnreachable(): void
	{
		foreach (['connect', 'confirm', 'separate'] as $action) {
			$this->signedOut();
			// Left over from before the setting was turned on
			Offer::begin('facebook', 'f-ana', self::verified('ana@example.com'), [1], true);
			$_SERVER['REQUEST_METHOD'] = 'GET';
			if ($action === 'separate') {
				$this->post();
			}
			$c = $this->byEmail();
			self::assertSame('/login', $this->stops(fn () => $c->$action())->to, $action);
			self::assertNull(Offer::current());
		}
		self::assertSame(0, $this->members());
	}
}
