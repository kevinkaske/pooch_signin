<?php
declare(strict_types=1);

namespace PoochSignin\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PoochSignin\Method;
use PoochSignin\Methods;
use PoochSignin\ReturnPath;
use PoochSignin\Settings;
use PoochSignin\StartLinks;

final class SettingsTest extends TestCase
{
	protected function setUp(): void
	{
		Methods::forgetAll();
		$_SESSION = [];
	}

	public function testDefaults(): void
	{
		$settings = Settings::fromConfig([]);
		self::assertNull($settings['methods']);
		self::assertSame('user_id', $settings['session_key']);
		self::assertSame('signin_identities', $settings['identities_table']);
		self::assertTrue($settings['offer_connect']);
		self::assertFalse($settings['one_account_per_email']);
		self::assertFalse($settings['dev_login']);
	}

	public function testStrictModeTurnsOnOffers(): void
	{
		$settings = Settings::fromConfig(['signin' => ['offer_connect' => false, 'one_account_per_email' => true]]);
		self::assertTrue($settings['offer_connect']);
	}

	public function testAccountsByEmailIsOffByDefaultAndTurnsOnStrictMode(): void
	{
		self::assertFalse(Settings::fromConfig([])['accounts_by_email']);
		self::assertFalse(Settings::fromConfig(['signin' => ['one_account_per_email' => true]])['accounts_by_email']);
		$settings = Settings::fromConfig(['signin' => ['accounts_by_email' => true, 'one_account_per_email' => false]]);
		self::assertTrue($settings['one_account_per_email']);
	}

	public function testDevLoginOnlyInDevelopment(): void
	{
		self::assertTrue(Settings::fromConfig(['env' => 'dev', 'signin' => ['dev_login' => true]])['dev_login']);
		self::assertFalse(Settings::fromConfig(['env' => 'prod', 'signin' => ['dev_login' => true]])['dev_login']);
		self::assertFalse(Settings::fromConfig(['signin' => ['dev_login' => true]])['dev_login']);
	}

	/** @return iterable<string,array{array}> */
	public static function badSettings(): iterable
	{
		yield 'not an array' => [['signin' => 'google']];
		yield 'unknown key' => [['signin' => ['method' => ['google']]]];
		yield 'methods not a list' => [['signin' => ['methods' => 'google']]];
		yield 'bad method name' => [['signin' => ['methods' => ['Google']]]];
		yield 'empty session key' => [['signin' => ['session_key' => '']]];
		yield 'table with SQL' => [['signin' => ['identities_table' => 'x; DROP TABLE users']]];
		yield 'external login path' => [['signin' => ['login_path' => 'https://evil.example/']]];
		yield 'protocol-relative path' => [['signin' => ['after_sign_in' => '//evil.example']]];
	}

	/** @dataProvider badSettings */
	#[\PHPUnit\Framework\Attributes\DataProvider('badSettings')]
	public function testBadSettingsAreRefused(array $config): void
	{
		$this->expectException(InvalidArgumentException::class);
		Settings::fromConfig($config);
	}

	public function testMethodsComeInRegistrationOrderOrTheConfiguredOrder(): void
	{
		Methods::register(new Method('google', 'Google', '/google/start'));
		Methods::register(new Method('passwordless', 'Email link', '/passwordless', 'passwordless/_form'));
		$names = fn (array $config): array => array_map(fn (Method $m): string => $m->name, Methods::enabled(Settings::fromConfig($config)));

		self::assertSame(['google', 'passwordless'], $names([]));
		self::assertSame(['passwordless', 'google'], $names(['signin' => ['methods' => ['passwordless', 'google']]]));
		self::assertSame(['google'], $names(['signin' => ['methods' => ['google']]]));
		self::assertSame(['google', 'passwordless', 'dev'], $names(['env' => 'dev', 'signin' => ['dev_login' => true]]));
		self::assertNull(Methods::enabledMethod(Settings::fromConfig(['signin' => ['methods' => ['google']]]), 'passwordless'));
	}

	public function testAConfiguredMethodNoPluginAddsIsAnError(): void
	{
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('facebook');
		Methods::enabled(Settings::fromConfig(['signin' => ['methods' => ['facebook']]]));
	}

	/** @return iterable<string,array{string,string,string,?string}> */
	public static function badMethods(): iterable
	{
		yield 'uppercase name' => ['Google', 'Google', '/google', null];
		yield 'empty label' => ['google', ' ', '/google', null];
		yield 'external start' => ['google', 'Google', 'https://accounts.google.com/', null];
		yield 'start without slash' => ['google', 'Google', 'google/start', null];
		yield 'partial outside views' => ['google', 'Google', '/google', '../config/config'];
	}

	/** @dataProvider badMethods */
	#[\PHPUnit\Framework\Attributes\DataProvider('badMethods')]
	public function testBadMethodsAreRefused(string $name, string $label, string $start, ?string $partial): void
	{
		$this->expectException(InvalidArgumentException::class);
		new Method($name, $label, $start, $partial);
	}

	public function testReturnPathsStayOnThisSite(): void
	{
		foreach (['/notes?x=1', '/'] as $good) {
			self::assertSame($good, ReturnPath::safe($good, 'fallback'));
		}
		foreach (['', 'notes', '//evil.com', '/\\evil.com', 'https://evil.com', "/x\r\nSet-Cookie: a=b", null, ['/x'], '/'.str_repeat('a', 2000)] as $bad) {
			self::assertSame('fallback', ReturnPath::safe($bad, 'fallback'), var_export($bad, true));
		}
		ReturnPath::remember('//evil.com');
		self::assertSame('/home', ReturnPath::take('/home'));
		ReturnPath::remember('/notes/5');
		self::assertSame('/notes/5', ReturnPath::take('/home'));
		self::assertSame('/home', ReturnPath::take('/home'), 'used once');
	}

	public function testStartLinksNeedThisSessionsToken(): void
	{
		$_SESSION['pooch_csrf_token'] = 'session-one';
		$token = StartLinks::tokenFor('session-one');
		self::assertTrue(StartLinks::isValid($token));
		self::assertNotSame('session-one', $token, 'the CSRF token itself never goes in a URL');
		foreach ([null, '', 'session-one', ['x'], StartLinks::tokenFor('session-two')] as $bad) {
			self::assertFalse(StartLinks::isValid($bad), var_export($bad, true));
		}
		$_SESSION = [];
		self::assertFalse(StartLinks::isValid($token), 'no session token: nothing is valid');
	}
}
