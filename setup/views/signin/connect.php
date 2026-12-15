<h1>You already have an account</h1>
<p>An account with <?php echo h($view_data['email']); ?> already exists. To use <?php echo h($view_data['method']); ?>
	with it, sign in the way you did before:</p>
<?php if ($view_data['methods'] === array()) { ?>
	<p>That account's sign-in methods aren't available here. Contact support to connect them.</p>
<?php } ?>
<?php foreach ($view_data['methods'] as $method) { ?>
	<p><a href="<?php echo h($method['url']); ?>">Sign in with <?php echo h($method['label']); ?></a></p>
<?php } ?>
<?php if ($view_data['allow_separate']) { ?>
	<form method="post" action="<?php echo h(basePath()); ?>/signin/separate">
		<?php echo csrfField(); ?>
		<button type="submit">Make a separate account instead</button>
	</form>
<?php } ?>
