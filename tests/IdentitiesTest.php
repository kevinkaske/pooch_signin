<?php
declare(strict_types=1);

namespace PoochSignin\Tests;

use InvalidArgumentException;
use MysqliDb;
use PHPUnit\Framework\TestCase;
use PoochSignin\AlreadyLinked;
use PoochSignin\Identities;
use PoochSignin\LastSignIn;
use RuntimeException;

/** Runs against MySQL (DB_TEST_DATABASE, default pooch_signin_test). Skipped without a server. */
final class IdentitiesTest extends TestCase
{
	private MysqliDb $db;
	private Identities $identities;

	protected function setUp(): void
	{
		$this->db = TestDatabase::connect($this);
		$this->identities = new Identities($this->db, 'members_identities', 'member_id');
	}

	private function newUser(): callable
	{
		return fn (array $profile): int => (int) $this->db->insert('members', ['name' => $profile['name'] ?? null]);
	}

	public function testFirstSignInCreatesTheUserAndLaterOnesFindIt(): void
	{
		$id = $this->identities->signIn('google', '1234', ['name' => 'Ana', 'email' => 'ana@example.com', 'email_verified' => true], $this->newUser());
		self::assertSame($id, $this->identities->signIn('google', '1234', [], fn () => self::fail('no new user')));
		self::assertSame($id, $this->identities->userFor('google', '1234'));
		self::assertSame(1, (int) $this->db->getValue('members', 'COUNT(*)'));
	}

	public function testMethodAndSubjectMatchOnlyExactly(): void
	{
		$id = $this->identities->signIn('google', 'Same', [], $this->newUser());
		foreach (['same', 'SAME', 'Sáme', 'Same ', ' Same'] as $other) {
			self::assertNull($this->identities->userFor('google', $other), $other);
			self::assertNotSame($id, $this->identities->signIn('google', $other, [], $this->newUser()), $other);
		}
		self::assertNull($this->identities->userFor('facebook', 'Same'), 'another method with the same id is another person');
		self::assertSame($id, $this->identities->userFor('google', 'Same'));
	}

	public function testLongSubjectsDontCollide(): void
	{
		$a = 'x'.str_repeat('y', 250).'1';
		$b = 'x'.str_repeat('y', 250).'2';
		$first = $this->identities->signIn('google', $a, [], $this->newUser());
		$second = $this->identities->signIn('google', $b, [], $this->newUser());
		self::assertNotSame($first, $second);
	}

	/** @return iterable<string,array{string,string}> */
	public static function badSignIns(): iterable
	{
		yield 'bad method' => ['Google', '1'];
		yield 'empty subject' => ['google', ''];
		yield 'subject too long' => ['google', str_repeat('a', 256)];
		yield 'control character' => ['google', "a\nb"];
		yield 'invalid UTF-8' => ['google', "a\xff"];
	}

	/** @dataProvider badSignIns */
	#[\PHPUnit\Framework\Attributes\DataProvider('badSignIns')]
	public function testBadSignInsAreRefused(string $method, string $subject): void
	{
		$this->expectException(InvalidArgumentException::class);
		$this->identities->signIn($method, $subject, [], $this->newUser());
	}

	public function testAFailedUserCreationSavesNothing(): void
	{
		try {
			$this->identities->signIn('google', '1', [], function (): int {
				$this->db->insert('members', ['name' => 'half']);
				throw new RuntimeException('app failed');
			});
			self::fail('expected the exception');
		} catch (RuntimeException $e) {
			self::assertSame('app failed', $e->getMessage());
		}
		self::assertSame(0, (int) $this->db->getValue('members', 'COUNT(*)'));
		self::assertNull($this->identities->userFor('google', '1'));
	}

	public function testLinkingAddsASignInButNeverMovesAnothersUsers(): void
	{
		$ana = $this->identities->signIn('google', 'ana', [], $this->newUser());
		$ben = $this->identities->signIn('google', 'ben', [], $this->newUser());
		$this->identities->link($ana, 'passwordless', 'ana@example.com', ['email' => 'ana@example.com', 'email_verified' => true]);
		$this->identities->link($ana, 'passwordless', 'ana@example.com', []); // again: nothing changes
		self::assertSame($ana, $this->identities->userFor('passwordless', 'ana@example.com'));
		self::assertSame(['google', 'passwordless'], $this->identities->methodsFor($ana));

		$this->expectException(AlreadyLinked::class);
		$this->identities->link($ben, 'passwordless', 'ana@example.com', []);
	}

	public function testOnlyVerifiedEmailsSuggestAnAccount(): void
	{
		$ana = $this->identities->signIn('google', 'ana', ['email' => 'ana@example.com', 'email_verified' => true], $this->newUser());
		$this->identities->signIn('facebook', 'imposter', ['email' => 'ana@example.com', 'email_verified' => false], $this->newUser());
		$this->identities->signIn('facebook', 'sloppy', ['email' => 'ana@example.com', 'email_verified' => 'true'], $this->newUser());
		self::assertSame([$ana], $this->identities->usersWithVerifiedEmail('ana@example.com'));
		self::assertSame([$ana], $this->identities->usersWithVerifiedEmail(' ana@example.com '));
		self::assertSame([], $this->identities->usersWithVerifiedEmail(''));
		self::assertSame([], $this->identities->usersWithVerifiedEmail('ben@example.com'));
	}

	public function testEmailsAreCheckedBeforeTheyAreStored(): void
	{
		self::assertNull(Identities::email(['email' => 'not an email']));
		self::assertNull(Identities::email(['email' => "a@b.c\r\nBcc: x@y.z"]));
		self::assertNull(Identities::email(['email' => str_repeat('a', 320).'@b.c']));
		self::assertSame('a@b.c', Identities::email(['email' => ' a@b.c ']));
		self::assertSame(0, Identities::emailVerified(['email_verified' => true]), 'verified, but no email');
		self::assertSame(1, Identities::emailVerified(['email' => 'a@b.c', 'email_verified' => true]));
	}

	public function testRemovingNeverLeavesAnAccountWithoutASignIn(): void
	{
		$ana = $this->identities->signIn('google', 'ana', [], $this->newUser());
		$ben = $this->identities->signIn('google', 'ben', [], $this->newUser());
		$this->identities->link($ana, 'passwordless', 'ana@example.com', []);
		[$google, $link] = $this->identities->forUser($ana);
		$benRow = $this->identities->forUser($ben)[0];

		self::assertFalse($this->identities->remove($ana, (int) $benRow['id']), "Ben's sign-in isn't Ana's to remove");
		self::assertSame($ben, $this->identities->userFor('google', 'ben'));
		self::assertTrue($this->identities->remove($ana, (int) $google['id']));
		self::assertSame(['passwordless'], $this->identities->methodsFor($ana));

		$this->expectException(LastSignIn::class);
		$this->identities->remove($ana, (int) $link['id']);
	}
}
