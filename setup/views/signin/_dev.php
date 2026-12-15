<form method="post" action="<?php echo h(basePath()); ?>/signin/dev">
	<?php echo csrfField(); ?>
	<label for="signin-dev-name">Test user (development only)</label>
	<input id="signin-dev-name" name="name" type="text" placeholder="someone@example.test" required>
	<button type="submit">Sign in</button>
</form>
