<?php
//Copy to controllers/signin_controller.php. The sign-in page is /signin; add a route such as
//array('/login', 'signin', 'index') to $config['routes'] to also answer /login.
class SigninController extends ApplicationController{
	use PoochSignin\SigninActions;

	//Pooch answers anything but POST with 405 before these run. dev and add/confirm handle
	//GET themselves.
	public $post_only_actions = array('logout', 'separate', 'remove');
}
