<?php
//What to add to your controllers/application_controller.php (keep what's already in it).
class ApplicationController extends Controller{
	use PoochSignin\SignedIn;

	//The first time someone signs in with a sign-in nobody has used, make their user and return
	//its id. $profile has 'method' ('google', 'passwordless'...) and may have 'name', 'email'
	//and 'email_verified'. Never look up an existing user by email here: a matching email isn't
	//proof that it's the same person (the core offers to connect accounts safely instead).
	protected function signinCreateUser(array $profile): int {
		return (int) $this->db->insert('users', array(
			'name' => isset($profile['name']) ? mb_substr((string) $profile['name'], 0, 190) : null,
			'email' => isset($profile['email']) ? $profile['email'] : null, //contact only
			'created_at' => gmdate('Y-m-d H:i:s'),
		));
	}
}
