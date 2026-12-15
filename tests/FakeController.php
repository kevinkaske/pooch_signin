<?php
declare(strict_types=1);

namespace PoochSignin\Tests;

use MysqliDb;
use PoochSignin\SignedIn;
use PoochSignin\SigninActions;

/** The app's ApplicationController + the setup SigninController, with Pooch's endings turned into exceptions */
final class FakeController
{
	use SignedIn;
	use SigninActions {
		signinComplete as public;
		signinFailed as public;
		signinNeedsFreshSignIn as public;
	}

	public array $values = [];
	public int $newSessionIds = 0;
	/** @var list<array{int,string}> */
	public array $signedInHooks = [];
	/** Replaces signinCreateUser()'s insert when set */
	public ?\Closure $createUser = null;

	public function __construct(public MysqliDb $db, public array $config)
	{
	}

	public function account(int $userId): array
	{
		return $this->signinAccount($userId);
	}

	public function userId(): ?int
	{
		return $this->signinUserId();
	}

	public function redirect($url, $allow_external = false): void
	{
		throw new Stopped('redirect', (string) $url);
	}

	public function halt($status, $message = ''): void
	{
		throw new Stopped('halt', (string) $message, (int) $status);
	}

	public function notFound(): void
	{
		throw new Stopped('notFound', '', 404);
	}

	protected function signinCreateUser(array $profile): int
	{
		if ($this->createUser !== null) {
			return ($this->createUser)($profile);
		}
		return (int) $this->db->insert('members', ['name' => $profile['method'].':'.($profile['name'] ?? '')]);
	}

	protected function signinNewSessionId(): void
	{
		$this->newSessionIds++;
	}

	protected function signinSignedIn(int $userId, string $method, array $profile): void
	{
		$this->signedInHooks[] = [$userId, $method];
	}
}
